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

class securityUpdates {
	private const POLICY = '/etc/apt/apt.conf.d/99zzzz-jeedom-security-upgrades';
	private const UNIT = 'jeedom-security-updates.service';

	public static function supported(): bool {
		// Le type de matériel enregistré peut dater d’une installation native.
		if (jeedom::getHardwareName() === 'docker' || is_file('/.dockerenv') || is_file('/.dockerinit')) {
			return false;
		}
		if (!is_dir('/run/systemd/system') || is_file('/run/.containerenv') || is_file('/run/systemd/container')) {
			return false;
		}
		$os = is_readable('/etc/os-release') ? parse_ini_file('/etc/os-release', false, INI_SCANNER_RAW) : array();
		return ($os['ID'] ?? '') === 'debian' && !empty($os['VERSION_CODENAME'])
			&& is_executable('/usr/bin/apt-config') && jeedom::isCapable('sudo');
	}

	public static function configure($_operation, $_confirmed): void {
		if ($_confirmed !== '1' || !in_array($_operation, array('enable', 'disable'), true) || !self::supported()) {
			throw new Exception(__('Modification des mises à jour automatiques non autorisée.', __FILE__));
		}
		// Une seule opération à la fois, indépendante de la durée de la requête HTTP.
		$script = __DIR__ . '/../../resources/security_updates.sh';
		$keepKernel = in_array(strtolower(jeedom::getHardwareName()), array('atlas', 'luna', 'smart'), true);
		exec(system::getCmdSudo() . '/usr/bin/systemd-run --quiet --no-block --collect --service-type=oneshot --unit=' . self::UNIT
			. ' /bin/sh ' . escapeshellarg($script) . ' ' . escapeshellarg($_operation) . ($keepKernel ? ' --keep-kernel' : '') . ' 2>&1', $output, $code);
		if ($code !== 0) {
			log::add('jeedom', 'error', implode("\n", $output));
			throw new Exception(__('Impossible de lancer la configuration des mises à jour. Consultez le journal Jeedom.', __FILE__));
		}
	}

	private static function timestamp(string $_path): ?int {
		return is_file($_path) ? filemtime($_path) : null;
	}

	private static function aptConfig(): array {
		// Lire les valeurs effectives, y compris celles de l'image ou d'une ancienne bêta.
		exec('/usr/bin/apt-config shell Periodic APT::Periodic::Enable Lists APT::Periodic::Update-Package-Lists Upgrade APT::Periodic::Unattended-Upgrade Shutdown Unattended-Upgrade::InstallOnShutdown/b', $lines, $code);
		if ($code !== 0) {
			throw new Exception(__('Lecture de la configuration APT impossible.', __FILE__));
		}
		$apt = array('Periodic' => '1', 'Lists' => '0', 'Upgrade' => '0', 'Shutdown' => 'false');
		foreach ($lines as $line) {
			list($key, $value) = explode('=', $line, 2);
			$apt[$key] = trim($value, "'");
		}
		return $apt;
	}

	private static function timersActive(): bool {
		exec('systemctl show --property=ActiveState,UnitFileState apt-daily.timer apt-daily-upgrade.timer', $timers, $code);
		$states = array_count_values($timers);
		return $code === 0 && ($states['ActiveState=active'] ?? 0) === 2 && ($states['UnitFileState=enabled'] ?? 0) === 2;
	}

	public static function status(bool $_details = true): array {
		if (!self::supported()) {
			return array('supported' => false);
		}
		$state = exec('systemctl show --property=ActiveState --value ' . self::UNIT . ' 2>/dev/null');
		if (in_array($state, array('activating', 'active', 'deactivating'), true)) {
			return array('supported' => true, 'busy' => true);
		}

		$apt = self::aptConfig();
		$enabled = !empty($apt['Upgrade']) || $apt['Shutdown'] === 'true';
		$lastUpdate = self::timestamp('/var/lib/apt/periodic/update-stamp');
		$lastRun = self::timestamp('/var/lib/apt/periodic/upgrade-stamp');
		$policy = self::timestamp(self::POLICY);
		$since = $policy
			?? self::timestamp('/etc/apt/apt.conf.d/99zz-luna-security')
			?? self::timestamp('/etc/apt/apt.conf.d/99zz-jeedom-security-upgrades')
			?? self::timestamp('/etc/apt/apt.conf.d/99jeedom-atlas-security')
			?? self::timestamp('/etc/apt/apt.conf.d/20auto-upgrades');
		// Une réactivation laisse les anciens horodatages APT en place.
		$limit = time() - 7 * 86400;
		$status = array(
			'supported' => true,
			'enabled' => $enabled,
			'lastUpdate' => $lastUpdate,
			'lastRun' => $lastRun,
			'listsLate' => $enabled && (max($lastUpdate, $since) ?? PHP_INT_MAX) <= $limit,
			'runLate' => $enabled && (max($lastRun, $since) ?? PHP_INT_MAX) <= $limit,
		);
		// Le contrôle horaire n'a besoin ni des timers ni de l'historique des paquets.
		if ($_details) {
			$status['managed'] = $policy !== null;
			$status['active'] = !empty($apt['Upgrade']) && !empty($apt['Periodic']) && !empty($apt['Lists'])
				&& is_executable('/usr/bin/unattended-upgrade') && self::timersActive();
			$status['packages'] = self::packageCount($lastRun);
			$status['reboot'] = $enabled && (is_file('/run/reboot-required') || !empty(message::byPluginLogicalId('core', 'securityReboot')));
			$status['rebootRecommended'] = $enabled && !$status['reboot'] && !empty(message::byPluginLogicalId('core', 'securityServicesRestart'));
		}
		return $status;
	}

	// L'historique APT est en heure locale du système, qui peut différer de celle de Jeedom.
	private static function packageCount(?int $_lastRun): ?int {
		if ($_lastRun === null) {
			return null;
		}
		$files = array_filter(array('/var/log/apt/history.log.1.gz', '/var/log/apt/history.log'), 'is_readable');
		if (empty($files)) {
			return null;
		}
		$script = <<<'AWK'
BEGIN { split(last, cutoff, " ") }
/^Start-Date:/ { automatic = 0; packages = 0 }
/^Commandline:/ { automatic = ($2 == "/usr/bin/unattended-upgrade" || $2 == "unattended-upgrade") }
automatic && /^(Install|Upgrade):/ { packages += gsub(/\(/, "") }
/^Error:/ { automatic = 0 }
automatic && /^End-Date:/ && $2 == cutoff[1] && $3 <= cutoff[2] { total += packages }
END { print total + 0 }
AWK;
		$count = exec('zcat -f ' . implode(' ', $files) . ' | awk -v last="$(date -d @' . $_lastRun . ' "+%F %T")" ' . escapeshellarg($script), $output, $code);
		return $code === 0 && is_numeric($count) ? (int) $count : null;
	}

	private static function alert(string $_id, bool $_show, string $_message): void {
		$exists = !empty(message::byPluginLogicalId('core', $_id));
		if ($_show && !$exists) {
			message::add('core', $_message, '', $_id);
		} elseif (!$_show && $exists) {
			message::removeAll('core', $_id);
		}
	}

	public static function clearPreviousBootAlerts(): void {
		// Jeedom peut redémarrer sans que la box ait redémarré.
		if (!self::supported() || !is_readable('/proc/stat')) {
			return;
		}
		if (!preg_match('/^btime (\d+)$/m', file_get_contents('/proc/stat'), $matches)) {
			return;
		}
		$bootTime = (int) $matches[1];
		foreach (array('securityReboot', 'securityServicesRestart') as $id) {
			if ($id === 'securityReboot' && is_file('/run/reboot-required')) {
				continue;
			}
			foreach (message::byPluginLogicalId('core', $id) as $message) {
				$date = strtotime($message->getDate());
				if ($date !== false && $date < $bootTime) {
					$message->remove();
				}
			}
		}
	}

	public static function cronHourly(): void {
		$status = self::status(false);
		if (!$status['supported'] || !empty($status['busy'])) {
			return;
		}
		self::alert('securityUpdatesLate', $status['listsLate'] || $status['runLate'],
			__('Depuis au moins 7 jours, Debian n’a pas réussi à actualiser ses dépôts ou à vérifier les mises à jour automatiques. Consultez la configuration de Jeedom, onglet OS/DB.', __FILE__));

		if ($status['enabled'] && !is_file('/run/reboot-required') && is_executable('/usr/sbin/needrestart')) {
			utils::executeAsync(__CLASS__, 'checkReboot');
			return;
		}
		self::rebootAlerts($status['enabled']);
	}

	public static function checkReboot(): void {
		if (!self::supported()) {
			return;
		}
		// Le mode batch vérifie aussi les bibliothèques sans relancer les services.
		exec(system::getCmdSudo() . '/usr/bin/timeout 60 /usr/sbin/needrestart -b 2>/dev/null', $output, $code);
		// La configuration a pu changer pendant le diagnostic.
		$status = self::status(false);
		if (!$status['supported'] || !empty($status['busy'])) {
			return;
		}
		$failures = cache::byKey('securityUpdates::needrestartFailures');
		if ($code !== 0 && $status['enabled'] && !is_file('/run/reboot-required')) {
			$count = (int) $failures->getValue(0) + 1;
			$failures->setValue($count)->save();
			if ($count === 3) {
				$reason = $code === 124 ? __('délai de 60 secondes dépassé', __FILE__) : sprintf(__('code de sortie %d', __FILE__), $code);
				log::add('jeedom', 'error', sprintf(__('Le diagnostic needrestart a échoué trois fois de suite (%s au dernier essai). Les alertes de redémarrage peuvent être obsolètes.', __FILE__), $reason));
			} else {
				log::add('jeedom', 'debug', 'needrestart (' . $code . ')');
			}
			return;
		}
		if ($failures->getValue(0)) {
			$failures->remove();
		}
		self::rebootAlerts($status['enabled'], $output);
	}

	/**
	 * Outside x86, needrestart expects the highest kernel found in /boot. Raspberry Pi OS installs
	 * several flavours of the same version (rpi-v8 and rpi-2712), so only a version change counts.
	 */
	private static function kernelUpgradePending(array $_output): bool {
		$values = array();
		foreach ($_output as $line) {
			if (preg_match('/^NEEDRESTART-(KCUR|KEXP|KSTA): (.*)$/', $line, $matches)) {
				$values[$matches[1]] = trim($matches[2]);
			}
		}
		if (($values['KSTA'] ?? '') === '2') {
			return true;
		}
		if (($values['KSTA'] ?? '') !== '3') {
			return false;
		}
		// 6.1.0-25-arm64 => 6.1.0-25, 6.6.51+rpt-rpi-2712 => 6.6.51
		$pattern = '/^\d+(?:\.\d+)*(?:-\d+)?/';
		if (!preg_match($pattern, $values['KCUR'] ?? '', $current) || !preg_match($pattern, $values['KEXP'] ?? '', $expected)) {
			return true;
		}
		return $current[0] !== $expected[0];
	}

	private static function rebootAlerts(bool $_enabled, array $_output = array()): void {
		$reboot = $_enabled && (is_file('/run/reboot-required') || self::kernelUpgradePending($_output) || preg_grep('/^NEEDRESTART-UCSTA: 2$/', $_output));
		$services = $_enabled && !$reboot && preg_grep('/^NEEDRESTART-SVC:\s+\S/', $_output);
		self::alert('securityReboot', $reboot,
			__('Redémarrez la box complète pour appliquer toutes les mises à jour. Le redémarrage de Jeedom seul ne suffit pas.', __FILE__));
		self::alert('securityServicesRestart', $services,
			__('Certains services utilisent encore d’anciennes versions de bibliothèques. Un redémarrage de la box est recommandé pour appliquer les mises à jour.', __FILE__));
	}
}
