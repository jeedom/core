<?php

/** @entrypoint */
/** @console */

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

require_once dirname(__DIR__) . '/core/php/console.php';
require_once dirname(__DIR__) . '/core/class/backupOperation.class.php';
require_once dirname(__DIR__) . '/core/class/fileLock.class.php';

fileLock::takeOrFail('backup');
$backupDump = null;

echo "[START BACKUP]\n";
$backupStart = hrtime(true);

try {
	require_once __DIR__ . '/../core/php/core.inc.php';
	echo "***************Start of Jeedom backup at " . date('Y-m-d H:i:s') . "***************\n";

	try {
		echo "Send begin backup event...";
		jeedom::event('begin_backup', true);
		echo "OK\n";
	} catch (Exception $e) {
		echo '***ERROR*** ' . $e->getMessage();
	}

	try {
		echo 'Checking files rights...';
		jeedom::cleanFileSystemRight();
		echo "OK\n";
	} catch (Exception $e) {
		echo "NOK\n";
	}

	global $CONFIG;
	$jeedom_dir = realpath(__DIR__ . '/..');
	$backup_dir = calculPath(config::byKey('backup::path'));
	if (!file_exists($backup_dir)) {
		mkdir($backup_dir, 0770, true);
	}
	if (!is_writable($backup_dir)) {
		throw new Exception('Can\'t access backup folder. Check rights: ' . $backup_dir);
	}
	$replace_name = array(
		'&' => '',
		' ' => '_',
		'#' => '',
		"'" => '',
		'"' => '',
		'+' => '',
		'-' => '',
	);
	$jeedom_name = str_replace(array_keys($replace_name), $replace_name, config::byKey('name', 'core', 'Jeedom'));
	$backup_name = str_replace(' ', '_', 'backup-' . $jeedom_name . '-' . jeedom::version() . '-' . date("Y-m-d-H\hi") . '.tar.gz');

	global $NO_PLUGIN_BACKUP;
	if (!isset($NO_PLUGIN_BACKUP) || $NO_PLUGIN_BACKUP === false) {
		foreach (plugin::listPlugin(true) as $plugin) {
			$plugin_id = $plugin->getId();
			if (method_exists($plugin_id, 'backup')) {
				echo 'Backing up plugin ' . $plugin_id . '...';
				$plugin_id::backup();
				echo "OK" . "\n";
			}
		}
	}

	$str_db_connexion = backupOperation::getMysqlClientOptions($CONFIG['db']);
	$check_command = null;
	foreach (['mariadb-check', 'mariadbcheck', 'mysqlcheck'] as $client) {
		if (system::checkHasExec($client)) {
			$check_command = $client;
			break;
		}
	}
	if ($check_command !== null) {
		$tables = DB::Prepare('SHOW TABLES', [], DB::FETCH_TYPE_ALL, PDO::FETCH_COLUMN);
		foreach ($tables as $table) {
			if ($table === 'event') {
				continue;
			}
			echo "Checking table " . $table . "...";
			// Even with exit code 0, --silent can report a problem on either output stream.
			$output = [];
			exec($check_command . ' ' . $str_db_connexion . ' --auto-repair --silent --tables ' . escapeshellarg($table) . ' 2>&1', $output, $rc);
			echo $rc === 0 && !$output ? "OK\n" : "WARNING: $check_command (exit code $rc) " . implode("\n", $output) . "\n";
		}
	} else {
		echo "WARNING: skipping table checks, no MariaDB or MySQL check utility available.\n";
	}

	echo 'Backing up database...';
	$backupDump = backupOperation::prepareDump();
	system('mysqldump ' . $str_db_connexion . ' > ' . escapeshellarg($backupDump), $rc);
	if ($rc != 0) {
		throw new Exception('Backing up database failed. Check mysqldump installation. Code: ' . $rc);
	}
	if (!filesize($backupDump) || filemtime($backupDump) < (strtotime('now') - 1200)) {
		throw new Exception('Backing up database failed. Backup file empty or too old, check rights.');
	}
	echo "OK" . "\n";

	echo "Cache persistence: \n";
	try {
		cache::persist();
		echo "OK" . "\n";
	} catch (Exception $e) {
		echo $e->getMessage();
	}

	echo "Creating archive...\n";

	$excludes = array(
		'tmp',
		'./log',
		'docs',
		'doc',
		'tests',
		'support',
		'backup',
		'script/tunnel',
		'.git',
		'.gitignore',
		'node_modules',
		'.log',
		'core/config/common.config.php',
		'data/imgOs',
		'python_venv',
		'resources/venv',
		'/vendor',
		'install/update/*.img.gz',
		config::byKey('backup::path'),
	);

	if (config::byKey('recordDir', 'camera') != '') {
		$excludes[] = config::byKey('recordDir', 'camera');
	}

	if (!isset($NO_PLUGIN_BACKUP) || $NO_PLUGIN_BACKUP === false) {
		foreach (plugin::listPlugin(true) as $plugin) {
			$plugin_id = $plugin->getId();
			if (method_exists($plugin_id, 'backupExclude')) {
				$plugin_excludes = $plugin_id::backupExclude();
				if (isset($plugin_excludes) === true) {
					foreach ($plugin_excludes as $plugin_exclude) {
						$plugin_exclude = trim($plugin_exclude);
						if ($plugin_exclude !== '') {
							if (strpos($plugin_exclude, '..') === false) {
								$excludes[] = "plugins/" . $plugin_id . "/" . $plugin_exclude;
								echo "Plugin " . $plugin_id . " - Following subfolder will be excluded from the backup: " . $plugin_exclude . "\n";
							}
						}
					}
				}
			}
		}
	}


	$exclude = '';
	foreach ($excludes as $folder) {
		$exclude .= ' --exclude=' . escapeshellarg($folder);
	}
	$backup_fullname = "{$backup_dir}/{$backup_name}";
	system('cd ' . escapeshellarg($jeedom_dir) . ' && tar cfz ' . escapeshellarg($backup_fullname) . $exclude . ' . > /dev/null', $rc);
	// GNU tar returns 1 for files changed during the backup and 2 for a fatal error.
	if ($rc > 1) {
		// A truncated archive would be listed and picked as the latest backup.
		@unlink($backup_fullname);
		throw new RuntimeException('Unable to create the backup (exit code ' . $rc . ').');
	}
	echo "OK" . "\n";

	if (!file_exists($backup_fullname)) {
		throw new Exception('Backup failed. Can\'t find: ' . $backup_fullname);
	}

	echo 'Cleaning old backup...';
	shell_exec('find ' . escapeshellarg($backup_dir) . ' -name "*.gz" -mtime ' . escapeshellarg('+' . config::byKey('backup::keepDays')) . ' -delete');
	echo "OK" . "\n";

	global $NO_CLOUD_BACKUP;
	if ((!isset($NO_CLOUD_BACKUP) || $NO_CLOUD_BACKUP === false)) {
		foreach (update::listRepo() as $key => $value) {
			if ($value['scope']['backup'] === false) {
				continue;
			}
			if (config::byKey($key . '::enable', 'core', 0) == 0) {
				continue;
			}
			if (config::byKey($key . '::cloudUpload', 'core', 0) == 0) {
				continue;
			}
			$class = 'repo_' . $key;
			echo 'Send backup ' . $value['name'] . '...';
			try {
				$class::backup_send($backup_fullname);
				echo "OK\n";
			} catch (Exception $e) {
				log::add('backup', 'error', $e->getMessage());
				echo "***ERROR*** " . br2nl($e->getMessage()) . "\n";
			}
		}
	}

	echo 'Limiting backup size to ' . config::byKey('backup::maxSize') . " Mb...\n";
	$max_size = config::byKey('backup::maxSize') * 1024 * 1024;
	$i = 0;
	while (getDirectorySize($backup_dir) > $max_size) {
		$older = array('file' => null, 'datetime' => null);
		foreach (ls($backup_dir, '*') as $file) {
			$candidate_fullname = "{$backup_dir}/{$file}";
			if ($candidate_fullname === $backup_fullname) {
				continue;
			}
			if (is_dir($candidate_fullname)) {
				foreach (ls($candidate_fullname, '*') as $file2) {
					updateOlderFile($older, "$candidate_fullname/$file2");
				}
			} else {
				updateOlderFile($older, $candidate_fullname);
			}
		}
		if ($older['file'] === null) {
			echo 'Warning: backup size limit cannot be met without deleting today\'s backup. Folder size is: ' . getDirectorySize($backup_dir) . "\n";
			break;
		}
		echo "Delete: " . $older['file'] . "\n";
		if (!unlink($older['file'])) {
			echo "Unable to delete: " . $older['file'] . "\n";
			break;
		}
		if (++$i > 50) {
			echo "More than 50 backups deleted, stopping.\n";
			break;
		}
	}
	echo "OK" . "\n";

	echo "Backup name: {$backup_fullname}\n";

	try {
		echo 'Checking files rights...';
		jeedom::cleanFileSystemRight();
		echo "OK\n";
	} catch (Exception $e) {
		echo "NOK\n";
	}

	try {
		echo 'Send end backup event...';
		jeedom::event('end_backup');
		echo "OK\n";
	} catch (Exception $e) {
		echo '***ERREUR*** ' . $e->getMessage();
	}
	echo "Backup operation duration: " . round((hrtime(true) - $backupStart) / 1e9) . "s\n";
	echo "***************Jeedom backup end***************\n";
	echo "[END BACKUP SUCCESS]\n";
} catch (Throwable $e) {
	echo 'Error during backup: ' . $e->getMessage() . "\n";
	echo "[END BACKUP ERROR]\n";
	throw $e;
} finally {
	backupOperation::finish('backup', $backupDump);
}

function updateOlderFile(array &$older, string $filePath) {
	if (!is_file($filePath)) {
		return;
	}

	$fileDatetime = filemtime($filePath);
	if ($older['datetime'] === null || $older['datetime'] > $fileDatetime) {
		$older['file'] = $filePath;
		$older['datetime'] = $fileDatetime;
	}
}
