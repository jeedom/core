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

// Used before Core startup and during rollback, when older Core classes may already be loaded.
final class backupOperation {
	private const DUMP_FILE = __DIR__ . '/../../DB_backup.sql';

	/** @return resource */
	public static function lock() {
		$path = __DIR__ . '/../../log/.backup-operation.lock';
		$lock = @fopen($path, 'ce') ?: @fopen($path, 're');
		if (!$lock) {
			throw new RuntimeException('Impossible d’ouvrir le verrou de sauvegarde.');
		}
		// A background script inherits the launcher's lock on stdin, also through sudo.
		if (defined('STDIN') && is_resource(STDIN)) {
			$input = fstat(STDIN);
			$file = fstat($lock);
			if ($input && $file && $input['dev'] === $file['dev'] && $input['ino'] === $file['ino']) {
				fclose($lock);
				$lock = STDIN;
			}
		}
		if (!flock($lock, LOCK_EX | LOCK_NB)) {
			fclose($lock);
			throw new RuntimeException('Une sauvegarde ou une restauration est déjà en cours.', 409);
		}
		return $lock;
	}

	// Never reuse a dump left by an interrupted backup or restore.
	public static function prepareDump(): string {
		$dump = self::DUMP_FILE;
		if ((file_exists($dump) || is_link($dump)) && !@unlink($dump)) {
			system(system::getCmdSudo() . 'rm -f -- ' . escapeshellarg($dump), $rc);
			if ($rc !== 0) {
				throw new RuntimeException('Cannot remove the previous DB_backup.sql.');
			}
		}
		return $dump;
	}

	/** @param resource $_lock */
	public static function finish($_lock, ?string $_dump) {
		if ($_dump === self::DUMP_FILE && (is_file($_dump) || is_link($_dump))) {
			unlink($_dump);
		}
		flock($_lock, LOCK_UN);
		fclose($_lock);
	}

	/** Arguments shared by mysql, mysqldump and mysqlcheck. */
	public static function getMysqlClientOptions(array $_db): string {
		$connection = [
			'--user=' . escapeshellarg($_db['username']),
			'--password=' . escapeshellarg($_db['password']),
		];
		if (isset($_db['unix_socket'])) {
			$connection[] = '--socket=' . escapeshellarg($_db['unix_socket']);
		} elseif ($_db['host'] !== 'localhost' || $_db['port'] != 3306) {
			$connection[] = '--host=' . escapeshellarg($_db['host']);
			$connection[] = '--port=' . (int) $_db['port'];
		}
		$connection[] = escapeshellarg($_db['dbname']);
		return implode(' ', $connection);
	}
}
