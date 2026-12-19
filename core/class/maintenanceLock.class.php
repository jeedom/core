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

require_once __DIR__ . '/fileLock.class.php';

/** Disponible même pendant le remplacement de la base. Le répertoire log est exclu des archives. */
final class maintenanceLock {
	private const DIRECTORY = __DIR__ . '/../../log/';
	private const START = self::DIRECTORY . '.maintenance-start.lock';
	private const ACTIONS = ['backup', 'restore', 'update', 'install'];
	private const BUSY = 'Une sauvegarde, une restauration, une installation ou une mise à jour est déjà en cours.';
	private static $update;

	private static function path(string $action): string {
		if (!in_array($action, self::ACTIONS, true)) {
			throw new InvalidArgumentException('Opération de maintenance inconnue.');
		}
		return self::DIRECTORY . '.' . $action . '.lock';
	}

	public static function running(string $action): bool {
		return fileLock::isLocked(self::path($action));
	}

	/**
	 * Réserver le lancement avant de vider le journal ou de créer le processus.
	 * Le script prend son propre verrou avant de fermer cette réservation.
	 * @return resource
	 */
	public static function reserve() {
		// stdin traverse aussi sudo. Même avec le bon inode, toujours prendre et vérifier le verrou.
		$input = defined('STDIN') && is_resource(STDIN) ? fstat(STDIN) : false;
		$file = @stat(self::START);
		if ($input && $file && $input['dev'] === $file['dev'] && $input['ino'] === $file['ino']) {
			$gate = STDIN;
			if (!fileLock::lock($gate, LOCK_EX | LOCK_NB)) {
				throw new RuntimeException(self::BUSY, 409);
			}
		} else {
			$gate = fileLock::acquire(self::START, LOCK_EX | LOCK_NB, 'Verrou de maintenance indisponible.', self::BUSY);
		}
		// Un verrou illisible est une erreur, jamais une autorisation de démarrer.
		foreach (self::ACTIONS as $action) {
			fclose(fileLock::acquire(self::path($action), LOCK_SH | LOCK_NB, 'Verrou de maintenance indisponible.', self::BUSY));
		}
		return $gate;
	}

	/** @return resource */
	public static function start(string $action) {
		// La sauvegarde préalable et le retour arrière sont inclus dans le même processus PHP.
		if (is_resource(self::$update) && in_array($action, ['backup', 'restore'], true)) {
			// La mise à jour exclut déjà les autres lancements. Attendre les lectures d'état.
			if (self::running($action)) {
				throw new RuntimeException(self::BUSY, 409);
			}
			return fileLock::acquire(self::path($action));
		}

		$gate = self::reserve();
		try {
			// Seuls les lecteurs de l'état peuvent encore détenir brièvement un verrou partagé.
			$lock = fileLock::acquire(self::path($action));
			if ($action === 'update') {
				self::$update = $lock;
			}
			return $lock;
		} finally {
			// Fermer uniquement notre référence. Le worker REST peut encore protéger les plugins du lot.
			fclose($gate);
		}
	}

	/** Réserver la relance avant de lâcher le verrou de la première étape. */
	public static function restartUpdate(array $options): int {
		$gate = fileLock::acquire(self::START, LOCK_EX);
		fclose(self::$update);
		$arguments = [];
		foreach ($options as $key => $value) {
			$arguments[] = $key . '=' . $value;
		}
		return self::runUpdate($arguments, $gate);
	}

	/** @param resource $gate */
	public static function runUpdate(array $arguments, $gate, ?string $log = null): int {
		$command = array_merge([PHP_BINARY, __DIR__ . '/../../install/update.php'], $arguments);
		$descriptors = [0 => $gate];
		if ($log !== null) {
			$descriptors[1] = ['file', $log, 'a'];
			$descriptors[2] = ['redirect', 1];
		}
		$process = proc_open($command, $descriptors, $pipes);
		// Le pre-update doit pouvoir réserver le lancement du nouvel installateur.
		if (in_array('preUpdate=1', $arguments, true)) {
			fclose($gate);
		}
		return is_resource($process) ? proc_close($process) : 1;
	}
}
