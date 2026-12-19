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

require_once __DIR__ . '/maintenanceLock.class.php';
require_once __DIR__ . '/progressLog.class.php';

/** Suivi sans base ni session. Le verrou de lancement sérialise le remplacement du fichier. */
final class restoreTracking {
	/** Conserver le suivi web lors de la restauration d'une ancienne archive. */
	public const FILES = [
		'restoring.php', 'core/class/fileLock.class.php', 'core/class/maintenanceLock.class.php',
		'core/class/restoreTracking.class.php', 'core/class/progressLog.class.php',
	];

	private const RESULT = __DIR__ . '/../../log/.restore-status';
	private const LIFETIME = 86400;

	private static function discard(): void {
		if (file_exists(self::RESULT) && !unlink(self::RESULT)) {
			throw new RuntimeException('Impossible de réinitialiser le suivi de restauration.');
		}
	}

	/** @return array{id: string, token: string} */
	public static function start(): array {
		self::discard();
		$id = bin2hex(random_bytes(16));
		$token = bin2hex(random_bytes(32));
		$header = json_encode(['id' => $id, 'hash' => hash('sha256', $token), 'expires' => time() + self::LIFETIME], JSON_THROW_ON_ERROR) . "\n";
		$result = @fopen(self::RESULT, 'xe');
		if ($result === false) {
			throw new RuntimeException('Impossible de créer le suivi de restauration.');
		}
		try {
			if (fwrite($result, $header) !== strlen($header)) {
				throw new RuntimeException('Impossible d’enregistrer le suivi de restauration.');
			}
		} finally {
			fclose($result);
		}
		return ['id' => $id, 'token' => $token];
	}

	/** @return resource|null Fichier du lancement web, conservé ouvert jusqu'au résultat. */
	public static function open(?string $id) {
		if ($id === null) {
			// Le terminal d'une restauration CLI n'alimente pas le journal du navigateur.
			self::discard();
			return null;
		}
		$result = @fopen(self::RESULT, 'r+e');
		if ($result === false) {
			return null;
		}
		$metadata = json_decode((string) fgets($result, 256), true);
		if (($metadata['id'] ?? null) !== $id || fseek($result, 0, SEEK_END) !== 0) {
			fclose($result);
			self::discard();
			return null;
		}
		return $result;
	}

	/** @return array{state: string, log: string}|null */
	public static function status($token, $operation = null): ?array {
		if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)) {
			return null;
		}
		$result = @fopen(self::RESULT, 're');
		if ($result === false) {
			return null;
		}
		try {
			// La réservation précède la prise du verrou du script, sans intervalle entre les deux.
			$running = maintenanceLock::starting() || maintenanceLock::running('restore');
			$metadata = json_decode((string) fgets($result, 256), true);
			if (!is_int($metadata['expires'] ?? null) || $metadata['expires'] <= time()
				|| ($operation !== null && $operation !== ($metadata['id'] ?? null))
				|| !is_string($metadata['hash'] ?? null) || !hash_equals($metadata['hash'], hash('sha256', $token))) {
				return null;
			}
			$state = fread($result, 8);
			if ($state !== 'success' && $state !== 'failed') {
				$state = $running ? 'running' : 'unknown';
			}
			$log = progressLog::tailOf(__DIR__ . '/../../log/restore');
			$stat = fstat($result);
			// Une autre restauration a pu remplacer le journal pendant cette lecture.
			if (!$stat || !$stat['nlink'] || ($state !== 'running' && time() - $stat['mtime'] > 300)) {
				return null;
			}
			return ['state' => $state, 'log' => $log];
		} finally {
			fclose($result);
		}
	}
}
