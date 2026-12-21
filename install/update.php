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

// Un ancien Core peut avoir remplacé uniquement ce script lors du pre-update.
if (is_file(__DIR__ . '/../core/class/fileLock.class.php')) {
	require_once __DIR__ . '/../core/class/fileLock.class.php';
	fileLock::takeOrFail('update');
} else {
	// L’ancien Core n’a pas encore fileLock. Le dossier install reste en place.
	$updateLock = @fopen(__DIR__, 're');
	if (!$updateLock || !flock($updateLock, LOCK_EX | LOCK_NB)) {
		throw new RuntimeException('Verrou de mise à jour indisponible.');
	}
}

set_time_limit(1800);
echo "[START UPDATE]\n";
$starttime = strtotime('now');

$update = false;
$backup_ok = false;
$update_begin = false;
try {
	require_once __DIR__ . '/../core/php/core.inc.php';

	echo "[PROGRESS][1]\n";
	echo "****Update from " . jeedom::version() . " (" . date('Y-m-d H:i:s') . ")****\n";
	echo "Parameters : " . json_encode($_GET) . "\n";
	$curentVersion = config::byKey('version');
	$reapply = (string) init('update::reapply');
	$reapplyScript = null;
	if (init('core', 1) == 1 && $reapply !== '') {
		if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $reapply)) {
			throw new RuntimeException('Invalid Core migration.');
		}
		$reapplyScript = __DIR__ . '/update/' . $reapply . '.php';
		if (!is_file($reapplyScript)) {
			throw new RuntimeException('Core migration not found.');
		}
	}

	/*         * ************************MISE A JOUR********************************** */

	try {
		echo "Send begin of update event...";
		jeedom::event('begin_update', true);
		echo "OK\n";
	} catch (Exception $e) {
		if (init('force') != 1) {
			throw $e;
		} else {
			echo '***ERROR***' . $e->getMessage();
		}
	}

	try {
		if (init('plugins', 1) == 1 && init('force') != 1) {
			echo "Check update...";
			update::checkAllUpdate('', false);
			echo "OK\n";
		}
	} catch (Exception $e) {
		if (init('force') != 1) {
			throw $e;
		} else {
			echo '***ERROR***' . $e->getMessage();
		}
	}
	echo "[PROGRESS][5]\n";
	try {
		echo "Check rights...";
		if (method_exists('jeedom', 'cleanFileSystemRight')) {
			jeedom::cleanFileSystemRight();
		}
		echo "OK\n";
	} catch (Exception $e) {
		echo '***ERROR***' . $e->getMessage();
	}
	if (init('backup::before') == 1 && init('force') != 1) {
		try {
			global $NO_CLOUD_BACKUP;
			$NO_CLOUD_BACKUP = true;
			jeedom::backup();
		} catch (Exception $e) {
			if (init('force') != 1) {
				throw $e;
			} else {
				echo '***ERROR***' . $e->getMessage();
			}
		}
		$backup_ok = true;
	}
	echo "[PROGRESS][10]\n";

	echo "[PROGRESS][12]\n";

	if (init('core', 1) == 1) {
		if (init('mode') == 'force') {
			echo "/!\ Force update /!\ \n";
		}
		echo "[PROGRESS][15]\n";
		if ($reapplyScript === null && config::byKey('update::allowCore', 'core', 1) != 0) {
			$tmp_dir = jeedom::getTmpFolder('install');
			$tmp = $tmp_dir . '/jeedom_update.zip';
			try {
				if (config::byKey('core::repo::provider') == 'default') {
					// Copie de update::officialCoreRef() : le pre-update peut exécuter ce script avec les classes du Core précédent.
					$branch = (string) config::byKey('core::branch', 'core', 'master');
					$isTag = strpos($branch, 'tag::') === 0;
					$name = $isTag ? substr($branch, 5) : $branch;
					$ref = ($isTag ? 'refs/tags/' : 'refs/heads/') . implode('/', array_map('rawurlencode', explode('/', $name)));
					$url = 'https://github.com/jeedom/core/archive/' . $ref . '.zip';
					echo "Download url : " . $url . "\n";
					echo "Download in progress...";
					if (!is_writable($tmp_dir)) {
						shell_exec('sudo chmod 777 -R ' . $tmp_dir);
					}
					if (!is_writable($tmp_dir)) {
						throw new Exception('Can not write : ' . $tmp . '. Please execute : sudo chmod 777 -R ' . $tmp_dir);
					}
					if (file_exists($tmp)) {
						unlink($tmp);
					}
					exec('wget --user-agent=Jeedom --progress=dot --dot=mega -O ' . escapeshellarg($tmp) . ' -- ' . escapeshellarg($url));
				} else {
					$class = 'repo_' . config::byKey('core::repo::provider');
					if (!class_exists($class)) {
						throw new Exception('Unable to find repo class : ' . $class);
					}
					if (!method_exists($class, 'downloadCore')) {
						throw new Exception('Unable to find method : ' . $class . '::downloadCore');
					}
					$class::downloadCore($tmp);
				}
				echo "[PROGRESS][25]\n";
				if (filesize($tmp) < 100) {
					throw new Exception('Download failed please retry later');
				}
				echo "OK\n";
				echo "Cleaning folders...";
				$cibDir = '/tmp/jeedom_unzip';
				if (file_exists($cibDir)) {
					rrmdir($cibDir);
				}
				echo "OK\n";
				echo "[PROGRESS][30]\n";
				echo "Create temporary folder...";
				if (!file_exists($cibDir) && !mkdir($cibDir, 0777, true)) {
					throw new Exception('Can not write into  : ' . $cibDir . '.');
				}
				echo "OK\n";
				echo "[PROGRESS][35]\n";
				echo "Unzip in progress...";
				$zip = new ZipArchive;
				$open = $zip->open($tmp);
				if ($open === TRUE) {
					if (!$zip->extractTo($cibDir)) {
						throw new Exception('Can not unzip file => ' . $zip->getStatusString());
					}
					$zip->close();
				} else {
					throw new Exception('Unable to unzip file : ' . $tmp . ' =>' . $open);
				}
				echo "OK\n";
				if (disk_free_space($cibDir) < 10) {
					throw new Exception('Error no more free space on ' . $cibDir . '. Free space : ' . disk_free_space($cibDir));
				}
				echo "[PROGRESS][40]\n";
				if (!file_exists($cibDir . '/core')) {
					$files = ls($cibDir, '*');
					if (count($files) == 1 && file_exists($cibDir . '/' . $files[0] . 'core')) {
						$cibDir = $cibDir . '/' . $files[0];
					}
				}

				if (init('preUpdate') == 1) {
					echo "Update updater...";
					$updater = $cibDir . '/install/update.php';
					if (!is_file($updater) || !filesize($updater) || !rmove($updater, __DIR__ . '/update.php', false)) {
						throw new RuntimeException('Unable to replace the update script.');
					}
					echo "OK\n";
					echo "Remove temporary files...";
					rrmdir($tmp_dir);
					echo "OK\n";
					$_GET['preUpdate'] = 0;
					if (!isset($updateLock)) {
						exit(update::restartUpdate($_GET));
					}
					fclose($updateLock);
					jeedom::update($_GET);
					exit;
				}
				try {
					echo 'Clean temporary files (tmp)...';
					shell_exec('rm -rf ' . __DIR__ . '/../install/update/*');
					shell_exec('rm -rf ' . __DIR__ . '/../doc');
					shell_exec('rm -rf ' . __DIR__ . '/../docs');
					shell_exec('rm -rf ' . __DIR__ . '/../support');
					shell_exec('rm -rf ' . __DIR__ . '/../core/template/*');
					shell_exec('rm -rf ' . __DIR__ . '/../core/themes/*');
					echo "OK\n";
				} catch (Exception $e) {
					echo '***ERROR*** ' . $e->getMessage() . "\n";
				}
				jeedom::stop();
				echo "[PROGRESS][45]\n";

				echo "Remove vendor folder (not use anymore)...";
				shell_exec('rm -rf ' . $cibDir . '/vendor');
				echo "OK\n";
				echo "[PROGRESS][46]\n";

				echo "Update modification date of unzip file...";
				shell_exec('find ' . $cibDir . '/ -exec touch {} +');
				echo "OK\n";
				echo "[PROGRESS][47]\n";

				echo "Moving files...";
				$update_begin = true;
				$file_copy = array();
				rmove($cibDir . '/', __DIR__ . '/../', false, array(), true, array('log' => true, 'ignoreFileSizeUnder' => 1));
				echo "OK\n";
				echo "[PROGRESS][50]\n";
				echo "Remove temporary files...";
				rrmdir($tmp_dir);
				try {
					shell_exec('rm -rf ' . __DIR__ . '/../.travis.yml');
					shell_exec('rm -rf ' . __DIR__ . '/../phpunit.xml.dist');
				} catch (Exception $e) {
					echo '***ERROR*** ' . $e->getMessage() . "\n";
				}
				echo "OK\n";
				echo "[PROGRESS][52]\n";
				if (strpos(config::byKey('core::branch'), 'tag::') !== 0) {
					echo "Remove useless files...\n";
					foreach (array('3rdparty', 'desktop', 'mobile', 'core', 'docs', 'install', 'script') as $folder) {
						echo 'Cleaning ' . $folder . "\n";
						shell_exec('find ' . __DIR__ . '/../' . $folder . '/* -mtime +30 -type f ! -iname "custom.*" ! -iname "common.config.php" -delete');
					}
					echo "OK\n";
				}
				echo "[PROGRESS][53]\n";
				if (exec('which composer | wc -l') == 0) {
					echo "\nNeed to install composer...";
					echo shell_exec(system::getCmdSudo() . ' ' . __DIR__ . '/../resources/install_composer.sh');
					echo "OK\n";
				}
				echo "Update composer file...\n";
				if (exec('which composer | wc -l') > 0) {
					shell_exec(system::getCmdSudo() . ' rm ' . __DIR__ . '/../composer.lock');
					shell_exec('export COMPOSER_HOME="/tmp/composer";export COMPOSER_ALLOW_SUPERUSER=1;' . system::getCmdSudo() . ' composer self-update > /dev/null 2>&1');
					shell_exec('cd ' . __DIR__ . '/../;export COMPOSER_ALLOW_SUPERUSER=1;export COMPOSER_HOME="/tmp/composer";' . system::getCmdSudo() . ' composer update --no-interaction --no-plugins --no-scripts --no-ansi --no-dev --no-progress --optimize-autoloader --with-all-dependencies --no-cache > /dev/null 2>&1');
					shell_exec(system::getCmdSudo() . ' rm /tmp/composer 2>/dev/null');
					if (method_exists('jeedom', 'cleanFileSystemRight')) {
						jeedom::cleanFileSystemRight();
					}
				}
				echo "OK\n";
				echo "[PROGRESS][58]\n";
				echo "Update jeedom information date...\n";
				try {
					$update = update::byLogicalId('jeedom');
					if (is_object($update) && method_exists($update, 'setUpdateDate')) {
						$update->setUpdateDate(date('Y-m-d H:i:s'));
						$update->save();
					}
				} catch (\Exception $e) {
				}
				echo "OK\n";
				echo "[PROGRESS][59]\n";
			} catch (Exception $e) {
				if (init('force') != 1) {
					throw $e;
				} else {
					echo '***ERROR***' . $e->getMessage();
				}
			}
		} else {
			$update = $reapplyScript !== null;
			jeedom::stop();
		}
		echo "[PROGRESS][60]\n";
		if ($reapplyScript !== null) {
			$update_begin = true;
			echo "Update system into : " . $reapply . "\n";
			passthru(system::getCmdSudo() . ' php ' . escapeshellarg($reapplyScript), $status);
			if ($status !== 0 && init('force') != 1) {
				throw new RuntimeException('Core migration failed (exit code ' . $status . ').');
			}
			echo $status === 0 ? "OK\n" : "***ERROR*** Core migration failed (exit code " . $status . ").\n";
		} else {
			echo "Upgrading from: {$curentVersion} to " . jeedom::version(true) . "\n";
			while (version_compare(jeedom::version(), $curentVersion, '>')) {
				$nextVersion = incrementVersion($curentVersion);
				$updateScript = __DIR__ . '/update/' . $nextVersion . '.php';
				if (file_exists($updateScript)) {
					try {
						echo "Update system into : " . $nextVersion . "...";
						echo exec(system::getCmdSudo() . ' php ' . $updateScript);
						echo "OK\n";
					} catch (Exception $e) {
						if (init('force') != 1) {
							throw $e;
						} else {
							echo '***ERROR***' . $e->getMessage();
						}
					}
				}
				$curentVersion = $nextVersion;
				config::save('version', $curentVersion);
			}
		}
		try {
			echo "Check jeedom consistency...\n";
			require_once __DIR__ . '/consistency.php';
			echo "OK\n";
		} catch (Exception $ex) {
			echo "***ERROR*** " . $ex->getMessage() . "\n";
		}
		try {
			echo "Check update...";
			update::checkAllUpdate('core', false);
			config::save('version', jeedom::version());
			echo "OK\n";
		} catch (Exception $ex) {
			echo "***ERROR*** " . $ex->getMessage() . "\n";
		}
		echo "***************Jeedom is up to date in " . jeedom::version() . "***************\n";
	}
	echo "[PROGRESS][75]\n";
	if (init('plugins', 1) == 1) {
		echo "***************Update plugins***************\n";
		update::updateAll();
		echo "***************Update plugin successfully***************\n";
	}
	echo "[PROGRESS][90]\n";
	try {
		echo "Check update\n";
		update::checkAllUpdate();
		update::refreshUpdateMessage();
		echo "OK\n";
	} catch (Throwable $ex) {
		echo "***ERROR*** " . $ex->getMessage() . "\n";
	}
	echo "[PROGRESS][95]\n";
	try {
		jeedom::start();
	} catch (Throwable $ex) {
		echo "***ERROR*** " . $ex->getMessage() . "\n";
	}
	config::save('version', jeedom::version());
	echo "[PROGRESS][100]\n";
} catch (Exception $e) {
	if ($update) {
		if ($backup_ok && $update_begin) {
			jeedom::restore();
		}
		jeedom::start();
	}
	echo 'Error during update : ' . $e->getMessage();
	echo 'Details : ' . print_r($e->getTrace(), true);
	echo "[END UPDATE ERROR]\n";
	throw $e;
}

try {
	echo "Launch cron dependancy plugins...";
	$cron = cron::byClassAndFunction('plugin', 'checkDeamon');
	if (is_object($cron)) {
		$cron->start();
	}
	echo "OK\n";
} catch (Exception $e) {
}

try {
	echo "Send end of update event...";
	jeedom::event('end_update');
	echo "OK\n";
} catch (Exception $e) {
}
echo "Update duration : " . (strtotime('now') - $starttime) . "s\n";
echo "[END UPDATE SUCCESS]\n";
if (isset($updateLock)) {
	fclose($updateLock);
} else {
	fileLock::release('update');
}

function incrementVersion($_version) {
	$version = explode('.', $_version);
	if (!isset($version[2])) {
		$version[2] = 0;
	}
	if ($version[2] < 100) {
		$version[2]++;
	} else {
		if ($version[1] < 100) {
			$version[1]++;
			$version[2] = 0;
		} else {
			$version[0]++;
			$version[1] = 0;
			$version[2] = 0;
		}
	}
	return $version[0] . '.' . $version[1] . '.' . $version[2];
}
