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

class system {

	private const APT_DAILY_LOCK = '/var/lib/apt/daily_lock';
	private const APT_WAIT = 600;
	private const APT_GET = 'apt-get -o DPkg::Lock::Timeout=' . self::APT_WAIT . ' ';

	private static $_hasExec = array();
	private static $_os_version = null;
	private static $_installPackage = array();
	private static $_distrib = null;
	private static $_command = array(
		'suse' => array('cmd_check' => ' rpm -qa | grep ', 'cmd_install' => ' zypper in --non-interactive ', 'www-uid' => 'wwwrun', 'www-gid' => 'www', 'type' => 'zypper'),
		'sles' => array('cmd_check' => ' rpm -qa | grep ', 'cmd_install' => ' zypper in --non-interactive ', 'www-uid' => 'wwwrun', 'www-gid' => 'www', 'type' => 'zypper'),
		'redhat' => array('cmd_check' => ' rpm -qa | grep ', 'cmd_install' => ' yum install ', 'www-uid' => 'www-data', 'www-gid' => 'www-data', 'type' => 'yum'),
		'fedora' => array('cmd_check' => ' rpm -qa | grep ', 'cmd_install' => ' dnf install ', 'www-uid' => 'www-data', 'www-gid' => 'www-data', 'type' => 'dnf'),
		'debian' => array('cmd_check' => ' dpkg --get-selections | grep -v deinstall | grep ', 'cmd_install' => ' ' . self::APT_GET . 'install -y ', 'www-uid' => 'www-data', 'www-gid' => 'www-data', 'type' => 'apt'),
	);

	/*     * ***********************Methode static*************************** */

	public static function loadCommand() {
		if (file_exists(__DIR__ . '/../../config/system_cmd.json')) {
			$content = file_get_contents(__DIR__ . '/../../config/system_cmd.json');
			if (is_json($content)) {
				self::$_command['custom'] = json_decode($content, true);
			}
		}
		return self::$_command;
	}

	/**
	 *
	 * @return string|object self::
	 */
	public static function getDistrib() {
		self::loadCommand();
		if (isset(self::$_command['custom'])) {
			return 'custom';
		}
		if (self::$_distrib === null) {
			self::$_distrib = trim(shell_exec('grep CPE_NAME /etc/os-release | cut -d \'"\' -f 2 | cut -d : -f 3 ') ?? '');
			if (self::$_distrib == '') {
				self::$_distrib = trim(shell_exec('grep -e "^ID" /etc/os-release | cut -d \'=\' -f 2'));
			}
			if (self::$_distrib == '' || !isset(self::$_command[self::$_distrib])) {
				self::$_distrib = 'debian';
			}
		}
		return self::$_distrib;
	}

	public static function get(string $_key = '') {
		$return = '';
		if (isset(self::$_command[self::getDistrib()][$_key])) {
			$return = self::$_command[self::getDistrib()][$_key];
		}
		if ($return == '') {
			if ($_key == 'www-uid') {
				$processUser = posix_getpwuid(posix_geteuid());
				$return = $processUser['name'];
			}
			if ($_key == 'www-gid') {
				$processGroup = posix_getgrgid(posix_getegid());
				$return = $processGroup['name'];
			}
		}
		return $return;
	}

	public static function getCmdSudo(): string {
		if (!class_exists('jeedom')) {
			return 'sudo ';
		}
		if (!jeedom::isCapable('sudo')) {
			return '';
		}
		return 'sudo ';
	}

	public static function fuserk(string $_port, string $_protocol = 'tcp'): void {
		if (file_exists($_port)) {
			exec(system::getCmdSudo() . 'fuser -k ' . escapeshellarg($_port) . ' > /dev/null 2>&1');
			return;
		}
		if (!ctype_digit($_port) || (int) $_port < 1 || (int) $_port > 65535 || !in_array($_protocol, array('tcp', 'udp'), true)) {
			return;
		}
		exec(system::getCmdSudo() . 'fuser -k ' . escapeshellarg($_port . '/' . $_protocol) . ' > /dev/null 2>&1');
	}

	/**
	 * Find processes matching a grep-compatible pattern.
	 *
	 * @param string $find Pattern used to match process command lines.
	 * @param string|int|array<string|int>|null $without One or more patterns to exclude.
	 * @return array<int, array<string, string>> Matching process details, or an empty array.
	 */
	public static function ps(string $find, $without = null): array {
		$return = array();
		$cmd = '(ps ax || ps w) | grep -ie ' . escapeshellarg($find) . ' | grep -v "grep"';
		if ($without != null) {
			if (!is_array($without)) {
				$without = array($without);
			}
			foreach ($without as $value) {
				$cmd .= ' | grep -v -e ' . escapeshellarg((string) $value);
			}
		}
		$execCmd = shell_exec($cmd);
		if (!$execCmd) {
			return $return;
		}
		$results = explode("\n", trim($execCmd));
		if (!is_array($results) || count($results) == 0) {
			return $return;
		}
		$order = array('pid', 'tty', 'stat', 'time', 'command');
		foreach ($results as $result) {
			if (trim($result) == '') {
				continue;
			}
			$explodes = explode(" ", $result);
			$info = array();
			$i = 0;
			foreach ($explodes as $value) {
				if (trim($value) == '') {
					continue;
				}
				if (isset($order[$i])) {
					$info[$order[$i]] = trim($value);
				} else {
					$info[end($order)] = $info[end($order)] . ' ' . trim($value);
				}
				$i++;
			}
			$return[] = $info;
		}
		return $return;
	}

	/**
	 * Kill a process by PID or name.
	 *
	 * @param int|string $find PID or name of the process to kill.
	 * @param boolean $kill9 Whether to force kill with signal 9.
	 * @return void
	 */
	public static function kill($find, bool $kill9 = true): void {
		if (trim($find) == '') {
			return;
		}
		if (is_numeric($find)) {
			if ((int) $find <= 0) {
				return;
			}
			$kill = posix_kill($find, 15);
			if ($kill) {
				return;
			}
			if ($kill9) {
				usleep(100);
				$kill = posix_kill($find, 9);
				if ($kill) {
					return;
				}
				usleep(100);
				exec(system::getCmdSudo() . 'kill -9 ' . escapeshellarg($find));
			} else {
				$kill = posix_kill($find, 15);
			}
			return;
		}
		if ($kill9) {
			$cmd = "(ps ax || ps w) | grep -ie " . escapeshellarg($find) . " | grep -v grep | awk '{print $1}' | xargs " . system::getCmdSudo() . "kill -9 > /dev/null 2>&1";
		} else {
			$cmd = "(ps ax || ps w) | grep -ie " . escapeshellarg($find) . " | grep -v grep | awk '{print $1}' | xargs " . system::getCmdSudo() . "kill > /dev/null 2>&1";
		}
		exec($cmd);
	}

	public static function php(string $arguments, bool $_sudo = false) {
		if ($_sudo) {
			return exec(self::getCmdSudo() . ' php ' . $arguments);
		}
		return exec('php ' . $arguments);
	}

	public static function getArch(): string {
		$arch = php_uname('m');
		if ($arch == 'x86_64') {
			return 'amd64';
		}
		if ($arch == 'aarch64') {
			return 'arm64';
		}
		if ($arch == 'armv7l' || $arch == 'armv6l') {
			return 'arm';
		}
		return $arch;
	}

	private static function getPython3VenvDir(string $_plugin) {
		if ($_plugin == '') return '';
		return __DIR__ . "/../../plugins/{$_plugin}/resources/python_venv";
	}

	public static function getCmdPython3(string $_plugin) {
		if ($_plugin == '') return 'python3 ';

		if (version_compare(self::getOsVersion(), '12', '<')) {
			return 'python3 ';
		} else {
			return escapeshellarg(self::getPython3VenvDir($_plugin) . '/bin/python3') . ' ';
		}
	}

	private static function splitpackageByPlugin(string $_type, string $_plugin = '') {
		if (version_compare(self::getOsVersion(), '12', '>=') && in_array($_type, ['pip3']) && $_plugin != '') {
			return true;
		} else {
			return false;
		}
	}

	public static function getInstallPackage(string $_type, string $_plugin) {
		if (self::splitpackageByPlugin($_type, $_plugin)) {
			$type_key = $_type . '::' . $_plugin;
		} else {
			$type_key = $_type;
		}

		if (isset(self::$_installPackage[$type_key])) {
			return self::$_installPackage[$type_key];
		}
		self::$_installPackage[$type_key] = array();
		switch ($_type) {
			case 'apt':
				$lines = explode("\n", shell_exec('dpkg -l | grep "^ii"'));
				foreach ($lines as $line) {
					$infos = array_values(array_filter(explode(" ", $line)));
					if (!isset($infos[1])) {
						continue;
					}
					if (strpos($infos[1], ':') !== false) {
						$infos[1] = explode(':', $infos[1])[0];
					}
					self::$_installPackage[$type_key][mb_strtolower($infos[1])] = array(
						'version' => $infos[2]
					);
				}
				$npm = shell_exec('npm -v 2>/dev/null');
				if ($npm != '') {
					self::$_installPackage[$type_key]['npm'] = array(
						'version' => $npm
					);
				}
				break;
			case 'pip3':
				// exclude gpg because python3-gpg is on version '1.14.0-unknown' on debian 11 and pip>24.1 raise error with non-standard version format
				$datas = json_decode(shell_exec(self::getCmdSudo() . self::getCmdPython3($_plugin) . ' -m pip list --exclude gpg --format=json 2>/dev/null'), true);
				if (!is_array($datas)) {
					break;
				}
				foreach ($datas as $value) {
					self::$_installPackage[$type_key][mb_strtolower($value['name'])] = array(
						'version' => $value['version']
					);
				}
				break;
			case 'npm':
				$datas = json_decode(shell_exec(self::getCmdSudo() . ' npm -g ls -json -depth 1 2>/dev/null'), true);
				if (isset($datas['dependencies']['yarn'])) {
					self::$_installPackage[$type_key]['yarn'] = array(
						'version' => $datas['dependencies']['yarn']['version']
					);
				}
				if (isset($datas['dependencies']) && is_array($datas['dependencies']) && count($datas['dependencies']) > 0) {
					foreach ($datas['dependencies'] as $key => $value) {
						self::$_installPackage[$type_key][mb_strtolower($key)] = array(
							'version' => $value['version']
						);
						if (isset($value['dependencies'])) {
							foreach ($value['dependencies'] as $key2 => $value2) {
								self::$_installPackage[$type_key][mb_strtolower($key2)] = array(
									'version' => $value2['version']
								);
							}
						}
					}
				}
				break;
			case 'yarn':
				$datas = json_decode(shell_exec('cat `' . self::getCmdSudo() . ' yarn global dir`/package.json 2>/dev/null'), true);
				if (is_array($datas['dependencies']) && count($datas['dependencies']) > 0) {
					foreach ($datas['dependencies'] as $key => $value) {
						self::$_installPackage[$type_key][mb_strtolower($key)] = array(
							'version' => json_decode(shell_exec('yarn info ' . escapeshellarg($key) . ' version --json 2>/dev/null'), true)['data']
						);
					}
				}
				break;
			case 'composer':
				$datas = json_decode(shell_exec('export COMPOSER_ALLOW_SUPERUSER=1;' . self::getCmdSudo() . ' composer show -f json 2>/dev/null'), true);
				if (is_array($datas['installed']) && count($datas['installed']) > 0) {
					foreach ($datas['installed'] as $value) {
						self::$_installPackage[$type_key][mb_strtolower($value['name'])] = array('version' => $value['version']);
					}
				}
				break;
			case 'plugin':
				$updates = update::byType('plugin');
				if (is_array($updates) && count($updates) > 0) {
					foreach ($updates as $update) {
						self::$_installPackage[$type_key][mb_strtolower($update->getLogicalId())] = array('version' => $update->getLocalVersion());
					}
				}
				break;
		}
		return self::$_installPackage[$type_key];
	}

	public static function os_incompatible(string $_type, string $_package, array $_info): bool {
		if (isset($_info['denyDebianHigherEqual']) && self::getDistrib() == 'debian' && version_compare(self::getOsVersion(), $_info['denyDebianHigherEqual'], '>=')) {
			return true;
		}
		if (isset($_info['denyDebianLower']) && self::getDistrib() == 'debian' && version_compare(self::getOsVersion(), $_info['denyDebianLower'], '<')) {
			return true;
		}
		if (version_compare(self::getOsVersion(), '11', '>=')) {
			if ($_type == 'apt' && strpos($_package, 'python-') !== false) {
				return true;
			}
		}
		return false;
	}

	public static function checkAndInstall(array $_packages, bool $_fix = false, bool $_foreground = false, string $_plugin = '', bool $_force = false) {
		$return = array();
		foreach ($_packages as $type => $value) {
			if ($type == 'post-install' || $type == 'pre-install') {
				continue;
			}
			$installPackage = self::getInstallPackage($type, $_plugin);

			foreach ($_packages[$type] as $package => $info) {
				$found = 0;
				$version = '';
				if (($type == 'npm' || $type == 'yarn') && strpos($package, '/') !== false) {
					$packageDir = __DIR__ . "/../../{$package}";
					if (file_exists("{$packageDir}/package.json")) {
						$version = json_decode(file_get_contents("{$packageDir}/package.json"), true)['version'];
						if ($type == 'npm') {
							if (file_exists("{$packageDir}/node_modules") && isset(scandir("{$packageDir}/node_modules", SCANDIR_SORT_NONE)[2])) {
								exec('cd ' . escapeshellarg($packageDir) . ' && ' . self::getCmdSudo() . ' npm ls', $output, $return_var);
								if ($return_var == 0) {
									$found = 1;
								}
							}
						} else {
							exec('cd ' . escapeshellarg($packageDir) . ' && ' . self::getCmdSudo() . ' yarn check', $output, $return_var);
							if ($return_var == 0) {
								$found = 1;
							}
						}
					} else {
						$version = __('Erreur', __FILE__);
					}
					$return[$type . '::' . $package] = array(
						'name' => $package,
						'status' => $found,
						'version' => empty($version) ? 'N/A' : $version,
						'type' => $type,
						'needUpdate' => '',
						'needVersion' => '',
						'alternative_found' => '',
						'optional' => isset($info['optional']) ? $info['optional'] : false,
						'reinstall' => isset($info['reinstall']) ? $info['reinstall'] : false,
						'fix' => ($found == 0) ?  self::installPackage($type, $package) : '',
						'remark' => isset($info['remark']) ? __($info['remark'], 'install/packages.json') : '',
					);
					continue;
				}
				if ($type == 'composer' && strpos($package, '/') !== false) {
					$version = 'N/A';
					$packageDir = __DIR__ . "/../../{$package}";
					if (file_exists("{$packageDir}/composer.json")) {
						$composer_info = json_decode(file_get_contents("{$packageDir}/composer.json"), true);
						if (isset($composer_info['version'])) {
							$version = $composer_info['version'];
						}
						$output = shell_exec('cd ' . escapeshellarg($packageDir) . ' && export COMPOSER_ALLOW_SUPERUSER=1;export COMPOSER_HOME="/tmp/composer";' . self::getCmdSudo() . ' composer install --dry-run 2>&1 | grep "\- Installing" | wc -l');
						if ($output == 0) {
							$found = 1;
						}
					} else {
						$version = __('Erreur', __FILE__);
					}
					$return[$type . '::' . $package] = array(
						'name' => $package,
						'status' => $found,
						'version' => empty($version) ? 'N/A' : $version,
						'type' => $type,
						'needUpdate' => '',
						'needVersion' => '',
						'alternative_found' => '',
						'optional' => isset($info['optional']) ? $info['optional'] : false,
						'reinstall' => isset($info['reinstall']) ? $info['reinstall'] : false,
						'fix' => ($found == 0) ?  self::installPackage($type, $package) : '',
						'remark' => isset($info['remark']) ? __($info['remark'], 'install/composer.json') : '',
					);
					continue;
				}
				if (self::os_incompatible($type, $package, $info)) {
					$return[$type . '::' . $package] = array(
						'name' => $package,
						'status' => 3,
						'version' => 'N/A',
						'type' => $type,
						'needUpdate' => '',
						'needVersion' => '',
						'alternative_found' => '',
						'optional' => isset($info['optional']) ? $info['optional'] : false,
						'reinstall' => isset($info['reinstall']) ? $info['reinstall'] : false,
						'fix' => '',
						'remark' => '',
					);
					continue;
				}
				$alternative_found = '';
				if (isset($installPackage[mb_strtolower($package)])) {
					$found = 1;
					$version = $installPackage[mb_strtolower($package)]['version'];
				} elseif (isset($info['alternative'])) {
					foreach ($info['alternative'] as $alternative) {
						if (isset($installPackage[mb_strtolower($alternative)])) {
							$found = 2;
							$alternative_found = $alternative;
							$version = $installPackage[mb_strtolower($alternative)]['version'];
							break;
						}
						$keys = array_values(preg_grep(mb_strtolower($alternative), array_keys($installPackage)));
						if (is_array($keys) && count($keys) > 0) {
							$found = 2;
							$alternative_found = $keys[0];
							$version = $installPackage[$keys[0]]['version'];
							break;
						}
					}
				}
				$needUpdate = false;
				if (isset($info['version']) && version_compare($version, $info['version']) < 0) {
					$found = 0;
					$needUpdate = true;
				}
				$return[$type . '::' . $package . '::' . (self::splitpackageByPlugin($type, $_plugin) ? $_plugin : '') . '::' . (isset($info['version']) ? $info['version'] : '')] = array(
					'name' => $package,
					'status' => $found,
					'version' => $version,
					'type' => $type,
					'needUpdate' => $needUpdate,
					'needVersion' => isset($info['version']) ? $info['version'] : '',
					'alternative_found' => $alternative_found,
					'optional' => isset($info['optional']) ? $info['optional'] : false,
					'reinstall' => isset($info['reinstall']) ? $info['reinstall'] : false,
					'fix' => ($found == 0) ? self::installPackage($type, $package, isset($info['version']) ? $info['version'] : '', $_plugin) : '',
					'remark' => isset($info['remark']) ? __($info['remark'], 'install/packages.json') : '',
				);
			}
		}
		if (!$_fix) {
			return $return;
		}
		$toInstall = array_filter($return, static function ($info) use ($_force) {
			return $_force || ($info['status'] != 3 && ($info['status'] == 0 || $info['reinstall']));
		});
		$hasWork = !empty($toInstall) || !empty($_packages['pre-install']['script']) || !empty($_packages['post-install']['script']);
		// En mode direct, conserver l'appel de fin du plugin même sans paquet à installer.
		if (!$hasWork && (!$_foreground || $_plugin == '')) {
			return;
		}
		if ($_foreground && $hasWork && is_dir('/var/lib/apt')) {
			$aptLock = self::lockApt();
		}
		$count = 0;

		$logName = $_plugin != '' ? $_plugin : 'packages';
		$debug = class_exists('log') && log::getLogLevel($logName) <= 100;

		$cmd = $debug ? "set -x\n" : '';
		$cmd .= "echo '*******************Begin of package installation******************'\n";
		$progress_file_arg = escapeshellarg(self::packageProgressFile($_plugin));
		$count++;
		$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
		$repair = $hasWork ? self::checkInstallationLog($_plugin) : '';
		if ($_foreground) {
			if ($repair != '') {
				self::runAptPreparation($repair);
			}
		} else {
			$cmd .= $repair;
			$count++;
			$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
		}
		if (!empty($_packages['pre-install']['script'])) {
			$scriptPath = escapeshellarg(__DIR__ . '/../../' . $_packages['pre-install']['script']);
			if ($_foreground) {
				echo shell_exec('sudo chmod +x ' . $scriptPath . ' 2>&1');
				echo shell_exec('sudo ' . $scriptPath . ' 2>&1');
			} else {
				$cmd .= "sudo chmod +x " . $scriptPath . "\n";
				$cmd .= "sudo " . $scriptPath . "\n";
				$count++;
				$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
			}
		}
		$first_type = [];
		foreach ($toInstall as $info) {
			if (!isset($first_type[$info['type']])) {
				$first_type[$info['type']] = false;
				switch ($info['type']) {
					case 'apt':
						$prepare = self::getCmdAptWait('configure') . "\n" . self::getCmdAptWait('update') . "\n";
						if ($_foreground) {
							self::runAptPreparation($prepare);
						} else {
							$cmd .= $prepare;
							$count++;
							$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
						}
						break;
					case 'pip3':
						if (version_compare(self::getOsVersion(), '12', '<')) {
							$cmd_cleaning_pip =  'RESULTTODELETE=$(find /usr/local/lib/python*/dist-packages/ -mindepth 1 -maxdepth 1 -type d -exec du -ks {} + | awk \'$1 <= 4\' | cut -f 2-);';
							$cmd_cleaning_pip .= 'RESULTTODELETE2=$(echo "$RESULTTODELETE" | sed \'s, ,\\ ,g\'); echo "$RESULTTODELETE2" | xargs rm -rf';
							if ($_foreground) {
								echo shell_exec($cmd_cleaning_pip . " 2>&1");
								echo shell_exec(self::getCmdSudo() . " pip3 cache purge 2>&1");
								echo shell_exec(self::getCmdSudo() . " pip3 install --upgrade pip 2>&1");
							} else {
								$cmd .= $cmd_cleaning_pip . "\n";
								$count++;
								$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
								$cmd .= self::getCmdSudo() . " pip3 cache purge\n";
								$count++;
								$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
								$cmd .= self::getCmdSudo() . " pip3 install --upgrade pip\n";
								$count++;
								$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
							}
						} else {
							$prepare = self::getCmdAptWait('update') . "\n";
							$prepare .= self::getCmdSudo() . self::APT_GET . "install -y python3 python3-pip python3-dev python3-venv\n";
							if ($_foreground) {
								self::runAptPreparation($prepare);
								echo shell_exec(self::getCmdSudo() . ' python3 -m venv --upgrade-deps ' . escapeshellarg(self::getPython3VenvDir($_plugin)));
								echo shell_exec(self::getCmdSudo() . self::getCmdPython3($_plugin) . ' -m pip install --upgrade pip wheel');
							} else {
								$cmd .= $prepare;
								$count++;
								$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
								$cmd .= self::getCmdSudo() . 'python3 -m venv --upgrade-deps ' . escapeshellarg(self::getPython3VenvDir($_plugin)) . "\n";
								$count++;
								$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
								$cmd .= self::getCmdSudo() . self::getCmdPython3($_plugin) . " -m pip install --upgrade pip wheel\n";
								$count++;
								$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
							}
						}
						break;
					case 'npm':
						if ($_foreground) {
							echo shell_exec(self::getCmdSudo() . ' chmod +x ' . __DIR__ . '/../../resources/install_nodejs.sh;' . self::getCmdSudo() . ' ' . __DIR__ . '/../../resources/install_nodejs.sh');
						} else {
							$cmd .= self::getCmdSudo() . ' chmod +x ' . __DIR__ . '/../../resources/install_nodejs.sh;' . self::getCmdSudo() . ' ' . __DIR__ . '/../../resources/install_nodejs.sh' . "\n";
							$count++;
							$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
						}
					case 'yarn':
						if ($_foreground) {
							echo shell_exec(self::getCmdSudo() . ' chmod +x ' . __DIR__ . '/../../resources/install_nodejs.sh;' . self::getCmdSudo() . ' ' . __DIR__ . '/../../resources/install_nodejs.sh');
						} else {
							$cmd .= self::getCmdSudo() . ' chmod +x ' . __DIR__ . '/../../resources/install_nodejs.sh;' . self::getCmdSudo() . ' ' . __DIR__ . '/../../resources/install_nodejs.sh' . "\n";
							$count++;
							$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
						}
					case 'composer':
						if ($_foreground) {
							echo shell_exec(self::getCmdSudo() . ' chmod +x ' . __DIR__ . '/../../resources/install_composer.sh;' . self::getCmdSudo() . ' ' . __DIR__ . '/../../resources/install_composer.sh');
						} else {
							$cmd .= self::getCmdSudo() . ' chmod +x ' . __DIR__ . '/../../resources/install_composer.sh;' . self::getCmdSudo() . ' ' . __DIR__ . '/../../resources/install_composer.sh' . "\n";
							$count++;
							$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
						}
				}
			}
			if ($_foreground) {
				echo shell_exec(self::installPackage($info['type'], $info['name'], $info['needVersion'], $_plugin) . ' 2>&1');
			} else {
				$cmd .= self::installPackage($info['type'], $info['name'], $info['needVersion'], $_plugin) . "\n";
				$count++;
				$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
			}
		}
		if (isset($_packages['post-install'])) {
			if (!empty($_packages['post-install']['restart_apache']) && !empty($toInstall)) {
				if ($_foreground) {
					echo shell_exec('sudo systemctl restart apache2 2>&1');
				} else {
					$cmd .= "sudo systemctl restart apache2\n";
					$count++;
					$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
				}
			}
			if (!empty($_packages['post-install']['script'])) {
				$scriptPath = escapeshellarg(__DIR__ . '/../../' . $_packages['post-install']['script']);
				if ($_foreground) {
					echo shell_exec('sudo chmod +x ' . $scriptPath . ' 2>&1');
					echo shell_exec('sudo ' . $scriptPath . ' 2>&1');
				} else {
					$cmd .= "sudo chmod +x " . $scriptPath . "\n";
					$cmd .= "sudo " . $scriptPath . "\n";
					$count++;
					$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
				}
			}
		}
		if ($_plugin != '') {
			if ($_foreground) {
				echo shell_exec('php ' . __DIR__ . '/../php/jeecli.php plugin dependancy_end ' . escapeshellarg($_plugin) . ' 2>&1');
			} else {
				$cmd .= 'php ' . __DIR__ . '/../php/jeecli.php plugin dependancy_end ' . escapeshellarg($_plugin) . "\n";
				$count++;
				$cmd .= 'echo ' . $count . ' > ' . $progress_file_arg . "\n";
			}
		}
		if (isset($aptLock)) {
			fclose($aptLock);
		}
		if ($_foreground) {
			return;
		}
		$cmd .= "echo '*******************End of package installation******************'\n";
		self::launchScriptPackage($_plugin, $_force, $cmd);
	}

	public static function getCmdAptWait(string $_action): string {
		// Interrompre la préparation uniquement si le verrou reste occupé.
		$script = escapeshellarg(__DIR__ . '/../../resources/apt_wait.sh');
		return self::getCmdSudo() . '/bin/bash ' . $script . ' ' . escapeshellarg($_action) . ' 2>&1 || [ $? -ne 75 ] || exit 75';
	}

	private static function runAptPreparation(string $_command): void {
		passthru($_command, $status);
		if ($status === 75) {
			throw new Exception('APT occupé après 10 minutes. Relancez l’installation plus tard.');
		}
	}

	private static function lockApt() {
		// Au premier démarrage, apt.systemd.daily n'a pas encore créé son verrou.
		if (!file_exists(self::APT_DAILY_LOCK)) {
			exec(self::getCmdSudo() . 'touch ' . self::APT_DAILY_LOCK);
		}
		// Le mode 'e' évite de transmettre le verrou aux processus lancés par Jeedom.
		$lock = @fopen(self::APT_DAILY_LOCK, 're');
		if (!$lock) {
			throw new Exception('Impossible d’ouvrir le verrou APT.');
		}
		$deadline = hrtime(true) + self::APT_WAIT * 1000000000;
		while (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
			if (!$wouldBlock || hrtime(true) >= $deadline) {
				throw new Exception('Impossible de prendre le verrou APT. Relancez l’installation plus tard.');
			}
			sleep(1);
		}
		return $lock;
	}

	private static function packageProgressFile(string $_plugin): string {
		return '/tmp/jeedom_install_in_progress' . ($_plugin != '' ? '_' . $_plugin : '');
	}

	public static function installPackageInProgress(string $_plugin = '', bool $_waitForApt = false): bool {
		// Le lanceur attend les verrous APT à l'exécution. Toujours vérifier les tâches Jeedom.
		if (!$_waitForApt && (count(self::ps('dpkg ')) > 0 || count(self::ps('apt-get ')) > 0)) {
			return true;
		}
		$progress_file = self::packageProgressFile($_plugin);
		if (file_exists($progress_file)) {
			$mtime = filemtime($progress_file);
			if ($mtime > strtotime('now')) {
				shell_exec(self::getCmdSudo() . ' rm ' . escapeshellarg($progress_file));
				return false;
			}
			if (strtotime('now') - $mtime > (30 * 60)) {
				shell_exec(self::getCmdSudo() . ' rm ' . escapeshellarg($progress_file));
				return false;
			}
			return true;
		}
		if (shell_exec('ls /tmp/jeedom_install_in_progress* | wc -l 2> /dev/null') > 0) {
			return true;
		}
		return false;
	}

	public static function launchScriptPackage(string $_plugin = '', bool $_force = false, string $_script = '') {
		if (!$_force && self::installPackageInProgress($_plugin, true)) {
			throw new \Exception(__('Installation de package impossible car il y a déjà une installation en cours', __FILE__));
		}
		if (class_exists('log')) {
			if ($_plugin != '') {
				$log = log::getPathToLog($_plugin . '_packages');
				log::clear($_plugin . '_packages');
			} else {
				$log = log::getPathToLog('packages');
				log::clear('packages');
			}
		} else {
			$log = '/tmp/jeedom_fix_package_log';
		}
		// Une seconde demande ne doit pas écraser le script en attente du verrou.
		$script = '/tmp/jeedom_fix_package';
		if ($_script !== '') {
			$script = tempnam('/tmp', 'jeedom_fix_package_');
			if (!$script) {
				throw new Exception(__('Impossible de préparer le script d’installation.', __FILE__));
			}
			if (file_put_contents($script, $_script) !== strlen($_script)) {
				unlink($script);
				throw new Exception(__('Impossible d’écrire le script d’installation.', __FILE__));
			}
		}
		$command = '/bin/bash ' . escapeshellarg($script);
		if (is_dir('/var/lib/apt')) {
			// Prendre le verrou à l'exécution, même avec at. Les démons ne doivent pas en hériter.
			$command = 'flock -o -w ' . self::APT_WAIT . ' -E 75 ' . self::APT_DAILY_LOCK . ' ' . $command;
			$command .= '; status=$?; if [ "$status" = 75 ]; then echo "APT occupé après 10 minutes. Relancez l’installation plus tard."; fi; exit "$status"';
		}
		if ($_script !== '') {
			// Signaler l'installation dès l'attente et nettoyer aussi en cas de dépassement du délai.
			$progress = escapeshellarg(self::packageProgressFile($_plugin));
			$cleanup = 'rm -f -- ' . escapeshellarg($script) . ' ' . $progress;
			$command = 'trap ' . escapeshellarg($cleanup) . ' EXIT; echo 0 > ' . $progress . '; ' . $command;
		}
		$command = '( ' . $command . ' ) >> ' . escapeshellarg($log) . ' 2>&1';
		if (!self::checkHasExec('at')) {
			exec(self::getCmdSudo() . '/bin/bash -c ' . escapeshellarg($command) . ' >/dev/null 2>&1 &');
		} else {
			if (!file_exists($log)) {
				touch($log);
			}
			exec('printf "%s\\n" ' . escapeshellarg($command) . ' | ' . self::getCmdSudo() . 'at now', $output, $status);
			if ($status !== 0) {
				if ($_script !== '') {
					unlink($script);
				}
				throw new Exception(__('Impossible de planifier l’installation des dépendances.', __FILE__));
			}
		}
	}

	public static function installPackage(string $_type, string $_package, string $_version = '', string $_plugin = '') {
		switch ($_type) {
			case 'apt':
				if ($_package == 'node' || $_package == 'nodejs' || $_package == 'npm') {
					return self::getCmdSudo() . ' chmod +x ' . __DIR__ . '/../../resources/install_nodejs.sh;' . self::getCmdSudo() . ' ' . __DIR__ . '/../../resources/install_nodejs.sh';
				}
				return self::getCmdSudo() . self::APT_GET . 'install -o Dpkg::Options::="--force-confdef" -y ' . escapeshellarg($_package);
			case 'pip3':
				if ($_version != '') {
					if (preg_match('/[<>]/', $_version)) {
						$_package .= $_version;
						return self::getCmdSudo() . self::getCmdPython3($_plugin) . ' -m pip install --force-reinstall ' . escapeshellarg($_package);
					}
					$_package .= '==' . $_version;
					return self::getCmdSudo() . self::getCmdPython3($_plugin) . ' -m pip install --force-reinstall --upgrade ' . escapeshellarg($_package);
				}
				return self::getCmdSudo() . self::getCmdPython3($_plugin) . ' -m pip install --force-reinstall --upgrade ' . escapeshellarg($_package);
			case 'npm':
				if (strpos($_package, '/') === false) {
					return self::getCmdSudo() . ' NODE_OPTIONS=--dns-result-order=ipv4first npm install --force -g ' . escapeshellarg($_package);
				}
				$packageDir = __DIR__ . "/../../{$_package}";
				if (!file_exists($packageDir . '/package.json')) {
					return '';
				}
				return 'cd ' . escapeshellarg($packageDir) . ' && rm -rf node_modules;' . self::getCmdSudo() . ' NODE_OPTIONS=--dns-result-order=ipv4first npm install;' . self::getCmdSudo() . ' chown -R www-data:www-data *';
			case 'yarn':
				if (strpos($_package, '/') === false) {
					return self::getCmdSudo() . ' yarn global add ' . escapeshellarg($_package);
				}
				$packageDir = __DIR__ . "/../../{$_package}";
				if (!file_exists($packageDir . '/package.json')) {
					return '';
				}
				return 'cd ' . escapeshellarg($packageDir) . ' && rm -rf node_modules;' . self::getCmdSudo() . ' yarn install;' . self::getCmdSudo() . ' chown -R www-data:www-data *';
			case 'plugin':
				return 'php ' . __DIR__ . '/../php/jeecli.php plugin install ' . escapeshellarg($_package);
			case 'composer':
				if (strpos($_package, '/') === false) {
					return 'export COMPOSER_ALLOW_SUPERUSER=1;export COMPOSER_HOME="/tmp/composer";' . self::getCmdSudo() . ' composer require --no-ansi --no-dev --no-interaction --no-plugins --no-progress --no-scripts --optimize-autoloader ' . escapeshellarg($_package);
				}
				$packageDir = __DIR__ . "/../../{$_package}";
				if (!file_exists($packageDir . '/composer.json')) {
					return '';
				}
				return 'cd ' . escapeshellarg($packageDir) . ' && rm -rf vendor;export COMPOSER_ALLOW_SUPERUSER=1;export COMPOSER_HOME="/tmp/composer";' . self::getCmdSudo() . ' composer install --no-ansi --no-dev --no-interaction --no-plugins --no-progress --no-scripts --optimize-autoloader;' . self::getCmdSudo() . ' chown -R www-data:www-data *';
		}
	}

	public static function checkHasExec(string $_exec) {
		if (isset(self::$_hasExec[$_exec])) {
			return self::$_hasExec[$_exec];
		}
		self::$_hasExec[$_exec] = (exec('which ' . escapeshellarg($_exec) . ' | wc -l') != 0);
		return self::$_hasExec[$_exec];
	}

	public static function getOsVersion() {
		if (self::getDistrib() != 'debian') {
			return 0;
		}
		if (isset(self::$_os_version)) {
			return self::$_os_version;
		}
		self::$_os_version = exec('cat /etc/debian_version');
		return self::$_os_version;
	}

	public static function checkInstallationLog(string $_plugin = ''): string {
		if (class_exists('log')) {
			if ($_plugin != '') {
				$log = log::getPathToLog($_plugin . '_packages');
			} else {
				$log = log::getPathToLog('packages');
			}
		} else {
			$log = '/tmp/jeedom_fix_package_log';
		}
		if (file_exists($log)) {
			$fix = '';
			$data = file_get_contents($log);
			if (strpos($data, 'dpkg configure -a')) {
				$fix .= self::getCmdAptWait('configure') . "\n";
			}
			if (strpos($data, 'oldstable')) {
				$fix .= self::getCmdSudo() . self::APT_GET . "--allow-releaseinfo-change\n";
			}
			return $fix;
		}
		return '';
	}
}
