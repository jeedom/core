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
			self::warning($id, $show, $text);
		}
	}

	private const SYNC_CACHE = 'jeehost::sync';
	private const TRIGGERS = [
		'power.changed' => 'jeehost_power', 'battery.changed' => 'jeehost_battery',
		'internet.changed' => 'jeehost_internet', 'cellular.changed' => 'jeehost_cellular',
		'service.changed' => 'jeehost_service', 'container.changed' => 'jeehost_container',
		'container.restarted' => 'jeehost_container', 'task.finished' => 'jeehost_task',
		'apt.completed' => 'jeehost_apt', 'availability.changed' => 'jeehost_availability',
	];

	/** Une seule lecture locale par minute. Les écrans et les scénarios ne consultent que le cache. */
	public static function sync(): void {
		if (!self::isDetected()) {
			return;
		}
		$old = cache::byKey(self::SYNC_CACHE)->getValue([]);
		if (($old['retry'] ?? 0) > time()) {
			return;
		}
		$cursor = $old['revision'] ?? 0;
		try {
			[$code, $body] = self::requestResponse('/sync' . ($cursor ? '?since=' . $cursor : ''), null, 2);
		} catch (Exception $e) {
			$code = 0;
		}
		$failures = $old['failures'] ?? 0;
		$offline = $failures >= 3;
		$next = $old;
		$failed = false;
		$events = [];
		$changes = [];
		if ($code === 404) {
			// Ancien Jeehost. Rechercher la nouvelle API chaque heure, conserver le contrôle APT quotidien.
			$next = ['retry' => time() + 3600, 'legacy' => $old['legacy'] ?? 0];
			if ($next['legacy'] <= time()) {
				self::checkUnattendedUpgrades();
				$next['legacy'] = time() + 86400;
			}
			if (!isset($old['legacy'])) {
				$changes[] = 'availability';
			}
		} elseif ($code === 204 && $cursor) {
			if (!$failures) {
				return;
			}
		} elseif ($code === 200 && self::validSnapshot($body, $cursor)) {
			$states = (array) $body->states;
			foreach (['apt', 'services', 'containers'] as $name) {
				if (isset($states[$name])) {
					$states[$name] = (array) $states[$name];
				}
			}
			$alerts = [];
			foreach ($body->alerts as $alert) {
				$alerts[$alert->id][] = $alert->key ?? '';
			}
			$next = ['revision' => $body->revision, 'states' => $states, 'alerts' => $alerts];
			if ($body->reset) {
				$changes[] = 'reset';
			} else {
				foreach ($body->events as $entry) {
					if (isset(self::TRIGGERS[$entry->type]) && $entry->type !== 'availability.changed') {
						$events[] = (array) $entry;
					}
				}
			}
			foreach (['apt', 'services', 'containers', 'internet', 'cellular', 'uplink'] as $name) {
				if (($states[$name] ?? null) !== ($old['states'][$name] ?? null)) {
					$changes[] = $name;
				}
			}
			if ($alerts !== ($old['alerts'] ?? null) || $body->reset || array_diff_key($states, $old['states'] ?? [])) {
				self::syncAlerts($states, $alerts);
			}
			$changes[] = 'health';
		} else {
			if ($offline) {
				return;
			}
			$next['failures'] = ++$failures;
			$failed = true;
			if ($failures < 3) {
				cache::set(self::SYNC_CACHE, $next);
				return;
			}
		}

		if (!$failed) {
			unset($next['failures']);
		}
		if ($failed !== $offline || (!isset($old['revision']) && !isset($old['legacy']))) {
			self::warning('jeehostUnavailable', $failed, __('La synchronisation avec Jeehost a échoué trois fois de suite.', __FILE__));
			$changes[] = 'availability';
			if ($failed !== $offline) {
				$events[] = ['type' => 'availability.changed', 'at' => time(), 'value' => $failed ? 'offline' : 'online', 'previous' => $failed ? 'online' : 'offline'];
			}
		}
		// Avancer le curseur avant de lancer les scénarios, même si l’un d’eux échoue.
		$next['history'] = array_slice(array_merge($old['history'] ?? [], $events), -20);
		cache::set(self::SYNC_CACHE, $next);
		if ($events) {
			$changes[] = 'events';
		}
		if ($changes) {
			event::add('jeehost::update', ['changes' => array_values(array_unique($changes))]);
		}
		foreach ($events as $entry) {
			try {
				jeedom::event(self::TRIGGERS[$entry['type']], false, [
					'trigger_value' => $entry['value'], 'jeehost_id' => $entry['key'] ?? '',
					'jeehost_previous' => $entry['previous'] ?? '', 'jeehost_event' => $entry['type'],
					'jeehost_time' => $entry['at'], 'jeehost_task_id' => $entry['task'] ?? '',
				]);
			} catch (Throwable $e) {
				log::add('jeehost', 'error', log::exception($e));
			}
		}
	}

	/** Une réponse partielle ou incohérente ne peut ni lever une alerte ni déclencher un scénario. */
	private static function validSnapshot($data, int $cursor): bool {
		if (!is_int($data->revision ?? null) || $data->revision < 1 || !is_bool($data->reset ?? null)
			|| !is_object($data->states ?? null) || !is_array($data->alerts ?? null) || !is_array($data->events ?? null)
			|| ($data->reset ? !empty($data->events) : (!$cursor || $data->revision <= $cursor)) || count($data->events) > 128) {
			return false;
		}
		$valid = static fn($s) => is_string($s) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $s);
		$s = $data->states;
		foreach (['cpu', 'memory', 'disk', 'battery', 'temperature'] as $key) {
			if (property_exists($s, $key) && (!is_int($s->$key) || $s->$key < ($key === 'temperature' ? -40 : 0) || $s->$key > ($key === 'temperature' ? 150 : 100))) {
				return false;
			}
		}
		foreach (['power', 'internet', 'cellular', 'uplink'] as $key) {
			if (property_exists($s, $key) && !($key === 'uplink' && $s->$key === '') && !$valid($s->$key)) {
				return false;
			}
		}
		foreach (['services', 'containers'] as $key) {
			if (!property_exists($s, $key)) {
				continue;
			}
			if (!is_object($s->$key)) {
				return false;
			}
			foreach ($s->$key as $name => $state) {
				if (!$valid((string) $name) || !$valid($state)) {
					return false;
				}
			}
		}
		foreach (['reboot', 'restart_recommended'] as $key) {
			if (property_exists($s, $key) && !is_bool($s->$key)) {
				return false;
			}
		}
		if ((isset($s->power) && !in_array($s->power, ['mains', 'battery'], true))
			|| (isset($s->internet) && !in_array($s->internet, ['online', 'offline', 'disabled'], true))) {
			return false;
		}
		if (property_exists($s, 'apt') && (!is_bool($s->apt->enabled ?? null) || !is_bool($s->apt->active ?? null)
			|| !is_bool($s->apt->lists_overdue ?? null) || !is_bool($s->apt->run_overdue ?? null)
			|| !in_array($s->apt->frequency ?? null, ['daily', 'weekly', 'monthly'], true))) {
			return false;
		}
		foreach ($data->alerts as $entry) {
			if (!$valid($entry->id ?? null) || !$valid($entry->level ?? null) || (isset($entry->key) && !$valid($entry->key))) {
				return false;
			}
		}
		foreach (['apt.lists.overdue' => $s->apt->lists_overdue ?? false, 'apt.upgrade.overdue' => $s->apt->run_overdue ?? false,
			'apt.inactive' => !($s->apt->active ?? true)] as $id => $flag) {
			if ((($s->apt->enabled ?? false) && $flag) !== in_array($id, array_column($data->alerts, 'id'), true)) {
				return false;
			}
		}
		foreach ($data->events as $entry) {
			if (!is_int($entry->id ?? null) || $entry->id <= $cursor || $entry->id > $data->revision
				|| !is_int($entry->at ?? null) || !$valid($entry->type ?? null) || !$valid($entry->value ?? null)) {
				return false;
			}
			foreach (['key', 'previous', 'task'] as $key) {
				if (property_exists($entry, $key) && !$valid($entry->$key)) {
					return false;
				}
			}
			$cursor = $entry->id;
		}
		return true;
	}

	private static function warning(string $id, bool $show, string $text): void {
		$exists = !empty(message::byPluginLogicalId('core', $id));
		if ($show && !$exists) {
			message::add('core', $text, '', $id, true, null, true, 'warning');
		} elseif (!$show && $exists) {
			message::removeAll('core', $id);
		}
	}

	private static function syncAlerts(array $states, array $alerts): void {
		if (isset($states['apt'])) {
			self::syncUnattendedAlerts([
				'enabled' => $states['apt']['enabled'], 'active' => !isset($alerts['apt.inactive']),
				'lists_overdue' => isset($alerts['apt.lists.overdue']), 'run_overdue' => isset($alerts['apt.upgrade.overdue']),
			]);
		}
		if (isset($states['reboot'])) {
			self::syncUnattendedAlerts(['enabled' => true, 'reboot_required' => isset($alerts['reboot.required'])]);
		}
		if (isset($states['restart_recommended'])) {
			self::warning('jeehostRestart', isset($alerts['restart.recommended']), __('Jeehost recommande un redémarrage de la box pour actualiser les services.', __FILE__));
		}
		if (isset($states['disk'])) {
			self::warning('jeehostDisk', isset($alerts['disk.full']), __('Le disque de Jeehost est occupé à au moins 90 %.', __FILE__));
		}
		if (isset($states['services'])) {
			self::warning('jeehostService', isset($alerts['service.error']), __('Un service Jeehost est en erreur. Consultez la page Santé pour identifier le service.', __FILE__));
		}
	}

	/** Lecture pour les plugins et les expressions de scénario, sans requête vers l’hôte. */
	public static function state(string $key, $default = '') {
		$sync = cache::byKey(self::SYNC_CACHE)->getValue([]);
		if (!$sync || !self::isDetected()) {
			return $default;
		}
		if ($key === 'availability') {
			return ($sync['failures'] ?? 0) >= 3 ? 'offline' : (isset($sync['revision']) ? 'online' : $default);
		}
		if (($sync['failures'] ?? 0) >= 3) {
			return $default;
		}
		$states = $sync['states'] ?? [];
		$path = explode('.', $key, 2);
		if (count($path) === 2 && in_array($path[0], ['services', 'containers', 'apt'], true)) {
			$value = $states[$path[0]][$path[1]] ?? null;
		} elseif (in_array($key, ['cpu', 'memory', 'disk', 'temperature', 'battery', 'power', 'internet', 'cellular', 'uplink', 'reboot', 'restart_recommended'], true)) {
			$value = $states[$key] ?? null;
		} else {
			return $default;
		}
		return is_bool($value) ? (int) $value : (is_scalar($value) ? $value : $default);
	}

	public static function syncHealth(): array {
		$sync = cache::byKey(self::SYNC_CACHE)->getValue([]);
		$states = $sync['states'] ?? [];
		$alerts = $sync['alerts'] ?? [];
		$checks = [];
		$add = static function ($key, $name, $result, $state = true, $comment = '') use (&$checks) {
			$checks[] = ['key' => 'jeehost::' . $key, 'name' => $name, 'state' => $state, 'result' => $result, 'comment' => $comment];
		};
		$offline = ($sync['failures'] ?? 0) >= 3;
		$status = isset($sync['revision']) ? __('Connecté', __FILE__) : (isset($sync['legacy']) ? __('Mise à jour de Jeehost disponible pour la synchronisation', __FILE__) : __('En attente', __FILE__));
		$add('availability', __('Synchronisation Jeehost', __FILE__), $offline ? __('Injoignable', __FILE__) : $status, !$offline);
		if ($offline) {
			return $checks;
		}
		foreach (['cpu' => __('Processeur', __FILE__), 'memory' => __('Mémoire utilisée', __FILE__), 'disk' => __('Disque utilisé', __FILE__),
			'temperature' => __('Température du processeur', __FILE__), 'battery' => __('Batterie', __FILE__)] as $key => $label) {
			if (isset($states[$key])) {
				$add($key, $label, $states[$key] . ($key === 'temperature' ? ' °C' : ' %'), $key === 'disk' && isset($alerts['disk.full']) ? 2 : true);
			}
		}
		if (isset($states['power'])) {
			$add('power', __('Alimentation', __FILE__), $states['power'] === 'battery' ? __('Sur batterie', __FILE__) : __('Secteur', __FILE__), $states['power'] === 'battery' ? 2 : true);
		}
		if (isset($states['internet'])) {
			$labels = ['online' => __('Connecté', __FILE__), 'offline' => __('Hors ligne', __FILE__), 'disabled' => __('Contrôle désactivé', __FILE__)];
			$add('internet', __('Internet Ethernet / Wi-Fi', __FILE__), $labels[$states['internet']] ?? $states['internet'], $states['internet'] === 'offline' ? 2 : true, $states['uplink'] ?? '');
		}
		if (isset($states['cellular'])) {
			$labels = ['fallback' => __('Secours actif', __FILE__), 'standby' => __('En veille', __FILE__), 'error' => __('Erreur', __FILE__), 'locked' => __('Verrouillé', __FILE__)];
			$add('cellular', __('Connexion mobile', __FILE__), $labels[$states['cellular']] ?? $states['cellular'], in_array($states['cellular'], ['error', 'locked'], true) ? 2 : true);
		}
		if (isset($states['apt'])) {
			$frequency = ['daily' => __('Quotidienne', __FILE__), 'weekly' => __('Hebdomadaire', __FILE__), 'monthly' => __('Mensuelle', __FILE__)];
			$issue = isset($alerts['apt.inactive']) || isset($alerts['apt.lists.overdue']) || isset($alerts['apt.upgrade.overdue']);
			$add('apt', __('Mises à jour de sécurité Debian', __FILE__), $states['apt']['enabled'] ? $frequency[$states['apt']['frequency']] : __('Désactivées', __FILE__), $issue ? 2 : true,
				$issue ? __('Vérifiez la planification et les dernières exécutions.', __FILE__) : '');
		}
		if (isset($alerts['reboot.required']) || isset($alerts['restart.recommended'])) {
			$add('reboot', __('Redémarrage complet de la box', __FILE__), isset($alerts['reboot.required']) ? __('Nécessaire', __FILE__) : __('Recommandé', __FILE__), 2);
		}
		foreach (['services' => __('Service', __FILE__), 'containers' => __('Conteneur', __FILE__)] as $group => $label) {
			foreach ($states[$group] ?? [] as $id => $value) {
				$problem = in_array($value, ['dead', 'error', 'conflict', 'missing', 'restarting', 'partial'], true);
				$add($group . '::' . $id, $label . ' ' . $id, $value === 'running' ? __('En marche', __FILE__) : $value, $problem ? 2 : true);
			}
		}
		return $checks;
	}

	public static function syncHistory(): array {
		return array_reverse(cache::byKey(self::SYNC_CACHE)->getValue([])['history'] ?? []);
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
