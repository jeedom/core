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

class planHeader {
	/*     * *************************Attributs****************************** */

	private $id;
	private $name;
	private $image;
	private $configuration;
	private $order = 9999;
	private $_changed = false;

	/*     * ***********************Méthodes statiques*************************** */

	public static function byId($_id) {
		$values = array(
			'id' => $_id,
		);
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM planHeader
		WHERE id=:id';
		return DB::Prepare($sql, $values, DB::FETCH_TYPE_ROW, PDO::FETCH_CLASS, __CLASS__);
	}

	public static function all() {
		$sql = 'SELECT ' . DB::buildField(__CLASS__) . '
		FROM planHeader
		ORDER BY `order`,`name`';
		return DB::Prepare($sql, array(), DB::FETCH_TYPE_ALL, PDO::FETCH_CLASS, __CLASS__);
	}
	
	/**
	 * searchByUse
	 *
	 * @param  mixed $_type
	 * @param  mixed $_id
	 * @return array
	 */
	public static function searchByUse($_type, $_id) {
		$return = array();
		$search = '#' . str_replace('cmd', '', $_type . $_id) . '#';
		$plans = array_merge(plan::byLinkTypeLinkId($_type, $_id), plan::searchByConfiguration($search, 'eqLogic'));
		foreach ($plans as $plan) {
			$planHeader = $plan->getPlanHeader();
			if (!is_object($planHeader)) {
				continue;
			}
			$return[$planHeader->getId()] = $planHeader;
		}
		return $return;
	}

	/*     * *********************Méthodes d'instance************************* */

	public function report($_format = 'pdf', $_parameters = array()) {
		$url = network::getNetworkAccess('internal') . '/index.php?v=d&p=plan';
		$url .= '&plan_id=' . $this->getId();
		$url .= '&report=1';
		if (isset($_parameters['theme']) && $_parameters['theme'] != '') {
			$url .= '&theme=' . $_parameters['theme'];
		}
		if (isset($_parameters['arg']) && trim($_parameters['arg']) != '') {
			$url .= '&' . $_parameters['arg'];
		}
		return report::generate($url, 'plan', $this->getId(), $_format, $_parameters);
	}

	public function copy($_name) {
		$planHeaderCopy = clone $this;
		$planHeaderCopy->setName($_name);
		$planHeaderCopy->setId('');
		$planHeaderCopy->save();
		$plans = (array) $this->getPlan();
		$displays = display::byPlanIds(array_map(static fn ($plan) => (int) $plan->getId(), $plans));
		$copiedIds = [];
		foreach ($plans as $plan) {
			$planCopy = clone $plan;
			$planCopy->setId('');
			$planCopy->setPlanHeader_id($planHeaderCopy->getId());
			$planCopy->save();
			$copiedIds[(int) $plan->getId()] = (int) $planCopy->getId();
			// Les réglages d'affichage (display) suivent l'élément copié.
			$row = $displays[(int) $plan->getId()] ?? null;
			if ($row !== null) {
				display::replaceForPlan((int) $planCopy->getId(), $row->getTargetType(), $row->getTargetId(), array(
					'template' => $row->getTemplate(), 'template_parameters' => $row->getTemplateParameters(),
				));
			}
		}
		if ($this->getConfiguration('layout') === 'grid') {
			$order = [];
			foreach ((array) $this->getConfiguration('gridItemOrder', []) as $id) {
				if (isset($copiedIds[$id])) {
					$order[] = $copiedIds[$id];
				}
			}
			$planHeaderCopy->setConfiguration('gridItemOrder', $order);
			$planHeaderCopy->save();
		}
		$filename1 = 'planHeader' . $this->getId() . '-' . $this->getImage('sha512') . '.' . $this->getImage('type');
		if (file_exists(__DIR__ . '/../../data/plan/' . $filename1)) {
			$filename2 = 'planHeader' . $planHeaderCopy->getId() . '-' . $planHeaderCopy->getImage('sha512') . '.' . $planHeaderCopy->getImage('type');
			copy(__DIR__ . '/../../data/plan/' . $filename1, __DIR__ . '/../../data/plan/' . $filename2);
		}
		return $planHeaderCopy;
	}

	public function preSave() {
		if (trim($this->getName()) == '') {
			throw new Exception(__('Le nom du plan ne peut pas être vide', __FILE__));
		}
		if ($this->getConfiguration('desktopSizeX') == '') {
			$this->setConfiguration('desktopSizeX', 500);
		}
		if ($this->getConfiguration('desktopSizeY') == '') {
			$this->setConfiguration('desktopSizeY', 500);
		}
		if ($this->getConfiguration('backgroundTransparent') == '') {
			$this->setConfiguration('backgroundTransparent', 1);
		}
		if ($this->getConfiguration('backgroundColor') == '') {
			$this->setConfiguration('backgroundColor', '#ffffff');
		}
	}

	public function refresh() {
		DB::refresh($this);
	}

	public function save() {
		DB::save($this);
	}

	/**
	 * Supprime le design avec ses éléments (et leurs réglages d'affichage) et son image de fond.
	 */
	public function remove() {
		foreach ((array) $this->getPlan() as $plan) {
			$plan->remove();
		}
		$this->removeImage();
		jeedom::addRemoveHistory(array('id' => $this->getId(), 'name' => $this->getName(), 'date' => date('Y-m-d H:i:s'), 'type' => 'plan'));
		DB::remove($this);
	}

	/**
	 * Chemin de l'image de fond, ou null sans image (ou avec un type inattendu).
	 */
	public function getImagePath(): ?string {
		if ($this->getImage('sha512') == '' || !in_array($this->getImage('type'), array('png', 'jpg', 'gif'), true)) {
			return null;
		}
		return __DIR__ . '/../../data/plan/planHeader' . (int) $this->getId() . '-'
			. basename((string) $this->getImage('sha512')) . '.' . $this->getImage('type');
	}

	/**
	 * Supprime le fichier de l'image de fond et l'oublie (sans enregistrer le design).
	 */
	public function removeImage(): void {
		$path = $this->getImagePath();
		if ($path !== null && is_file($path)) {
			unlink($path);
		}
		$this->setImage('sha512', '');
	}

	public function displayImage() {
		if ($this->getImage('sha512') == '') {
			return '';
		}
		$size = $this->getImage('size');
		$filename = 'planHeader' . $this->getId() . '-' . $this->getImage('sha512') . '.' . $this->getImage('type');
		$div = '<div id="planHeaderImage" style="';
		$div .= 'z-index: 997;';
		$div .= 'background: url(data/plan/' . $filename . ');';
		$div .= 'background-size: ' . $this->getConfiguration('desktopSizeX') . 'px ' . $this->getConfiguration('desktopSizeY') . 'px;';
		$div .= 'width:' . $this->getConfiguration('desktopSizeX') . 'px;';
		$div .= 'height:' . $this->getConfiguration('desktopSizeY') . 'px;';
		$div .= '" data-sixe_y="' . $size[1] . '" data-sixe_x="' . $size[0] . '"';
		$div .= '></div>';
		return $div;
	}

	public function getPlan() {
		return plan::byPlanHeaderId($this->getId());
	}

	public function getLinkData(&$_data = array('node' => array(), 'link' => array()), $_level = 0, $_drill = 3) {
		if (isset($_data['node']['plan' . $this->getId()])) {
			return;
		}
		$_level++;
		if ($_level > $_drill) {
			return $_data;
		}
		$icon = findCodeIcon($this->getConfiguration('icon', '<i class="fas fa-paint-brush"></i>'));
		$_data['node']['plan' . $this->getId()] = array(
			'id' => 'plan' . $this->getId(),
			'type' => __('Design', __FILE__),
			'name' => substr($this->getName(), 0, 20),
			'icon' => $icon['icon'],
			'fontfamily' => $icon['fontfamily'],
			'fontsize' => '1.5em',
			'fontweight' => ($_level == 1) ? 'bold' : 'normal',
			'texty' => -14,
			'textx' => 0,
			'title' => __('Design :', __FILE__) . ' ' . $this->getName(),
			'url' => 'index.php?v=d&p=plan&plan_id=' . $this->getId(),
		);
	}

	public function hasRight($_right, $_user = null) {
		if ($_user != null) {
			if ($_user->getProfils() == 'admin' || $_user->getProfils() == 'user') {
				return true;
			}
			if (strpos($_user->getRights('plan' . $this->getId()), $_right) !== false) {
				return true;
			}
			return false;
		}
		if (!isConnect()) {
			return false;
		}
		if (isConnect('admin') || isConnect('user')) {
			return true;
		}
		if (strpos($_SESSION['user']->getRights('plan' . $this->getId()), $_right) !== false) {
			return true;
		}
		return false;
	}

	/*     * **********************Getteur Setteur*************************** */

	public function getId() {
		return $this->id;
	}

	public function getName() {
		return $this->name;
	}

	public function getOrder() {
		if ($this->order == '' || !is_numeric($this->order)) {
			return 0;
		}
		return $this->order;
	}

	public function setId($_id) {
		$this->_changed = utils::attrChanged($this->_changed, $this->id, $_id);
		$this->id = $_id;
		return $this;
	}

	public function setName($_name) {
		$_name = trim($_name);
		$this->_changed = utils::attrChanged($this->_changed, $this->name, $_name);
		$this->name = $_name;
		return $this;
	}

	public function setOrder($_order) {
		$this->_changed = utils::attrChanged($this->_changed, $this->order, $_order);
		$this->order = $_order;
		return $this;
	}

	public function getImage($_key = '', $_default = '') {
		return utils::getJsonAttr($this->image, $_key, $_default);
	}

	public function setImage($_key, $_value) {
		$image = utils::setJsonAttr($this->image, $_key, $_value);
		$this->_changed = utils::attrChanged($this->_changed, $this->image, $image);
		$this->image = $image;
		return $this;
	}

	public function getConfiguration($_key = '', $_default = '') {
		return utils::getJsonAttr($this->configuration, $_key, $_default);
	}

	public function setConfiguration($_key, $_value) {
		if ($_key == 'accessCode' && $_value != '' && !is_sha512($_value)) {
			$_value = sha512($_value);
		}
		$configuration = utils::setJsonAttr($this->configuration, $_key, $_value);
		$this->_changed = utils::attrChanged($this->_changed, $this->configuration, $configuration);
		$this->configuration = $configuration;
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
