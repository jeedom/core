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
    private const ROUTES = ['/api/v1/pro/connection', '/api/v1/pro/health', '/api/v1/pro/messages'];

    public static function isLogin(string $login): bool
    {
        return strcasecmp(trim($login), self::LOGIN) === 0;
    }

    public static function isAccount(\user $user): bool
    {
        return self::isLogin($user->getLogin()) && (int) $user->getOptions(self::MARKER, 0) === 1;
    }

    public static function allows(Request $request): bool
    {
        return $request->getMethod() === 'GET' && in_array($request->getUri()->getPath(), self::ROUTES, true);
    }

    public function status(Request $request, Response $response): Response
    {
        Auth::requireAccountAdmin($request);
        $link = self::setting(self::CONFIG);
        $account = \user::byLogin(self::LOGIN);
        $active = $account instanceof \user && self::isAccount($account)
            && isset($link['sessionId'], array_column(\session::connections($account), null, 'id')[$link['sessionId']]);
        return self::respond($response, [
            'connected' => $active,
            'integrator' => $active ? $link['integrator'] : null,
            'login' => $active ? $link['login'] : null,
        ]);
    }

    public function preview(Request $request, Response $response): Response
    {
        Auth::requireAccountAdmin($request);
        $code = self::code($request);
        $pending = self::setting(self::PENDING);
        $invitation = ($pending['codeHash'] ?? null) === hash('sha256', $code) && ($pending['expiresAt'] ?? 0) > time()
            ? $pending['invitation'] : self::remote('/box-associations/check', ['code' => $code]);
        return self::respond($response, $invitation);
    }

    public function associate(Request $request, Response $response): Response
    {
        Auth::requireAccountAdmin($request);
        $code = self::code($request);
        $link = self::locked(static function () use ($code): array {
            $digest = hash('sha256', $code);
            $pending = self::setting(self::PENDING);
            $account = self::account();
            if (($pending['codeHash'] ?? null) !== $digest || ($pending['expiresAt'] ?? 0) <= time()) {
                if (isset($pending['sessionId'])) {
                    \session::revoke($account, $pending['sessionId']);
                    \config::remove(self::PENDING);
                }
                $invitation = self::remote('/box-associations/check', ['code' => $code]);
                $expiry = strtotime($invitation['expiresAt'] ?? '');
                if ($expiry === false || $expiry <= time()) {
                    throw new ApiError(422, 'pro_invitation_expired', 'Code d’association invalide ou expiré.');
                }
                $session = \session::create($account, false, '', null, null, 'api', self::LOGIN, self::SCOPE, true);
                $pending = ['codeHash' => $digest, 'expiresAt' => $expiry, 'invitation' => $invitation, 'sessionId' => $session['id'],
                    'refreshToken' => $session['refreshToken']];
                \config::save(self::PENDING, $pending);
            }
            try {
                $result = self::remote('/box-associations', [
                    'code' => $code, 'sessionId' => $pending['sessionId'], 'refreshToken' => $pending['refreshToken'],
                ]);
            } catch (ApiError $error) {
                if ($error->status === 422) {
                    \session::revoke($account, $pending['sessionId']);
                    \config::remove(self::PENDING);
                }
                throw $error;
            }
            if (($result['sessionId'] ?? null) !== $pending['sessionId']) {
                throw new ApiError(502, 'pro_session_unconfirmed', 'Jeedom Pro n’a pas confirmé cette session.');
            }
            $link = ['sessionId' => $pending['sessionId'], 'integrator' => $result['integrator'], 'login' => $result['login']];
            \config::save(self::CONFIG, $link);
            \config::remove(self::PENDING);
            self::revokeSessions($account, $link['sessionId']);
            return $link;
        });
        return self::respond($response, ['connected' => true, 'integrator' => $link['integrator'], 'login' => $link['login']]);
    }

    public function revoke(Request $request, Response $response): Response
    {
        Auth::requireAccountAdmin($request);
        self::locked(static function (): void {
            $account = \user::byLogin(self::LOGIN);
            if ($account instanceof \user && self::isAccount($account)) {
                \session::revokeAll((int) $account->getId());
            }
            \config::remove(self::CONFIG);
            \config::remove(self::PENDING);
        });
        return $response->withStatus(204);
    }

    public function connection(Request $request, Response $response): Response
    {
        return self::respond($response, ['sessionId' => self::requireSession($request)]);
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

    private static function code(Request $request): string
    {
        $code = strtoupper(str_replace('-', '', Json::textField(Json::body($request, 1024), 'code', 32)));
        if (!preg_match('/\A[A-F0-9]{20}\z/D', $code)) {
            throw new ApiError(422, 'pro_invitation_invalid', 'Code d’association invalide ou expiré.');
        }
        return $code;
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

    private static function remote(string $path, array $data): array
    {
        $url = rtrim(getenv('JEEDOM_PRO_ASSOCIATION_URL') ?: 'https://pro.jeedom.com', '/');
        if (!CloudService::acceptsUrl($url)) {
            throw new ApiError(503, 'pro_unavailable', 'L’adresse HTTPS de Jeedom Pro est invalide.');
        }
        if (!\repo_market::connected()) {
            throw new ApiError(409, 'pro_market_required', 'Connectez la box au Market avant de l’associer à Jeedom Pro.');
        }
        try {
            $bearer = \repo_market::getCloudToken();
        } catch (\Exception) {
            throw new ApiError(502, 'pro_market_unavailable', 'Impossible de vérifier la session Market de la box.');
        }
        $curl = curl_init($url . '/api/v2' . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($data, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $bearer, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 55,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_PROXY => '',
        ]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (in_array($status, [400, 401, 403, 404, 422], true)) {
            throw new ApiError(422, 'pro_invitation_invalid', 'Code d’association invalide, expiré ou destiné à une autre box.');
        }
        $result = is_string($raw) ? json_decode($raw, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($result) || !is_string($result['integrator'] ?? null)
            || !is_string($result['login'] ?? null) || !is_string($result['boxName'] ?? null)
            || !is_string($result['expiresAt'] ?? null)) {
            throw new ApiError(502, 'pro_unavailable', 'La liaison avec Jeedom Pro n’a pas pu être confirmée.');
        }
        return $result;
    }

    private static function revokeSessions(\user $account, string $except): void
    {
        foreach (\session::connections($account) as $session) {
            if ($session['scope'] === self::SCOPE && $session['id'] !== $except) {
                \session::revoke($account, $session['id']);
            }
        }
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
