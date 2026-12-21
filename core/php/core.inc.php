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
// Les premières traductions lisent déjà la table config, avant l'enregistrement de l'autoloader.
if (PHP_SAPI !== 'cli' && substr($_SERVER['SCRIPT_FILENAME'] ?? '', -9) === '.ajax.php') {
	require_once __DIR__ . '/../class/maintenanceLock.class.php';
	if (maintenanceLock::running('restore')) {
		http_response_code(503);
		header('Content-Type: application/json');
		header('Cache-Control: no-store');
		header('Retry-After: 5');
		header('X-Jeedom-Restore: 1');
		echo json_encode(['state' => 'error', 'code' => 503, 'result' => 'Restauration en cours']);
		exit;
	}
}

date_default_timezone_set('Europe/Brussels');
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../config/common.config.php';
require_once __DIR__ . '/../class/DB.class.php';
require_once __DIR__ . '/../class/config.class.php';
require_once __DIR__ . '/../class/jeedom.class.php';
require_once __DIR__ . '/../class/plugin.class.php';
require_once __DIR__ . '/../class/translate.class.php';
require_once __DIR__ . '/utils.inc.php';
include_file('core', 'jeedom', 'config');
include_file('core', 'compatibility', 'config');
include_file('core', 'utils', 'class');
include_file('core', 'log', 'class');

try {
	$configs = config::byKeys(array('timezone', 'log::level'));
	if (isset($configs['timezone'])) {
		date_default_timezone_set($configs['timezone']);
	}
} catch (\Throwable $e) {
}

try {
	if (isset($configs['log::level'])) {
		log::define_error_reporting($configs['log::level']);
	}
} catch (\Throwable $e) {
}

function jeedomAutoload(string $_classname): void {
	if (file_exists(__DIR__ . "/../../core/class/$_classname.class.php")) {
		/* core class always in /core/class : */
		include_file('core', $_classname, 'class');
	} else if (substr($_classname, 0, 4) === 'com_') {
		/* class com_$1 in /core/com/$1.com.php */
		include_file('core', substr($_classname, 4), 'com');
	} else if (substr($_classname, 0, 5) === 'repo_') {
		/* class repo_$1 in /core/repo/$1.repo.php */
		include_file('core', substr($_classname, 5), 'repo');
	} else if (strpos($_classname, '\\') === false && strpos($_classname, '/') === false) {
		/* autoload for plugins : no namespace */
		$classname = str_replace(array('Real', 'Cmd'), '', $_classname);
		$plugin_active = config::byKey('active', $classname, null);
		if (($plugin_active === null || $plugin_active == '' || $plugin_active == 0) && strpos($classname, '_') !== false) {
			$classname = explode('_', $classname)[0];
			$plugin_active = config::byKey('active', $classname, null);
		}
		if ($plugin_active == 1) {
			try {
				if ($classname !== $_classname && file_exists(__DIR__ . "/../../plugins/$classname/core/class/$_classname.class.php")) {
					include_file('core', $_classname, 'class', $classname);
				} else {
					include_file('core', $classname, 'class', $classname);
				}
			} catch (Throwable $e) {
				log::add('plugin', 'error', $e->getMessage());
			}
		}
	}
}

spl_autoload_register('jeedomAutoload', true, true);
