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

class message {
	public const LEVELS = ['info', 'warning', 'error'];

	/*     * *************************Attributs****************************** */

	private $id;
	private $date;
	private $logicalId;
	private $plugin;
	private $message;
	private $action;
	private $_changed = false;
	private $occurrences;
	private $level = 'info';
	private $read = 0;

	/*     * ***********************Methode static*************************** */
	/**
	 *
	 * @param string $_type
	 * @param string $_message
	 * @param string $_action
	 * @param string $_logicalId
	 * @param bool $_writeMessage
	 * @param string|null $_channel
	 * @param bool $_notifySystem Whether the message can trigger system notifications
	 * @param string $_level Message severity shown in the notification center (self::LEVELS).
	 *   Correspondance dans le core : `error` pour les journaux error et au-delà (log::add), les alertes
	 *   danger, la batterie danger, les expressions de scénario invalides et la désactivation d'un
	 *   équipement ; `warning` pour les alertes warning, la batterie warning, le timeout d'équipement,
	 *   le heartbeat et les crons de plugin bloqués ; `info` pour le reste.
	 */
	public static function add($_type, $_message, $_action = '', $_logicalId = '', $_writeMessage = true, $_channel = null, bool $_notifySystem = true, string $_level = 'info') {
		if (is_array($_message)) $_message = json_encode($_message, JSON_PRETTY_PRINT);
		$message = (new message())
			->setPlugin(secureXSS($_type))
			->setMessage(secureXSS($_message))
			->setAction(secureXSS($_action))
			->setDate(date('Y-m-d H:i:s'))
			->setLevel($_level)
			->setLogicalId(secureXSS($_logicalId));
		$message->save($_writeMessage, $_channel, $_notifySystem);
	}

	public static function sendNotification(string $type, string $message): void {
		static $sending = false;
		// Une commande de notification peut elle-même ajouter un message ou une erreur au journal.
		if ($sending) {
			return;
		}
		$settings = config::notificationSettings();
		if ($settings['destinations'] === [] || !in_array($type, $settings['types'], true)) {
			return;
		}
		$name = config::byKey('name', 'core', 'JEEDOM');
		$options = ['title' => '[' . $name . '] : ' . $message, 'message' => $name . ' : ' . $message];
		$sending = true;
		try {
			foreach ($settings['destinations'] as $id) {
				try {
					$command = cmd::byId($id);
					if (is_object($command) && $command->getType() === 'action' && $command->getSubType() === 'message') {
						$command->execCmd($options);
					}
				} catch (Throwable $e) {
					log::add('jeedomAlert', 'error', __('Erreur lors de l’envoi de la notification vers la commande', __FILE__)
						. ' #' . $id . '# : ' . log::exception($e));
				}
			}
		} finally {
			$sending = false;
		}
	}

	public static function removeAll($_plugin = '', $_logicalId = '', $_search = false) {
		$values = array();
		$sql = 'DELETE FROM message';
		if ($_plugin != '') {
			$values['plugin'] = $_plugin;
			$sql .= ' WHERE plugin=:plugin';
			if ($_logicalId != '') {
				if ($_search) {
					$values['logicalId'] = '%' . $_logicalId . '%';
					$sql .= ' AND logicalId LIKE :logicalId';
				} else {
					$values['logicalId'] = $_logicalId;
					$sql .= ' AND logicalId=:logicalId';
				}
			}
		}
		DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW);
		event::add('message::refreshMessageNumber');
		return true;
	}

	public static function nbMessage() {
		$sql = 'SELECT count(*)
		FROM message';
		$count = DB::Prepare($sql, array(), DB::FETCH_TYPE_ROW);
		return $count['count(*)'];
	}

	public static function counts(): array {
		$counts = DB::Prepare('SELECT COUNT(*) AS total, COUNT(CASE WHEN `read` = 0 THEN 1 END) AS unread FROM message',
			[], DB::FETCH_TYPE_ROW);
		return ['count' => (int) $counts['total'], 'unread' => (int) $counts['unread']];
	}

	public static function markAllRead(string $_plugin = ''): void {
		$sql = 'UPDATE message SET `read` = 1 WHERE `read` = 0';
		$values = [];
		if ($_plugin !== '') {
			$sql .= ' AND plugin = :plugin';
			$values['plugin'] = $_plugin;
		}
		DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW);
		event::add('message::refreshMessageNumber');
	}

	public function markRead(): void {
		DB::Prepare('UPDATE message SET `read` = 1 WHERE id = :id', ['id' => $this->getId()], DB::FETCH_TYPE_ROW);
		$this->read = 1;
		event::add('message::refreshMessageNumber');
	}

	public static function byId($_id) {
		$values = array(
			'id' => $_id,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM message
		WHERE id=:id';
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW, PDO::FETCH_CLASS, __CLASS__);
	}

	public static function byPluginLogicalId($_plugin, $_logicalId) {
		$values = array(
			'logicalId' => $_logicalId,
			'plugin' => $_plugin,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM message
		WHERE logicalId=:logicalId
		AND plugin=:plugin';
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}

	public static function removeByPluginLogicalId($_plugin, $_logicalId) {
		$values = array(
			'logicalId' => $_logicalId,
			'plugin' => $_plugin,
		);
		$sql = 'DELETE FROM message
		WHERE logicalId=:logicalId
		AND plugin=:plugin';
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW);
	}

	public static function byPlugin($_plugin) {
		$values = array(
			'plugin' => $_plugin,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM message
		WHERE plugin=:plugin
		ORDER BY date DESC';
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}

	public static function listPlugin() {
		$sql = 'SELECT DISTINCT(plugin)
		FROM message';
		return DB::Prepare($sql, array(), DB::FETCH_TYPE_ALL);
	}

	public static function all() {
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM message
		ORDER BY date DESC
		LIMIT 500';
		return DB::Prepare($sql, array(), DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}

	/**
	 * Messages du centre de notifications (API REST) : non lus d'abord, puis du plus récent au plus ancien.
	 * Sans $_limit, tous les messages correspondant aux filtres sont renvoyés.
	 */
	public static function notificationList(string $_plugin = '', ?string $_level = null, ?bool $_read = null, ?int $_limit = null, int $_offset = 0): array {
		[$where, $values] = self::notificationFilters($_plugin, $_level, $_read);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . ' FROM message' . $where . ' ORDER BY `read` ASC, date DESC, id DESC';
		if ($_limit !== null || $_offset > 0) {
			$sql .= ' LIMIT ' . max(0, $_offset) . ', ' . ($_limit === null ? PHP_INT_MAX : max(0, $_limit));
		}
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}

	public static function notificationCount(string $_plugin = '', ?string $_level = null, ?bool $_read = null): int {
		[$where, $values] = self::notificationFilters($_plugin, $_level, $_read);
		$count = DB::Prepare('SELECT COUNT(*) AS total FROM message' . $where, $values, DB::FETCH_TYPE_ROW);
		return (int) $count['total'];
	}

	/** @return array{0: string, 1: array<string, mixed>} */
	private static function notificationFilters(string $_plugin, ?string $_level, ?bool $_read): array {
		$filters = [];
		$values = [];
		if ($_plugin !== '') {
			$filters[] = 'plugin = :plugin';
			$values['plugin'] = $_plugin;
		}
		if ($_level !== null) {
			$filters[] = '`level` = :level';
			$values['level'] = $_level;
		}
		if ($_read !== null) {
			$filters[] = '`read` = :read';
			$values['read'] = (int) $_read;
		}
		return [$filters === [] ? '' : ' WHERE ' . implode(' AND ', $filters), $values];
	}

	/*     * *********************Methode d'instance************************* */

	public function save($_writeMessage = true, $_channel = null, bool $_notifySystem = true) {
		if ($this->getMessage() == '') {
			return;
		}
		$values = ['plugin' => $this->getPlugin()];
		if ($this->getLogicalId() == '' || $this->getLogicalId() == 'newUpdate') {
			$this->setLogicalId($this->getPlugin() . '::' . config::genKey());
			$match = 'message = :message';
			$values['message'] = $this->getMessage();
		} else {
			$match = 'logicalId = :logicalId';
			$values['logicalId'] = $this->getLogicalId();
		}
		$existing = DB::Prepare('SELECT id, level, `read` FROM message WHERE plugin = :plugin AND ' . $match . ' ORDER BY id LIMIT 1',
			$values, DB::FETCH_TYPE_ROW);
		if (is_array($existing)) {
			$values = ['id' => $existing['id'], 'date' => $this->getDate()];
			$sql = 'UPDATE message SET date = :date, occurrences = IFNULL(occurrences, 1) + 1';
			if ($_writeMessage) {
				$sql .= ', level = :level, `read` = 0';
				$values['level'] = $this->getLevel();
			}
			DB::Prepare($sql . ' WHERE id = :id', $values, DB::FETCH_TYPE_ROW);
			if ($_writeMessage && ((bool) $existing['read'] || $existing['level'] !== $this->getLevel())) {
				event::add('message::refreshMessageNumber');
			}
			return;
		}
		if ($_writeMessage) {
			DB::save($this);
			if ($_notifySystem) {
				self::sendNotification('system', htmlspecialchars_decode($this->getMessage(), ENT_QUOTES | ENT_HTML5));
			}
			$configKey = ($_channel == null) ? 'actionOnMessage' : 'actionOnMessage' . $_channel;
			$actions = config::byKey($configKey);
			if (!is_array($actions) || count($actions) == 0) {
				$actions = config::byKey('actionOnMessage');
			}
			if (is_array($actions) && count($actions) > 0) {
				$params = array(
					'#plugin#' => $this->getPlugin(),
					'#subject#' => htmlspecialchars_decode($this->getMessage(), ENT_QUOTES | ENT_HTML5),
					'#message#' => htmlspecialchars_decode($this->getMessage(), ENT_QUOTES | ENT_HTML5),
				);
				foreach ($actions as $action) {
					$options = array();
					if (isset($action['options'])) {
						$options = $action['options'];
					}
					if (count($options) > 0) {
						foreach ($options as &$value) {
							$value = str_replace(array_keys($params), $params, $value);
						}
					}
					scenarioExpression::createAndExec('action', $action['cmd'], $options);
				}
			}
			event::add('notify', array('title' => __('Message de', __FILE__) . ' ' . ' ' . $this->getPlugin(), 'message' => $this->getMessage(true), 'category' => 'message'));
			event::add('message::refreshMessageNumber');
		}
		return true;
	}

	public function remove() {
		DB::remove($this);
		event::add('message::refreshMessageNumber');
	}

	/*     * **********************Getteur Setteur*************************** */
	public function toArray() {
		$return = utils::o2a($this, true);
		$return['message'] = $this->getMessage(true);
		$return['action'] = $this->getAction(true);
		return $return;
	}

	public function getId() {
		return $this->id;
	}

	public function getDate() {
		return $this->date;
	}

	public function getPlugin() {
		return $this->plugin;
	}

	private static function formatForDisplay($_text) {
		$display = html_entity_decode(
			str_replace('&apos;', '&#039;', (string) $_text),
			ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401,
			'UTF-8'
		);
		// During an upgrade, the previous Core may already have loaded utils.
		if (!method_exists('utils', 'sanitizeHtml')) {
			return htmlspecialchars($display, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
		}
		return utils::sanitizeHtml($display, array('i', 'a'));
	}

	public function getMessage($display = false) {
		return $display === true ? self::formatForDisplay($this->message) : $this->message;
	}

	public function getAction($display = false) {
		return $display === true ? self::formatForDisplay($this->action) : $this->action;
	}

	public function getOccurrences() {
		return $this->occurrences;
	}

	public function getLevel(): string {
		return $this->level;
	}

	public function setLevel(string $_level): self {
		$_level = in_array($_level, self::LEVELS, true) ? $_level : 'info';
		$this->_changed = utils::attrChanged($this->_changed, $this->level, $_level);
		$this->level = $_level;
		return $this;
	}

	public function isRead(): bool {
		return $this->getRead() === 1;
	}

	public function getRead(): int {
		return (int) $this->read;
	}

	public function setId($_id) {
		$this->_changed = utils::attrChanged($this->_changed, $this->id, $_id);
		$this->id = $_id;
		return $this;
	}

	public function setDate($_date) {
		$this->_changed = utils::attrChanged($this->_changed, $this->date, $_date);
		$this->date = $_date;
		return $this;
	}

	public function setPlugin($_plugin) {
		$this->_changed = utils::attrChanged($this->_changed, $this->plugin, $_plugin);
		$this->plugin = $_plugin;
		return $this;
	}

	public function setMessage($_message) {
		$this->_changed = utils::attrChanged($this->_changed, $this->message, $_message);
		$this->message = $_message;
		return $this;
	}

	public function setAction($_action) {
		$this->_changed = utils::attrChanged($this->_changed, $this->action, $_action);
		$this->action = $_action;
		return $this;
	}

	public function getLogicalId() {
		return $this->logicalId;
	}

	public function setLogicalId($_logicalId) {
		$_logicalId = substr($_logicalId,0,126);
		$this->_changed = utils::attrChanged($this->_changed, $this->logicalId, $_logicalId);
		$this->logicalId = $_logicalId;
		return $this;
	}

	public function getChanged() {
		return $this->_changed;
	}

	public function setChanged($_changed) {
		$this->_changed = $_changed;
		return $this;
	}
}
