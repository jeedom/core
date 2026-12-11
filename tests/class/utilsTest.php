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

class utilsClassTest extends TestCase {
	public function getSanitizeHtmlCases() {
		return array(
			// unchanged values
			array("Bonjour l'alarme est ON", "Bonjour l'alarme est ON"),
			array('21°C & éàü', '21°C & éàü'),
			array(12.5, 12.5),
			array(null, null),
			// harmless HTML is kept
			array('ligne1<br/>ligne2', 'ligne1<br>ligne2'),
			array('<b>gras</b> <i class="fas fa-bell"></i> <span style="color:red">rouge</span>', '<b>gras</b> <i class="fas fa-bell"></i> <span style="color:red">rouge</span>'),
			array('<img src="plugins/weather/core/img/sun.png" width="20">', '<img src="plugins/weather/core/img/sun.png" width="20">'),
			array('<a href="https://www.jeedom.com" target="_blank">lien</a>', '<a href="https://www.jeedom.com" target="_blank" rel="noopener noreferrer">lien</a>'),
			array('<font color="red">x</font>', '<font color="red">x</font>'),
			array('a < b', 'a &lt; b'),
			// dangerous content is removed
			array('<script>alert(1)</script>texte', 'texte'),
			array('<img src=x onerror=alert(1)>', '<img src="x">'),
			array('<IMG SRC=x OnErRoR=alert(1)>', '<img src="x">'),
			array('<a href="javascript:alert(1)">x</a>', '<a>x</a>'),
			array('<a href="jav&#x09;ascript:alert(1)">x</a>', '<a>x</a>'),
			array('<img src="data:image/svg+xml;base64,PHN2Zz4=">', '<img>'),
			array('<svg onload=alert(1)>', ''),
			array('<iframe src="https://example.com"></iframe>ok', 'ok'),
			array('<div style="width:expression(alert(1))">x</div>', '<div>x</div>'),
			array('<details open ontoggle=alert(1)>x</details>', 'x'),
			array('<!--<img src=x onerror=alert(1)>-->ok', 'ok'),
			array('<div data-action="remove" id="x">x</div>', '<div>x</div>'),
		);
	}

	/**
	* @dataProvider getSanitizeHtmlCases
	*/
	public function testSanitizeHtml($in, $out) {
		$this->assertSame($out, utils::sanitizeHtml($in));
	}
}
