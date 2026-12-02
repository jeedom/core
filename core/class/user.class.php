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
require_once __DIR__ . '/../../core/php/core.inc.php';

use PragmaRX\Google2FA\Google2FA;

class user {
	/*     * *************************Constantes****************************** */

	/** Refus renvoyés par user::authenticate(). */
	const AUTH_INVALID_CREDENTIALS = 1;
	const AUTH_LOCAL_ONLY = 2;

	/*     * *************************Attributs****************************** */

	private $id;
	private $login;
	private $profils = 'admin';
	private $password;
	private $options;
	private $rights;
	private $enable = 1;
	private ?string $hash = '';
	private $_changed = false;

	private $_changes_trace = array();
	private bool $_revokeWebSessions = false;

	/*     * ***********************Méthodes statiques*************************** */

	/**
	 * Return user object if exists
	 *
	 * @param int|string $_id user ID
	 * @return user|null user object if exists, null otherwise
	 */
	public static function byId($_id, bool $_forUpdate = false) {
		$values = array(
			'id' => $_id,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM user
		WHERE id=:id' . ($_forUpdate ? ' FOR UPDATE' : '');
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW, PDO::FETCH_CLASS, __CLASS__);
	}

	/**
	 * Return user object if login and password are correct, else return false
	 * @param string $_login login
	 * @param string $_pswd password in plain text
	 * @return user|false object user or false if authentication fails
	 */
	public static function connect(string $_login, string $_pswd) {
		if (plugin::isDaemonAccount($_login) || \Jeedom\Api\Rest\CloudService::isLogin($_login)
			|| \Jeedom\Api\Rest\ProService::isLogin($_login)) {
			return false;
		}
		if (config::byKey('ldap:enable') == '1' && function_exists('ldap_connect')) {
			log::add("connection", "info", 'LDAP Authentication');
			$ad = ldap_connect(config::byKey('ldap:host'), config::byKey('ldap:port'));
			if (!$ad) {
				log::add("connection", "info", 'Connection LDAP Error');
				return false;
			}
			log::add("connection", "info", 'LDAP Connection OK');
			ldap_set_option($ad, LDAP_OPT_PROTOCOL_VERSION, 3);
			ldap_set_option($ad, LDAP_OPT_REFERRALS, 0);
			if (config::byKey('ldap:tls')) {
				if (!ldap_start_tls($ad)) {
					log::add("connection", "debug", 'start TLS KO');
					return false;
				} else {
					log::add("connection", "debug", 'start TLS OK');
				}
			}
			if (config::byKey('ldap:samba4')) {
				if (!ldap_bind($ad, $_login . '@' . config::byKey('ldap:domain'), $_pswd)) {
					log::add("connection", "info", 'LDAP bind user - login/password denied');
					return false;
				}
			} else {
				if (!ldap_bind($ad, config::byKey('ldap::usersearch') . '=' . $_login . ',' . config::byKey('ldap:basedn'), $_pswd)) {
					log::add("connection", "info", 'LDAP bind user - login/password denied');
					return false;
				}
			}
			log::add("connection", "debug", 'LDAP Bind user - OK');
			if (config::bykey('ldap:filter:admin') == "" && config::bykey('ldap:filter:user') == "" && config::bykey('ldap:filter:restrict') == "") {
				log::add("connection", "warning", 'LDAP Profile Check - [WARNING] None filter was set, "' . $_login . '"  authenticated as an administrator');
				$profile = 'admin';
			} else {
				foreach (array('admin', 'user', 'restrict', 'none') as $profile) {
					if ($profile == 'none') {
						log::add("connection", "warning", 'LDAP Profile Check - [WARNING] No profile has been set for "' . $_login . '" user in the LDAP');
						break;
					}
					if (config::bykey('ldap:filter:' . $profile) != "") {
						$filters = '(&(' . config::bykey('ldap::usersearch') . '=' . $_login . ')' . config::bykey('ldap:filter:' . $profile) . ')';
						log::add("connection", "debug", 'LDAP Profile Check - filter:, "' . $filters . '"');
						$result = ldap_search($ad, config::byKey('ldap:basedn'), $filters);
						$entries = ldap_get_entries($ad, $result);
						if ($entries['count'] > 0) {
							log::add("connection", "info", 'LDAP Profile Check - The "' . $profile . '" profile was FOUND for "' . $_login . '" user in the LDAP');
							break;
						}
					}
				}
			}
			if ($profile != 'none') {
				$user = self::byLogin($_login);
				if (is_object($user)) {
					if (!password_verify($_pswd, $user->getPassword())) {
						$user->setPassword($_pswd);
					}
					$user->setOptions('lastConnection', date('Y-m-d H:i:s'))
						->setProfils($profile);
					$user->save();
					return $user;
				}
				$user = (new user)
					->setLogin($_login)
					->setPassword($_pswd)
					->setOptions('lastConnection', date('Y-m-d H:i:s'))
					->setProfils($profile);
				$user->save();
				log::add("connection", "info", 'User created from the LDAP: ' . $_login);
				// TODO : if username == password => change ldap password
				return $user;
			} else {
				$user = self::byLogin($_login);
				if (is_object($user)) {
					$user->remove();
				}
				log::add("connection", "info", "User not allowed to access to Jeedom according to the LDAP ({$_login})");
			}
		}
		$user = self::byLogin($_login);
		if (is_object($user)) {
			$match = $user->passwordMatch($_pswd);
			if ($match === 'native') {
				if (password_needs_rehash($user->getPassword(), PASSWORD_DEFAULT)) {
					$user->setPassword($_pswd);
				}
			} elseif ($match === 'sha512') {
				$user->setPassword($_pswd);
				log::audit('Password migrated from sha512 to native hash', [
					'login' => $_login
				]);
			} else {
				$user = false;
			}
		}
		if (is_object($user)) {
			$user->setOptions('lastConnection', date('Y-m-d H:i:s'));
			$user->save();
		}
		return $user;
	}

	/**
	 * Vérifie une connexion par identifiant et mot de passe (user::connect), puis que le compte
	 * est actif et, s'il est réservé au réseau local, que la demande en vient. La double
	 * authentification reste à vérifier par l'appelant (requiresTwoFactor) ; aucun échec n'est
	 * compté ici (failedLogin) : chaque point d'entrée applique sa politique.
	 *
	 * @return user|int l'utilisateur, ou self::AUTH_INVALID_CREDENTIALS / self::AUTH_LOCAL_ONLY
	 */
	public static function authenticate(string $_login, string $_password): user|int {
		$user = self::connect($_login, $_password);
		if (!is_object($user) || $user->getEnable() == 0) {
			return self::AUTH_INVALID_CREDENTIALS;
		}
		if ($user->getOptions('localOnly', 0) == 1 && network::getUserLocation() != 'internal') {
			return self::AUTH_LOCAL_ONLY;
		}
		return $user;
	}

	public static function connectToLDAP() {
		$ad = ldap_connect(config::byKey('ldap:host'), config::byKey('ldap:port'));
		ldap_set_option($ad, LDAP_OPT_PROTOCOL_VERSION, 3);
		ldap_set_option($ad, LDAP_OPT_REFERRALS, 0);
		if (config::byKey('ldap:tls') && !ldap_start_tls($ad)) {
			return false;
		}
		if (config::byKey('ldap:samba4')) {
			if (ldap_bind($ad, config::byKey('ldap:username') . "@" . config::byKey('ldap:domain'), config::byKey('ldap:password'))) {
				return $ad;
			}
		} else {
			if (ldap_bind($ad, config::byKey('ldap:username'), config::byKey('ldap:password'))) {
				return $ad;
			}
		}
		return false;
	}

	/**
	 * Get user by login
	 *
	 * @return user
	 */
	public static function byLogin($_login) {
		$values = array(
			'login' => $_login,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM user
		WHERE login=:login';
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW, PDO::FETCH_CLASS, __CLASS__);
	}

	/**
	 * Get user by hash
	 *
	 * @return user
	 */
	public static function byHash($_hash) {
		$values = array(
			'hash' => $_hash,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM user';
		if (is_sha512($_hash)) {
			$sql .= ' WHERE SHA2(hash,512)=:hash';
		} else {
			$sql .= ' WHERE hash=:hash';
		}
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW, PDO::FETCH_CLASS, __CLASS__);
	}

	/**
	 * Get user by login and hash
	 *
	 * @return user
	 */
	public static function byLoginAndHash($_login, $_hash) {
		$values = array(
			'login' => $_login,
			'hash' => $_hash,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM user
		WHERE login=:login
		AND hash=:hash';
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW, PDO::FETCH_CLASS, __CLASS__);
	}

	/**
	 * Get all users
	 *
	 * @return user[] Array of all users
	 */
	public static function all() {
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM user ORDER by login';
		return DB::Prepare($sql, array(), DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}

	/**
	 * Convert user to array, stripping sensitive data (password hash, 2FA secret)
	 *
	 * @return array<string, mixed>
	 */
	public function toArray() {
		$return = utils::o2a($this, true);
		unset($return['password'], $return['options']['twoFactorAuthentificationSecret']);
		foreach ($return['options']['registerDevice'] ?? array() as &$registerDevice) {
			unset($registerDevice['session_id']);
		}
		return $return;
	}

	/**
	 * Search users by right
	 *
	 * @return user[] Array of users with the specified right
	 */
	public static function searchByRight(string $_rights) {
		$values = array(
			'rights' => '%"' . $_rights . '":1%',
			'rights2' => '%"' . $_rights . '":"1"%',
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM user
		WHERE rights LIKE :rights
		OR rights LIKE :rights2';
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}

	/**
	 * Search users by options
	 *
	 * @return user[] Array of users with the specified options
	 */
	public static function searchByOptions(string $_search) {
		$value = array(
			'search' => '%' . $_search . '%'
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM user
		WHERE options LIKE :search';
		return DB::Prepare($sql, $value, DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}

	/**
	 * Search users by profils
	 *
	 * @return user[] Array of users with the specified profils
	 */
	public static function byProfils(string $_profils, bool $_enable = false) {
		$values = array(
			'profils' => $_profils,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM user
		WHERE profils=:profils';
		if ($_enable) {
			$sql .= ' AND enable=1';
		}
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}

	/**
	 * Search users by enable status
	 *
	 * @return user[] Array of users with the specified enable status
	 */
	public static function byEnable(bool $_enable) {
		$values = array(
			'enable' => $_enable,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM user
		WHERE enable=:enable';
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}

	public static function failedLogin(array $_context = []): void {
		$current_ip = getClientIp();
		$failed_login = cache::byKey('security::failed_login::' . $current_ip);
		$newValue = $failed_login->getValue(0) + 1;
		$maxValue = config::byKey('security::maxFailedLogin');
		cache::set('security::failed_login::' . $current_ip, $newValue, config::byKey('security::timeLoginFailed'));
		$_context['ip'] = $current_ip;
		log::audit("Login failed ({$newValue}/{$maxValue})", $_context);
		if ($newValue > $maxValue) {
			$ban_ips = json_decode(cache::byKey('security::banip')->getValue('[]'), true);
			$newBan = !isset($ban_ips[$current_ip]);
			$ban_ips[$current_ip] = strtotime('now');
			cache::set('security::banip', json_encode($ban_ips));
			log::audit('IP banned', [
				'ip' => $current_ip,
			]);
			// Une seule fois par bannissement, et pas pour une adresse de la liste blanche (jamais bloquée).
			if ($newBan && !self::isWhiteIp($current_ip)) {
				jeedom::event('ip_ban', false, ['ip' => $current_ip, 'datetime' => $ban_ips[$current_ip]]);
			}
		}
	}

	public static function removeBanIp(): void {
		$cache = cache::byKey('security::banip');
		$cache->remove();
	}

	public static function isBan(): bool {
		$current_ip = getClientIp();
		if ($current_ip == '') {
			return false;
		}
		if (self::isWhiteIp($current_ip)) {
			return false;
		}
		$ban_ips = json_decode(cache::byKey('security::banip')->getValue('[]'), true);
		if (!is_array($ban_ips) || count($ban_ips) == 0) {
			return false;
		}
		if (count($ban_ips) > 0 && is_int(intval(config::byKey('security::bantime')))) {
			$expired = false;
			foreach ($ban_ips as $ip => $datetime) {
				if (!is_int(intval($datetime))) {
					continue;
				}
				if (intval(config::byKey('security::bantime')) == -1 || intval($datetime) + intval(config::byKey('security::bantime')) > strtotime('now')) {
					if ($ip == $current_ip) {
						return true;
					}
					continue;
				}
				unset($ban_ips[$ip]);
				$expired = true;
			}
			// Appelé à chaque requête : n'écrire que si un bannissement a expiré.
			if ($expired) {
				cache::set('security::banip', json_encode($ban_ips));
			}
		}
		return false;
	}

	private static function isWhiteIp(string $ip): bool {
		foreach (explode(';', config::byKey('security::whiteips')) as $whiteip) {
			if (netMatch($whiteip, $ip)) {
				return true;
			}
		}
		return false;
	}

	public static function getAccessKeyForReport(): string {
		$user = user::byLogin('internal_report');
		if (!is_object($user)) {
			$user = new user();
			$user->setLogin('internal_report');
			$google2fa = new Google2FA();
			$user->setOptions('twoFactorAuthentificationSecret', $google2fa->generateSecretKey());
			$user->setOptions('twoFactorAuthentification', 1);
		}
		$user->setPassword(config::genKey(255));
		$user->setOptions('localOnly', 1);
		$user->setProfils('admin');
		$user->setEnable(1);
		$key = config::genKey();
		$registerDevice = array(
			sha512($key) => array(
				'datetime' => date('Y-m-d H:i:s'),
				'ip' => '127.0.0.1',
				'session_id' => 'none',
			),
		);
		$user->setOptions('registerDevice', $registerDevice);
		$user->save();
		try {
			$sessions = listSession();
			foreach ($sessions as $id => $session) {
				if ($session['user_id'] == $user->getId()) {
					deleteSession($id);
				}
			}
		} catch (\Exception $e) {
		}
		return $user->getHash() . '-' . $key;
	}

	public static function supportAccess($_enable = true): void {
		if ($_enable) {
			$user = user::byLogin('jeedom_support');
			if (!is_object($user)) {
				$user = new user();
				$user->setLogin('jeedom_support');
			}
			$user->setPassword(config::genKey(255));
			$user->setProfils('admin');
			$user->setEnable(1);
			$key = config::genKey();
			$registerDevice = array(
				sha512($key) => array(
					'datetime' => date('Y-m-d H:i:s'),
					'ip' => '127.0.0.1',
					'session_id' => 'none',
				),
			);
			$user->setOptions('registerDevice', $registerDevice);
			$user->save();
			repo_market::supportAccess(true, $user->getHash() . '-' . $key);
		} else {
			$user = user::byLogin('jeedom_support');
			if (is_object($user)) {
				$user->remove();
			}
			repo_market::supportAccess(false);
		}
	}

	public static function deadCmd(): array {
		$return = array();
		foreach ((user::all()) as $user) {
			$cmd = $user->getOptions('notification::cmd');
			if ($cmd != '') {
				if (!cmd::byId(str_replace('#', '', $cmd))) {
					$return[] = array('detail' => __('Utilisateur', __FILE__), 'help' => __('Commande notification utilisateur', __FILE__), 'who' => $cmd);
				}
			}
		}
		return $return;
	}

	public static function regenerateHashes() {
		foreach ((user::all()) as $user) {
			if ($user->getHash() != '') {
				if ($user->getProfils() != 'admin' || $user->getOptions('doNotRotateHash', 0) == 1 || $user->getEnable() == 0) {
					continue;
				}
				if (strtotime($user->getOptions('hashGenerated')) > strtotime('now -3 month')) {
					continue;
				}
			}
			$user->regenerateHash()->save();
		}
	}

	public static function cleanPasswordAndHashInput(array $_params): array {
		if (isset($_params['password']) && $_params['password'] == '') {
			unset($_params['password']);
		}
		if (isset($_params['hash']) && $_params['hash'] != '') {
			unset($_params['hash']); // hash cannot be changed to a chosen value, it is generated by the system; to regenerate a new hash, it must be set to empty string, which will generate a new hash
		}
		return $_params;
	}

	public static function raiseForInvalidLogin(string $_login): void {
		if (plugin::isDaemonAccount($_login) || \Jeedom\Api\Rest\CloudService::isLogin($_login)
			|| \Jeedom\Api\Rest\ProService::isLogin($_login) || in_array($_login, ['internal_report', 'jeedom_support', supportAccess::LOGIN], true)) {
			throw new RunTimeException(sprintf(__('Vous ne pouvez pas utiliser ce login: %s', __FILE__), $_login));
		}
	}

	/*     * *********************Méthodes d'instance************************* */

	public function preInsert(): void {
		if (is_object(self::byLogin($this->getLogin()))) {
			throw new Exception(__("Ce nom d'utilisateur existe déjà", __FILE__));
		}
	}

	public function preUpdate(): void {
		if (is_object($user = self::byLogin($this->getLogin())) && $user->getId() != $this->getId()) {
			throw new Exception(__("Ce nom d'utilisateur existe déjà", __FILE__));
		}
	}

	public function preSave(): void {
		if ($this->getLogin() == '') {
			throw new Exception(__("Le nom d'utilisateur ne peut pas être vide", __FILE__));
		}
		if ($this->getPassword() == '') {
			throw new Exception(__('Le mot de passe ne peut pas être vide', __FILE__));
		}
		$admins = user::byProfils('admin', true);
		if (count($admins) == 1 && $admins[0]->getId() == $this->getId()) {
			if ($this->getProfils() == 'admin' && $this->getEnable() == 0) {
				throw new Exception(__('Vous ne pouvez pas désactiver le dernier utilisateur', __FILE__));
			}
			if ($this->getProfils() != 'admin') {
				throw new Exception(__('Vous ne pouvez pas changer le profil du dernier administrateur', __FILE__));
			}
		}
		if ($this->getHash() == '') {
			$this->regenerateHash();
		}
	}

	public function postSave(): void {
		if ($this->_revokeWebSessions) {
			session::revokeAll((int) $this->getId());
			$this->_revokeWebSessions = false;
		}
		foreach ($this->_changes_trace as $change) {
			log::audit($change, [
				'login' => $this->getLogin(),
				'profils' => $this->getProfils(),
			]);
		}
		$this->_changes_trace = array();
	}

	public function postInsert(): void {
		log::audit('User created', [
			'login' => $this->getLogin(),
			'profils' => $this->getProfils(),
		]);
	}

	public function encrypt(): void {
		$this->getOptions('twoFactorAuthentification', utils::encrypt($this->getOptions('twoFactorAuthentification')));
	}

	public function decrypt(): void {
		$this->getOptions('twoFactorAuthentification', utils::decrypt($this->getOptions('twoFactorAuthentification')));
	}

	public function save(): bool {
		return DB::save($this);
	}

	public function preRemove(): void {
		if (count(user::byProfils('admin', true)) == 1 && ($this->getProfils() == 'admin' && $this->getEnable() == 1)) {
			throw new Exception(__('Vous ne pouvez pas supprimer le dernier administrateur', __FILE__));
		}
	}

	public function remove(): bool {
		jeedom::addRemoveHistory(array('id' => $this->getId(), 'name' => $this->getLogin(), 'date' => date('Y-m-d H:i:s'), 'type' => 'user'));
		return DB::remove($this);
	}

	public function postRemove(): void {
		session::revokeAll((int) $this->getId());
		log::audit('User removed', [
			'login' => $this->getLogin(),
			'profils' => $this->getProfils(),
		]);
	}

	public function refresh(): void {
		DB::refresh($this);
	}

	private function regenerateHash() {
		do {
			$_hash = config::genKey();
		} while (is_object(self::byHash($_hash)));

		$this->setHash($_hash);
		$this->setOptions('hashGenerated', date('Y-m-d H:i:s'));
		return $this;
	}

	/**
	 *
	 * @deprecated Replaced by user::isValidAndEnabled()
	 */
	public function is_Connected(): bool {
		return $this->isValidAndEnabled();
	}

	public function isValidAndEnabled(): bool {
		return (is_numeric($this->id) && $this->login != '' && $this->enable == 1);
	}

	/**
	 * Close all the PHP sessions opened with this account
	 */
	public function closeSessions(): void {
		$sessions = listSession();
		foreach ($sessions as $sessionId => $sessionData) {
			if (isset($sessionData['user_id']) && $sessionData['user_id'] == $this->getId()) {
				deleteSession($sessionId);
			}
		}
	}

	/**
	 * Copy the rights of this user to another one, key by key
	 */
	public function copyRightsTo(user $_to): void {
		$rights = $this->getRights();
		foreach ($rights as $key => $value) {
			$_to->setRights($key, $value);
		}
		$_to->save();
	}

	/**
	 * Vérifie le mot de passe local de ce compte, sans le modifier.
	 */
	public function checkPassword(string $_password): bool {
		return $this->passwordMatch($_password) !== null;
	}

	/**
	 * Empreinte qui correspond au mot de passe : 'native' (password_hash), 'sha512' (ancienne
	 * empreinte, à migrer) ou null.
	 */
	private function passwordMatch(string $_password): ?string {
		$stored = (string) $this->getPassword();
		if (password_verify($_password, $stored)) {
			return 'native';
		}
		return hash_equals($stored, sha512($_password)) ? 'sha512' : null;
	}

	/**
	 * Double authentification activée (option et secret présents).
	 */
	public function hasTwoFactor(): bool {
		return $this->getOptions('twoFactorAuthentification', 0) == 1 && $this->getOptions('twoFactorAuthentificationSecret') != '';
	}

	/**
	 * Code de double authentification exigé à la connexion : depuis l'extérieur seulement pour
	 * la connexion historique, partout si $_everywhere (API REST).
	 */
	public function requiresTwoFactor(bool $_everywhere = false): bool {
		return $this->hasTwoFactor() && ($_everywhere || network::getUserLocation() != 'internal');
	}

	public function validateTwoFactorCode($_code) {
		$google2fa = new Google2FA();
		return $google2fa->verifyKey($this->getOptions('twoFactorAuthentificationSecret'), $_code, 8);
	}

	/*     * **********************Getteur Setteur*************************** */

	public function getId() {
		return $this->id;
	}

	public function getLogin() {
		return $this->login;
	}

	public function getPassword(): string {
		return (string) $this->password;
	}

	public function setId($_id): self {
		$this->_changed = utils::attrChanged($this->_changed, $this->id, $_id);
		$this->id = $_id;
		return $this;
	}

	public function setLogin($_login): self {
		$this->_changed = utils::attrChanged($this->_changed, $this->login, $_login);
		$this->traceChange($this->login, $_login, "User login updated (old login: {$this->login}");
		$this->login = $_login;
		return $this;
	}

	public function setPassword(string $_password): self {
		if ($_password != '') {
			$_password = password_hash($_password, PASSWORD_DEFAULT);
		} else {
			throw new Exception(__('Le mot de passe ne peut pas être vide', __FILE__));
		}
		$this->_changed = utils::attrChanged($this->_changed, $this->password, $_password);
		$this->traceChange($this->password, $_password, "User password updated");
		$this->password = $_password;
		return $this;
	}

	public function getOptions($_key = '', $_default = '') {
		return utils::getJsonAttr($this->options, $_key, $_default);
	}

	public static function registerDeviceLifetime(): int {
		$registerDeviceLifetime = (int) config::byKey('security::registerDeviceLifetime', 'core', 30);
		return $registerDeviceLifetime * 24 * 3600;
	}

	public static function cleanExpiredRegisterDevices(): void {
		$expiration = time() - self::registerDeviceLifetime();
		foreach (self::all() as $user) {
			$registerDevice = $user->getOptions('registerDevice', array());
			if (!is_array($registerDevice)) {
				continue;
			}
			$changed = false;
			foreach ($registerDevice as $key => $value) {
				if (!is_array($value) || !isset($value['datetime']) || strtotime($value['datetime']) < $expiration) {
					unset($registerDevice[$key]);
					$changed = true;
				}
			}
			if ($changed) {
				$user->setOptions('registerDevice', $registerDevice);
				$user->save();
			}
		}
	}

	public static function isValidRegisteredDevice(array $registeredDevices, string $key): bool {
		return isset($registeredDevices[$key])
			&& is_array($registeredDevices[$key])
			&& isset($registeredDevices[$key]['datetime'])
			&& strtotime($registeredDevices[$key]['datetime']) >= time() - self::registerDeviceLifetime();
	}

	// session::changeCredentials gère elle-même la révocation et conserve la session courante.
	public function setOptions($_key, $_value, bool $_revokeWebSessions = true) {
		if ($_revokeWebSessions && $this->getId() && in_array($_key, ['twoFactorAuthentification', 'twoFactorAuthentificationSecret'], true)
			&& (string) $this->getOptions($_key) !== (string) $_value) {
			$this->_revokeWebSessions = true;
		}
		if ($_key == 'registerDevice' && is_array($_value) &&  count($_value) > 20) {
			uasort($_value, function ($a, $b) {
				return strtotime($b['datetime']) - strtotime($a['datetime']);
			});
			$_value = array_slice($_value, 0, 20, true);
		}
		$options = utils::setJsonAttr($this->options, $_key, $_value);
		$this->_changed = utils::attrChanged($this->_changed, $this->options, $options);
		$this->options = $options;
		return $this;
	}

	public function getRights($_key = '', $_default = '') {
		return utils::getJsonAttr($this->rights, $_key, $_default);
	}

	public function setRights($_key, $_value): self {
		$rights = utils::setJsonAttr($this->rights, $_key, $_value);
		$this->_changed = utils::attrChanged($this->_changed, $this->rights, $rights);
		$this->traceChange($this->rights, $rights, "User rights updated");
		$this->rights = $rights;
		return $this;
	}

	public function getEnable() {
		return $this->enable;
	}

	public function setEnable($_enable): self {
		if ($this->getId() && $this->enable == 1 && $_enable != 1) {
			$this->_revokeWebSessions = true;
		}
		$this->_changed = utils::attrChanged($this->_changed, $this->enable, $_enable);
		$this->traceChange($this->enable, $_enable, $_enable == 1 ? "User enabled" : "User disabled");
		$this->enable = $_enable;
		return $this;
	}

	public function getHash(): string {
		return (string) $this->hash;
	}

	public function setHash(string $_hash) {
		if ($_hash == '') {
			return $this->regenerateHash();
		}
		$this->_changed = utils::attrChanged($this->_changed, $this->getHash(), $_hash);

		$this->traceChange($this->getHash(), $_hash, "User hash updated");
		$this->hash = $_hash;
		return $this;
	}

	public function getProfils() {
		return $this->profils;
	}

	public function setProfils($_profils): self {
		$this->_changed = utils::attrChanged($this->_changed, $this->profils, $_profils);
		$this->traceChange($this->profils, $_profils, "User profile updated (old profile: {$this->profils})");
		$this->profils = $_profils;
		return $this;
	}

	private function traceChange($old, $new, string $message): void {
		if ($old != '' && $old != $new) {
			$this->_changes_trace[] = $message;
		}
	}

	public function getChanged() {
		return $this->_changed;
	}

	public function setChanged($_changed): self {
		$this->_changed = $_changed;
		return $this;
	}

	public function sendResetPasswordLink(): void {
		self::raiseForInvalidLogin($this->getLogin());

		if ($this->getEnable() == 0) {
			throw new RuntimeException(__('Utilisateur désactivé', __FILE__));
		}

		$cmdOption = $this->getOptions('notification::cmd');
		if ($cmdOption == '') {
			log::audit(__('Demande de réinitialisation du mot de passe : aucune commande de notification configurée, aucun envoi', __FILE__), [
				'login' => $this->getLogin(),
				'ip' => network::getClientIp(),
			]);
			return;
		}
		$cmd = cmd::byId(str_replace('#', '', $cmdOption));
		if (!is_object($cmd)) {
			log::audit(__('Demande de réinitialisation du mot de passe : commande de notification introuvable, aucun envoi', __FILE__), [
				'login' => $this->getLogin(),
				'ip' => network::getClientIp(),
			]);
			return;
		}
		if ($cmd->getType() != 'action' || $cmd->getSubType() != 'message') {
			log::audit(__('Demande de réinitialisation du mot de passe : la commande de notification n\'est pas une commande message, aucun envoi', __FILE__), [
				'login' => $this->getLogin(),
				'ip' => network::getClientIp(),
				'cmdId' => $cmd->getId(),
			]);
			return;
		}
		try {
			$key = config::genKey();
			cache::set('user::resetPassword::' . $key, $this->getLogin(), 300);
			$link = network::getNetworkAccess() . '/index.php?v=d&rpk=' . $key;
			$cmd->execCmd(array(
				'title' => __('Réinitialisation de votre mot de passe', __FILE__),
				'message' => __('Voici votre lien de réinitialisation de mot de passe (valable 5 minutes) : ', __FILE__) . $link,
			));
			log::audit(__('Demande de réinitialisation du mot de passe : lien envoyé', __FILE__), [
				'login' => $this->getLogin(),
				'ip' => network::getClientIp(),
			]);
		} catch (\Exception $e) {
			log::audit(
				__("Demande de réinitialisation du mot de passe : échec de l'envoi", __FILE__),
				[
					'login' => $this->getLogin(),
					'ip' => network::getClientIp(),
					'exception' => $e->getMessage()
				],
				'warning'
			);
		}
	}

	public static function loginFromResetToken(string $_key): string {
		$cache = cache::byKey('user::resetPassword::' . $_key);
		$login = $cache->getValue();
		if ($login == '') {
			return '';
		}
		if (($cache->getTimestamp() + $cache->getLifetime()) < strtotime('now')) {
			$cache->remove();
			return '';
		}
		return $login;
	}

	public static function resetPasswordFromToken(string $_key, string $_newPassword): bool {
		$login = self::loginFromResetToken($_key);
		if ($login == '') {
			return false;
		}
		self::raiseForInvalidLogin($login);
		$user = self::byLogin($login);
		if (!is_object($user)) {
			cache::byKey('user::resetPassword::' . $_key)->remove();
			return false;
		}
		$user->setPassword($_newPassword)->save();
		cache::byKey('user::resetPassword::' . $_key)->remove();
		return true;
	}
}
