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

require_once __DIR__ . '/fileLock.class.php';

class system {

	private const PACKAGE_LOCK = '/.packages';
	private const APT_HELPER = __DIR__ . '/../../resources/apt_wait.sh';

	private static $_hasExec = array();
	private static $_os_version = null;
	private static $_installPackage = array();
	private static $_distrib = null;
	private static $_command = array(
		'suse' => array('cmd_check' => ' rpm -qa | grep ', 'cmd_install' => ' zypper in --non-interactive ', 'www-uid' => 'wwwrun', 'www-gid' => 'www', 'type' => 'zypper'),
		'sles' => array('cmd_check' => ' rpm -qa | grep ', 'cmd_install' => ' zypper in --non-interactive ', 'www-uid' => 'wwwrun', 'www-gid' => 'www', 'type' => 'zypper'),
		'redhat' => array('cmd_check' => ' rpm -qa | grep ', 'cmd_install' => ' yum install ', 'www-uid' => 'www-data', 'www-gid' => 'www-data', 'type' => 'yum'),
		'fedora' => array('cmd_check' => ' rpm -qa | grep ', 'cmd_install' => ' dnf install ', 'www-uid' => 'www-data', 'www-gid' => 'www-data', 'type' => 'dnf'),
		'debian' => array('cmd_check' => ' dpkg --get-selections | grep -v deinstall | grep ', 'cmd_install' => ' apt-get -o DPkg::Lock::Timeout=600 install -y ', 'www-uid' => 'www-data', 'www-gid' => 'www-data', 'type' => 'apt'),
	);

	/*     * ***********************Methode static*************************** */

	public const CONSOLE_TIMEOUT_ERROR = 1970;
	private const CONSOLE_SECONDS = 30;
	private const CONSOLE_BYTES = 2097152;

	/**
	 * Exécute une commande de la console : 30 secondes et 2 Mio de sortie au plus.
	 * Au-delà, la commande et ses descendants sont tués et une exception est levée
	 * (RuntimeException de code CONSOLE_TIMEOUT_ERROR, ou LengthException).
	 */
	public static function executeConsoleCommand(string $command): array {
		// Un groupe de processus à part permet de tuer aussi les commandes lancées par le shell.
		$setsid = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid' : (is_executable('/bin/setsid') ? '/bin/setsid' : null);
		$process = proc_open(array_merge($setsid === null ? [] : [$setsid], ['/bin/sh', '-c', $command]), [
			0 => ['file', '/dev/null', 'r'],
			1 => ['pipe', 'w'],
			2 => ['redirect', 1],
		], $pipes, dirname(__DIR__, 2));
		if ($process === false) {
			throw new RuntimeException('Impossible de démarrer le shell.');
		}
		$output = '';
		$error = null;
		$deadline = microtime(true) + self::CONSOLE_SECONDS;
		stream_set_blocking($pipes[1], false);
		try {
			while (!feof($pipes[1])) {
				$left = $deadline - microtime(true);
				if ($left <= 0) {
					$error = new RuntimeException('Le délai maximal de ' . self::CONSOLE_SECONDS . ' secondes est dépassé.', self::CONSOLE_TIMEOUT_ERROR);
					break;
				}
				$read = [$pipes[1]];
				$write = $except = null;
				$ready = stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1000000));
				if ($ready === false) {
					$error = new RuntimeException('Impossible de lire la sortie du shell.');
					break;
				}
				if ($ready === 0) {
					continue;
				}
				$chunk = fread($pipes[1], 65536);
				if ($chunk === false) {
					$error = new RuntimeException('Impossible de lire la sortie du shell.');
					break;
				}
				$output .= $chunk;
				if (strlen($output) > self::CONSOLE_BYTES) {
					$error = new LengthException('La sortie de la commande dépasse 2 Mio.');
					break;
				}
			}
		} finally {
			if ($error !== null || !feof($pipes[1])) {
				self::killConsoleProcess($process, $setsid !== null);
			}
			fclose($pipes[1]);
			$exitCode = proc_close($process);
		}
		if ($error !== null) {
			throw $error;
		}
		return ['output' => $output, 'exitCode' => $exitCode];
	}

	private static function killConsoleProcess($process, bool $ownGroup): void {
		$pid = (int) (proc_get_status($process)['pid'] ?? 0);
		if ($ownGroup && $pid > 1) {
			if (function_exists('posix_kill')) {
				posix_kill(-$pid, 9);
			} else {
				exec('kill -KILL -- -' . $pid . ' 2>/dev/null');
			}
		}
		proc_terminate($process, 9);
	}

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

	public static function checkAndInstall(array $_packages, bool $_fix = false, bool $_foreground = false, string $_plugin = '', bool $_force = false, $_launch = null) {
		$return = array();
		foreach ($_packages as $type => $value) {
			if ($type == 'post-install' || $type == 'pre-install') {
				continue;
			}
			$installPackage = null;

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
				if ($installPackage === null) {
					$installPackage = self::getInstallPackage($type, $_plugin);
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
			// Le statut 3 indique un paquet incompatible avec la distribution.
			return $_force || $info['status'] == 0 || ($info['reinstall'] && $info['status'] != 3);
		});
		$before = $_packages['pre-install']['script'] ?? '';
		$after = $_packages['post-install']['script'] ?? '';
		$endPlugin = $_plugin != '' ? 'php ' . __DIR__ . '/../php/jeecli.php plugin dependancy_end ' . escapeshellarg($_plugin) : '';

		// Éviter la prise du verrou APT lors d'un simple contrôle de cohérence.
		if (empty($toInstall) && empty($before) && empty($after)) {
			if (is_resource($_launch)) {
				fclose($_launch);
			}
			if ($_foreground && $endPlugin != '') {
				echo shell_exec($endPlugin . ' 2>&1');
			}
			return;
		}

		// Une étape associe la commande à sa phase, sans exposer la commande à l'interface.
		$steps = [];
		$repair = self::checkInstallationLog($_plugin);
		if ($repair !== '') {
			$steps[] = ['repair', $repair];
		}
		if (!empty($before)) {
			$steps[] = ['pre-install', self::packageHook($before)];
		}
		$prepared = [];
		foreach ($toInstall as $info) {
			$type = $info['type'];
			if (!isset($prepared[$type])) {
				foreach (self::packageSetupSteps($type, $_plugin) as $command) {
					$steps[] = ['prepare', $command];
				}
				$prepared[$type] = true;
			}
			$command = self::installPackage($type, $info['name'], $info['needVersion'], $_plugin);
			if (!empty($command)) {
				$steps[] = [$type, $command];
			}
		}
		if (!empty($_packages['post-install']['restart_apache']) && !empty($toInstall)) {
			$steps[] = ['apache', 'sudo systemctl restart apache2'];
		}
		if (!empty($after)) {
			$steps[] = ['post-install', self::packageHook($after)];
		}
		if ($endPlugin != '') {
			$steps[] = ['finish', $endPlugin];
		}

		if (!$steps) {
			return;
		}
		$script = self::buildPackageScript($steps, $_plugin, $_foreground);
		self::launchScriptPackage($_plugin, $_force, $script, $_foreground, $_launch);
	}

	private static function packageHook(string $_path): string {
		$script = escapeshellarg(__DIR__ . '/../../' . $_path);
		// sudo filtre les variables d'environnement, transmettre explicitement le compteur.
		return "sudo chmod +x $script\n" . 'sudo env JEEDOM_APT_BUDGET="${JEEDOM_APT_BUDGET:-}" ' . $script;
	}

	private static function packageSetupSteps(string $_type, string $_plugin): array {
		switch ($_type) {
			case 'apt':
				return [self::getCmdAptWait('configure') . "\n" . self::getCmdAptWait('update')];
			case 'pip3':
				return self::pythonSetupSteps($_plugin);
			case 'npm':
			case 'yarn':
			case 'composer':
				$sudo = self::getCmdSudo();
				$script = escapeshellarg(__DIR__ . '/../../resources/install_composer.sh');
				$composer = $sudo . 'chmod +x ' . $script . '; ' . $sudo . $script;
				return $_type == 'composer' ? [$composer] : [self::getCmdAptWait('node'), $composer];
			default:
				return [];
		}
	}

	private static function pythonSetupSteps(string $_plugin): array {
		$sudo = self::getCmdSudo();
		if (version_compare(self::getOsVersion(), '12', '<')) {
			$cleanup = 'RESULTTODELETE=$(find /usr/local/lib/python*/dist-packages/ -mindepth 1 -maxdepth 1 -type d -exec du -ks {} + | awk \'$1 <= 4\' | cut -f 2-);';
			$cleanup .= 'RESULTTODELETE2=$(echo "$RESULTTODELETE" | sed \'s, ,\\ ,g\'); echo "$RESULTTODELETE2" | xargs rm -rf';
			return [$cleanup, $sudo . 'pip3 cache purge', $sudo . 'pip3 install --upgrade pip'];
		}
		$packages = ['-y', 'python3', 'python3-pip', 'python3-dev', 'python3-venv'];
		return [
			self::getCmdAptWait('update') . "\n" . self::getCmdAptWait('install', $packages),
			$sudo . 'python3 -m venv --upgrade-deps ' . escapeshellarg(self::getPython3VenvDir($_plugin)),
			$sudo . self::getCmdPython3($_plugin) . ' -m pip install --upgrade pip wheel',
		];
	}

	private static function buildPackageScript(array $_steps, string $_plugin, bool $_foreground): string {
		$script = '';
		if (!$_foreground) {
			$logName = $_plugin != '' ? $_plugin : 'packages';
			if (class_exists('log') && log::getLogLevel($logName) <= 100) {
				$script .= "set -x\n";
			}
			$script .= "echo '*******************Begin of package installation******************'\n";
		}
		// La phase en cours n'est pas encore terminée. Ne jamais annoncer 100 % avant la fin.
		$total = count($_steps);
		foreach ($_steps as $index => [$phase, $command]) {
			if ($_plugin !== '') {
				$script .= 'echo ' . escapeshellarg(intdiv($index * 100, $total) . ' ' . $phase) . ' > "$JEEDOM_PACKAGE_PROGRESS"' . "\n";
			}
			$script .= $command . "\n";
		}
		if (!$_foreground) {
			$script .= "echo '*******************End of package installation******************'\n";
		}
		return $script;
	}

	public static function getCmdAptWait(string $_action, array $_args = []): string {
		$command = self::getCmdSudo() . 'env JEEDOM_PACKAGE_PROGRESS="${JEEDOM_PACKAGE_PROGRESS:-}" /bin/bash ' . escapeshellarg(self::APT_HELPER) . ' "${JEEDOM_APT_BUDGET:-}" ' . escapeshellarg($_action);
		foreach ($_args as $arg) {
			$command .= ' ' . escapeshellarg($arg);
		}
		// L'expiration du délai doit arrêter tout le script, y compris les étapes de fin.
		return $command . ' 2>&1; if [ "$?" -eq 75 ]; then exit 75; fi';
	}

	public static function packageInstallProgressFile(string $_plugin = ''): string {
		return $_plugin === '' ? '' : '/tmp/jeedom_install_in_progress_' . $_plugin;
	}

	private static function packageLockPath(string $_plugin): string {
		if ($_plugin !== '') {
			plugin::validatePluginId($_plugin);
		}
		return fileLock::directory() . self::PACKAGE_LOCK . ($_plugin === '' ? '' : '_' . $_plugin) . '.lock';
	}

	// Garder le second argument pour les plugins existants. La durée ne détermine plus l'état.
	public static function hasPackageInstallProgress(string $_plugin = '', int $_maxMinutes = 30): bool {
		return fileLock::isPathLocked(self::packageLockPath($_plugin));
	}

	public static function installPackageInProgress(string $_plugin = '', bool $_waitForApt = false): bool {
		foreach (glob(fileLock::directory() . self::PACKAGE_LOCK . '*.lock') ?: [] as $path) {
			if (fileLock::isPathLocked($path)) {
				return true;
			}
		}
		if (!$_waitForApt) {
			exec(self::getCmdSudo() . '/bin/bash ' . escapeshellarg(self::APT_HELPER) . ' busy', $output, $status);
			return $status === 0;
		}
		return false;
	}

	/** @return resource Réserver le lancement avant de toucher au démon, au journal ou au script. */
	public static function reservePackageInstallation(string $_plugin, bool $_allowOther = false) {
		$busy = __('Une installation de dépendances est déjà en cours.', __FILE__);
		// Un pré-install peut déjà démarrer un autre plugin pendant le passage de relais à atd.
		$mode = ($_allowOther && getenv('JEEDOM_APT_BUDGET')) ? LOCK_EX : (LOCK_EX | LOCK_NB);
		$launch = fileLock::acquire(fileLock::directory() . '/.package-start.lock', $mode, __('Verrou de lancement indisponible.', __FILE__), $busy);
		if (!$_allowOther && self::installPackageInProgress($_plugin, true)) {
			throw new RuntimeException($busy, 409);
		}
		// Créer le fichier avec le compte appelant avant le passage par sudo ou atd.
		fclose(fileLock::acquire(self::packageLockPath($_plugin), LOCK_SH | LOCK_NB, __('Verrou des dépendances indisponible.', __FILE__), $busy));
		return $launch;
	}

	public static function launchScriptPackage(string $_plugin = '', bool $_force = false, string $_script = '', bool $_foreground = false, $_launch = null) {
		$_launch ??= self::reservePackageInstallation($_plugin, $_force || $_foreground);
		// Sans contenu fourni, conserver le chemin utilisé par les anciens appelants.
		$temporary = $_script !== '';
		$script = $temporary ? self::writePackageScript($_script) : '/tmp/jeedom_fix_package';
		$mode = $_foreground ? ($temporary ? 'run-temporary' : 'run') : 'background';
		$command = ['/bin/bash', self::APT_HELPER, $mode, $script];
		if ($temporary) {
			$command[] = self::packageInstallProgressFile($_plugin);
		}
		try {
			if ($_foreground) {
				// Le lanceur APT conserve aussi le verrou si le processus PHP disparaît.
				$lock = fileLock::acquire(self::packageLockPath($_plugin));
				fclose($_launch);
				$process = proc_open($command, [2 => ['redirect', 1], 3 => $lock], $pipes);
				if (!is_resource($process)) {
					throw new RuntimeException(__('Impossible de démarrer l’installation des dépendances.', __FILE__), 503);
				}
				$temporary = false; // Le lanceur nettoie le script même si PHP est arrêté.
				$status = proc_close($process);
				if ($status === 75) {
					throw new Exception(__('APT occupé après 10 minutes d’attente cumulée. Relancez l’installation plus tard.', __FILE__));
				}
				if ($status !== 0) {
					throw new Exception(__('Échec de l’installation des dépendances.', __FILE__));
				}
				return;
			}
			self::launchDependencyScript($_plugin, implode(' ', array_map('escapeshellarg', $command)), self::packageLog($_plugin, true), $_launch);
			$temporary = false; // apt_wait.sh est maintenant responsable du nettoyage.
		} finally {
			if (isset($lock)) {
				fclose($lock);
			}
			if ($temporary) {
				@unlink($script);
			}
		}
	}

	/** @param resource $_launch Réservation conservée jusqu'à la prise du verrou par la tâche. */
	public static function launchDependencyScript(string $_plugin, string $_command, string $_log, $_launch): void {
		$hasAt = self::checkHasExec('at');
		$useAt = $hasAt && self::isAtdRunning();
		if ($hasAt && !$useAt) {
			file_put_contents($_log, __('Le service atd ne répond pas : installation lancée sans at.', __FILE__) . "\n", FILE_APPEND);
		}
		if (!file_exists($_log) && !touch($_log)) {
			throw new RuntimeException(__('Impossible de créer le journal des dépendances.', __FILE__), 503);
		}

		// atd ne transmet pas les descripteurs du lanceur. La tâche retire le témoin sous
		// verrou, avant toute exécution. Une tâche annulée ne pourra pas démarrer en retard.
		$pending = tempnam('/tmp', 'jeedom_package_start_');
		if ($pending === false) {
			throw new RuntimeException(__('Impossible de préparer le lancement des dépendances.', __FILE__));
		}
		$run = 'exec >> ' . escapeshellarg($_log) . ' 2>&1 && rm -- ' . escapeshellarg($pending) . ' 2>/dev/null && exec ' . $_command;
		// Le verrou reste dans flock et ne fuit pas dans les démons lancés par le plugin.
		$command = 'flock -w 1 -o ' . escapeshellarg(self::packageLockPath($_plugin)) . ' /bin/bash -c ' . escapeshellarg($run);
		if ($useAt) {
			exec('printf "%s\n" ' . escapeshellarg($command) . ' | ' . self::getCmdSudo() . 'at now', $output, $status);
		} else {
			exec(self::getCmdSudo() . '/bin/bash -c ' . escapeshellarg($command) . ' >/dev/null 2>&1 &', $output, $status);
		}
		// Attendre au plus 5 secondes le démarrage, jamais la fin de l'installation.
		for ($i = 0; $status === 0 && $i < 250; $i++) {
			clearstatcache(true, $pending);
			if (!file_exists($pending)) {
				break;
			}
			usleep(20000);
		}
		if (file_exists($pending) && @unlink($pending)) {
			throw new RuntimeException(__('Impossible de démarrer l’installation des dépendances.', __FILE__), 503);
		}
		fclose($_launch);
	}

	// Sans atd, at accepte la tâche et répond 0, mais elle ne part jamais.
	public static function isAtdRunning(): bool {
		$pid = (int) @file_get_contents('/run/atd.pid');
		if ($pid > 0 && file_exists('/proc/' . $pid)) {
			return true;
		}
		exec(self::getCmdSudo() . 'systemctl start atd > /dev/null 2>&1', $output, $status);
		return $status === 0;
	}

	private static function writePackageScript(string $_contents): string {
		// Une seconde demande ne doit pas écraser le script en attente du verrou.
		$path = tempnam('/tmp', 'jeedom_fix_package_');
		if (!$path) {
			throw new Exception(__('Impossible de préparer le script d’installation.', __FILE__));
		}
		if (file_put_contents($path, $_contents) !== strlen($_contents)) {
			unlink($path);
			throw new Exception(__('Impossible d’écrire le script d’installation.', __FILE__));
		}
		return $path;
	}

	public static function canRepairApt(): bool {
		return is_dir('/var/lib/apt') && jeedom::isCapable('sudo');
	}

	public static function repairApt(int $_userId, string $_confirmation = ''): array {
		if (!self::canRepairApt()) {
			throw new Exception(__('Déblocage APT indisponible sur ce système.', __FILE__));
		}
		$command = 'sudo -n /bin/bash ' . escapeshellarg(__DIR__ . '/../../install/repair_apt.sh');
		$key = 'aptRepair::' . $_userId;
		// Le navigateur confirme le diagnostic. Il ne choisit jamais le processus à arrêter.
		if ($_confirmation === '') {
			exec($command . ' --check', $output, $status);
		} else {
			$request = cache::byKey($key)->getValue([]);
			if (!isset($request['token'], $request['target']) || !hash_equals($request['token'], $_confirmation)) {
				throw new Exception(__('Confirmation expirée. Relancez le diagnostic APT.', __FILE__));
			}
			cache::delete($key);
			$log = escapeshellarg(log::getPathToLog('apt_repair'));
			exec($command . ' --start ' . escapeshellarg($request['target']) . ' >> ' . $log . ' 2>&1', $output, $status);
		}
		if ($status !== 0) {
			$errors = [
				10 => __('dpkg est actif ou le détenteur du verrou ne peut pas être identifié avec certitude. Réessayez plus tard.', __FILE__),
				11 => __('Le verrou quotidien est occupé sans processus APT identifiable. Réessayez plus tard.', __FILE__),
				12 => __('Un déblocage est déjà en cours. Consultez le log apt_repair.', __FILE__),
				13 => __('La situation a changé. Relancez le diagnostic APT.', __FILE__),
			];
			throw new Exception($errors[$status] ?? __('Impossible de lancer le dépannage APT.', __FILE__));
		}
		if ($_confirmation !== '') {
			return [];
		}
		if (!preg_match('/^((idle|apt|apt-get|unattended-upgrade):[0-9]+:[0-9]+) ([0-9]+)$/D', $output[0] ?? '', $matches)) {
			throw new Exception(__('Diagnostic APT illisible.', __FILE__));
		}
		$token = bin2hex(random_bytes(16));
		cache::set($key, ['token' => $token, 'target' => $matches[1]], 120);
		return ['process' => $matches[2], 'duration' => (int) $matches[3], 'confirmation' => $token];
	}

	private static function packageLog(string $_plugin, bool $_clear = false): string {
		if (!class_exists('log')) {
			return '/tmp/jeedom_fix_package_log';
		}
		$name = $_plugin != '' ? $_plugin . '_packages' : 'packages';
		$path = log::getPathToLog($name);
		if ($_clear) {
			log::clear($name);
		}
		return $path;
	}

	// Les installations locales s'exécutent dans un sous-shell pour isoler leur changement de répertoire.
	public static function installPackage(string $_type, string $_package, string $_version = '', string $_plugin = '') {
		switch ($_type) {
			case 'apt':
				if ($_package == 'node' || $_package == 'nodejs' || $_package == 'npm') {
					return self::getCmdAptWait('node');
				}
				return self::getCmdAptWait('install', ['-o', 'Dpkg::Options::=--force-confdef', '-y', $_package]);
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
				return '(cd ' . escapeshellarg($packageDir) . ' && rm -rf node_modules;' . self::getCmdSudo() . ' NODE_OPTIONS=--dns-result-order=ipv4first npm install;' . self::getCmdSudo() . ' chown -R www-data:www-data *)';
			case 'yarn':
				if (strpos($_package, '/') === false) {
					return self::getCmdSudo() . ' yarn global add ' . escapeshellarg($_package);
				}
				$packageDir = __DIR__ . "/../../{$_package}";
				if (!file_exists($packageDir . '/package.json')) {
					return '';
				}
				return '(cd ' . escapeshellarg($packageDir) . ' && rm -rf node_modules;' . self::getCmdSudo() . ' yarn install;' . self::getCmdSudo() . ' chown -R www-data:www-data *)';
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
				return '(cd ' . escapeshellarg($packageDir) . ' && rm -rf vendor;export COMPOSER_ALLOW_SUPERUSER=1;export COMPOSER_HOME="/tmp/composer";' . self::getCmdSudo() . ' composer install --no-ansi --no-dev --no-interaction --no-plugins --no-progress --no-scripts --optimize-autoloader;' . self::getCmdSudo() . ' chown -R www-data:www-data *)';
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

	public static function getDebianMajorVersion(): int {
		$version = strtolower(trim((string) self::getOsVersion()));
		// /etc/debian_version can also contain a codename such as bullseye/sid.
		$codenames = ['bullseye' => 11, 'bookworm' => 12, 'trixie' => 13];
		return $codenames[explode('/', $version, 2)[0]] ?? (int) $version;
	}

	public static function checkInstallationLog(string $_plugin = ''): string {
		$log = self::packageLog($_plugin);
		if (file_exists($log)) {
			$fix = '';
			$data = file_get_contents($log);
			if (strpos($data, 'dpkg configure -a')) {
				$fix .= self::getCmdAptWait('configure') . "\n";
			}
			if (strpos($data, 'oldstable')) {
				$fix .= self::getCmdAptWait('--allow-releaseinfo-change') . "\n";
			}
			return $fix;
		}
		return '';
	}
}
