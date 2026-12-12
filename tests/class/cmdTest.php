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

class cmdTest extends TestCase
{
    public function testStringWidgetKeepsTextSeparateFromDisplayHtml()
    {
        $cmd = new class extends cmd {
            public function execCmd($_options = null, $_sendNodeJsEvent = false, $_quote = false)
            {
                return "L'eau < 50 %\r\nC:\\test #valueDate#";
            }

            public function getCache($_key = '', $_default = '')
            {
                return $_default;
            }

            public function getWidgetTemplateCode($_version = 'dashboard', $_clean = true, $_widgetName = '')
            {
                return ['template' => '[#value_json#, #state_json#]', 'isCoreWidget' => false];
            }
        };
        $cmd->setType('info')->setSubType('string');
        $json = $cmd->toHtml();
        self::assertFalse(strpos($json, '<'));
        self::assertSame([$cmd->execCmd(), "L&apos;eau &lt; 50 %<br/>C:\\test #valueDate#"], json_decode($json, true));
    }

    public function testFormatValueNumericRoundWithNonNumericCalculResult()
    {
        $cmd = new cmd();
        $cmd->setType('info');
        $cmd->setSubType('numeric');
        $cmd->setConfiguration('historizeRound', 1);
        $cmd->setConfiguration('calculValueOffset', '#value# * 2 ~ \'mm\'');

        $actualResult = $cmd->formatValue('1,2');

        self::assertSame(2.4, $actualResult);
    }
}
