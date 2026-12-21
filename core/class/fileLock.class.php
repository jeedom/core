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
	private const DIRECTORY = __DIR__ . '/../../log/';
	private const MAINTENANCE = ['backup', 'restore', 'update', 'install'];
	private const BUSY = 'Une sauvegarde, une restauration, une installation ou une mise à jour est déjà en cours.';
	private static $locks = [];

	private static function path(string $name): string {
		if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,190}\z/', $name)) {
			throw new InvalidArgumentException('Nom de verrou invalide.');
		}
		// Séparer les noms libres des fichiers internes du Core.
		$core = in_array($name, self::MAINTENANCE, true) || $name === 'maintenance' || $name === 'maintenance-start';
		return self::DIRECTORY . ($core ? '.' : '.lock-') . $name . '.lock';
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
		$path = self::path($name);
		if (!in_array($name, self::MAINTENANCE, true)) {
			self::$locks[$name] = self::acquire($path, LOCK_EX | LOCK_NB);
			return;
		}

		try {
			$update = self::$locks['update'] ?? null;
			if ($update !== null) {
				// Seule la mise à jour courante peut inclure sa sauvegarde ou son retour arrière.
				if ($update['pid'] !== getmypid() || !in_array($name, ['backup', 'restore'], true)
					|| isset(self::$locks['backup']) || isset(self::$locks['restore'])) {
					throw new RuntimeException(self::BUSY, 409);
				}
				$maintenance = $update['maintenance'];
			} else {
				$gate = self::reserveMaintenance();
				$maintenance = self::acquire(self::path('maintenance'), LOCK_EX | LOCK_NB, 'Verrou de maintenance indisponible.', self::BUSY);
			}
			$lock = self::acquire($path, LOCK_EX | LOCK_NB, 'Verrou de maintenance indisponible.', self::BUSY);
			self::$locks[$name] = ['lock' => $lock, 'maintenance' => $maintenance, 'pid' => getmypid()];
		} finally {
			if (isset($gate)) {
				fclose($gate);
			}
		}
	}

	public static function release(string $name): void {
		// La dernière référence ferme le descripteur, y compris pour le verrou commun.
		unset(self::$locks[$name]);
	}

	public static function isLocked(string $name): bool {
		return self::isPathLocked(self::path($name));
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

	/**
	 * Réserver le lancement avant de vider le journal. Le script reprend le descripteur
	 * sur stdin (même derrière sudo) et le ferme une fois les verrous en place.
	 * @return resource
	 */
	public static function reserveMaintenance(bool $restart = false) {
		$start = self::path('maintenance-start');
		$input = defined('STDIN') && is_resource(STDIN) ? fstat(STDIN) : false;
		$file = @stat($start);
		if ($input && $file && $input['dev'] === $file['dev'] && $input['ino'] === $file['ino']) {
			$gate = STDIN;
			if (!self::lock($gate, LOCK_EX | LOCK_NB)) {
				throw new RuntimeException(self::BUSY, 409);
			}
		} else {
			$gate = self::acquire($start, LOCK_EX | LOCK_NB, 'Verrou de lancement indisponible.', self::BUSY);
		}
		if ($restart && isset(self::$locks['update'])) {
			self::release('update');
		}
		// Sous la réservation, seuls les lecteurs d'état peuvent encore arriver.
		fclose(self::acquire(self::path('maintenance'), LOCK_SH | LOCK_NB, 'Verrou de maintenance indisponible.', self::BUSY));
		return $gate;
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
	public static function acquire(string $path, int $mode = LOCK_EX, string $error = 'Verrou indisponible.', string $busy = 'Une opération est déjà en cours.') {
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

	public static function withPath(string $path, callable $action, int $mode = LOCK_EX, string $error = 'Verrou indisponible.', string $busy = 'Une opération est déjà en cours.') {
		$lock = self::acquire($path, $mode, $error, $busy);
		try {
			return $action();
		} finally {
			fclose($lock);
		}
	}
}
