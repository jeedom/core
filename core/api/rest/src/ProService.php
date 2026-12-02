<?php
declare(strict_types=1);

namespace Jeedom\Api\Rest;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ProService
{
    public const LOGIN = 'Jeedom Pro Service';
    public const SCOPE = 'pro-service';
    private const MARKER = 'proService::technical';
    private const CONFIG = 'service::pro::connection';
    private const PENDING = 'service::pro::pending';
    private const ROUTES = [
        'supervision' => 'GET /pro/(?:health|messages)',
        'logs.read' => 'GET /logs(?:/[^/]+)?',
        'logs.clear' => 'DELETE /logs/[^/]+/contents',
        'updates.read' => 'GET /pro/updates',
        'updates.run' => 'POST /(?:pro/updates|updates/check)',
        'backups.read' => 'GET /backups(?:/repositories/market/archives)?',
        'backups.create' => 'POST /backups',
        'backups.restore' => 'POST /backups/[^/]+/restore',
        'backups.delete' => 'DELETE /backups/[^/]+',
        'plugins.read' => 'GET /pro/(?:plugins|plugin-details)',
        'scenarios.read' => 'GET /pro/scenarios',
        'scenarios.run' => 'PATCH /pro/scenarios/[1-9][0-9]*',
    ];

    public static function isLogin(string $login): bool
    {
        return strcasecmp(trim($login), self::LOGIN) === 0;
    }

    public static function isAccount(\user $user): bool
    {
        return self::isLogin($user->getLogin()) && (int) $user->getOptions(self::MARKER, 0) === 1;
    }

    public static function permission(Request $request): ?string
    {
        $path = $request->getUri()->getPath();
        if (!str_starts_with($path, '/api/v1/')) {
            return null;
        }
        $route = $request->getMethod() . ' ' . substr($path, strlen('/api/v1'));
        foreach (self::ROUTES as $permission => $pattern) {
            if (preg_match('~\A' . $pattern . '\z~D', $route)) {
                return $permission;
            }
        }
        return null;
    }

    public static function allows(Request $request, string $sessionId): bool
    {
        $link = self::setting(self::CONFIG);
        if (($link['sessionId'] ?? null) !== $sessionId) {
            return false;
        }
        if ($request->getMethod() === 'GET' && $request->getUri()->getPath() === '/api/v1/pro/connection') {
            return true;
        }
        return in_array(self::permission($request), self::grants($link), true);
    }

    public function status(Request $request, Response $response): Response
    {
        Auth::requireAccountAdmin($request);
        $link = self::setting(self::CONFIG);
        $account = \user::byLogin(self::LOGIN);
        $active = isset($link['sessionId']) && $account instanceof \user && self::isAccount($account)
            && isset(array_column(\session::connections($account), null, 'id')[$link['sessionId']]);
        $pending = self::setting(self::PENDING);
        return self::respond($response, [
            'connected' => $active,
            'pending' => isset($pending['codeHash']) && !isset($pending['result']) && ($pending['expiresAt'] ?? 0) > time(),
            'permissions' => $active ? self::grants($link) : [],
            'installer' => $link['installer'] ?? null,
        ]);
    }

    private static function invitation(array $data): string
    {
        if (!is_string($data['invitation'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $data['invitation'])) {
            throw self::invalidCode();
        }
        return $data['invitation'];
    }

    private static function portal(string $action, string $invitation, array $fields = []): array
    {
        // Only this locally configured origin may describe an installer or receive an approval.
        $url = rtrim((string) \config::byKey('service::pro::url', 'core', 'https://pro.jeedom.com'), '/');
        if (!CloudService::acceptsUrl($url)) {
            throw new ApiError(503, 'pro_unavailable', 'Adresse de Jeedom Pro invalide.');
        }
        $curl = curl_init($url . '/api/v2/box-invitations/' . $action);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(
            ['invitation' => $invitation, 'hardwareDigest' => hash('sha256', \jeedom::getHardwareKey())] + $fields, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 35]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (in_array($status, [403, 404, 410, 422], true)) {
            throw self::invalidCode();
        }
        $result = is_string($raw) ? json_decode($raw, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($result)) {
            throw new ApiError(502, 'pro_unavailable', 'Jeedom Pro est indisponible.');
        }
        return $result;
    }

    public function preview(Request $request, Response $response): Response
    {
        Auth::requireAccountAdmin($request);
        $details = self::portal('preview', self::invitation(Json::body($request)));
        return self::respond($response, ['installer' => $details['installer'], 'boxName' => $details['boxName']]);
    }

    public function generate(Request $request, Response $response): Response
    {
        Auth::requireAccountAdmin($request);
        $data = Json::body($request);
        $invitation = self::invitation($data);
        $details = self::portal('preview', $invitation);
        $permissions = $data['permissions'] ?? null;
        if (!is_array($permissions) || !array_is_list($permissions) || $permissions === []
            || array_filter($permissions, static fn ($value) => !is_string($value) || !isset(self::ROUTES[$value]))) {
            throw new ApiError(422, 'pro_permissions_invalid', 'Sélectionnez des droits Jeedom Pro valides.');
        }
        foreach ($permissions as $permission) {
            $read = explode('.', $permission, 2)[0] . '.read';
            if (isset(self::ROUTES[$read]) && !in_array($read, $permissions, true)) {
                throw new ApiError(422, 'pro_permissions_invalid', 'Autorisez aussi la consultation pour les fonctions de maintenance sélectionnées.');
            }
        }
        $code = self::locked(static function () use ($invitation, $details, $permissions): string {
            $id = hash('sha256', $invitation);
            $pending = self::setting(self::PENDING);
            if (($pending['id'] ?? null) === $id && ($pending['expiresAt'] ?? 0) > time()) {
                return $pending['code'];
            }
            if (self::setting(self::CONFIG) || ($pending['expiresAt'] ?? 0) > time()) {
                throw new ApiError(409, 'pro_already_linked', 'Révoquez la liaison en cours avant de changer d’installateur.');
            }
            $code = bin2hex(random_bytes(32));
            \config::save(self::PENDING, ['id' => $id, 'invitation' => $invitation, 'installer' => $details['installer'], 'code' => $code,
                'codeHash' => hash('sha256', $code), 'expiresAt' => time() + 600,
                'permissions' => array_values(array_unique($permissions))]);
            return $code;
        });
        // Do not hold the box lock while the portal redeems the code on the selected box.
        self::confirm($invitation, $code);
        return $this->status($request, $response);
    }

    private static function confirm(string $invitation, string $code): void
    {
        self::portal('complete', $invitation, ['code' => $code]);
        self::locked(static function () use ($invitation): void {
            if ((self::setting(self::PENDING)['id'] ?? null) === hash('sha256', $invitation)) {
                \config::remove(self::PENDING);
            }
        });
    }

    public static function maintain(): void
    {
        self::notifyMarket();
        $pending = self::setting(self::PENDING);
        if (!isset($pending['invitation'])) {
            return;
        }
        if ($pending['expiresAt'] > time() || isset($pending['result'])) {
            try {
                self::confirm($pending['invitation'], $pending['code']);
                return;
            } catch (ApiError $error) {
                if ($error->status !== 403) {
                    return;
                }
            }
        }
        self::locked(static function () use ($pending): void {
            if ((self::setting(self::PENDING)['id'] ?? null) !== $pending['id']) {
                return;
            }
            if ((self::setting(self::CONFIG)['id'] ?? null) === $pending['id']) {
                self::revokeLocally($pending['id']);
            } else {
                \config::remove(self::PENDING);
            }
        });
    }

    public function exchange(Request $request, Response $response): Response
    {
        $code = Json::body($request, 1024)['code'] ?? null;
        $attempt = $request->getHeaderLine('Idempotency-Key');
        if (!is_string($code) || !preg_match('/\A[a-f0-9]{64}\z/D', $code)
            || !preg_match('/\A[a-f0-9]{64}\z/D', $attempt)) {
            throw self::invalidCode();
        }
        $digest = hash('sha256', $code);
        if (!hash_equals(self::setting(self::PENDING)['codeHash'] ?? '', $digest)) {
            throw self::invalidCode();
        }
        $result = self::locked(static function () use ($digest, $attempt): array {
            $pending = self::setting(self::PENDING);
            if (!hash_equals($pending['codeHash'] ?? '', $digest) || ($pending['expiresAt'] ?? 0) <= time()) {
                throw self::invalidCode();
            }
            if (isset($pending['result'])) {
                if (!hash_equals($pending['attemptHash'], hash('sha256', $attempt))
                    || (self::setting(self::CONFIG)['sessionId'] ?? null) !== $pending['result']['sessionId']) {
                    throw self::invalidCode();
                }
                return $pending['result'];
            }
            $account = self::account();
            $session = \session::create($account, false, '', null, null, 'api', self::LOGIN, self::SCOPE);
            $result = [
                'associationId' => $pending['id'], 'hardwareDigest' => hash('sha256', \jeedom::getHardwareKey()),
                'addressKey' => bin2hex(random_bytes(32)), 'sessionId' => $session['id'], 'accessToken' => $session['token'], 'refreshToken' => $session['refreshToken'],
                'accessExpiresAt' => gmdate(DATE_ATOM, $session['expires']),
            ];
            try {
                \DB::beginTransaction();
                \config::save(self::CONFIG, ['id' => $pending['id'], 'installer' => $pending['installer'], 'addressKey' => $result['addressKey'],
                    'sessionId' => $session['id'], 'permissions' => $pending['permissions']]);
                \config::save(self::PENDING, $pending + ['attemptHash' => hash('sha256', $attempt), 'result' => $result]);
                \DB::commit();
            } catch (\Throwable $error) {
                if (\DB::getConnection()->inTransaction()) {
                    \DB::rollBack();
                }
                \session::revoke($account, $session['id']);
                throw $error;
            }
            foreach (\session::connections($account) as $connection) {
                if ($connection['scope'] === self::SCOPE && $connection['id'] !== $session['id']) {
                    \session::revoke($account, $connection['id']);
                }
            }
            return $result;
        });
        return self::respond($response, $result);
    }

    public function revoke(Request $request, Response $response): Response
    {
        Auth::requireAccountAdmin($request);
        self::locked(static function (): void {
            $id = self::setting(self::CONFIG)['id'] ?? self::setting(self::PENDING)['id'] ?? null;
            self::revokeLocally($id);
        });
        self::notifyMarket();
        return $response->withStatus(204);
    }

    private static function revokeLocally(?string $id): void
    {
        \DB::beginTransaction();
        try {
            if ($id !== null) {
                $queue = self::setting('service::pro::revocations');
                $queue[$id] = true;
                \config::save('service::pro::revocations', $queue);
            }
            self::clear();
            \DB::commit();
        } catch (\Throwable $error) {
            \DB::rollBack();
            throw $error;
        }
    }

    private static function clear(): void
    {
        \config::remove(self::PENDING);
        \config::remove(self::CONFIG);
        $account = \user::byLogin(self::LOGIN);
        if ($account instanceof \user && self::isAccount($account)) {
            \session::revokeAll((int) $account->getId());
        }
    }

    public static function notifyMarket(): void
    {
        foreach (array_keys(self::setting('service::pro::revocations')) as $id) {
            try {
                \repo_market::revokeProAssociation($id);
                self::locked(static function () use ($id): void {
                    $queue = self::setting('service::pro::revocations');
                    unset($queue[$id]);
                    \config::save('service::pro::revocations', $queue);
                });
            } catch (\Throwable) {
                return; // Local revocation is immediate. The Market cron retries the notification.
            }
        }
    }

    public function verifyAddress(Request $request, Response $response): Response
    {
        $data = Json::body($request);
        $link = self::setting(self::CONFIG);
        $nonce = $data['nonce'] ?? null;
        if (!isset($link['id']) || $link['id'] !== ($data['associationId'] ?? null)
            || !is_string($nonce) || !preg_match('/\A[a-f0-9]{64}\z/D', $nonce)) {
            throw self::invalidCode();
        }
        $url = rtrim((string) \network::getNetworkAccess('external'), '/');
        return self::respond($response, ['proof' => hash_hmac('sha256', 'address|' . $link['id'] . '|' . $nonce . '|' . $url, $link['addressKey'])]);
    }

    public function remoteRevoke(Request $request, Response $response): Response
    {
        $data = Json::body($request);
        self::locked(static function () use ($data): void {
            $link = self::setting(self::CONFIG);
            if (!isset($link['id']) || $link['id'] !== ($data['associationId'] ?? null)) {
                return;
            }
            if (!hash_equals(hash_hmac('sha256', 'revoke|' . $link['id'], $link['addressKey']), (string) ($data['proof'] ?? ''))) {
                throw self::invalidCode();
            }
            self::clear();
        });
        return $response->withStatus(204);
    }

    public function connection(Request $request, Response $response): Response
    {
        return self::respond($response, ['sessionId' => self::requireSession($request),
            'permissions' => self::grants(self::setting(self::CONFIG))]);
    }

    public function health(Request $request, Response $response): Response
    {
        self::requireSession($request);
        return self::respond($response, ['items' => \jeedom::health()]);
    }

    public function messages(Request $request, Response $response): Response
    {
        self::requireSession($request);
        return (new MessagesController())->list($request, $response->withHeader('Cache-Control', 'no-store'));
    }

    public function updates(Request $request, Response $response): Response
    {
        self::requireSession($request);
        return self::respond($response, ['nbUpdate' => \update::nbNeedUpdate()]);
    }

    public function plugins(Request $request, Response $response): Response
    {
        self::requireSession($request);
        return self::respond($response, ['items' => array_map(static fn (\plugin $plugin) => [
            'id' => $plugin->getId(), 'name' => $plugin->getName(), 'active' => (int) $plugin->isActive(),
        ], \plugin::listPlugin(true))]);
    }

    public function pluginDetails(Request $request, Response $response): Response
    {
        self::requireSession($request);
        $items = [];
        foreach (\plugin::listPlugin() as $plugin) {
            $id = $plugin->getId();
            if (is_callable([$id, 'proApi'])) {
                $items[] = $id::proApi();
            }
        }
        return self::respond($response, ['items' => $items]);
    }

    public function scenarios(Request $request, Response $response): Response
    {
        self::requireSession($request);
        return self::respond($response, ['items' => array_map(static fn (\scenario $scenario) => [
            'id' => (int) $scenario->getId(), 'name' => $scenario->getName(), 'state' => $scenario->getState(),
            'isActive' => (int) $scenario->getIsActive(), 'lastLaunch' => $scenario->getLastLaunch(),
        ], \scenario::all())]);
    }

    public function changeScenario(Request $request, Response $response, array $args): Response
    {
        self::requireSession($request);
        $scenario = \scenario::byId((int) $args['id']);
        if (!$scenario instanceof \scenario) {
            throw new ApiError(404, 'scenario_not_found', 'Scénario introuvable.');
        }
        $state = Json::body($request, 1024)['state'] ?? null;
        if (!in_array($state, ['run', 'stop', 'enable', 'disable'], true)) {
            throw new ApiError(422, 'validation_error', 'Action de scénario invalide.');
        }
        switch ($state) {
            case 'run':
                $scenario->addTag('trigger', 'api');
                $scenario->addTag('trigger_message', 'Scénario exécuté depuis Jeedom Pro');
                $scenario->launch();
                break;
            case 'stop':
                $scenario->stop();
                break;
            case 'enable':
            case 'disable':
                $scenario->setIsActive((int) ($state === 'enable'));
                $scenario->save();
                break;
        }
        return $response->withStatus(204);
    }

    private static function grants(array $link): array
    {
        return $link['permissions'] ?? ['supervision'];
    }

    private static function invalidCode(): ApiError
    {
        return new ApiError(403, 'pro_invitation_invalid', 'Code d’association invalide, expiré ou déjà utilisé.');
    }

    private static function requireSession(Request $request): string
    {
        if ($request->getAttribute('proServiceSession') !== true) {
            throw new ApiError(403, 'pro_session_required', 'Une session technique Jeedom Pro est nécessaire.');
        }
        return $request->getAttribute('restSessionId');
    }

    private static function locked(callable $work): mixed
    {
        $lock = fopen(\jeedom::getTmpFolder() . '/pro-service.lock', 'c');
        if ($lock === false) {
            throw new ApiError(503, 'pro_busy', 'La liaison Jeedom Pro est indisponible.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new ApiError(503, 'pro_busy', 'La liaison Jeedom Pro est indisponible.');
            }
            return $work();
        } finally {
            fclose($lock);
        }
    }

    private static function setting(string $key): array
    {
        $value = \config::byKey($key, 'core', [], true);
        return is_array($value) ? $value : [];
    }

    private static function account(): \user
    {
        $account = \user::byLogin(self::LOGIN);
        if (!$account instanceof \user) {
            $account = (new \user())->setLogin(self::LOGIN)->setPassword(bin2hex(random_bytes(32)))
                ->setProfils('restrict')->setEnable(1)->setOptions('api::mode', 'disable')
                ->setOptions(self::MARKER, 1);
            $account->save();
        }
        if (!self::isAccount($account) || !$account->isValidAndEnabled()) {
            throw new ApiError(503, 'pro_account_unavailable', 'Le compte technique Jeedom Pro est indisponible.');
        }
        return $account;
    }

    private static function respond(Response $response, array $data): Response
    {
        return Json::respond($response->withHeader('Cache-Control', 'no-store'), $data);
    }
}
