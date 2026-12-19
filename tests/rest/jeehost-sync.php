<?php
/** Contrat du cron avec l'API locale et du flux SSE avec les clients. Aucune connexion réseau. */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only.');
require dirname(__DIR__, 2) . '/core/class/jeehost.class.php';
require dirname(__DIR__, 2) . '/core/api/rest/src/EventsController.php';
require dirname(__DIR__, 2) . '/core/api/rest/src/EventFilter.php';

use Jeedom\Api\Rest\EventFilter;

function __($s, $file) { return $s; }
function verify($ok, $what) { if (!$ok) throw new RuntimeException($what); }
foreach (['CURLOPT_CONNECTTIMEOUT', 'CURLOPT_FOLLOWLOCATION', 'CURLOPT_PROXY'] as $i => $option) {
    if (!defined($option)) define($option, $i);
}
class user {
    public function __construct(private string $profile) {}
    public function getProfils() { return $this->profile; }
}
class com_http {
    public static array $responses = [];
    public static array $urls = [];
    private int $code;
    public function __construct($url) { self::$urls[] = $url; }
    public function setHeader($value) {}
    public function setCURLOPT($value) {}
    public function setNoReportError($value) {}
    public function exec($timeout, $attempts) {
        verify($attempts === 1 && count(self::$responses), 'Appel inattendu');
        [$this->code, $response] = array_shift(self::$responses);
        return json_encode($response);
    }
    public function getHttpCode() { return $this->code; }
}
class cache {
    public static array $items = [];
    public function __construct(private string $key) {}
    public static function byKey($key) { return new self($key); }
    public static function set($key, $value) { self::$items[$key] = $value; }
    public function getValue($default) { return self::$items[$this->key] ?? $default; }
}
class message {
    public static array $items = [];
    public static int $added = 0;
    public static function byPluginLogicalId($plugin, $id) { return self::$items[$id] ?? []; }
    public static function add($plugin, $text, $action, $id, $write, $channel, $notify, $level) {
        self::$items[$id] = [$text];
        self::$added++;
    }
    public static function removeAll($plugin, $id) { unset(self::$items[$id]); }
}
class event {
    public static array $events = [];
    public static function add($name, $value) {
        verify($name === 'jeehost::update' && array_keys($value) === ['changes'], 'Diffusion inattendue');
        self::$events[] = $value;
    }
}
class jeedom {
    public static array $events = [];
    public static function event($name, $sync, $tags) { self::$events[] = [$name, $tags]; }
}
function poll($code, $data = null) {
    com_http::$responses[] = [$code, $data];
    jeehost::sync();
    verify(!com_http::$responses, 'Réponse non consommée');
}

putenv('JEEHOST_API_URL=http://127.0.0.1:82/api/v1');
putenv('JEEHOST_API_KEY=fixture');
$apt = ['enabled' => true, 'active' => true, 'frequency' => 'weekly', 'run_overdue' => true, 'lists_overdue' => false];
$frame = ['revision' => 100, 'reset' => true, 'states' => ['apt' => $apt, 'disk' => 92, 'power' => 'mains',
    'services' => ['mqtt' => 'running'], 'reboot' => true, 'restart_recommended' => false],
    'alerts' => array_map(fn($id) => ['id' => $id, 'level' => 'warning'], ['apt.upgrade.overdue', 'disk.full', 'reboot.required']), 'events' => []];
poll(200, $frame);
verify(message::$added === 3 && isset(message::$items['jeehostAptRun']) && !jeedom::$events, 'État initial sans déclenchement');
verify(jeehost::state('services.mqtt') === 'running' && jeehost::state('apt.frequency') === 'weekly', 'Lecture en cache');
poll(204);
verify(str_ends_with(end(com_http::$urls), '/sync?since=100') && count(event::$events) === 1, 'Révision inchangée');
$frame['revision'] = 102;
$frame['reset'] = false;
$frame['states']['power'] = 'battery';
$frame['events'] = [['id' => 102, 'type' => 'power.changed', 'at' => 1234, 'value' => 'battery', 'previous' => 'mains']];
poll(200, $frame);
verify(jeedom::$events[0][0] === 'jeehost_power' && jeedom::$events[0][1]['trigger_value'] === 'battery' && message::$added === 3, 'Changement sans doublon');
poll(200, $frame);
poll(500);
verify(count(jeedom::$events) === 1 && message::$added === 3, 'Révision rejouée ou coupure brève');
poll(200, ['revision' => 108]);
poll(503);
verify(jeehost::state('availability') === 'offline' && jeehost::state('power', '?') === '?' && message::$added === 4, 'Trois échecs consécutifs');
verify(count(jeehost::syncHealth()) === 1 && !jeehost::syncHealth()[0]['state'], 'Santé indisponible');
poll(204);
verify(jeehost::state('availability') === 'online' && count(message::$items) === 3 && count(jeedom::$events) === 3, 'Retour sans changement');
$frame['revision'] = 2;
$frame['reset'] = true;
$frame['events'] = [];
$frame['alerts'] = [];
$frame['states']['disk'] = 55;
$frame['states']['reboot'] = false;
$frame['states']['apt']['run_overdue'] = false;
poll(200, $frame);
verify(!message::$items && count(jeehost::syncHistory()) === 3 && count(jeedom::$events) === 3, 'Reprise complète sans rejouer les événements');
$frame['revision'] = 4;
$frame['reset'] = false;
$frame['events'] = [['id' => 4, 'type' => 'power.changed', 'at' => 1235, 'value' => '#bad#']];
poll(200, $frame);
verify(count(jeedom::$events) === 3, 'Valeur de tag invalide');
com_http::$responses = [[404, null], [200, $apt]];
jeehost::sync();
jeehost::sync();
verify(str_ends_with(end(com_http::$urls), '/host/unattended-upgrades') && isset(message::$items['jeehostAptRun']), 'Compatibilité avec les anciennes versions');
foreach (['admin', 'user', 'restrict'] as $profile) {
    $filter = new EventFilter(new user($profile), ['jeehost::update'], []);
    verify($filter->accepts('jeehost::update', []) === ($profile === 'admin'), 'Filtrage SSE');
}
echo "Synchronisation Jeehost OK\n";
