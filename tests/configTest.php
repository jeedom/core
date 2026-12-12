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

use PHPUnit\Framework\TestCase;

class configHookFixture {
	public static $_encryptConfigKey = array('secret');
	public static $calls = array();

	public static function preConfig_sample($_value) {
		return trim($_value);
	}

	public static function postConfig_sample($_value) {
		self::$calls[] = $_value;
	}

	public static function postConfig_secret($_value) {
		self::$calls[] = utils::decrypt($_value);
	}
}

class configTest extends TestCase {
	public function testPostConfigOnlyRunsWhenTheEffectiveValueChanges() {
		$plugin = configHookFixture::class;
		configHookFixture::$calls = array();
		try {
			config::save('sample', 'first', $plugin);
			config::save('sample', ' first ', $plugin);
			config::save('sample', 'second', $plugin);
			$this->assertSame(array('first', 'second'), configHookFixture::$calls);

			configHookFixture::$calls = array();
			config::save('sample', array('level' => 1), $plugin);
			config::save('sample', '{ "level": 1 }', $plugin);
			config::save('sample', array('level' => 2), $plugin);
			$this->assertSame(array('{"level":1}', '{"level":2}'), configHookFixture::$calls);

			configHookFixture::$calls = array();
			config::save('secret', 'one', $plugin);
			config::save('secret', 'one', $plugin);
			config::save('secret', 'two', $plugin);
			$this->assertSame(array('one', 'two'), configHookFixture::$calls);
		} finally {
			config::remove('sample', $plugin);
			config::remove('secret', $plugin);
		}
	}

	public function testMarketSessionIsEncrypted() {
		$this->assertTrue(config::shouldBeEncrypted('market::restSession'));
	}

	public function testSave() {
		echo "\n" . __CLASS__ . '::' . __FUNCTION__ . ' : ';
		config::save('toto', 'toto');
		$this->assertTrue(true);
	}
	
	/**
	* @depends testSave
	*/
	public function testLoad() {
		echo "\n" . __CLASS__ . '::' . __FUNCTION__ . ' : ';
		$this->assertEquals('toto', config::byKey('toto'));
	}
	
	/**
	* @depends testLoad
	*/
	public function testRemove() {
		echo "\n" . __CLASS__ . '::' . __FUNCTION__ . ' : ';
		config::remove('toto');
		$this->assertTrue(config::byKey('toto') == '');
	}
	
	/**
	* @depends testRemove
	*/
	public function testDefault() {
		echo "\n" . __CLASS__ . '::' . __FUNCTION__ . ' : ';
		$this->assertEquals('plop', config::byKey('toto', 'core', 'plop'));
	}
	
}
?>
