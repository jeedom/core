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
	/** @param resource $handle */
	public static function lock($handle, int $mode, &$blocked = null): bool {
		return flock($handle, $mode, $blocked);
	}

	/** Un lecteur ne crée pas le fichier et ne bloque pas les autres lecteurs. */
	public static function isLocked(string $path): bool {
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
		$lock = self::tryAcquire($path, $mode, null, $blocked);
		if ($lock === false) {
			throw new RuntimeException($blocked ? $busy : $error, $blocked ? 409 : 503);
		}
		return $lock;
	}

	public static function with(string $path, callable $action, int $mode = LOCK_EX, string $error = 'Verrou indisponible.', string $busy = 'Une opération est déjà en cours.') {
		$lock = self::acquire($path, $mode, $error, $busy);
		try {
			return $action();
		} finally {
			fclose($lock);
		}
	}
}
