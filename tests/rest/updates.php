<?php
/** Real Slim/Auth/JSON routes and operation service; native updater is isolated. */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only.');
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/operations-fixtures.php';
require_once dirname(__DIR__, 2) . '/core/class/progressLog.class.php';
use Jeedom\Api\Rest\App;
use Slim\Psr7\Factory\ServerRequestFactory;

$root = sys_get_temp_dir() . '/jeedom-rest-updates-' . bin2hex(random_bytes(8));
mkdir($root);
loadMaintenanceLocks($root);
symlink(__DIR__ . '/operations-fixtures.php', $root . '/install/operations-fixtures.php');
file_put_contents($root . '/install/update.php', <<<'PHP'
<?php
require dirname(__DIR__) . '/core/class/fileLock.class.php';
fileLock::takeOrFail('update');
echo implode(' ', $argv) . "\n";
if (in_array('hold', $argv, true)) {
    fflush(STDOUT);
    sleep(15);
    exit(1);
}
if (in_array('preUpdate=1', $argv, true)) {
    require __DIR__ . '/operations-fixtures.php';
    defineRestOperationsFixture('update', '', ["__DIR__ . '/../../install/update.php'" => var_export(__FILE__, true)]);
    exit(update::restartUpdate(['preUpdate' => 0]));
}
if (file_exists(__DIR__ . '/fail')) {
    echo "[END UPDATE ERROR]\n";
    exit(1);
}
echo "[PROGRESS][100]\n[END UPDATE SUCCESS]\n";
PHP);
register_shutdown_function(static function () use ($root) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    rmdir($root);
});
class config extends FixtureMcpConfig {
    public static array $values = [];
    public static function byKey($key, $plugin = 'core', $default = '', $refresh = false) { return self::$values[$plugin][$key] ?? $default; }
    public static function save($key, $value, $plugin = 'core') { self::$values[$plugin][$key] = $value; }
}
class user {
    public static bool $enabled = true;
    public function __construct(private int $id) {}
    public static function isBan(): bool { return false; }
    public static function byId($id) { return new self($id); }
    public function getId() { return $this->id; }
    public function getLogin() { return $this->id === 1 ? 'admin' : 'member'; }
    public function getEnable() { return 1; }
    public function getProfils() { return $this->id === 1 ? 'admin' : 'user'; }
    public function isValidAndEnabled() { return self::$enabled; }
    public function getOptions($key, $default = '') { return $default; }
}
class jeedom {
    public static function apiModeResult(string $mode): bool { return $mode === 'enable'; }
    public static function version($refresh = false) {
        if ($refresh) update::$executed[] = 'core';
        return '5.0.0';
    }
    public static function getTmpFolder($name) { global $root; $path = $root . '/' . $name; if (!is_dir($path)) mkdir($path); return $path; }
    public static function getDocUrl(...$args) { return 'https://doc.jeedom.com/changelog'; }
}
class system {
    public static array $commands = [];
    public static function php($arguments) { self::$commands[] = $arguments; }
}
class log {
    public static function getPathToLog($name) { return jeedom::getTmpFolder('logs') . '/' . $name; }
    public static function clear($name) { file_put_contents(self::getPathToLog($name), ''); }
    public static function add($name, $level, $text) { file_put_contents(self::getPathToLog($name), $text . "\n", FILE_APPEND); }
}
defineRestOperationsFixture('plugin', <<<'PHP'
    public static function getPathById($id) { return jeedom::getTmpFolder('plugins') . '/' . $id . '.json'; }
    public static function getPluginPath($id) { return jeedom::getTmpFolder('plugins') . '/' . $id; }
    public static function listPlugin(...$args) { return array_map(static fn ($id) => new self($id), ['hue', 'weather', 'manual']); }
    public function getId() { return $this->id; }
    public function getCategory() { return 'communication'; }
    public function isActive() { return 1; }
    public function getHasOwnDeamon() { return false; }
    public function __construct(private string $id) {}
    public static function byId($id) { return new self($id); }
    public function getName() { return strtoupper($this->id); }
    public function getPathImgIcon() { return 'https://outside.example/image.png'; }
    public function getDocumentation() { return $this->id === 'manual' ? '' : 'https://example.org/' . $this->id . '/docs'; }
    public function getDocumentation_beta() { return $this->id === 'hue' ? 'https://example.org/hue/beta-docs' : 'javascript:alert(1)'; }
    public function getIssue() { return ''; }
    public function getChangelog() { return $this->id === 'manual' ? 'javascript:alert(1)' : 'https://example.org/' . $this->id . '/changes'; }
    public function getChangelog_beta() { return $this->id === 'hue' ? 'https://example.org/hue/beta-changes' : ''; }
PHP);
defineRestOperationsFixture('update', <<<'PHP'
    public static array $items = [];
    public static array $executed = [];
    public static array $checked = [];
    public static ?int $failure = null;
    public function __construct(private int $id, private string $type, private string $logicalId, private string $status = 'update', private bool $disabled = false) {}
    public static function all() { return self::$items; }
    public static function byTypeAndLogicalId($type, $id) { foreach (self::$items as $item) if ($item->getType() === $type && $item->getLogicalId() === $id) return $item; return null; }
    public static function byId($id) { foreach (self::$items as $item) if ($item->getId() === $id) return $item; return null; }
    public static function listCoreUpdate() { return scandir(__DIR__ . '/../../install/update'); }
    public static function checkAllUpdate($filter, $findNew = true, $saveLastCheck = true) {
        self::$checked[] = [$filter, $saveLastCheck];
        if ($saveLastCheck) config::save('update::lastCheck', '2026-11-09 08:30:00');
    }
    public static function refreshUpdateMessage() {}
    public function getId() { return $this->id; }
    public function getType() { return $this->type; }
    public function getLogicalId() { return $this->logicalId; }
    public function getName() { return $this->logicalId; }
    public function getSource() { return 'market'; }
    public function getConfiguration($key, $default = '') { return $key === 'doNotUpdate' ? (int) $this->disabled : 'beta'; }
    public function getLocalVersion() { return '1'; }
    public function getRemoteVersion() { return '2'; }
    public function getUpdateDate() { return null; }
    public function getStatus() { return $this->status; }
    public function checkUpdate() { self::$checked[] = $this->logicalId; }
    public function doUpdate() { self::$executed[] = $this->id; if (self::$failure === $this->id) throw new RuntimeException('https://user:secret@example.org/?token=secret'); }
PHP, ["__DIR__ . '/../../install/update.php'" => var_export($root . '/install/update.php', true)]);
class queue {
    public static array $items = [];
    public static function all() { return self::$items; }
}
class repo_market {
    public static bool $connected = true;
    public static function isConnected(): bool { return self::$connected; }
    public static function downloadObject($update) {}
}
update::$items = [new update(1, 'core', 'jeedom'), new update(2, 'plugin', 'hue'), new update(3, 'plugin', 'weather'),
    new update(4, 'plugin', 'held', 'hold'), new update(5, 'plugin', 'blocked', 'update', true), new update(6, 'os', 'debian')];
foreach (['hue', 'weather', 'held', 'blocked', 'manual'] as $id) file_put_contents(plugin::getPathById($id), '{}');
$app = App::create(); $checks = 0;
function check($condition, $message) { global $checks; $checks++; if (!$condition) throw new RuntimeException($message); }
function call($method, $path, $status = 200, $body = null, $token = 'admin', $key = 'request-key-00000001') {
    global $app;
    $request = (new ServerRequestFactory())->createServerRequest($method, 'https://localhost/api/v1' . $path);
    if ($body !== null) { $request->getBody()->write(json_encode($body)); $request = $request->withHeader('Content-Type', 'application/json'); }
    if ($token !== null) $request = $request->withHeader('Authorization', 'Bearer ' . fixtureRestToken($token));
    if ($key !== null) $request = $request->withHeader('Idempotency-Key', $key);
    $response = $app->handle($request);
    $raw = (string) $response->getBody();
    check($response->getStatusCode() === $status, "$method $path expected $status got " . $response->getStatusCode() . ': ' . $raw);
    return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
}
function resetOperation() { config::$values['core']['rest::updateOperation'] = null; }

foreach (['/plugins/management', '/updates/operations/latest'] as $path) { call('GET', $path, 401, token: null); call('GET', $path, 403, token: 'member'); }
foreach (['/updates/check', '/updates/operations'] as $path) call('POST', $path, 403, ['ids' => [2]], 'member');
$catalog = call('GET', '/plugins/management');
check($catalog['total'] === 3 && $catalog['core']['update']['id'] === 1, 'Installed inventory or Core missing');
$managed = array_column($catalog['items'], 'management', 'id');
check($managed['hue']['documentationUrl'] === 'https://example.org/hue/beta-docs', 'Beta documentation not preferred');
check($managed['weather']['documentationUrl'] === 'https://example.org/weather/docs', 'Invalid beta documentation did not fall back to stable');
check($managed['manual']['documentationUrl'] === null, 'Missing documentation must be null');
check($managed['hue']['changelogUrl'] === 'https://example.org/hue/beta-changes', 'Beta changelog not preferred');
check($managed['weather']['changelogUrl'] === 'https://example.org/weather/changes', 'Stable changelog not used as fallback');
check($managed['manual']['changelogUrl'] === null, 'Invalid changelog URL exposed');
$manual = array_values(array_filter($catalog['items'], fn ($item) => $item['id'] === 'manual'))[0];
check($manual['management']['update'] === null, 'Manual plugin without update must remain visible');
$job = call('POST', '/updates/check', 202); update::executeOperation($job['id']);
check(update::$checked === [['core', false], ['plugin', true]], 'Check must include only Core and plugins and record completion once');
check(call('GET', '/plugins/management')['lastCheck'] === '2026-11-09 08:30:00', 'Last check date not visible in inventory');
resetOperation(); system::$commands = [];
foreach ([[], ['ids' => []], ['ids' => [1, 1]], ['ids' => ['1']], ['ids' => [true]], ['ids' => [[1]]], ['ids' => [0]], ['ids' => [2], 'os' => true]] as $body) call('POST', '/updates/operations', 422, $body);
call('POST', '/updates/operations', 422, ['ids' => [2]], key: null);
foreach ([4, 5, 6, 999] as $id) call('POST', '/updates/operations', 409, ['ids' => [$id]]);
// L'arrêt brutal ne passe ni par un finally ni par une fonction de fin de script.
$process = proc_open([PHP_BINARY, $root . '/install/update.php', 'hold'], [1 => ['pipe', 'w']], $pipes);
check(fgets($pipes[1]) !== false && fileLock::isLocked('update'), 'Native worker did not acquire the update lock');
rename($root . '/log', $root . '/previous-log');
mkdir($root . '/log');
check(fileLock::isLocked('update') && !fileLock::take('restore'), 'Replacing the log directory bypassed the update lock');
proc_terminate($process, 9);
fclose($pipes[1]);
proc_close($process);
check(!fileLock::isLocked('update') && !fileLock::isMaintenanceRunning(), 'Killed worker kept the update locked');
fileLock::with('update', static function () {
    foreach (['backup', 'restore'] as $action) {
        fileLock::with($action, static function () use ($action) {
            check(fileLock::isLocked('update') && fileLock::isLocked($action), 'Nested action lost its parent lock');
            check(!fileLock::take('backup') && !fileLock::take('restore'), 'Overlapping maintenance accepted');
        });
        check(!fileLock::isLocked($action) && fileLock::isMaintenanceRunning(), 'Nested action released the wrong lock');
    }
});
check(!fileLock::isMaintenanceRunning(), 'Update kept the maintenance lock');
foreach (['backup', 'restore', 'update', 'install'] as $action) {
    fileLock::takeOrFail($action);
    call('POST', '/updates/operations', 409, ['ids' => [2]]);
    fileLock::release($action);
}
$job = call('POST', '/updates/operations', 202, ['ids' => [1]]);
fileLock::takeOrFail('update');
file_put_contents(log::getPathToLog('update'), 'native update');
update::executeOperation($job['id']);
check(update::latestOperation()['state'] === 'failed' && file_get_contents(log::getPathToLog('update')) === 'native update', 'Worker overwrote a concurrent native update');
fileLock::release('update');
resetOperation(); system::$commands = [];
$job = call('POST', '/updates/operations', 202, ['ids' => [1, 2, 3]]);
check(array_column($job['items'], 'id') === [1, 2, 3], 'Core must run before plugins');
check(!isset($job['userId'], $job['requestKey']), 'Private job metadata exposed');
$repeat = call('POST', '/updates/operations', 202, ['ids' => [3, 2, 1]]);
check($job['id'] === $repeat['id'] && count(system::$commands) === 1, 'Retry launched twice');
call('POST', '/updates/operations', 409, ['ids' => [2]]);
call('POST', '/updates/operations', 409, ['ids' => [2]], key: 'request-key-00000002');
call('POST', '/updates/check', 409);
try { update::withPluginMutation(static fn () => null); check(false, 'Plugin mutation accepted during a queued update'); } catch (RuntimeException $e) { check($e->getCode() === 409, 'Wrong mutation conflict'); }
update::executeOperation($job['id']);
$finished = call('GET', '/updates/operations/latest')['operation'];
check($finished['state'] === 'succeeded' && count(array_filter($finished['items'], fn ($item) => $item['state'] === 'succeeded')) === 3, 'Batch did not finish');
check(update::$executed === ['core', 2, 3], 'Core did not execute before the selected plugins');
$command = file_get_contents(log::getPathToLog('update'));
check(str_contains($command, 'core=1 plugins=0') && str_contains($command, 'backup::before=1'), 'Unsafe Core installer options');
check(!fileLock::isLocked('update'), 'Core installer still holds the lock');
call('POST', '/updates/operations', 200, ['ids' => [1, 2, 3]]);
resetOperation(); update::$failure = 2;
$job = call('POST', '/updates/operations', 202, ['ids' => [2, 3]]);
update::executeOperation($job['id']);
$failed = call('GET', '/updates/operations/latest')['operation'];
check($failed['state'] === 'failed' && array_column($failed['items'], 'state') === ['failed', 'skipped'], 'Failure did not stop remaining updates');
check(!str_contains($failed['error'], 'secret'), 'Error exposed credentials');
resetOperation(); update::$failure = null; touch($root . '/install/fail');
$job = call('POST', '/updates/operations', 202, ['ids' => [1, 2]]); update::executeOperation($job['id']);
$failedCore = call('GET', '/updates/operations/latest')['operation'];
check($failedCore['state'] === 'failed' && array_column($failedCore['items'], 'state') === ['failed', 'skipped'], 'Plugins must not start after Core failure');
unlink($root . '/install/fail');
resetOperation();
$job = call('POST', '/updates/operations', 202, ['ids' => [2]]);
user::$enabled = false;
update::executeOperation($job['id']);
call('GET', '/updates/operations/latest', 401);
user::$enabled = true;
check(call('GET', '/updates/operations/latest')['operation']['state'] === 'failed', 'Revoked worker actor was accepted');
resetOperation();
$job = call('POST', '/updates/operations', 202, ['ids' => [2]]);
config::$values['core']['rest::updateOperation']['createdAt'] = date('c', time() - 130);
check(call('GET', '/updates/operations/latest')['operation']['state'] === 'failed', 'Unstarted worker remained queued forever');
resetOperation();
$job = call('POST', '/updates/operations', 202, ['ids' => [1]]);
config::$values['core']['rest::updateOperation']['state'] = 'running';
config::$values['core']['rest::updateOperation']['items'][0]['state'] = 'running';
file_put_contents(log::getPathToLog('update'), "[PROGRESS][35]\n");
$lock = fopen(jeedom::getTmpFolder('rest-updates') . '/runner.lock', 'c'); flock($lock, LOCK_EX);
check(call('GET', '/updates/operations/latest')['operation']['progress'] === 35, 'Native Core progress not exposed');
file_put_contents(log::getPathToLog('update'), "[PROGRESS][36]\nDownload in progress...[PROGRESS][40]\n[PROGRESS][x]\n", FILE_APPEND);
check(call('GET', '/updates/operations/latest')['operation']['progress'] === 40, 'Last progress marker not read');
file_put_contents(log::getPathToLog('update'), str_repeat('-', progressLog::TAIL) . "\n", FILE_APPEND);
check(!isset(call('GET', '/updates/operations/latest')['operation']['progress']), 'Progress read beyond the log tail');
flock($lock, LOCK_UN); fclose($lock);
check(call('GET', '/updates/operations/latest')['operation']['state'] === 'failed', 'Lost running worker not detected');
resetOperation();
update::$items[0] = new update(1, 'core', 'jeedom', 'ok');
update::$items[1] = new update(2, 'plugin', 'hue', 'ok');
call('POST', '/updates/operations', 422, ['ids' => [2], 'force' => 'true']);
call('POST', '/updates/operations', 409, ['ids' => [2]]);
repo_market::$connected = false;
call('POST', '/updates/operations', 409, ['ids' => [2], 'force' => true]);
repo_market::$connected = true;
foreach ([4, 5, 6] as $id) call('POST', '/updates/operations', 409, ['ids' => [$id], 'force' => true]);
$job = call('POST', '/updates/operations', 202, ['ids' => [2, 1], 'force' => true]);
call('POST', '/updates/operations', 409, ['ids' => [1, 2]]);
check(call('POST', '/updates/operations', 202, ['ids' => [1, 2], 'force' => true])['id'] === $job['id'], 'Forced update replay created a new job');
update::$executed = [];
update::executeOperation($job['id']);
check(call('GET', '/updates/operations/latest')['operation']['state'] === 'succeeded' && update::$executed === ['core', 2], 'Reinstall did not use the native Core and plugin update paths');

resetOperation();
update::$checked = [];
$target = ['target' => ['type' => 'plugin', 'pluginId' => 'hue']];
$job = call('POST', '/updates/check', 202, $target);
call('POST', '/updates/check', 409, ['target' => ['type' => 'core']]);
update::executeOperation($job['id']);
check(update::$checked === ['hue'], 'Targeted check ran for other components');
check(call('GET', '/plugins/management')['lastCheck'] === '2026-11-09 08:30:00', 'Targeted check changed the global date');
check($catalog['core']['changelogUrl'] === 'https://doc.jeedom.com/changelog', 'Core changelog not exposed');

resetOperation();
call('POST', '/updates/operations', 422, ['ids' => [2], 'force' => true, 'backupBefore' => false]);
$job = call('POST', '/updates/operations', 202, ['ids' => [1], 'force' => true, 'backupBefore' => false]);
call('POST', '/updates/operations', 409, ['ids' => [1], 'force' => true, 'backupBefore' => true]);
update::executeOperation($job['id']);
$command = file_get_contents(log::getPathToLog('update'));
check(str_contains($command, 'backup::before=0'), 'Core update ignored the backup choice');
check(!str_contains($command, 'force=1'), 'Reinstall used the native forced mode');

resetOperation();
$maintenancePath = '/updates/core/maintenance';
$maintenance = call('GET', $maintenancePath);
check($maintenance['enabled'] && in_array('4.6.3', $maintenance['migrations'], true), 'Installed migration missing');
call('POST', $maintenancePath, 422, ['action' => 'reapply', 'version' => '0.0.1']);
$job = call('POST', $maintenancePath, 202, ['action' => 'reapply', 'version' => '4.6.3']);
check($job['kind'] === 'maintenance' && !isset($job['options']), 'Invalid public maintenance operation');
call('POST', $maintenancePath, 409, ['action' => 'force']);
update::executeOperation($job['id']);
$command = file_get_contents(log::getPathToLog('update'));
check(str_contains($command, 'update::reapply=4.6.3') && str_contains($command, 'backup::before=1'), 'Migration did not use the native Core path with backup');

resetOperation();
$job = call('POST', $maintenancePath, 202, ['action' => 'force']);
update::executeOperation($job['id']);
$command = file_get_contents(log::getPathToLog('update'));
check(str_contains($command, 'force=1') && str_contains($command, 'backup::before=0'), 'Forced Core maintenance used the wrong native flags');
check(call('GET', '/updates/operations/latest')['operation']['state'] === 'succeeded', 'Forced Core maintenance did not finish');

resetOperation();
call('POST', $maintenancePath, 422, ['action' => 'preUpdate', 'version' => '4.6.3']);
$job = call('POST', $maintenancePath, 202, ['action' => 'preUpdate']);
update::executeOperation($job['id']);
$command = file_get_contents(log::getPathToLog('update'));
check(str_contains($command, 'preUpdate=1') && str_contains($command, 'backup::before=1'), 'Updater renewal did not pass the expected native flags');
check(call('GET', '/updates/operations/latest')['operation']['state'] === 'succeeded' && str_contains($command, 'preUpdate=0'),
    'Updater renewal did not wait for the relaunched installer');
echo "OK $checks REST update checks on PHP " . PHP_VERSION . "\n";
