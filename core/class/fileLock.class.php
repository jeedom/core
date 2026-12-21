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

/**
 * Verrous locaux utilisables avant le chargement du Core.
 * Garder le descripteur ouvert pendant l'opération. Ne jamais supprimer le fichier :
 * un autre processus pourrait alors verrouiller un nouvel inode sous le même nom.
 */
final class fileLock {
	private const MAINTENANCE = ['backup', 'restore', 'update', 'install'];
	private const BUSY = 'A backup, restore, installation or update is already in progress.';
	private static $locks = [];

	/** La base de données peut être indisponible. Apache, sudo et atd doivent voir les mêmes fichiers. */
	public static function directory(bool $create = true): string {
		$directory = '/tmp/jeedom-locks-' . substr(hash('sha256', dirname(__DIR__, 2)), 0, 24);
		$stat = @lstat($directory);
		if (!$stat && !$create) {
			return $directory;
		}
		$owner = fileowner(__DIR__);
		if ($owner === 0 && function_exists('posix_getpwnam')) {
			$owner = posix_getpwnam('www-data')['uid'] ?? 0;
		}
		if (!$stat) {
			if (@mkdir($directory, 0700) && fileowner($directory) !== $owner) {
				@chown($directory, $owner);
			}
			$stat = @lstat($directory);
		}
		// Refuser les liens et les dossiers créés par un autre utilisateur dans /tmp.
		if (!$stat || ($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== $owner) {
			throw new RuntimeException('Lock directory unavailable.', 503);
		}
		// Les anciennes images Docker modifient récursivement les droits de /tmp au démarrage.
		if (($stat['mode'] & 0777) !== 0700 && !@chmod($directory, 0700)) {
			throw new RuntimeException('Cannot secure the lock directory.', 503);
		}
		return $directory;
	}

	private static function path(string $name, bool $create = true): string {
		if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,190}\z/', $name)) {
			throw new InvalidArgumentException('Invalid lock name.');
		}
		return self::directory($create) . '/' . $name . '.lock';
	}

	/** Retourne false si le verrou est occupé. Une erreur de fichier reste une exception. */
	public static function take(string $name): bool {
		try {
			self::takeOrFail($name);
			return true;
		} catch (RuntimeException $error) {
			if ($error->getCode() !== 409) {
				throw $error;
			}
			return false;
		}
	}

	public static function takeOrFail(string $name): void {
		if (!in_array($name, self::MAINTENANCE, true)) {
			self::$locks[$name] = self::acquire(self::path($name), LOCK_EX | LOCK_NB);
			return;
		}

		$update = self::$locks['update'] ?? null;
		if ($update !== null && ($update['pid'] !== getmypid() || !in_array($name, ['backup', 'restore'], true)
			|| isset(self::$locks['backup']) || isset(self::$locks['restore']))) {
			throw new RuntimeException(self::BUSY, 409);
		}

		// La sauvegarde et le retour arrière partagent le verrou de leur mise à jour.
		$gate = $update === null ? self::startLock() : null;
		try {
			$maintenance = $update['maintenance'] ?? self::acquireMaintenance('maintenance');
			$lock = self::acquireMaintenance($name);
			self::$locks[$name] = ['lock' => $lock, 'maintenance' => $maintenance, 'pid' => getmypid()];
		} finally {
			if ($gate !== null) {
				fclose($gate);
			}
		}
	}

	public static function release(string $name): void {
		// La dernière référence ferme le descripteur, y compris pour le verrou commun.
		unset(self::$locks[$name]);
	}

	public static function isLocked(string $name): bool {
		return self::isPathLocked(self::path($name, false));
	}

	public static function isMaintenanceRunning(): bool {
		return self::isLocked('maintenance-start') || self::isLocked('maintenance');
	}

	public static function with(string $name, callable $action) {
		self::takeOrFail($name);
		try {
			return $action();
		} finally {
			self::release($name);
		}
	}

	/** @return resource */
	private static function acquireMaintenance(string $name, int $mode = LOCK_EX) {
		return self::acquire(self::path($name), $mode | LOCK_NB, 'Maintenance lock unavailable.', self::BUSY);
	}

	/** @return resource Réserver le lancement avant de vider le journal ou de créer le processus. */
	public static function reserveMaintenance(bool $restart = false) {
		try {
			$gate = self::startLock();
			if ($restart) {
				self::release('update');
			}
			fclose(self::acquireMaintenance('maintenance', LOCK_SH));
			return $gate;
		} catch (RuntimeException $error) {
			unset($gate);
			// Traduire uniquement pour le lanceur. La base peut être absente pendant la restauration.
			if (!function_exists('__')) {
				throw $error;
			}
			try {
				$message = $error->getCode() === 409
					? __('Une sauvegarde, une restauration, une installation ou une mise à jour est déjà en cours.', __FILE__)
					: __('Impossible de verrouiller les opérations de maintenance.', __FILE__);
			} catch (Throwable $ignored) {
				throw $error;
			}
			throw new RuntimeException($message, $error->getCode(), $error);
		}
	}

	/** @return resource Le script reprend la réservation transmise sur stdin, même derrière sudo. */
	private static function startLock() {
		$start = self::path('maintenance-start');
		$input = defined('STDIN') && is_resource(STDIN) ? fstat(STDIN) : false;
		$file = @stat($start);
		if (!$input || !$file || $input['dev'] !== $file['dev'] || $input['ino'] !== $file['ino']) {
			return self::acquire($start, LOCK_EX | LOCK_NB, 'Startup lock unavailable.', self::BUSY);
		}
		if (!self::lock(STDIN, LOCK_EX | LOCK_NB)) {
			throw new RuntimeException(self::BUSY, 409);
		}
		return STDIN;
	}

	/** @param resource $handle */
	public static function lock($handle, int $mode, &$blocked = null): bool {
		return flock($handle, $mode, $blocked);
	}

	/** Un lecteur ne crée pas le fichier et ne bloque pas les autres lecteurs. */
	public static function isPathLocked(string $path): bool {
		$lock = self::tryAcquire($path, LOCK_SH | LOCK_NB, 'r', $blocked);
		if ($lock !== false) {
			fclose($lock);
		}
		return (bool) $blocked;
	}

	/** @return resource|false */
	public static function tryAcquire(string $path, int $mode = LOCK_EX, ?string $openMode = null, &$blocked = null) {
		// « e » ferme le descripteur à l'exec. Un démon lancé sous verrou ne doit pas le conserver.
		// Sous Linux, la lecture suffit aussi pour verrouiller un fichier créé par root.
		$blocked = 0;
		$handle = $openMode === null ? (@fopen($path, 're') ?: @fopen($path, 'ce')) : @fopen($path, $openMode . 'e');
		if ($handle === false) {
			return false;
		}
		if (!self::lock($handle, $mode, $blocked)) {
			fclose($handle);
			return false;
		}
		return $handle;
	}

	/** @return resource */
	public static function acquire(string $path, int $mode = LOCK_EX, string $error = 'Lock unavailable.', string $busy = 'An operation is already in progress.') {
		// Une lecture d'état prend brièvement un verrou partagé. Ne patienter que
		// dans ce cas, jamais quand une autre opération détient le verrou exclusif.
		for ($attempt = 0; ; $attempt++) {
			$lock = self::tryAcquire($path, $mode, null, $blocked);
			if ($lock !== false) {
				return $lock;
			}
			if (!$blocked || $mode !== (LOCK_EX | LOCK_NB) || $attempt >= 8 || self::isPathLocked($path)) {
				throw new RuntimeException($blocked ? $busy : $error, $blocked ? 409 : 503);
			}
			usleep(1000);
		}
	}

	public static function withPath(string $path, callable $action, int $mode = LOCK_EX, string $error = 'Lock unavailable.', string $busy = 'An operation is already in progress.') {
		$lock = self::acquire($path, $mode, $error, $busy);
		try {
			return $action();
		} finally {
			fclose($lock);
		}
	}
}
