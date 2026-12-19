<?php

class jeehost {
	/** Seul un refus explicite « busy » peut être retenté sans rejouer une tâche acceptée. */
	public const BUSY = 40901;
	public const TASK_STATUSES = array('running', 'succeeded', 'failed', 'interrupted');
	public const IDENTIFIER_PATTERN = '/^[a-z][a-z0-9-]{0,31}$/D';
	private const HARDWARE_CONFIG = 'jeehost::hardware';
	/** Clé de cache d'un échec récent de /info : évite un appel HTTP (2 s) à chaque lecture. */
	private const HARDWARE_FAILURE_CACHE = 'jeehost::hardware::failure';
	private const HARDWARE_FAILURE_LIFETIME = 60;

	public static function isDetected(): bool {
		self::loadEnvironment();
		return (string) getenv('JEEHOST_API_URL') !== '' || (string) getenv('JEEHOST_API_KEY') !== '';
	}

	/** Apache et les scripts de dépendances peuvent perdre l'environnement du conteneur. */
	private static function loadEnvironment(): void {
		static $checked = false;
		if ($checked || !is_file('/.dockerenv') || (getenv('JEEHOST_API_URL') && getenv('JEEHOST_API_KEY'))) {
			return;
		}
		$checked = true;
		$environment = @file_get_contents('/proc/1/environ');
		if ($environment === false && function_exists('shell_exec')) {
			$environment = shell_exec("sudo -n /usr/bin/grep -azE '^JEEHOST_API_(URL|KEY)=.' /proc/1/environ 2>/dev/null");
		}
		foreach (explode("\0", (string) $environment) as $entry) {
			if (preg_match('/^(JEEHOST_API_(?:URL|KEY))=.+$/D', $entry, $matches) && (string) getenv($matches[1]) === '') {
				putenv($entry);
			}
		}
	}

	/** Le calendrier et les seuils de retard restent sous la responsabilité de Jeehost. */
	public static function checkUnattendedUpgrades(): void {
		if (!self::isDetected()) {
			return;
		}
		try {
			$status = self::request('/host/unattended-upgrades', null, 8, 200);
		} catch (Exception $e) {
			// Les anciennes versions ne proposent pas cette route. Conserver les alertes sur erreur.
			if ($e->getCode() !== 404) {
				log::add('jeehost', 'warning', __('Impossible de vérifier les mises à jour automatiques de Jeehost.', __FILE__));
			}
			return;
		}
		self::syncUnattendedAlerts($status);
	}

	private static function syncUnattendedAlerts(array $status): void {
		if (!is_bool($status['enabled'] ?? null)) {
			return;
		}
		$enabled = $status['enabled'];
		$alerts = [
			'jeehostAptLists' => ['lists_overdue', __('Jeehost n’a pas pu actualiser les dépôts Debian dans le délai prévu.', __FILE__)],
			'jeehostAptRun' => ['run_overdue', __('Les mises à jour automatiques de sécurité Debian sont en retard. Vérifiez la configuration de la machine dans Jeedom.', __FILE__)],
			'jeehostAptInactive' => ['active', __('Les mises à jour automatiques de Debian sont activées mais la planification de Jeehost est inactive.', __FILE__)],
			'jeehostReboot' => ['reboot_required', __('Jeehost signale qu’un redémarrage complet de la box est nécessaire pour appliquer les mises à jour.', __FILE__)],
		];
		foreach ($alerts as $id => [$field, $text]) {
			// Un redémarrage peut aussi être demandé après une mise à jour manuelle.
			if (!$enabled && $field !== 'reboot_required') {
				$show = false;
			} elseif (!is_bool($status[$field] ?? null)) {
				continue;
			} else {
				$show = $field === 'active' ? !$status[$field] : $status[$field];
			}
			$exists = !empty(message::byPluginLogicalId('core', $id));
			if ($show && !$exists) {
				message::add('core', $text, '', $id, true, null, true, 'warning');
			} elseif (!$show && $exists) {
				message::removeAll('core', $id);
			}
		}
	}

	public static function getHardwareName(): string {
		$hardware = config::byKey(self::HARDWARE_CONFIG, 'core', array());
		if (is_string($hardware) && $hardware !== '') {
			return $hardware;
		}

		$previous = $hardware['name'] ?? null;
		$fallback = is_string($previous) && $previous !== '' ? $previous : 'diy';
		if (cache::byKey(self::HARDWARE_FAILURE_CACHE)->getValue(0) == 1) {
			return $fallback;
		}
		$lock = self::openHardwareLock();
		if ($lock === false) {
			return $fallback;
		}
		try {
			if (!flock($lock, LOCK_EX | LOCK_NB)) {
				return $fallback;
			}
			$hardware = config::byKey(self::HARDWARE_CONFIG, 'core', array(), true);
			if (is_string($hardware) && $hardware !== '') {
				return $hardware;
			}

			if (is_array($hardware) && $hardware !== array()) {
				$previous = $hardware['name'] ?? null;
				if (is_string($previous) && $previous !== '' && $previous !== 'diy') {
					config::save(self::HARDWARE_CONFIG, $previous);
					return $previous;
				}
				// The previous format also stored DIY when the API was unavailable.
				config::remove(self::HARDWARE_CONFIG);
			}

			try {
				$info = self::request('/info', null, 2);
			} catch (Exception $e) {
				cache::set(self::HARDWARE_FAILURE_CACHE, 1, self::HARDWARE_FAILURE_LIFETIME);
				return 'diy';
			}
			// Type inconnu : on garde le type brut (ou diy) pour ne pas réinterroger l'API à chaque lecture.
			$detected = self::normalizeHardware($info['host'] ?? array()) ?? self::rawHardware($info['host'] ?? array());
			config::save(self::HARDWARE_CONFIG, $detected);
			return $detected;
		} finally {
			fclose($lock);
		}
	}

	private static function rawHardware($host): string {
		$type = is_array($host) ? ($host['machine_type'] ?? null) : null;
		return is_string($type) && trim($type) !== '' ? trim($type) : 'diy';
	}

	public static function resetHardwareName(): void {
		cache::delete(self::HARDWARE_FAILURE_CACHE);
		$lock = self::openHardwareLock();
		if ($lock === false) {
			config::remove(self::HARDWARE_CONFIG);
			return;
		}
		try {
			flock($lock, LOCK_EX);
			config::remove(self::HARDWARE_CONFIG);
		} finally {
			fclose($lock);
		}
	}

	private static function openHardwareLock() {
		$path = jeedom::getTmpFolder() . '/jeehost-hardware.lock';
		// Restore and consistency can create the lock as root before the web worker uses it.
		$lock = @fopen($path, 'r');
		return $lock !== false ? $lock : @fopen($path, 'c');
	}

	private static function normalizeHardware($host): ?string {
		if (!is_array($host)) {
			return null;
		}
		$type = $host['machine_type'] ?? null;
		if (!is_string($type)) {
			return null;
		}
		if ($type !== 'Raspberry Pi') {
			$types = array('Luna' => 'Luna', 'Atlas' => 'Atlas', 'Smart' => 'smart', 'Odroid' => 'odroid', 'DIY' => 'diy');
			return $types[$type] ?? null;
		}

		$model = $host['model'] ?? '';
		if (!is_string($model)) {
			return 'rpi';
		}
		// Keep the identifiers used by existing Core and plugin compatibility checks.
		$models = array(
			'Raspberry Pi Model A' => 'RPI 1 A',
			'Raspberry Pi Model A+' => 'RPI 1 A+',
			'Raspberry Pi Model B' => 'RPI 1 B',
			'Raspberry Pi Model B+' => 'RPI 1 B+',
			'Raspberry Pi 2 Model B' => 'RPI 2 B',
			'Raspberry Pi 3 Model A+' => 'RPI 3 A+',
			'Raspberry Pi 3 Model B' => 'RPI 3 B',
			'Raspberry Pi 3 Model B+' => 'RPI 3 B+',
			'Raspberry Pi 4 Model B' => 'RPI 4 B',
			'Raspberry Pi 5 Model B' => 'RPI 5',
			'Raspberry Pi Zero' => 'RPI Zero',
			'Raspberry Pi Zero W' => 'RPI Zero W',
			'Raspberry Pi Zero 2 W' => 'RPI Zero 2 W',
			'Raspberry Pi Compute Module' => 'RPI 1 Compute',
			'Raspberry Pi Compute Module 3' => 'RPI 3 Compute',
			'Raspberry Pi Compute Module 3 Plus' => 'RPI 3 Compute+',
			'Raspberry Pi Compute Module 4' => 'RPI 4 Compute',
			'Raspberry Pi Compute Module 4S' => 'RPI 4S Compute',
			'Raspberry Pi Compute Module 5' => 'RPI 5 Compute',
			'Raspberry Pi 400' => 'RPI 400',
			'Raspberry Pi 500' => 'RPI 500',
			'Raspberry Pi 500+' => 'RPI 500+',
		);
		return $models[preg_replace('/ Rev [0-9.]+$/D', '', $model)] ?? 'rpi';
	}

	public static function checkConfiguration(bool $requireGeneratedKey = false): void {
		$api = self::credentials();
		if ($requireGeneratedKey && (!preg_match('/^[a-f0-9]{64}$/D', $api['key']) || !parse_url($api['url'], PHP_URL_PORT))) {
			throw new RuntimeException(__('Configuration de l’API Jeehost invalide.', __FILE__));
		}
	}

	private static function credentials(): array {
		self::loadEnvironment();
		$url = rtrim((string) getenv('JEEHOST_API_URL'), '/');
		$key = (string) getenv('JEEHOST_API_KEY');
		$parts = parse_url($url) ?: array();
		$localApi = ($parts['scheme'] ?? '') === 'http'
			&& in_array($parts['host'] ?? '', array('127.0.0.1', '[::1]'), true)
			&& ($parts['path'] ?? '') === '/api/v1'
			&& !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment']);

		if (!$localApi || $key === '') {
			throw new Exception(__('Configuration de l’API locale Jeehost absente ou invalide', __FILE__));
		}
		return array('url' => $url, 'key' => $key);
	}

	public static function redact(string $message): string {
		return str_replace((string) getenv('JEEHOST_API_KEY'), '[masquée]', $message);
	}

	public static function request(string $path, ?array $body = null, int $timeout = 8, ?int $expected = null): array {
		list($code, $response) = self::exchange($path, $body, $timeout);
		$result = is_string($response) ? json_decode($response, true) : null;
		if ($code < 200 || $code >= 300 || ($expected !== null && $code !== $expected) || !is_array($result)) {
			// Une tâche acceptée ne doit jamais être relancée sur erreur de lecture de son état.
			if ($code === 409 && ($result['error']['code'] ?? '') === 'busy' && str_starts_with($path, '/services/')) {
				throw new RuntimeException(__('Une opération Jeehost est en cours.', __FILE__), self::BUSY);
			}
			if (is_string($result['error']['message'] ?? null)) {
				throw new RuntimeException(substr(self::redact($result['error']['message']), 0, 512), $code);
			}
			throw new Exception(__('API locale Jeehost indisponible ou requête refusée', __FILE__) . ' (HTTP ' . $code . ')', $code);
		}
		return $result;
	}

	/** @return array{0: int, 1: mixed} */
	public static function requestResponse(string $path, ?array $body = null, int $timeout = 8): array {
		list($code, $response) = self::exchange($path, $body, $timeout);
		return array($code, is_string($response) ? json_decode($response) : null);
	}

	/** @param resource $stream */
	public static function requestLogArchive($stream): int {
		$remaining = 110 * 1024 * 1024;
		[$status, $completed] = self::exchange('/logs/archive', null, 75, array(
			CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($stream, &$remaining): int {
				$length = strlen($chunk);
				if ($length > $remaining) {
					return 0;
				}
				$remaining -= $length;
				return (int) fwrite($stream, $chunk);
			},
		));
		return $completed === true ? $status : 0;
	}

	private static function exchange(string $path, ?array $body, int $timeout, array $options = array()): array {
		if ($timeout < 1 || $path === '' || $path[0] !== '/') {
			throw new InvalidArgumentException(__('Requête API Jeehost invalide', __FILE__));
		}
		$credentials = self::credentials();
		$http = new com_http($credentials['url'] . $path);
		$http->setHeader(array('Authorization: Bearer ' . $credentials['key'], 'Content-Type: application/json'));
		$http->setCURLOPT(array(
			CURLOPT_CONNECTTIMEOUT => min(2, $timeout),
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROXY => '',
		) + $options);
		$http->setNoReportError(true);
		if ($body !== null) {
			$http->setPost(json_encode((object) $body, JSON_THROW_ON_ERROR));
		}
		$response = $http->exec($timeout, 1);
		return array((int) $http->getHttpCode(), $response);
	}

	private static function identifier(string $value): string {
		if (!preg_match(self::IDENTIFIER_PATTERN, $value)) {
			throw new InvalidArgumentException(__('Identifiant de service ou d’action Jeehost invalide', __FILE__));
		}
		return $value;
	}

	public static function getService(string $service, int $timeout = 8): array {
		return self::request('/services/' . self::identifier($service), null, $timeout, 200);
	}

	public static function registerPluginService(string $plugin, string $service): bool {
		if ($plugin === 'core' || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $plugin)) {
			throw new InvalidArgumentException(__('Identifiant de plugin invalide', __FILE__));
		}
		$service = self::identifier($service);
		$path = dirname(__DIR__, 2) . '/plugins/' . $plugin . '/plugin_info/jeehost-' . $service . '.json';
		return self::registerServiceDefinition($service, $path, array('plugin' => $plugin)) !== null;
	}

	public static function registerCoreService(string $service): ?string {
		$service = self::identifier($service);
		return self::registerServiceDefinition($service, __DIR__ . '/../config/jeehost-' . $service . '.json', array('owner' => 'core'));
	}

	private static function registerServiceDefinition(string $service, string $path, array $owner): ?string {
		$contents = is_file($path) ? file_get_contents($path, false, null, 0, 65537) : false;
		if ($contents === false || strlen($contents) > 65536) {
			throw new RuntimeException(__('Description du service Jeehost absente ou trop volumineuse', __FILE__));
		}
		$definition = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
		if (!is_object($definition) || ($definition->id ?? '') !== $service) {
			throw new RuntimeException(__('Description du service Jeehost invalide', __FILE__));
		}
		[$status, $result] = self::requestResponse('/services/' . $service . '/definition', $owner + array('definition' => $definition));
		if ($status === 404 && ($result->error->code ?? '') === 'not_found') {
			return null;
		}
		if ($status === 409 && ($result->error->code ?? '') === 'busy') {
			throw new RuntimeException(__('Une opération Jeehost est en cours.', __FILE__), self::BUSY);
		}
		if ($status !== 200 || ($result->id ?? '') !== $service) {
			throw new RuntimeException(self::redact($result->error->message ?? __('Déclaration du service Jeehost refusée', __FILE__)), $status);
		}
		return hash('sha256', $contents);
	}

	public static function serviceAction(string $service, string $action, array $request = array()): array {
		$path = '/services/' . self::identifier($service) . '/actions/' . self::identifier($action);
		return self::validateTask(self::request($path, $request, 8, 202));
	}

	public static function validTaskId(mixed $id): bool {
		return is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1;
	}

	private static function validateTask(array $task, ?string $id = null): array {
		if (!self::validTaskId($task['id'] ?? null)
			|| ($id !== null && $task['id'] !== $id)
			|| !in_array($task['status'] ?? '', self::TASK_STATUSES, true)) {
			throw new RuntimeException(__('Réponse de tâche Jeehost invalide.', __FILE__));
		}
		return $task;
	}

	public static function getTask(string $id, int $timeout = 8): array {
		if (!self::validTaskId($id)) {
			throw new InvalidArgumentException(__('Identifiant de tâche Jeehost invalide', __FILE__));
		}
		return self::validateTask(self::request('/tasks/' . $id, null, $timeout, 200), $id);
	}

	public static function waitTask(string $id, int $timeout = 20): array {
		if ($timeout < 1) {
			throw new InvalidArgumentException(__('Délai d’attente Jeehost invalide', __FILE__));
		}
		$deadline = microtime(true) + $timeout;
		while (($remaining = $deadline - microtime(true)) > 0) {
			$task = self::getTask($id, min(8, (int) ceil($remaining)));
			if ($task['status'] !== 'running') {
				return $task;
			}
			$remaining = max(0, $deadline - microtime(true));
			usleep((int) min(250000, $remaining * 1000000));
		}
		throw new Exception(__('Une opération est encore en cours dans Jeehost', __FILE__));
	}
}
