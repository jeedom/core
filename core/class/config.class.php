<?php

/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

/* * ***************************Includes********************************* */
require_once __DIR__ . '/../../core/php/core.inc.php';

/**
 * Manages Jeedom configuration system
 * @see jeedom
 */
class config {
	public const MCP_ENABLED_KEY = 'security::mcp::enabled';
	public const NOTIFICATION_TYPES = ['timeout', 'batterywarning', 'batterydanger', 'warning', 'danger', 'system'];

	/*     * *************************Attributs****************************** */

	/** @var array<string, array<string, array<string, mixed>>> Default configuration values */
	private static $defaultConfiguration = array();

	/** @var array<string, mixed> Configuration cache */
	private static $cache = array();

	/** @var string[] List of configuration keys to encrypt */
	private static $encryptKey = [
		'api',
		'apimarket',
		'apitts',
		'dns::token',
		'github::token',
		'ldap:host',
		'ldap:password',
		'ldap:username',
		'market::apikey',
		'market::cloud::backup::password',
		'market::cloud::backup::password_confirmation',
		'market::password',
		'market::restSession',
		'proxyPassword',
		'samba::backup::ip',
		'samba::backup::password',
		'samba::backup::username'
	];

	/** @var string[] Configuration keys that should not be cached */
	private static $nocache = array('enableScenario');

	/*     * ***********************Methode static*************************** */

	/**
	 * Gets default configuration for a plugin
	 *
	 * @param string $_plugin Plugin name
	 * @return array<string, array<string, mixed>> Default configuration
	 */
	public static function getDefaultConfiguration(string $_plugin = 'core'): array {
		if (isset(self::$defaultConfiguration[$_plugin])) {
			return self::$defaultConfiguration[$_plugin];
		}

		if ($_plugin == 'core') {
			self::$defaultConfiguration[$_plugin] = parse_ini_file(__DIR__ . '/../../core/config/default.config.ini', true);

			if (file_exists(__DIR__ . '/../../data/custom/custom.config.ini')) {
				$custom =  parse_ini_file(__DIR__ . '/../../data/custom/custom.config.ini', true);
				if (isset($custom['core'])) {
					self::$defaultConfiguration[$_plugin]['core'] = array_merge(self::$defaultConfiguration[$_plugin]['core'], $custom['core']);
				}
			}
		} else {
			self::$defaultConfiguration[$_plugin] = array();

			$filename = __DIR__ . '/../../plugins/' . $_plugin . '/core/config/' . $_plugin . '.config.ini';
			if (file_exists($filename)) {
				self::$defaultConfiguration[$_plugin] = parse_ini_file($filename, true);
			}

			$specificConf = __DIR__ . '/../../plugins/' . $_plugin . '/core/config/specific.config.ini';
			if (file_exists($specificConf)) {
				$specific = parse_ini_file($specificConf, true);
				$hardware = strtolower(jeedom::getHardwareName());
				if (isset($specific[$hardware])) {
					self::$defaultConfiguration[$_plugin] = array_replace_recursive(self::$defaultConfiguration[$_plugin], $specific[$hardware]);
				}
			}
		}

		return self::$defaultConfiguration[$_plugin];
	}

	/**
	 * Saves a configuration value
	 *
	 * @param string $_key Configuration key
	 * @param mixed $_value Configuration value
	 * @param string $_plugin Plugin name
	 * @return bool Success status
	 */
	public static function save($_key, $_value, $_plugin = 'core') {
		if ($_plugin === 'core' && $_key === self::MCP_ENABLED_KEY) {
			return self::saveMcpEnabled(in_array($_value, [true, 1, '1'], true));
		}
		$class = ($_plugin == 'core') ? 'config' : $_plugin;
		if (is_object($_value) || is_array($_value)) {
			$_value = json_encode($_value, JSON_UNESCAPED_UNICODE);
		}
		if (isset(self::$cache[$_plugin . '::' . $_key])) {
			unset(self::$cache[$_plugin . '::' . $_key]);
		}
		$postConfig = 'postConfig_' . str_replace(array('::', ':'), '_', $_key);
		$hasPostConfig = method_exists($class, $postConfig);
		$oldValue = $hasPostConfig ? self::byKey($_key, $_plugin) : null;
		$defaultConfiguration = self::getDefaultConfiguration($_plugin);
		if (isset($defaultConfiguration[$_plugin][$_key]) && $_value == $defaultConfiguration[$_plugin][$_key]) {
			self::remove($_key, $_plugin);
			$defaultValue = $defaultConfiguration[$_plugin][$_key];
			if ($hasPostConfig && $oldValue !== is_json($defaultValue, $defaultValue)) {
				$class::$postConfig($_value);
			}
			return true;
		}
		if ($_plugin == 'core') {
			$jeedomConfig = jeedom::getConfiguration($_key, true);
			if ($jeedomConfig != '' && $jeedomConfig == $_value) {
				self::remove($_key);
				return true;
			}
		}
		$function = 'preConfig_' . str_replace(array('::', ':', '-'), '_', $_key);
		if (method_exists($class, $function)) {
			$_value = $class::$function($_value);
		}
		$encrypted = self::shouldBeEncrypted($_key, $_plugin);
		if ($encrypted) {
			$_value = utils::encrypt($_value);
		}
		$values = array(
			'plugin' => $_plugin,
			'key' => $_key,
			'value' => $_value,
		);
		$sql = 'REPLACE config
		SET `key`=:key,
		`value`=:value,
		plugin=:plugin';
		DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW);

		if ($_plugin !== 'core' && $_key === 'active' && (int) $_value !== 1) {
			plugin::revokeDaemonSession($_plugin);
		}
		if ($hasPostConfig) {
			unset(self::$cache[$_plugin . '::' . $_key]);
			$newValue = (string) ($encrypted ? utils::decrypt($_value) : $_value);
			$newValue = $newValue === '' ? ($defaultConfiguration[$_plugin][$_key] ?? '') : $newValue;
			if ($oldValue !== is_json($newValue, $newValue)) {
				$class::$postConfig($_value);
			}
		}
		return true;
	}

	/**
	 * Removes a configuration key
	 *
	 * @param string $_key Configuration key
	 * @param string $_plugin Plugin name
	 * @return bool Success status
	 */
	public static function remove(string $_key, string $_plugin = 'core') {
		if ($_plugin === 'core' && $_key === self::MCP_ENABLED_KEY) {
			return self::saveMcpEnabled(false);
		}
		if ($_key == "*" && $_plugin != 'core') {
			$values = array(
				'plugin' => $_plugin,
			);
			$sql = 'DELETE FROM config
			WHERE plugin=:plugin';
			DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW);
			foreach (self::$cache as $cacheKey => $value) {
				if (strpos($cacheKey, $_plugin . '::') === 0) {
					unset(self::$cache[$cacheKey]);
				}
			}
		} else {
			$values = array(
				'plugin' => $_plugin,
				'key' => $_key,
			);
			$sql = 'DELETE FROM config
			WHERE `key`=:key
			AND plugin=:plugin';
			DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW);
			unset(self::$cache[$_plugin . '::' . $_key]);
		}
		if ($_plugin !== 'core' && ($_key === '*' || ($_key === 'active' && (int) self::byKey('active', $_plugin, 0) !== 1))) {
			plugin::revokeDaemonSession($_plugin);
		}
		return true;
	}

	/** La création d'une session verrouille la même ligne que la désactivation. */
	public static function mcpEnabled(bool $forUpdate = false): bool {
		$row = DB::Prepare("SELECT `value` FROM config WHERE plugin = 'core' AND `key` = :key" . ($forUpdate ? ' FOR UPDATE' : ''),
			['key' => self::MCP_ENABLED_KEY], DB::FETCH_TYPE_ROW);
		return (string) ($row['value'] ?? '0') === '1';
	}

	private static function saveMcpEnabled(bool $enabled): bool {
		$ownsTransaction = !DB::getConnection()->inTransaction();
		if ($ownsTransaction) {
			DB::beginTransaction();
		}
		try {
			$params = ['key' => self::MCP_ENABLED_KEY];
			DB::Prepare("INSERT INTO config (plugin, `key`, `value`) VALUES ('core', :key, '0')
				ON DUPLICATE KEY UPDATE `value` = `value`", $params);
			$wasEnabled = self::mcpEnabled(true);
			if ($enabled !== $wasEnabled) {
				DB::Prepare("UPDATE config SET `value` = :value WHERE plugin = 'core' AND `key` = :key",
					$params + ['value' => $enabled ? '1' : '0']);
			}
			if (!$enabled || !$wasEnabled) {
				session::revokeMcpSessions();
			}
			if ($ownsTransaction) {
				DB::commit();
			}
		} catch (Throwable $error) {
			if ($ownsTransaction && DB::getConnection()->inTransaction()) {
				DB::rollBack();
			}
			throw $error;
		}
		unset(self::$cache['core::' . self::MCP_ENABLED_KEY]);
		return true;
	}

	/**
	 * Determines whether a configuration key should be stored encrypted
	 */
	public static function shouldBeEncrypted(string $_key, string $_plugin = 'core'): bool {
		if ($_key == 'api') {
			return true;
		}
		if ($_plugin == 'core') {
			return in_array($_key, self::$encryptKey);
		}
		return (class_exists($_plugin) && property_exists($_plugin, '_encryptConfigKey') && in_array($_key, $_plugin::$_encryptConfigKey));
	}

	/**
	 * Gets configuration value by key
	 *
	 * @param string $_key Configuration key
	 * @param string $_plugin Plugin name
	 * @param mixed $_default Default value
	 * @param bool $_forceFresh Force cache refresh
	 * @return string|mixed Configuration value
	 */
	public static function byKey($_key, $_plugin = 'core', $_default = '', $_forceFresh = false) {
		if ($_key === 'hardware_name' && $_plugin === 'core' && jeehost::isDetected()) {
			return jeehost::getHardwareName();
		}
		if (!$_forceFresh && isset(self::$cache[$_plugin . '::' . $_key]) && !in_array($_key, self::$nocache)) {
			return self::$cache[$_plugin . '::' . $_key];
		}
		$values = array(
			'plugin' => $_plugin,
			'key' => $_key,
		);
		$sql = 'SELECT `value`
		FROM config
		WHERE `key`=:key
		AND plugin=:plugin';
		$value = DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW);
		if (!is_array($value) || !isset($value['value']) || $value['value'] === '' || $value['value'] === null) {
			$defaultConfiguration = self::getDefaultConfiguration($_plugin);
			if (isset($defaultConfiguration[$_plugin][$_key])) {
				$defaultConfiguration[$_plugin][$_key] = is_json($defaultConfiguration[$_plugin][$_key], $defaultConfiguration[$_plugin][$_key]);
				self::$cache[$_plugin . '::' . $_key] = $defaultConfiguration[$_plugin][$_key];
			} else if ($_default !== '') {
				self::$cache[$_plugin . '::' . $_key] = $_default;
			}
		} else {
			if (self::shouldBeEncrypted($_key, $_plugin)) {
				$value['value'] = utils::decrypt($value['value']);
			}
			self::$cache[$_plugin . '::' . $_key] = is_json($value['value'], $value['value']);
		}
		return isset(self::$cache[$_plugin . '::' . $_key]) ? self::$cache[$_plugin . '::' . $_key] : '';
	}

	/**
	 * Gets multiple configuration values by keys
	 *
	 * @param array<string>|mixed $_keys Configuration keys
	 * @param string $_plugin Plugin name
	 * @param mixed $_default Default value
	 * @return array<string, mixed> Configuration values
	 * @throws Exception On error
	 */
	public static function byKeys($_keys, $_plugin = 'core', $_default = '') {
		if (!is_array($_keys) || count($_keys) == 0) {
			return array();
		}
		$values = array(
			'plugin' => $_plugin,
		);
		$keys = '(\'' . implode('\',\'', $_keys) . '\')';
		$sql = 'SELECT `key`,`value`
		FROM config
		WHERE `key` IN ' . $keys . '
		AND plugin=:plugin';
		$values = DB::Prepare($sql, $values, DB::FETCH_TYPE_ALL);
		$return = array();
		foreach ($values as $value) {
			if (self::shouldBeEncrypted($value['key'], $_plugin)) {
				$value['value'] = utils::decrypt($value['value']);
			}
			$return[$value['key']] = $value['value'];
		}
		$defaultConfiguration = self::getDefaultConfiguration($_plugin);
		foreach ($_keys as $key) {
			if ($key === 'hardware_name' && $_plugin === 'core' && jeehost::isDetected()) {
				$return[$key] = jeehost::getHardwareName();
				continue;
			}
			if (isset($return[$key])) {
				$return[$key] = is_json($return[$key], $return[$key]);
			} elseif (isset($defaultConfiguration[$_plugin][$key])) {
				$defaultConfiguration[$_plugin][$key] = is_json($defaultConfiguration[$_plugin][$key], $defaultConfiguration[$_plugin][$key]);
				$return[$key] = $defaultConfiguration[$_plugin][$key];
			} else {
				if (is_array($_default)) {
					if (isset($_default[$key])) {
						$return[$key] = $_default[$key];
					} else {
						$return[$key] = '';
					}
				} else {
					$return[$key] = $_default;
				}
			}
			self::$cache[$_plugin . '::' . $key] = $return[$key];
		}
		return $return;
	}

	/**
	 * Searches configuration by key pattern
	 *
	 * @param string $_key Key pattern to search
	 * @param string $_plugin Plugin name
	 * @return array<string, mixed>[] Matching configurations
	 * @throws Exception On error
	 */
	public static function byValue($_value, string $_key = null): array {
		$values = array(
			'value' => $_value
		);

		if ($_key) {
			$values['key'] = $_key;
			$sql = 'SELECT `plugin` FROM config	WHERE `value`=:value AND `key`=:key';
		} else {
			$sql = 'SELECT `plugin`,`key` FROM config	WHERE `value`=:value';
		}
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ALL);
	}

	public static function searchKey($_key, $_plugin = 'core') {
		$values = array(
			'plugin' => $_plugin,
			'key' => '%' . $_key . '%',
		);
		$sql = 'SELECT *
		FROM config
		WHERE `key` LIKE :key
		AND plugin=:plugin';
		$results = DB::Prepare($sql, $values, DB::FETCH_TYPE_ALL);
		foreach ($results as &$result) {
			if (self::shouldBeEncrypted($result['key'], $_plugin)) {
				$result['value'] = utils::decrypt($result['value']);
			}
			$result['value'] = is_json($result['value'], $result['value']);
		}
		return $results;
	}

	/**
	 * Generates a random key
	 *
	 * @param int $_car Key length
	 * @return string Generated key
	 * @throws \Random\RandomException On random generation error
	 */
	public static function genKey($_car = 64) {
		if ($_car > 256) {
			throw new \Exception('Key length too long');
		}
		$key = '';
		$chaine = "abcdefghijklmnopqrstuvwxyz1234567890ABCDEFGHIJKLMNOPQRSTUVWXYZ";
		for ($i = 0; $i < $_car; $i++) {
			if (function_exists('random_int')) {
				$key .= $chaine[random_int(0, strlen($chaine) - 1)];
			} else {
				$key .= $chaine[rand(0, strlen($chaine) - 1)];
			}
		}
		return $key;
	}

	/**
	 * Gets list of enabled plugins
	 *
	 * @return array<string, mixed> Enabled plugins
	 * @throws Exception On error
	 */
	public static function getPluginEnable() {
		$sql = 'SELECT `value`,`plugin`
		FROM config
		WHERE `key`=\'active\'';
		$values = DB::Prepare($sql, array(), DB::FETCH_TYPE_ALL);
		$return = array();
		foreach ($values as $value) {
			$return[$value['plugin']] = $value['value'];
		}
		return $return;
	}

	/**
	 * Gets log levels by plugin
	 *
	 * @return array<string, mixed> Log levels
	 * @throws Exception On error
	 */
	public static function getLogLevelPlugin() {
		$sql = 'SELECT `value`,`key`
		FROM config
		WHERE `key` LIKE \'log::level::%\'';
		$values = DB::Prepare($sql, array(), DB::FETCH_TYPE_ALL);
		$return = array();
		foreach ($values as $value) {
			$return[$value['key']] = is_json($value['value'], $value['value']);
		}
		return $return;
	}

	/**
	 * Gets generic types configuration
	 *
	 * @param bool $_coreOnly Get only core types
	 * @return array<string, array<string, mixed>> Generic types
	 */
	public static function getGenericTypes($_coreOnly = false) {
		$types = array(
			'byType',
			'byFamily'
		);

		foreach ((jeedom::getConfiguration('cmd::generic_type')) as $key => $info) {
			$types['byType'][$key] = $info;
			$types['byFamily'][$info['familyid']] = $info['family'];
		}

		if (!$_coreOnly) {
			foreach (plugin::listPlugin(true) as $plugin) {
				if (method_exists($plugin->getId(), 'pluginGenericTypes')) {
					try {
						$generics = $plugin->getId()::pluginGenericTypes();
						foreach ($generics as $key => $info) {
							//check data:
							if (!isset($info['familyid']) || !isset($info['family']) || !isset($info['name']) || !isset($info['type'])) {
								unset($generics[$key]);
								continue;
							}
							//Do not overide Core Family/id:
							if (!isset($types['byFamily'][$info['familyid']])) {
								$types['byFamily'][$info['familyid']] = $info['family'];
							} else {
								$generics[$key]['family'] = $types['byFamily'][$info['familyid']];
							}
						}
						$types['byType'] = array_merge($types['byType'], $generics);
					} catch (Exception $e) {
					}
				}
			}
		}

		if (is_array($types['byFamily'])) {
			asort($types['byFamily'], SORT_STRING | SORT_FLAG_CASE);
		}

		return $types;
	}

	/*     * *********************Generic check value************************* */

	/**
	 * Ensures value is between bounds
	 *
	 * @param int|float|mixed $_value Value to check
	 * @param int|float|null $_min Minimum bound
	 * @param int|float|null $_max Maximum bound
	 * @return float|int|mixed Checked value
	 */
	public static function checkValueBetween($_value, $_min = null, $_max = null) {
		if ($_min !== null && $_value < $_min) {
			return $_min;
		}
		if ($_max !== null && $_value > $_max) {
			return $_max;
		}
		if (!is_numeric($_value) || $_value === '') {
			return ($_min !== 0) ? $_min : 0;
		}
		return $_value;
	}

	/*     * *********************Action sur config************************* */

	public static function postConfig_hardware_name($_value): void {
		if ($_value === '' && jeehost::isDetected()) {
			jeehost::resetHardwareName();
		}
	}

	/**
	 * Handles DNS configuration changes
	 *
	 * @param int $_value New DNS allow status (0|1)
	 * @return void
	 * @throws Exception If DNS operation fails
	 */
	public static function postConfig_market_allowDns($_value) {
		if ($_value == 1) {
			if (!network::dns_run()) {
				network::dns_start();
			}
		} else {
			network::dns_stop();
		}
	}

	public static function postConfig_dns_mode($_value) {
		if (!in_array($_value, array('openvpn', 'frp'), true)) {
			throw new Exception(__('Mode DNS inconnu', __FILE__));
		}
		if (config::byKey('market::allowDNS') == 1) {
			network::dns_start();
		}
	}

	/**
	 * Updates day theme start hour
	 *
	 * @param string $_value Hour in format HH:mm
	 * @return void
	 */
	public static function postConfig_theme_start_day_hour($_value) {
		event::add('checkThemechange', array('theme_start_day_hour' => $_value));
	}

	/**
	 * Updates day theme end hour
	 *
	 * @param string $_value Hour in format HH:mm
	 * @return void
	 */
	public static function postConfig_theme_end_day_hour($_value) {
		event::add('checkThemechange', array('theme_end_day_hour' => $_value));
	}

	/**
	 * Refreshes object summaries after configuration change
	 *
	 * @param mixed $_value Not used
	 * @return void
	 */
	public static function postConfig_object_summary($_value) {
		$events = array();
		try {
			foreach (jeeObject::all() as $object) {
				$object->setChanged(true);
				$object->cleanSummary();
			}

			//force refresh all summaries:
			$global = array();
			$objects = jeeObject::all(true);
			foreach ($objects as $object) {
				$summaries = $object->getConfiguration('summary');
				if (!is_array($summaries)) continue;
				$event = array('object_id' => $object->getId(), 'keys' => array(), 'force' => 1);
				foreach ($summaries as $key => $summary) {
					$value = $object->getSummary($key);
					$event['keys'][$key] = array('value' => $value);
					$global[$key] = 1;
				}
				$events[] = $event;
			}
			if (count($global) > 0) {
				$event = array('object_id' => 'global', 'keys' => array(), 'force' => 1);
				foreach ($global as $key => $value) {
					try {
						$result = jeeObject::getGlobalSummary($key);
						if ($result === null) continue;
						$event['keys'][$key] = array('value' => $result);
					} catch (Exception $e) {
					}
				}
				$events[] = $event;
			}
			if (count($events) > 0) {
				event::adds('jeeObject::summary::update', $events);
			}
		} catch (\Exception $e) {
		}
	}

	/** @return array{destinations: list<int>, types: list<string>} */
	public static function notificationSettings(): array {
		$settings = self::byKey('notifications::settings');
		return [
			'destinations' => is_array($settings['destinations'] ?? null) ? $settings['destinations'] : [],
			'types' => is_array($settings['types'] ?? null) ? $settings['types'] : [],
		];
	}

	/** @return array{destinations: list<int>, types: list<string>} */
	public static function validateNotificationSettings($settings): array {
		$destinations = $settings['destinations'] ?? null;
		$types = $settings['types'] ?? null;
		if (!is_array($settings) || count($settings) !== 2 || !is_array($destinations) || !is_array($types)
			|| array_values($destinations) !== $destinations || array_values($types) !== $types) {
			throw new InvalidArgumentException(__('Configuration des notifications invalide.', __FILE__));
		}
		$current = $destinations !== [] ? self::notificationSettings()['destinations'] : [];
		foreach ($destinations as $id) {
			if (!is_int($id) || $id < 1) {
				throw new InvalidArgumentException(__('Identifiant de destination invalide.', __FILE__));
			}
			if (in_array($id, $current, true)) {
				continue;
			}
			$command = cmd::byId($id);
			if (!is_object($command) || $command->getType() !== 'action' || $command->getSubType() !== 'message') {
				throw new InvalidArgumentException(__('Choisissez une commande de type Message ou retirez la destination', __FILE__) . ' #' . $id . '#.');
			}
		}
		foreach ($types as $type) {
			if (!in_array($type, self::NOTIFICATION_TYPES, true)) {
				throw new InvalidArgumentException(__('Type de notification inconnu.', __FILE__));
			}
		}
		return ['destinations' => array_values(array_unique($destinations)), 'types' => array_values(array_unique($types))];
	}

	public static function preConfig_notifications_settings(string $value): string {
		$settings = self::validateNotificationSettings(json_decode($value, true));
		// La validation a pu relire la valeur que save() vient de retirer du cache.
		unset(self::$cache['core::notifications::settings']);
		return json_encode($settings, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Validates history archive package value
	 *
	 * @param int $_value Archive package count
	 * @return int Validated value (minimum 1)
	 */
	public static function preConfig_historyArchivePackage($_value) {
		return self::checkValueBetween($_value, 1);
	}

	/**
	 * Validates history archive time value
	 *
	 * @param int $_value Archive time in days
	 * @return int Validated value (minimum 2)
	 */
	public static function preConfig_historyArchiveTime($_value) {
		return self::checkValueBetween($_value, 2);
	}

	/**
	 * Ensures market password is hashed
	 *
	 * @param string $_value Password value
	 * @return string SHA1 hashed password
	 */
	public static function preConfig_market_password($_value) {
		if (!is_sha1($_value)) {
			return sha1($_value);
		}
		return $_value;
	}

	/**
	 * Validates widget margin value
	 *
	 * @param int $_value Margin in pixels
	 * @return int Validated value (minimum 0)
	 */
	public static function preConfig_widget_margin($_value) {
		return self::checkValueBetween($_value, 0);
	}

	/**
	 * Validates widget width step value
	 *
	 * @param int $_value Width step in pixels
	 * @return int Validated value (minimum 1)
	 */
	public static function preConfig_widget_step_width($_value) {
		return self::checkValueBetween($_value, 1);
	}

	/**
	 * Validates widget height step value
	 *
	 * @param int $_value Height step in pixels
	 * @return int Validated value (minimum 1)
	 */
	public static function preConfig_widget_step_height($_value) {
		return self::checkValueBetween($_value, 1);
	}

	/**
	 * Validates background opacity value
	 *
	 * @param float $_value Opacity value
	 * @return float Validated value (between 0 and 1)
	 */
	public static function preConfig_css_background_opacity($_value) {
		return self::checkValueBetween($_value, 0, 1);
	}

	/**
	 * Validates border radius value
	 *
	 * @param float $_value Border radius value
	 * @return float Validated value (between 0 and 1)
	 */
	public static function preConfig_css_border_radius($_value) {
		return self::checkValueBetween($_value, 0, 1);
	}

	public static function initializeName(): void {
		if ((int) self::byKey('name::initialized') === 1) {
			return;
		}

		DB::beginTransaction();
		try {
			// Crée les lignes manquantes et verrouille les deux clés durant l’initialisation.
			DB::Prepare("INSERT INTO config (plugin, `key`, `value`) VALUES ('core', 'name', ''), ('core', 'name::initialized', '0')
				ON DUPLICATE KEY UPDATE `value` = `value`", []);

			if ((int) self::byKey('name::initialized', 'core', '', true) !== 1) {
				$name = self::byKey('name', 'core', '', true);
				if (is_string($name) && in_array(strtolower(trim($name)), ['', 'jeedom'], true)) {
					$mountains = [
						'Fuji', 'Etna', 'Teide', 'Denali', 'Aoraki', 'Makalu', 'Lhotse', 'Annapurna', 'Manaslu', 'Toubkal',
						'Meru', 'Roraima', 'Shasta', 'Rinjani', 'Taranaki', 'Batur', 'Agung', 'Hekla', 'Katla', 'Vinson',
					];
					self::save('name', $mountains[random_int(0, count($mountains) - 1)] . ' ' . random_int(10, 99));
				}
				self::save('name::initialized', '1');
			}
			DB::commit();
		} catch (Throwable $error) {
			DB::rollBack();
			throw $error;
		}
	}

	/**
	 * Sanitizes name value
	 *
	 * @param string $_value Raw name
	 * @return string Sanitized name (removed special chars)
	 */
	public static function preConfig_name($_value) {
		return str_replace(array('\\', '/', "'", '"'), '', $_value);
	}

	/**
	 * Formats latitude value
	 *
	 * @param string $_value Raw latitude
	 * @return string Formatted latitude (decimal format)
	 */
	public static function preConfig_info_latitude($_value) {
		return trim(str_replace(',', '.', $_value));
	}

	/**
	 * Formats longitude value
	 *
	 * @param string $_value Raw longitude
	 * @return string Formatted longitude (decimal format)
	 */
	public static function preConfig_info_longitude($_value) {
		return trim(str_replace(',', '.', $_value));
	}

	/**
	 * Updates TTS engine configuration
	 *
	 * @param string $_value Engine identifier
	 * @return string Validated engine identifier
	 */
	public static function preConfig_tts_engine($_value) {
		try {
			if ($_value != config::byKey('tts::engine')) {
				rrmdir(jeedom::getTmpFolder('tts'));
			}
		} catch (\Exception $e) {
		}
		return $_value;
	}

	public static function preConfig_session_lifetime($_value): int {
		if (!is_numeric($_value)) {
			return 24;
		}
		return max(1, min(8760, (int) $_value));
	}

	public static function preConfig_security_registerDeviceLifetime($_value): int {
		if (!is_numeric($_value)) {
			return 30;
		}
		return max(3, min(90, (int) $_value));
	}

	public static function preConfig_security_maxFailedLogin($_value): int {
		if (!is_numeric($_value)) {
			return 6;
		}
		return max(0, (int) $_value);
	}

	public static function preConfig_security_timeLoginFailed($_value): int {
		if (!is_numeric($_value)) {
			return 300;
		}
		return max(0, (int) $_value);
	}

	public static function preConfig_security_bantime($_value): int {
		if (!is_numeric($_value)) {
			return 600;
		}
		return max(-1, (int) $_value);
	}

	/*     * *********************Stats************************************* */

	/**
	 * Gets number of historized commands
	 *
	 * @return int Number of commands
	 * @throws Exception On error
	 */
	public static function getHistorizedCmdNum() {
		$sql = 'SELECT COUNT(*) FROM `cmd` WHERE `isHistorized` = 1';
		$result = DB::Prepare($sql, array(), DB::FETCH_TYPE_ALL);
		return $result[0]['COUNT(*)'];
	}

	/**
	 * Gets number of timelined commands
	 *
	 * @return int Number of commands
	 * @throws Exception On error
	 */
	public static function getTimelinedCmdNum() {
		$sql = 'SELECT COUNT(*) FROM `cmd` WHERE `configuration` LIKE \'%"timeline::enable":"1"%\'';
		$result = DB::Prepare($sql, array(), DB::FETCH_TYPE_ALL);
		return $result[0]['COUNT(*)'];
	}

	/*     * *********************Methode d'instance************************* */

	/*     * **********************Getteur Setteur*************************** */
}
