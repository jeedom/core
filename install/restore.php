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
require_once dirname(__DIR__) . '/core/class/restoreTracking.class.php';

fileLock::takeOrFail('restore');
$backupDump = null;

echo "[START RESTORE]\n";
$backupStart = hrtime(true);

$restart = false;
$restoreResult = null;
$restored = false;
$pendingFiles = [];
try {
	$restoreResult = restoreTracking::open($_GET['restoreTracking'] ?? null);
	global $CONFIG, $BACKUP_FILE;
	require_once __DIR__ . '/../core/config/common.config.php';
	require_once __DIR__ . '/../core/class/DB.class.php';
	// A previous import may have stopped after DROP TABLE config. In that case even
	// loading the translations in core.inc.php would prevent a retry from the CLI.
	$hasConfig = (bool) DB::Prepare("SHOW TABLES LIKE 'config'", array());
	if ($hasConfig) {
		require_once __DIR__ . '/../core/php/core.inc.php';
	} else {
		require_once __DIR__ . '/../core/php/utils.inc.php';
		require_once __DIR__ . '/../core/class/system.class.php';
		echo "Missing config table, restoring without loading Jeedom.\n";
	}
	echo "***************Begin Jeedom restore " . date('Y-m-d H:i:s') . "***************\n";

	$backupPath = $hasConfig ? config::byKey('backup::path') : 'backup';
	$backup = $BACKUP_FILE ?? $_GET['backup'] ?? '';
	if ($backup === '') {
		$directory = calculPath($backupPath);
		$files = ls($directory, '*.tar.gz', false, ['files', 'quiet', 'datetime_asc']);
		$backup = $directory . '/' . ($files[0] ?? '');
	}
	$backup = calculPath($backup);
	if (!is_file($backup) || !is_readable($backup)) {
		throw new Exception('Backup not found: ' . $backup);
	}

	if ($hasConfig) {
		try {
			echo "Send begin restore event...";
			jeedom::event('begin_restore', true);
			echo "OK\n";
		} catch (Exception $e) {
			echo '***ERROR*** ' . $e->getMessage() . "\n";
		}
		echo "Checking rights...";
		try {
			jeedom::cleanFileSystemRight();
			echo "OK\n";
		} catch (Exception $e) {
			echo '***ERROR*** ' . $e->getMessage() . "\n";
		}
	}

	$jeedom_dir = realpath(__DIR__ . '/../');

	echo "Restore from file : " . $backup . "\n";

	if ($hasConfig) {
		$restart = true;
		try {
			jeedom::stop();
		} catch (Exception $e) {
			// A partial restore may also be missing cron or scenario tables.
			echo 'Error stopping Jeedom: ' . $e->getMessage() . "\n";
		}
	}

	$backupDump = backupOperation::prepareDump();
	echo "Unpacking backup...";
	$excludes = array(
		'tmp',
		'log',
		'backup',
		'script/tunnel',
		'.git',
		'.log',
		'core/config/common.config.php',
		'/vendor',
		$backupPath,
	);
	$exclude = '';
	foreach ($excludes as $folder) {
		$exclude .= ' --exclude=' . escapeshellarg($folder);
	}
	// Older archives contain scripts without the lock. Install them only after a successful restore.
	$prefix = 'install/.restore-' . bin2hex(random_bytes(8)) . '-';
	$deferred = [
		'index.php', 'install/backup.php', 'install/restore.php', 'install/update.php', 'install/install.php',
		'core/php/core.inc.php', 'core/class/ajax.class.php',
		'core/class/backupOperation.class.php', 'core/class/jeedom.class.php', 'core/class/system.class.php',
		...restoreTracking::FILES,
	];
	$versionFile = $jeedom_dir . '/core/config/version';
	$currentVersion = trim((string) @file_get_contents($versionFile));
	foreach ($deferred as $file) {
		$pending = $prefix . basename($file);
		$pendingFiles[$jeedom_dir . '/' . $pending] = $jeedom_dir . '/' . $file;
		$exclude .= ' --transform=' . escapeshellarg('flags=r;s|^\(\./\)\?' . preg_quote($file, '|') . '$|' . $pending . '|');
	}
	system('cd ' . escapeshellarg($jeedom_dir) . ' && tar xfz ' . escapeshellarg($backup) . $exclude, $rc);
	if ($rc !== 0) {
		throw new RuntimeException('Unable to unpack the backup (exit code ' . $rc . ').');
	}
	// The browser keeps polling the current tracking files. An older archive would replace them
	// with an incompatible version, so keep them. A newer archive needs its own to match the Core.
	if (isset($_GET['restoreTracking']) && version_compare(trim((string) @file_get_contents($versionFile)), $currentVersion, '<')) {
		foreach (restoreTracking::FILES as $file) {
			$pending = array_search($jeedom_dir . '/' . $file, $pendingFiles, true);
			if ($pending !== false) {
				@unlink($pending);
				unset($pendingFiles[$pending]);
			}
		}
	}
	if (!is_file($backupDump) || is_link($backupDump) || !is_readable($backupDump)) {
		throw new RuntimeException('Missing or empty DB_backup.sql.');
	}
	system("sed -i '1{/999999.*sandbox/d}' " . escapeshellarg($backupDump), $rc);
	if ($rc !== 0) {
		throw new RuntimeException('Unable to prepare DB_backup.sql (exit code ' . $rc . ').');
	}
	clearstatcache(true, $backupDump);
	if (!filesize($backupDump)) {
		throw new RuntimeException('Missing or empty DB_backup.sql.');
	}
	if (!exec('command -v mysql')) {
		throw new RuntimeException('Cannot find the mysql client.');
	}
	echo "OK\n";

	if (!exec('command -v composer')) {
		echo "\nNeed to install composer...";
		echo shell_exec(system::getCmdSudo() . escapeshellarg($jeedom_dir . '/resources/install_composer.sh'));
		echo "OK\n";
	}
	echo "Update composer file...\n";
	if (exec('command -v composer')) {
		shell_exec('export COMPOSER_HOME="/tmp/composer";export COMPOSER_ALLOW_SUPERUSER=1;' . system::getCmdSudo() . ' composer self-update > /dev/null 2>&1');
		shell_exec('cd ' . escapeshellarg($jeedom_dir) . ' || exit 1;export COMPOSER_ALLOW_SUPERUSER=1;export COMPOSER_HOME="/tmp/composer";' . system::getCmdSudo() . ' composer update --no-interaction --no-plugins --no-scripts --no-ansi --no-dev --no-progress --optimize-autoloader --with-all-dependencies --no-cache > /dev/null 2>&1');
		shell_exec(system::getCmdSudo() . ' rm /tmp/composer 2>/dev/null');
		if ($hasConfig) {
			jeedom::cleanFileSystemRight();
		}
		echo "OK\n";
	} else {
		echo "ERROR : no composer available !\n";
	}
	echo "[PROGRESS][58]\n";

	echo "Deleting database...";
	$tables = DB::Prepare("SHOW TABLES", array(), DB::FETCH_TYPE_ALL);
	DB::Prepare("SET foreign_key_checks = 0", array());
	$restart = false;
	try {
		foreach ($tables as $table) {
			$table = array_values($table)[0];
			echo "Deleting table : " . $table . ' ...';
			DB::Prepare('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`', array());
			echo "OK\n";
		}
	} finally {
		DB::Prepare("SET foreign_key_checks = 1", array());
	}

	echo "Restoring database from backup...";
	system('mysql ' . backupOperation::getMysqlClientOptions($CONFIG['db']) . ' < ' . escapeshellarg($backupDump), $rc);
	if ($rc !== 0) {
		throw new RuntimeException('Unable to import the database (exit code ' . $rc . ').');
	}
	DB::Prepare('SELECT 1 FROM config LIMIT 1', array());
	echo "OK\n";

	if (!$hasConfig) {
		require_once __DIR__ . '/../core/php/core.inc.php';
		jeedom::cleanFileSystemRight();
	}
	$restart = true;
	echo "Restoring cache...";
	try {
		cache::restore();
	} catch (Exception $e) {
	}
	echo "OK\n";

	echo "Loading active plugins...\n";
	foreach (plugin::listPlugin(true) as $plugin) {
		$plugin_id = null;
		try {
			$plugin_id = $plugin->getId();
			echo 'Checking plugin dependencies: ' . $plugin_id . "\n";
			$plugin->dependancy_info(true);
			if (method_exists($plugin_id, 'restore')) {
				echo 'Restoring Plugin: ' . $plugin_id . '...';
				$plugin_id::restore();
				echo "OK\n";
			}
		} catch (\Exception $e) {
			if ($plugin_id !== null) {
				echo '[error] on plugin: ' . $plugin_id . ' => ' . $e->getMessage() . "\n";
			} else {
				echo '[error] on unknown plugin => ' . $e->getMessage() . "\n";
			}
		}
	}
	echo "Resetting hardware and sudo cache...\n";
	config::save('hardware_name', '');
	$cache = cache::byKey('jeedom::isCapable::sudo');
	$cache->remove();

	try {
		echo "Check jeedom consistency...";
		require_once __DIR__ . '/consistency.php';
		echo "OK\n";
	} catch (Exception $ex) {
		echo "***ERROR*** " . $ex->getMessage() . "\n";
	}

	$restart = false;
	jeedom::start();

	try {
		echo "Sending end restore event...";
		jeedom::event('end_restore');
		echo "OK\n";
	} catch (Exception $e) {
		echo '***ERROR*** ' . $e->getMessage();
	}
	foreach ($pendingFiles as $pending => $destination) {
		if (is_file($pending) && !rename($pending, $destination)) {
			throw new RuntimeException('Cannot restore ' . $destination);
		}
	}
	echo "Restore duration : " . round((hrtime(true) - $backupStart) / 1e9) . "s\n";
	echo "***************Jeedom Restore End***************\n";
	echo "[END RESTORE SUCCESS]\n";
	$restored = true;
} catch (Throwable $e) {
	echo 'Error during restore : ' . $e->getMessage() . "\n";
	if ($restart) {
		try {
			jeedom::start();
		} catch (Throwable $restartError) {
			echo 'Error restarting Jeedom: ' . $restartError->getMessage() . "\n";
		}
	}
	echo "[END RESTORE ERROR]\n";
	throw $e;
} finally {
	foreach ($pendingFiles as $pending => $destination) {
		if (is_file($pending)) {
			unlink($pending);
		}
	}
	if (is_resource($restoreResult)) {
		fwrite($restoreResult, $restored ? 'success' : 'failed');
		fclose($restoreResult);
	}
	backupOperation::finish('restore', $backupDump);
}
