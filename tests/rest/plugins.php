<?php
/** Standalone REST integration suite: real Slim routes/Auth/JSON, isolated native services. */
if (PHP_SAPI !== 'cli') throw new RuntimeException('Run directly with php tests/rest/plugins.php.');
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/operations-fixtures.php';

use Jeedom\Api\Rest\App;
use Slim\Psr7\Factory\ServerRequestFactory;

$testRoot = sys_get_temp_dir() . '/jeedom-plugin-rest-' . bin2hex(random_bytes(8));
mkdir($testRoot);
loadMaintenanceLocks($testRoot);
register_shutdown_function(static function () use ($testRoot): void {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    rmdir($testRoot);
});
class config extends FixtureMcpConfig {
    public static array $values = ['core' => ['name' => 'Maison', 'enableQueue' => 1]];
    public static function byKey($key, $plugin = 'core', $default = '', $refresh = false) { return self::$values[$plugin][$key] ?? $default; }
    public static function byKeys($keys, $plugin = 'core', $default = '') {
        return array_replace(array_fill_keys($keys, $default), array_intersect_key(self::$values[$plugin] ?? [], array_flip($keys)));
    }
    public static function shouldBeEncrypted(string $key, string $plugin = 'core'): bool { return false; }
    public static function save($key, $value, $plugin = 'core') { self::$values[$plugin][$key] = $value; }
}
class user {
    public static bool $enabled = true;
    public static array $options = [];
    private ?int $enable = null;
    public function __construct(private int $id) {}
    public static function isBan(): bool { return false; }
    public static function byId($id) { return in_array($id, [1, 2, 3, 4], true) ? new self($id) : null; }
    public static function byProfils($profile, $enabled) { return [new self(1)]; }
    public static function byLogin($login) {
        foreach ([3, 4] as $id) if ((new self($id))->getLogin() === $login) return new self($id);
        return null;
    }
    public function getId() { return $this->id; }
    public function getLogin() {
        $daemon = [3 => 'fixture', 4 => 'without-handler'][$this->id] ?? null;
        return $daemon === null ? 'fixture-' . $this->id : '__rest_daemon_' . substr(hash('sha256', $daemon), 0, 30);
    }
    public function getProfils() { return $this->id === 1 ? 'admin' : 'user'; }
    public function getEnable() { return $this->enable ?? (self::$enabled ? 1 : 0); }
    public function isValidAndEnabled() { return $this->getEnable() === 1; }
    public function setEnable(int $enable): void { $this->enable = $enable; }
    public function getOptions($key, $default = '') { return self::$options[$key] ?? $default; }
    public function hasTwoFactor(): bool { return false; }
    public function save(): void {}
}
class jeedom {
    public static function apiModeResult(string $mode): bool { return $mode === 'enable'; }
    public static function version() { return trim(file_get_contents(dirname(__DIR__, 2) . '/core/config/version')); }
    public static function getDocUrl(...$args) { return 'https://doc.jeedom.com/changelog'; }
    public static function getHardwareName() { return 'docker'; }
    public static function getTmpFolder($name) { global $testRoot; $path = $testRoot . '/' . $name; if (!is_dir($path)) mkdir($path); return $path; }
}
class system {
    public static function getOsVersion() { return '13'; }
    public static function getDistrib() { return 'debian'; }
}
class log { public static function add(...$args) {} public static function audit(...$args) {} }
class network { public static function getUserLocation() { return 'internal'; } }
class eqLogic {}
class fixture extends eqLogic {
    public static array $messages = [];
    public static function handleDaemonMessages(array $messages): void { self::$messages[] = $messages; }
}
function getClientIp(): string { return $GLOBALS['_JEEDOM_REST_CLIENT_IP'] ?? ''; }
defineRestOperationsFixture('plugin', <<<'PHP'
    public static int $dependencyInstalls = 0;
    public static string $dependencyState = 'ok';
    public static array $daemon = ['state' => 'nok', 'launchable' => 'ok', 'launchable_message' => '', 'auto' => 1, 'log' => 'fixture', 'last_launch' => '2026-11-08'];
    public static function getPluginPath($id) { return jeedom::getTmpFolder('plugins') . '/' . $id; }
    public static function getPathById($id) { return self::getPluginPath($id) . '/plugin_info/info.json'; }
    public static array $byIdRequests = [];
    public static function byId($id, $full = false) { self::$byIdRequests[] = $id; if (!is_file(self::getPathById($id))) throw new RuntimeException('Absent'); return new self($id, $full); }
    public static function listPlugin(...$args) { return [self::byId('fixture')]; }
    public function __construct(private string $id, private bool $full = false) {}
    public function getId() { return $this->id; }
    public function getName() { return 'Plugin de recette'; }
    public function getCategory() { return 'energy'; }
    public function isActive() { return config::byKey('active', $this->id, 0); }
    public function setIsEnable($state, $_force = false, $_foreground = false, bool $_guided = false) {
        config::save('active', $state, $this->id);
        config::save('guidedActivationPending', (bool) $state && $_guided, $this->id);
    }
    public function isGuidedActivationPending(): bool { return config::byKey('guidedActivationPending', $this->id, false); }
    public function finishGuidedActivation(): void { config::save('guidedActivationPending', false, $this->id); }
    public function getPathImgIcon() { return is_file(self::getPluginPath($this->id) . '/plugin_info/icon.png') ? 'plugins/' . $this->id . '/plugin_info/icon.png' : 'core/img/no-image-plugin.png'; }
    public function getDescription() { return '<b>Description</b>'; }
    public function getAuthor() { return 'Développeur'; }
    public function getLicense() { return 'AGPL'; }
    public function getRequire() { return '4.4'; }
    public function getRequireOsVersion() { return '12'; }
    public function getPathToConfigurationById() { return ''; }
    public function getHasDependency() { return 1; }
    public function getMaxDependancyInstallTime() { return 20; }
    public function getHasOwnDeamon() { return 1; }
    public function getUsedSpace() { return $this->full ? 1234 : null; }
    public function getInstallation() { return '<p>Installation</p>'; }
    public function getDocumentation() { return 'https://doc.example.org/'; }
    public function getDocumentation_beta() { return ''; }
    public function getChangelog() { return 'javascript:alert(1)'; }
    public function getChangelog_beta() { return ''; }
    public function getIssue() { return 'https://user:secret@example.org/'; }
    public function getFunctionality() { return ['cron' => ['exists' => 1, 'controlable' => 1], 'health' => ['exists' => 1, 'controlable' => 0]]; }
    public function getLogList() { return ['fixture', '../secret', '/etc/passwd']; }
    public function dependancy_info() { return ['state' => self::$dependencyInstalls ? 'in_progress' : self::$dependencyState, 'log' => 'fixture_dep', 'auto' => config::byKey('dependancyAutoMode', $this->id, 1), 'progression' => 42, 'progressLabel' => self::$dependencyInstalls ? 'Attente du verrou APT' : null, 'duration' => 2]; }
    public function dependancy_install($_force = false, $_foreground = false, ?bool $_forcePackages = null) {
        check($_force && $_forcePackages === false, 'REST retries must bypass only the plugin cooldown, without forcing package reinstallation');
        if (self::$dependencyInstalls) throw new RuntimeException('Déjà en cours', 409);
        self::$dependencyInstalls++;
    }
    public function dependancy_changeAutoMode($auto) { config::save('dependancyAutoMode', $auto, $this->id); }
    public function deamon_info() { return self::$daemon; }
    public function deamon_start($force) { self::$daemon['state'] = 'ok'; }
    public function deamon_stop() { self::$daemon['state'] = 'nok'; }
    public function deamon_changeAutoMode($auto) { self::$daemon['auto'] = $auto; }
    public function getCommunityPost() { return ['url' => 'https://community.jeedom.com/new-topic?body=fixture', 'plugin' => $this->getName()]; }
PHP, ["dirname(__DIR__, 2) . '/data/daemon-sessions/'" => "jeedom::getTmpFolder('daemon-sessions') . '/'"]);
defineRestOperationsFixture('update', <<<'PHP'
    public static function listRepo() {
        $fields = [
            'github' => ['user' => ['name' => 'Utilisateur', 'type' => 'input'], 'repository' => ['name' => 'Dépôt', 'type' => 'input'], 'token' => ['name' => 'Token', 'type' => 'input'], 'version' => ['name' => 'Branche', 'type' => 'input', 'default' => 'master']],
            'url' => ['url' => ['name' => 'URL', 'type' => 'input']],
            'file' => ['path' => ['name' => 'Archive', 'type' => 'file']],
        ];
        $repos = [];
        foreach ($fields as $id => $parameters) $repos[$id] = ['name' => $id, 'scope' => ['plugin' => true], 'configuration' => ['parameters_for_add' => $parameters]];
        $repos['samba'] = ['name' => 'Samba', 'scope' => ['plugin' => false, 'backup' => true]];
        $repos['market'] = ['name' => 'Market', 'scope' => ['plugin' => true]];
        return $repos;
    }
    public static array $items = [];
    public static int $installs = 0;
    public static bool $fail = false;
    public static $duringInstall = null;
    private array $values = ['id' => 0, 'type' => 'plugin', 'logicalId' => '', 'source' => 'market', 'name' => ''];
    private array $configuration = [];
    public static function byTypeAndLogicalId($type, $id) { return self::$items[$id] ?? null; }
    public function __call($method, $args) { $key = lcfirst(substr($method, 3)); if (str_starts_with($method, 'set')) $this->values[$key] = $args[0]; else return $this->values[$key] ?? ''; }
    public function getConfiguration($key, $default = '') { return $this->configuration[$key] ?? $default; }
    public function setConfiguration($key, $value) { $this->configuration[$key] = $value; }
    public function save() { $this->values['id'] = $this->values['id'] ?: count(self::$items) + 1; self::$items[$this->values['logicalId']] = $this; }
    public function remove() { unset(self::$items[$this->values['logicalId']]); }
    public function deleteObjet() { if (!$this->values['id']) throw new RuntimeException('Update record must be saved'); unlink(plugin::getPathById($this->values['logicalId'])); $this->remove(); }
    public function doUpdate() {
        self::$installs++;
        if (self::$duringInstall) (self::$duringInstall)();
        if (self::$fail) throw new RuntimeException('Téléchargement refusé https://market.example.org/?password=secret&username=fixture&other=ok');
        manifest($this->values['logicalId']);
        config::save('active', 1, $this->values['logicalId']);
        $this->values['localVersion'] = '2026-11-08';
    }
PHP);
class repo_market {
    public static int $reads = 0;
    public static bool $connected = true;
    public static int $synchronizations = 0;
    public static bool $revoked = true;
    public static int $catalogError = 0;
    public static ?string $connectionReason = null;
    public static function catalogPage(string $name, int $offset): array {
        if (self::$catalogError) throw new RuntimeException('Remote error', self::$catalogError);
        return ['items' => [['id' => 123, 'pluginId' => 'newplugin', 'name' => $name,
            'summary' => 'Éclairage', 'cost' => 4.99, 'canInstall' => self::$connected]], 'nextOffset' => $offset + 12];
    }
    public static function isConnected(): bool { return self::$connected; }
    public static function connectionStatus(): array {
        $status = ['connected' => self::$connected, 'login' => 'fixture'];
        return self::$connectionReason === null ? $status : $status + ['reason' => self::$connectionReason];
    }
    public static function synchronize(): void { self::$synchronizations++; }
    public static function disconnect(): array {
        self::$connected = false;
        return self::connectionStatus() + ['revoked' => self::$revoked];
    }
    public static bool $purchase = true;
    public static array $allowed = ['stable', 'beta'];
    public static int $published = 1;
    public static string $minimum = '4.4';
    public static array $parameters = [];
    public static array $hardware = [];
    public static string $type = 'plugin';
    public static string $logicalId = 'newplugin';
    public static function byId($id) { self::$reads++; if ($id !== 123) throw new RuntimeException('Plugin absent', 404); return new self(); }
    public function getId() { return 123; }
    public function getType() { return self::$type; }
    public function getLogicalId() { return self::$logicalId; }
    public function getName() { return 'Nouveau plugin'; }
    public function getPurchase() { return self::$purchase; }
    public function getAllowVersion() { return self::$allowed; }
    public function getStatus($version) { return self::$published; }
    public function getMinJeedomVersion() { return self::$minimum; }
    public function getParameters($key) { return self::$parameters[$key] ?? ''; }
    public function getHardwareCompatibility() { return self::$hardware; }
    public function getDatetime($version) { return '2026-11-08'; }
}
class queue {
    public static array $items = [];
    public static array $dispatches = [];
    public static bool $failDispatch = false;
    private int $id = 0;
    private string $class;
    private string $function;
    public string $state = 'stop';
    public bool $running = false;
    public array $arguments = [];
    public function __call($method, $args) {}
    public function setClass($class) { $this->class = $class; }
    public function getClass() { return $this->class; }
    public function setFunction($function) { $this->function = $function; }
    public function getFunction() { return $this->function; }
    public static function all() { return self::$items; }
    public function setArguments($args) { $this->arguments = $args; }
    public function save() { $this->id = count(self::$items) + 1; self::$items[$this->id] = $this; }
    public function start() { $this->state = 'starting'; }
    public static function runNext(string $queueId): void {
        self::$dispatches[] = $queueId;
        if (self::$failDispatch) throw new RuntimeException('Worker unavailable');
    }
    public function getId() { return $this->id; }
    public static function byId($id) { return self::$items[$id] ?? null; }
    public function getState() { return $this->state; }
    public function running() { return $this->running; }
}
function manifest($id) { $path = plugin::getPathById($id); if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true); file_put_contents($path, json_encode(['id' => $id])); }
class utils {
    public static function writeFileAtomic(string $path, string $contents, int $mode): void {
        if (file_put_contents($path, $contents) !== strlen($contents) || !chmod($path, $mode)) {
            throw new RuntimeException('Cannot write fixture file');
        }
    }
    public static function encrypt($value) { return base64_encode(openssl_encrypt($value, 'aes-256-cbc', str_repeat('k', 32), OPENSSL_RAW_DATA, str_repeat('i', 16))); }
    public static function decrypt($value) { return openssl_decrypt(base64_decode($value), 'aes-256-cbc', str_repeat('k', 32), OPENSSL_RAW_DATA, str_repeat('i', 16)); }
}
require dirname(__DIR__, 2) . '/core/class/pluginRepository.class.php';
manifest('fixture');
$app = App::create();
$checks = 0;
function check($condition, $message) { global $checks; $checks++; if (!$condition) throw new RuntimeException($message); }
function call($method, $path, $status = 200, $body = null, $token = 'admin', $headers = [], $cookies = [], $files = [], $peer = '127.0.0.1') {
    global $app;
    $request = (new ServerRequestFactory())->createServerRequest($method, 'https://localhost/api/v1' . $path, ['REMOTE_ADDR' => $peer]);
    $query = parse_url($path, PHP_URL_QUERY); if ($query) { parse_str($query, $params); $request = $request->withQueryParams($params); }
    if ($body !== null) { $request->getBody()->write(json_encode($body)); $request = $request->withHeader('Content-Type', 'application/json'); }
    if ($token !== null) $request = $request->withHeader('Authorization', 'Bearer ' . fixtureRestToken($token));
    if ($files) $request = $request->withUploadedFiles($files);
    foreach ($headers as $name => $value) $request = $request->withHeader($name, $value);
    $response = $app->handle($request->withCookieParams($cookies));
    $raw = (string) $response->getBody();
    check($response->getStatusCode() === $status, "$method $path: expected $status, got " . $response->getStatusCode() . ': ' . $raw);
    check(!isset($GLOBALS['_USER_GLOBAL']), 'REST user leaked between requests');
    if (in_array($response->getHeaderLine('Content-Type'), ['image/png', 'text/javascript'], true)) return $raw;
    return $raw !== '' ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
}
function runJob($operation) {
    $queue = queue::byId(plugin::latestInstallation($operation['pluginId'])['queueId']);
    $queue->state = 'run'; $queue->running = true;
    $worker = [$queue->getClass(), $queue->getFunction()];
    $worker(...$queue->arguments);
    $queue->running = false; unset(queue::$items[$queue->getId()]);
}
$key = ['Idempotency-Key' => 'request-key-00000001'];
config::save('active', 1, 'fixture');
config::save('active', 1, 'without-handler');
$messages = ['messages' => ['kitchen' => ['value' => 2], '0' => ['value' => false]]];
call('POST', '/plugins/fixture/daemon/messages', 204, $messages, token: 'daemon-fixture');
call('POST', '/plugins/fixture/daemon/messages', 422, ['messages' => 'invalid'], token: 'daemon-fixture');
call('POST', '/plugins/fixture/daemon/messages', 403, $messages);
call('POST', '/plugins/fixture/daemon/messages', 401, $messages, token: null);
call('POST', '/plugins/fixture/daemon/messages', 403, $messages, token: 'daemon-without-handler');
call('POST', '/plugins/fixture/daemon/messages', 403, $messages, token: 'daemon-fixture', peer: '192.0.2.20');
call('POST', '/plugins/without-handler/daemon/messages', 404, $messages, token: 'daemon-without-handler');
check(fixture::$messages === [$messages['messages']], 'Only the authorized plugin daemon may deliver its message batch');
// Accès REST du démon : chaque lancement reçoit un jeton neuf, même après désactivation/réactivation ou rotation.
$daemonToken = static fn (string $path): string => json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)['refreshToken'];
$credential = plugin::daemonCredentialFile('fixture');
check(dirname($credential) === jeedom::getTmpFolder('daemon-sessions') && (fileperms($credential) & 0777) === 0600, 'Daemon credential written outside the private store');
$firstToken = $daemonToken($credential);
check(array_column(session::$daemonSessions, 'refreshToken') === [$firstToken] && array_values(session::$daemonSessions)[0]['scope'] === 'fixture'
    && array_values(session::$daemonSessions)[0]['userId'] === 3, 'Daemon credential not bound to its local session');
config::save('active', 0, 'fixture');
plugin::revokeDaemonSession('fixture'); // effet de config::save('active', 0) natif
check(!is_file($credential) && session::$daemonSessions === [], 'Disabling a plugin must revoke its daemon access');
try { plugin::daemonCredentialFile('fixture'); check(false, 'An inactive plugin must not receive daemon credentials'); } catch (DomainException) { $checks++; }
config::save('active', 1, 'fixture');
$credential = plugin::daemonCredentialFile('fixture');
$secondToken = $daemonToken($credential);
check($secondToken !== $firstToken && array_column(session::$daemonSessions, 'refreshToken') === [$secondToken], 'Restart after reactivation must restore daemon access');
// Redémarrage après une rotation par refresh que le fichier ne reflète pas : identifiants neufs, ancienne session révoquée.
$thirdToken = $daemonToken(plugin::daemonCredentialFile('fixture'));
check($thirdToken !== $secondToken && array_column(session::$daemonSessions, 'refreshToken') === [$thirdToken], 'Each daemon start must replace the previous session');
unlink($credential);
check(is_file(plugin::daemonCredentialFile('fixture')) && count(session::$daemonSessions) === 1, 'A missing credential file must be recreated');
call('POST', '/plugins/fixture/daemon/session', 403, token: 'member');
$before = $daemonToken($credential);
call('POST', '/plugins/fixture/daemon/session', 204);
check($daemonToken($credential) !== $before && count(session::$daemonSessions) === 1, 'Administrator reprovisioning must replace the daemon session');
plugin::$byIdRequests = [];
foreach (['unknown-plugin', 'without-handler', '-invalid'] as $unknown) call('POST', '/plugins/' . $unknown . '/daemon/session', 404);
check(plugin::$byIdRequests === [], 'Reprovisioning must not load an absent plugin (plugin::byId disables it)');
config::save('active', 0, 'fixture');
config::save('active', 0, 'without-handler');
$daemonAccount = call('GET', '/users/3');
check($daemonAccount['kind'] === 'plugin' && $daemonAccount['daemonPluginName'] === 'Plugin de recette'
    && $daemonAccount['login'] === user::byId(3)->getLogin(), 'An existing daemon account should show the installed plugin name without changing its login');
$missingPlugin = call('GET', '/users/4');
check($missingPlugin['kind'] === 'plugin' && array_key_exists('daemonPluginName', $missingPlugin)
    && $missingPlugin['daemonPluginName'] === null, 'Daemon accounts for removed plugins must remain visible');
check(jeedom::version() === '5.0.0', 'Wrong Core version');
call('GET', '/market/catalog', 401, token: null);
call('GET', '/market/catalog', 403, token: 'member');
call('GET', '/market/catalog?q%5B%5D=Hue', 422);
call('GET', '/market/catalog?offset=-1', 422);
$catalog = call('GET', '/market/catalog?q=%20Hue%20&offset=12');
check($catalog['items'][0]['name'] === 'Hue' && $catalog['items'][0]['canInstall'] && $catalog['nextOffset'] === 24, 'Market catalogue lost the query or entitlement');
repo_market::$catalogError = 401;
check(call('GET', '/market/catalog', 409)['error']['code'] === 'market_not_connected', 'An expired Market session must not log out Jeedom');
repo_market::$catalogError = 429;
call('GET', '/market/catalog', 429);
repo_market::$catalogError = 0;
call('POST', '/market/connection/synchronize', 403, token: 'member');
call('DELETE', '/market/connection', 403, token: 'member');
check(repo_market::$synchronizations === 0 && repo_market::$connected, 'A non-admin changed the Market connection');
check(call('POST', '/market/connection/synchronize')['connected'] === true && repo_market::$synchronizations === 1, 'Market synchronization not delegated');
repo_market::$connected = false;
repo_market::$connectionReason = 'session_rejected';
check(call('GET', '/market/connection') === ['connected' => false, 'login' => 'fixture', 'reason' => 'session_rejected'],
    'Market connection status must explain the refused renewal');
repo_market::$connectionReason = null;
repo_market::$connected = true;
repo_market::$revoked = false;
$marketConnection = call('DELETE', '/market/connection');
check($marketConnection['connected'] === false && isset($marketConnection['warning']), 'Local disconnection must report an unconfirmed remote revocation');
check(call('POST', '/market/connection/synchronize', 409)['error']['code'] === 'market_not_connected' && repo_market::$synchronizations === 1, 'Disconnected account was synchronized');
repo_market::$revoked = true;
check(call('DELETE', '/market/connection') === ['connected' => false, 'login' => 'fixture'], 'Disconnection must support retries');
repo_market::$connected = true;
call('GET', '/plugins', 401, token: null);
// L'accès REST reste utilisable quand la clé personnelle historique est désactivée.
user::$options['api::mode'] = 'disable';
call('GET', '/plugins', 200, token: 'member');
unset(user::$options['api::mode']);
call('GET', '/plugins?enabled=nonsense', 422);
$detail = call('GET', '/plugins/fixture?full=true');
check($detail['usedSpace'] === 1234 && $detail['description'] === 'Description', 'Full plugin metadata incorrect');
check($detail['logs'] === ['fixture'] && $detail['links']['changelog'] === null && $detail['links']['issue'] === null, 'Unsafe plugin metadata exposed');
check($detail['update'] === null && $detail['compatible'], 'Local plugin without update not supported');
$packageDirectory = plugin::getPluginPath('fixture') . '/plugin_info';
mkdir(plugin::getPluginPath('mqtt2') . '/plugin_info', 0775, true);
file_put_contents(plugin::getPathById('mqtt2'), '{}');
file_put_contents($packageDirectory . '/packages.json', json_encode(['plugin' => [
    'mqtt2' => [], 'fixture' => [], 'missing' => [], '../invalid' => [],
]]));
check(call('GET', '/plugins/fixture?full=true')['requiredPlugins'] === ['mqtt2'], 'Installed inactive plugin dependency not exposed');
unlink($packageDirectory . '/packages.json');
foreach (['/plugins/fixture', '/plugins/fixture/dependencies', '/plugins/fixture/daemon', '/plugins/fixture/community-post', '/plugins/installations/preview?marketId=123&version=stable', '/plugins/fixture/installations/latest'] as $path) call('GET', $path, 403, token: 'member');
foreach (['/plugins/absent', '/plugins/..%2Fpasswd'] as $path) call('GET', $path, 404);
call('GET', '/plugins/fixture?full=invalid', 422);

$settingsPath = plugin::getPluginPath('fixture') . '/plugin_info/ui-settings.json';
$formPath = '/plugins/fixture/configuration/form';
$fields = ['recordDir' => ['type' => 'string']];
config::save('recordDir', '/recordings', 'fixture');
file_put_contents($settingsPath, json_encode($fields, JSON_THROW_ON_ERROR));
check(call('GET', $formPath, 500)['error']['code'] === 'invalid_plugin_settings', 'Unversioned plugin settings must be rejected');
file_put_contents($settingsPath, json_encode(['version' => 1, 'plugin' => $fields], JSON_THROW_ON_ERROR));
$form = call('GET', $formPath);
check($form['fields'] === $fields && $form['values'] === ['recordDir' => '/recordings'], 'Version 1 settings must read the existing plugin value');

$storage = ['label' => 'Stockage', 'icon' => 'mdi:folder-open-outline', 'description' => 'Emplacement des enregistrements'];
$grouped = ['recordDir' => $fields['recordDir'] + ['section' => 'storage']];
$declaration = ['version' => 1, 'sections' => ['storage' => $storage], 'plugin' => $grouped, 'eqLogic' => $grouped, 'cmd' => $grouped];
file_put_contents($settingsPath, json_encode($declaration, JSON_THROW_ON_ERROR));
$resolved = ['recordDir' => $fields['recordDir'] + ['section' => ['id' => 'storage'] + $storage]];
$form = call('GET', $formPath);
check($form['fields'] === $resolved && $form['values'] === ['recordDir' => '/recordings'], 'Section metadata must not change the stored setting');
check(call('GET', '/plugins/fixture/configuration/schema') === ['eqLogic' => $resolved, 'cmd' => $resolved], 'Entity settings must resolve section metadata');
$declaration['sections']['storage']['width'] = 6;
$resolved['recordDir']['section']['width'] = 6;
file_put_contents($settingsPath, json_encode($declaration, JSON_THROW_ON_ERROR));
check(call('GET', $formPath)['fields'] === $resolved, 'Plugin settings must expose the section width');
check(call('GET', '/plugins/fixture/configuration/schema') === ['eqLogic' => $resolved, 'cmd' => $resolved], 'Entity settings must expose the section width');
foreach ([0, 13, '6', 6.5, null] as $invalidWidth) {
    $declaration['sections']['storage']['width'] = $invalidWidth;
    file_put_contents($settingsPath, json_encode($declaration, JSON_THROW_ON_ERROR));
    check(call('GET', $formPath, 500)['error']['code'] === 'invalid_plugin_settings', 'Section width must be an integer between 1 and 12');
}
$declaration['sections']['storage'] = $storage;
$declaration['plugin']['recordDir']['section'] = 'missing';
file_put_contents($settingsPath, json_encode($declaration, JSON_THROW_ON_ERROR));
check(call('GET', $formPath, 500)['error']['code'] === 'invalid_plugin_settings', 'A field cannot reference an undeclared section');
unlink($settingsPath);

call('PATCH', '/plugins/fixture', 422, ['guidedActivation' => true]);
call('PATCH', '/plugins/fixture', 422, ['isEnable' => true, 'guidedActivation' => 'true']);
$activation = call('PATCH', '/plugins/fixture', body: ['isEnable' => true, 'guidedActivation' => true]);
check($activation['guidedActivationPending'] === true, 'Guided activation must suspend automatic management');
check(call('PATCH', '/plugins/fixture', body: ['isEnable' => true, 'guidedActivation' => true])['guidedActivationPending'] === true, 'Replaying a pending guided activation must succeed');
plugin::$dependencyState = 'nok';
config::save('lastDependancyInstallTime', date('Y-m-d H:i:s'), 'fixture');
$dependencies = call('POST', '/plugins/fixture/dependencies/install', 202, (object) []);
check(plugin::$dependencyInstalls === 0 && $dependencies['maxInstallMinutes'] === 20, 'A just-started dependency installation must have time to report progress');
config::save('lastDependancyInstallTime', date('Y-m-d H:i:s', time() - 60), 'fixture');
call('POST', '/plugins/fixture/dependencies/install', 202, (object) []);
call('POST', '/plugins/fixture/dependencies/install', 202, (object) []);
check(plugin::$dependencyInstalls === 1, 'Retrying during guided activation must not start dependencies twice');
$progress = call('GET', '/plugins/fixture/dependencies');
check($progress['progression'] == 42 && $progress['progressLabel'] === 'Attente du verrou APT' && $progress['duration'] == 2, 'APT wait must retain progress and elapsed time');
$activation = call('PATCH', '/plugins/fixture', body: ['guidedActivation' => false]);
check($activation['guidedActivationPending'] === false && config::byKey('active', 'fixture') === 1, 'Finishing guided activation must keep the plugin enabled');
$conflict = call('PATCH', '/plugins/fixture', 409, ['isEnable' => true, 'guidedActivation' => true]);
check($conflict['error']['code'] === 'plugin_already_enabled' && config::byKey('guidedActivationPending', 'fixture') === false, 'Guided activation of an enabled plugin must be refused without effect');
call('PATCH', '/plugins/fixture', body: ['isEnable' => false]);
plugin::$dependencyInstalls = 0;
plugin::$dependencyState = 'ok';

call('PATCH', '/plugins/fixture', body: ['isEnable' => true, 'functionality' => ['cron' => false], 'heartbeatDelay' => 5, 'heartbeatRestartDaemon' => true, 'logLevel' => 'debug']);
check(config::byKey('active', 'fixture') === 1 && config::byKey('functionality::cron::enable', 'fixture') === 0, 'Native activation/options not saved');
foreach ([['isEnable' => 1], ['heartbeatDelay' => -1], ['heartbeatDelay' => '5'], ['logLevel' => null], ['apiKey' => 'secret'], ['functionality' => ['health' => false]], ['functionality' => ['unknown' => true]], ['isEnable' => false, 'logLevel' => 'invalid']] as $invalid) call('PATCH', '/plugins/fixture', 422, $invalid);
check(config::byKey('active', 'fixture') === 1, 'Invalid request partly applied');
call('GET', '/plugins/fixture/dependencies');
call('PATCH', '/plugins/fixture/dependencies', body: ['auto' => false]);
call('POST', '/plugins/fixture/dependencies/install', 202, (object) []);
call('POST', '/plugins/fixture/dependencies/install', 409, (object) []);
call('PATCH', '/plugins/fixture/dependencies', 422, ['auto' => 1]);
check(call('POST', '/plugins/fixture/daemon/start', 202, ['forceRestart' => true])['state'] === 'ok', 'Daemon start not delegated');
check(call('POST', '/plugins/fixture/daemon/stop', body: (object) [])['state'] === 'nok', 'Daemon stop not delegated');
call('PATCH', '/plugins/fixture/daemon', body: ['auto' => false]);
call('POST', '/plugins/fixture/daemon/start', 422, ['forceRestart' => null]);
call('GET', '/plugins/fixture/community-post');
call('GET', '/plugins/installations/preview?marketId=123&version=beta');
check(update::$installs === 0 && queue::$items === [] && queue::$dispatches === [], 'GET prepared an installation with side effects');
foreach (['', '?marketId=123', '?marketId=123&version=pro', '?marketId=abc&version=stable', '?marketId=2147483648&version=stable'] as $query) call('GET', '/plugins/installations/preview' . $query, 422);
repo_market::$purchase = false; call('GET', '/plugins/installations/preview?marketId=123&version=stable', 403); repo_market::$purchase = true;
repo_market::$allowed = ['stable']; call('GET', '/plugins/installations/preview?marketId=123&version=beta', 403); repo_market::$allowed[] = 'beta';
repo_market::$published = 0; call('GET', '/plugins/installations/preview?marketId=123&version=stable', 409); repo_market::$published = 1;
repo_market::$minimum = '6.0'; call('GET', '/plugins/installations/preview?marketId=123&version=stable', 409); repo_market::$minimum = '4.4';
repo_market::$parameters = ['os::stable::min' => '14']; call('GET', '/plugins/installations/preview?marketId=123&version=stable', 409); repo_market::$parameters = [];
repo_market::$hardware = ['docker' => 0]; call('GET', '/plugins/installations/preview?marketId=123&version=stable', 409); repo_market::$hardware = [];
repo_market::$type = 'service'; call('GET', '/plugins/installations/preview?marketId=123&version=stable', 404); repo_market::$type = 'plugin';
repo_market::$logicalId = '../bad'; call('GET', '/plugins/installations/preview?marketId=123&version=stable', 422); repo_market::$logicalId = 'newplugin';
call('POST', '/plugins/installations', 422, ['marketId' => 123, 'version' => 'stable']);
call('POST', '/plugins/installations', 422, ['marketId' => '123', 'version' => 'stable'], headers: $key);
call('POST', '/plugins/installations', 422, ['marketId' => 123, 'version' => 'stable', 'url' => 'https://attacker.invalid'], headers: $key);
$operation = call('POST', '/plugins/installations', 202, ['marketId' => 123, 'version' => 'beta'], headers: $key);
check($operation['version'] === 'beta' && array_intersect_key($operation, array_flip(['queueId', 'userId', 'requestKey'])) === [], 'Wrong public operation projection');
check(update::$installs === 0, 'POST did not queue the installation');
check(call('POST', '/plugins/installations', 202, ['marketId' => 123, 'version' => 'beta'], headers: $key)['id'] === $operation['id'] && count(queue::$items) === 1, 'Duplicate request created another task');
check(queue::$dispatches === ['rest-plugin-installations'], 'The first confirmation must dispatch the queue once');
call('POST', '/updates/check', 409, headers: $key);
call('POST', '/plugins/installations', 409, ['marketId' => 123, 'version' => 'stable'], headers: $key);
call('POST', '/plugins/installations', 409, ['marketId' => 123, 'version' => 'beta'], headers: ['Idempotency-Key' => 'request-key-00000002']);
call('GET', '/plugins/installations/' . $operation['id'] . '/status');
call('GET', '/plugins/newplugin/installations/latest');
update::$duringInstall = static function () use ($key, $operation): void {
    check(call('GET', '/plugins/installations/' . $operation['id'] . '/status')['state'] === 'running', 'Running state not visible');
    call('POST', '/plugins/installations', 202, ['marketId' => 123, 'version' => 'beta'], headers: $key);
    call('POST', '/plugins/installations', 409, ['marketId' => 123, 'version' => 'beta'], headers: ['Idempotency-Key' => 'request-key-00000003']);
};
runJob($operation); update::$duringInstall = null;
check(call('GET', '/plugins/installations/' . $operation['id'] . '/status')['state'] === 'succeeded', 'Successful installation not visible');
check(update::$installs === 1 && config::byKey('active', 'newplugin') === 0, 'First installation activated the plugin or ran twice');
call('POST', '/plugins/installations', 200, ['marketId' => 123, 'version' => 'beta'], headers: $key);
check(update::$installs === 1 && queue::$items === [], 'Completed request replay installed again');
config::save('active', 1, 'newplugin'); config::save('private-setting', 'retained', 'newplugin');
$operation = call('POST', '/plugins/installations', 202, ['marketId' => 123, 'version' => 'stable'], headers: ['Idempotency-Key' => 'request-key-00000004']);
runJob($operation);
check(config::byKey('active', 'newplugin') === 1 && config::byKey('private-setting', 'newplugin') === 'retained', 'Reinstallation lost configuration or active state');
update::$fail = true;
$operation = call('POST', '/plugins/installations', 202, ['marketId' => 123, 'version' => 'beta'], headers: ['Idempotency-Key' => 'request-key-00000005']);
runJob($operation); update::$fail = false;
$failed = call('GET', '/plugins/installations/' . $operation['id'] . '/status');
check($failed['state'] === 'failed' && !str_contains(json_encode($failed), 'secret'), 'Failure hidden or credentials exposed');
check(update::byTypeAndLogicalId('plugin', 'newplugin')->getConfiguration('version') === 'stable', 'Failed install changed installed branch');
check(config::byKey('active', 'newplugin') === 1, 'Failed install changed active state');
$operation = call('POST', '/plugins/installations', 202, ['marketId' => 123, 'version' => 'stable'], headers: ['Idempotency-Key' => 'request-key-00000006']);
repo_market::$purchase = false; runJob($operation); repo_market::$purchase = true;
check(call('GET', '/plugins/installations/' . $operation['id'] . '/status')['state'] === 'failed', 'Worker did not revalidate Market rights');
$operation = call('POST', '/plugins/installations', 202, ['marketId' => 123, 'version' => 'stable'], headers: ['Idempotency-Key' => 'request-key-00000007']);
user::$enabled = false; runJob($operation); user::$enabled = true;
check(call('GET', '/plugins/installations/' . $operation['id'] . '/status')['state'] === 'failed', 'Worker accepted revoked administrator');
$operation = call('POST', '/plugins/installations', 202, ['marketId' => 123, 'version' => 'stable'], headers: ['Idempotency-Key' => 'request-key-00000008']);
queue::$items = [];
check(call('GET', '/plugins/installations/' . $operation['id'] . '/status')['state'] === 'failed', 'Lost task reported as successful');
call('GET', '/plugins/installations/invalid/status', 404);
$csrf = 'browser-csrf';
$cookies = ['__Host-JeedomAccess' => fixtureRestToken('browser-token')];
call('PATCH', '/plugins/fixture', 401, ['isEnable' => false], token: null, cookies: ['PHPSESSID' => 'browser-token']);
call('PATCH', '/plugins/fixture', 403, ['isEnable' => false], token: null, cookies: $cookies);
call('PATCH', '/plugins/fixture', body: ['isEnable' => false], token: null, cookies: $cookies, headers: ['X-CSRF-Token' => $csrf]);
// Plugin routes share the API middleware and are loaded only for the requested, active plugin.
$pluginApi = '/plugins/fixture/api';
$routeFile = plugin::getPluginPath('fixture') . '/core/api/rest/routes.php';
mkdir(dirname($routeFile), 0775, true);
call('GET', $pluginApi . '/status/12', 404);
$routes = <<<'PHP'
<?php
use Jeedom\Api\Rest\Auth;
use Jeedom\Api\Rest\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

return static function (RouteCollectorProxy $routes): void {
    $routes->get('/status/{id:[0-9]+}', static function (Request $request, Response $response, array $args): Response {
        return Json::respond($response, ['user' => $request->getAttribute('user')->getId(), 'id' => (int) $args['id']]);
    });
    $routes->post('/settings', static function (Request $request, Response $response): Response {
        Auth::requireAdmin($request);
        return Json::respond($response, Json::body($request), 201);
    });
};
PHP;
file_put_contents($routeFile, $routes);
call('GET', $pluginApi . '/status/12', 404);
config::save('active', 1, 'fixture');
call('GET', $pluginApi . '/status/12', 401, token: null);
check(call('GET', $pluginApi . '/status/12', token: 'member') === ['user' => 2, 'id' => 12], 'Plugin route lost the authenticated user or its path parameter');
check(call('GET', $pluginApi . '/status/15', token: null, cookies: $cookies) === ['user' => 1, 'id' => 15], 'Plugin route did not accept a browser session');
call('GET', $pluginApi . '/unknown', 404);
call('GET', '/plugins/unknown/api/status/12', 404);
call('GET', '/plugins/fixture/status/12', 404);
call('GET', '/plugins/fixture');
call('POST', $pluginApi . '/status/12', 405);
call('POST', $pluginApi . '/settings', 403, ['value' => 1], token: 'member');
check(call('POST', $pluginApi . '/settings', 403, ['value' => 1], token: null, cookies: $cookies)['error']['code'] === 'csrf_invalid', 'Plugin route bypassed CSRF');
check(call('POST', $pluginApi . '/settings', 201, ['value' => 1], token: null, headers: ['X-CSRF-Token' => $csrf], cookies: $cookies) === ['value' => 1], 'Plugin route lost the JSON body');
file_put_contents($routeFile, '<?php return [];');
call('GET', $pluginApi . '/status/12', 500);
unlink($routeFile);
$outsideRoute = $testRoot . '/outside-route.php';
file_put_contents($outsideRoute, $routes);
symlink($outsideRoute, $routeFile);
call('GET', $pluginApi . '/status/12', 404);
unlink($routeFile);
config::save('active', 0, 'fixture');
call('DELETE', '/me/sessions/unknown', 404, token: null, headers: ['X-CSRF-Token' => $csrf], cookies: $cookies);
call('DELETE', '/me/sessions/browser-id', 409, token: null, headers: ['X-CSRF-Token' => $csrf], cookies: $cookies);
$disabled = call('PATCH', '/users/2', body: ['enable' => false], token: null, headers: ['X-CSRF-Token' => $csrf], cookies: $cookies);
check($disabled['enable'] === false, 'REST must disable accounts without using legacy PHP sessions');
call('DELETE', '/plugins/fixture', 403, token: 'member');
call('DELETE', '/plugins/fixture', 204);
check(!is_file(plugin::getPathById('fixture')), 'Native plugin removal not used');
// Direct installation: metadata, rights, validation, queued native updates, replay and archives.
manifest('fixture');
call('GET', '/plugins/fixture/icon', 401, token: null);
call('GET', '/plugins/fixture/icon', 404);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==');
$icon = dirname(plugin::getPathById('fixture')) . '/icon.png';
file_put_contents($icon, $png);
check(call('GET', '/plugins/fixture/icon', token: null, cookies: $cookies) === $png, 'Plugin image not served for the browser session');
manifest('installations');
file_put_contents(dirname(plugin::getPathById('installations')) . '/icon.png', $png);
check(call('GET', '/plugins/installations/icon') === $png, 'Installation status must not shadow the icon of a plugin named installations');
unlink($icon);
$outside = jeedom::getTmpFolder('plugins') . '/outside.png';
file_put_contents($outside, $png);
symlink($outside, $icon);
call('GET', '/plugins/fixture/icon', 404);
unlink($icon);
// L'image suit un lien interne au plugin ; l'interface n'admet aucun lien sous la racine du plugin.
$pluginRoot = plugin::getPluginPath('fixture');
file_put_contents($pluginRoot . '/plugin_info/real.png', $png);
symlink($pluginRoot . '/plugin_info/real.png', $icon);
check(call('GET', '/plugins/fixture/icon') === $png, 'Plugin image behind an internal link not served');
unlink($icon);
unlink($pluginRoot . '/plugin_info/real.png');
config::save('active', 1, 'fixture');
mkdir($pluginRoot . '/ui', 0775, true);
file_put_contents($pluginRoot . '/ui/ui.js', 'export default 1;');
check(call('GET', '/plugins/fixture/ui/ui.js') === 'export default 1;', 'Plugin UI asset not served');
call('GET', '/plugins/fixture/ui/../plugin_info/info.json', 404);
symlink($pluginRoot . '/ui/ui.js', $pluginRoot . '/ui/link.js');
call('GET', '/plugins/fixture/ui/link.js', 404);
unlink($pluginRoot . '/ui/link.js');
unlink($pluginRoot . '/ui/ui.js');
rmdir($pluginRoot . '/ui');
config::save('active', 0, 'fixture');
call('GET', '/plugins/fixture/ui/ui.js', 404);
call('GET', '/plugins?management=invalid', 422);
call('GET', '/plugins?management=true', 403, token: 'member');
call('GET', '/plugins/repositories', 403, token: 'member');
check(!isset(call('GET', '/plugins')['items'][0]['management']), 'Management metadata leaked to the menu list');
$managed = call('GET', '/plugins?management=true')['items'][0]['management'];
call('GET', '/plugins/management', 403, token: 'member');
$managementPage = call('GET', '/plugins/management');
check($managementPage['core']['version'] === jeedom::version() && $managementPage['operation'] === null, 'Core or resumable operation missing');
check($managementPage['items'][0]['id'] === 'fixture' && array_key_exists('update', $managementPage['items'][0]['management']), 'Installed inventory missing update information');
check($managed['hasOwnDaemon'] && $managed['daemonState'] === null, 'Inactive daemon must not be reported as broken');
check($managed['documentationUrl'] === 'https://doc.example.org/', 'Plugin documentation missing');
$repos = call('GET', '/plugins/repositories')['items'];
check(count($repos) === 4 && $repos[0]['fields'][2]['type'] === 'password' && !$repos[0]['fields'][2]['required'], 'Repository schema or secret field incorrect');
check(array_column($repos, 'id') === ['github', 'url', 'file', 'market'], 'Plugin sources should include Market and exclude backup-only Samba');
repo_market::$connected = false;
check(array_column(call('GET', '/plugins/repositories')['items'], 'id') === ['github', 'url', 'file'], 'Only Market must depend on the account connection');
call('GET', '/plugins/installations/preview?marketId=123&version=stable', 409);
repo_market::$connected = true;
$direct = ['pluginId' => 'directplugin', 'source' => 'github', 'configuration' => ['user' => 'jeedom', 'repository' => 'plugin-test', 'token' => 'github_secret', 'version' => 'main']];
$directKey = ['Idempotency-Key' => 'direct-request-key-0001'];
call('POST', '/plugins/installations/repository', 403, $direct, token: 'member', headers: $directKey);
call('POST', '/plugins/installations/repository', 403, $direct, token: null, cookies: $cookies, headers: $directKey);
foreach ([[], ['Idempotency-Key' => 'short']] as $headers) {
    check(call('POST', '/plugins/installations/repository', 422, $direct, headers: $headers)['error']['details'][0]['field'] === 'Idempotency-Key', 'Direct installation must validate its idempotency key like Market installations');
}
foreach ([['pluginId' => '../bad'], ['source' => 'market'], ['configuration' => ['user' => 'x;touch']], ['configuration' => ['user' => 'jeedom', 'repository' => 'repo', 'version' => '$(cmd)']], ['configuration' => ['user' => 'jeedom', 'repository' => 'repo', 'version' => 'main', 'unknown' => 'value']]] as $change) call('POST', '/plugins/installations/repository', 422, array_replace($direct, $change), headers: $directKey);
$dispatchCount = count(queue::$dispatches);
queue::$failDispatch = true;
$op = call('POST', '/plugins/installations/repository', 202, $direct, token: null, cookies: $cookies, headers: $directKey + ['X-CSRF-Token' => $csrf]);
queue::$failDispatch = false;
check(count(queue::$dispatches) === $dispatchCount + 1 && end(queue::$dispatches) === 'rest-plugin-installations' && $op['state'] === 'queued', 'An immediate launch failure must leave the direct installation queued');
check($op['source'] === 'github' && !str_contains(json_encode($op), 'github_secret') && !str_contains(json_encode(plugin::latestInstallation('directplugin')), 'github_secret'), 'Direct installation exposed plaintext parameters');
check(call('POST', '/plugins/installations/repository', 202, $direct, headers: $directKey)['id'] === $op['id'], 'Direct replay created another job');
call('POST', '/plugins/installations/repository', 409, $direct, headers: ['Idempotency-Key' => 'direct-request-key-0002']);
$different = $direct; $different['configuration']['version'] = 'beta';
call('POST', '/plugins/installations/repository', 409, $different, headers: $directKey);
runJob($op);
check(call('GET', '/plugins/installations/' . $op['id'] . '/status')['state'] === 'succeeded', 'Direct installation failed');
$installed = update::byTypeAndLogicalId('plugin', 'directplugin');
check($installed->getSource() === 'github' && $installed->getConfiguration('version') === 'main' && config::byKey('active', 'directplugin') === 0, 'Native source/branch/activation not preserved');
check(!isset(plugin::latestInstallation('directplugin')['parameters']), 'Completed job retained its encrypted input');
call('POST', '/plugins/installations/repository', 200, $direct, headers: $directKey);
config::save('active', 1, 'directplugin');
$op = call('POST', '/plugins/installations/repository', 202, $different, headers: ['Idempotency-Key' => 'direct-request-key-0003']);
update::$fail = true; runJob($op); update::$fail = false;
check(call('GET', '/plugins/installations/' . $op['id'] . '/status')['state'] === 'failed' && update::byTypeAndLogicalId('plugin', 'directplugin')->getConfiguration('version') === 'main' && config::byKey('active', 'directplugin') === 1, 'Failed direct installation lost previous settings');
// Une mise à jour démarrée entre la planification et le worker fait échouer l’installation avec la vraie cause.
$op = call('POST', '/plugins/installations/repository', 202, $direct, headers: ['Idempotency-Key' => 'direct-request-key-0005']);
$nativeLock = maintenanceLock::start('update');
runJob($op);
fclose($nativeLock);
$blocked = call('GET', '/plugins/installations/' . $op['id'] . '/status');
check($blocked['state'] === 'failed' && $blocked['error']['code'] === 'installation_failed' && $blocked['error']['message'] === 'Une mise à jour est déjà en cours.'
    && !isset(plugin::latestInstallation('directplugin')['parameters']), 'An installation refused by an update must fail with its real cause');
$op = call('POST', '/plugins/installations/repository', 202, $direct, headers: ['Idempotency-Key' => 'direct-request-key-0004']);
config::save('github::enable', 0);
runJob($op);
check(call('GET', '/plugins/installations/' . $op['id'] . '/status')['state'] === 'succeeded', 'Legacy source flag blocked a GitHub job');
foreach (['file:///etc/passwd', 'ftp://example.org/a.zip', 'https://user:secret@example.org/a.zip', "https://example.org/a\n.zip"] as $url) call('POST', '/plugins/installations/repository', 422, ['pluginId' => 'urlplugin', 'source' => 'url', 'configuration' => ['url' => $url]], headers: $directKey);
$op = call('POST', '/plugins/installations/repository', 202, ['pluginId' => 'urlplugin', 'source' => 'url', 'configuration' => ['url' => 'https://example.org/a.zip?a=1&b=2']], headers: $directKey);
runJob($op); check(update::byTypeAndLogicalId('plugin', 'urlplugin')->getSource() === 'url', 'URL installation not delegated');
call('POST', '/plugins/installations/repository', 422, ['pluginId' => 'sambaplugin', 'source' => 'samba', 'configuration' => ['path' => 'plugins/archive.zip']], headers: $directKey);
call('POST', '/plugins/installations/repository', 422, ['pluginId' => 'fileplugin', 'source' => 'file', 'configuration' => ['path' => '/etc/passwd']], headers: $directKey);
function archiveFile($id, $extra = []) {
    $path = jeedom::getTmpFolder('incoming') . '/' . bin2hex(random_bytes(8)) . '.zip';
    $zip = new ZipArchive(); $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('plugin_info/info.json', json_encode(['id' => $id]));
    foreach ($extra as $name => $value) $zip->addFromString($name, $value);
    $zip->close();
    return new \Slim\Psr7\UploadedFile($path, 'plugin.zip', 'application/zip', filesize($path));
}
call('POST', '/plugins/archives', 403, token: 'member');
call('POST', '/plugins/archives', 422);
call('POST', '/plugins/archives', 422, files: ['file' => archiveFile('fileplugin', ['../outside.php' => 'bad'])]);
$archive = call('POST', '/plugins/archives', 201, files: ['file' => archiveFile('fileplugin')]);
check($archive['pluginId'] === 'fileplugin' && !str_contains(json_encode($archive), $testRoot), 'Upload did not read manifest or leaked local path');
call('POST', '/plugins/installations/repository', 422, ['pluginId' => 'otherplugin', 'source' => 'file', 'configuration' => ['path' => $archive['id']]], headers: $directKey);
$fileRequest = ['pluginId' => 'fileplugin', 'source' => 'file', 'configuration' => ['path' => $archive['id']]];
$op = call('POST', '/plugins/installations/repository', 202, $fileRequest, headers: $directKey);
$archivePath = pluginRepository::archivePath($archive['id'], 'fileplugin');
check((fileperms($archivePath) & 0777) === 0600, 'Uploaded ZIP is not private');
runJob($op);
check(call('GET', '/plugins/installations/' . $op['id'] . '/status')['state'] === 'succeeded' && !is_file($archivePath), 'File installation failed or retained ZIP');
call('POST', '/plugins/installations/repository', 200, $fileRequest, headers: $directKey);
// Adresse du client : résolution partagée avec getClientIp() (trustedProxy).
function restClientIp(string $peer, array $headers = []): string {
    $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://localhost/api/v1/session', ['REMOTE_ADDR' => $peer]);
    foreach ($headers as $name => $value) $request = $request->withHeader($name, $value);
    $ip = \Jeedom\Api\Rest\RequestSecurity::clientIp($request);
    check(\Jeedom\Api\Rest\RequestSecurity::withClientIp($request, static fn () => getClientIp()) === $ip, 'getClientIp diverges from REST client IP');
    return $ip;
}
check(restClientIp('127.0.0.1', ['X-Forwarded-For' => '198.51.100.1']) === '127.0.0.1', 'Proxy trusted without configuration');
config::$values['core']['network::trustedProxies'] = '127.0.0.1;::1';
check(restClientIp('203.0.113.9', ['X-Forwarded-For' => '198.51.100.1', 'X-Real-IP' => '198.51.100.2', 'CF-Connecting-IP' => '198.51.100.3']) === '203.0.113.9', 'Forwarding headers trusted from untrusted peer');
check(restClientIp('127.0.0.1', ['X-Forwarded-For' => '198.51.100.1, 203.0.113.9']) === '203.0.113.9', 'X-Forwarded-For not walked from the right');
check(restClientIp('127.0.0.1', ['CF-Connecting-IP' => '198.51.100.3', 'X-Real-IP' => '198.51.100.2', 'X-Forwarded-For' => '198.51.100.1']) === '198.51.100.1', 'Single-value header preferred to X-Forwarded-For');
check(restClientIp('::1', ['CF-Connecting-IP' => '2001:DB8::1', 'X-Forwarded-For' => 'unknown']) === '2001:db8::1', 'CF-Connecting-IP ignored without usable X-Forwarded-For');
check(restClientIp('127.0.0.1', ['X-Real-IP' => 'invalid', 'CF-Connecting-IP' => '198.51.100.3']) === '198.51.100.3', 'Invalid X-Real-IP not skipped');
unset(config::$values['core']['network::trustedProxies']);
echo "OK $checks REST plugin checks on PHP " . PHP_VERSION . "\n";

