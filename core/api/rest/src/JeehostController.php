<?php
declare(strict_types=1);

namespace Jeedom\Api\Rest;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class JeehostController
{
    private const MAX_BODY_BYTES = 32768;
    private const LOG_RETENTION_PATH = '/logs/retention';
    private const REBOOT_SCHEDULE_PATH = '/host/reboot-schedule';

    private const SECTIONS = [
        'hostname' => '/host/hostname',
        'time' => '/host/time',
        'unattended-upgrades' => '/host/unattended-upgrades',
        'network' => '/network/status',
        'network-pending' => '/network/pending',
        'cellular' => '/cellular/status',
    ];

    // Each action defines its path, input fields, and the kind of task it can start.
    private const ACTIONS = [
        'hostname' => ['/host/hostname', ['hostname'], 'host-hostname-configure'],
        'time' => ['/host/time', ['timezone', 'servers'], 'host-time-configure'],
        'time-setup' => ['/host/time/setup', [], 'host-time-setup'],
        'time-sync' => ['/host/time/sync', [], 'host-time-sync'],
        'unattended-upgrades' => ['/host/unattended-upgrades', ['enabled', 'frequency'], 'host-unattended-upgrades'],
        'network-apply' => ['/network/apply', ['interface', 'mode', 'address', 'mask', 'gateway', 'dns', 'action', 'ssid', 'password', 'security', 'reservations'], 'network-change'],
        'network-internet-check' => ['/network/internet-check', ['enabled'], 'network-internet-check'],
        'network-confirm' => ['/network/confirm', ['id'], null],
        'network-cancel' => ['/network/cancel', ['id'], null],
        'network-setup' => ['/network/setup', [], 'network-manager-install'],
        'network-setup-cancel' => ['/network/setup/cancel', [], 'network-manager-cancel'],
        'wifi-scan' => ['/wifi/scan', ['interface'], 'network-scan'],
        'hotspot-install' => ['/hotspot/install', [], 'network-hotspot-install'],
        'cellular-configure' => ['/cellular/configure', ['modem', 'primary', 'apn', 'pin', 'username', 'password'], 'cellular-configure'],
        'cellular-install' => ['/cellular/install', [], 'cellular-install'],
        'cellular-power' => ['/cellular/power', [], 'cellular-power'],
        'cellular-disable' => ['/cellular/disable', [], 'cellular-disable'],
    ];

    private const IMAGE_ACTIONS = [
        'check' => ['image-check', []],
        'restart' => ['jeedom-restart', []],
        'update' => ['image-update', ['confirm', 'strategy', 'instance_id', 'version']],
        'revert' => ['image-revert', ['confirm', 'strategy', 'instance_id', 'image']],
    ];

    private const SERVICE_ACTIONS = [
        'install' => ['parameters'],
        'start' => [],
        'restart' => [],
        'stop' => ['confirm'],
        'update' => ['confirm'],
        'policy' => ['enabled', 'time', 'stable_hours'],
    ];

    public function logSources(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $sources = self::call('/logs/sources', 200);
        // Only advertise the REST action when both Core and the local Jeehost provide it.
        $sources->retentionAvailable = ($sources->retention_supported ?? false) === true;
        unset($sources->retention_supported);
        return self::respond($response, $sources);
    }

    public function logRetention(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        return self::retentionResponse($response, self::call(self::LOG_RETENTION_PATH, 200));
    }

    public function saveLogRetention(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $body = Json::body($request, self::MAX_BODY_BYTES, true);
        $hours = $body['hours'] ?? null;
        $maxMiB = $body['max_mib'] ?? null;
        if (!is_int($hours) || $hours < 1 || $hours > 168) {
            throw ApiError::field(422, 'validation_error', 'hours', 'Indiquez un nombre entier de 1 à 168 heures.');
        }
        if (!is_int($maxMiB) || $maxMiB < 8 || $maxMiB > 4096) {
            throw ApiError::field(422, 'validation_error', 'max_mib', 'Indiquez un nombre entier de 8 à 4 096 Mio.');
        }
        if (array_key_exists('level', $body) && !in_array($body['level'], ['debug', 'info', 'notice', 'warning', 'err'], true)) {
            throw ApiError::field(422, 'validation_error', 'level', 'Niveau minimal enregistré invalide.');
        }
        if (array_diff(array_keys($body), ['hours', 'max_mib', 'level'])) {
            throw new ApiError(422, 'validation_error', 'Champ de conservation inconnu.');
        }
        return self::retentionResponse($response, self::call(self::LOG_RETENTION_PATH, 200, $body, 30));
    }

    public function setLogVerbose(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $body = Json::body($request, self::MAX_BODY_BYTES, true);
        if (count($body) !== 1 || !is_bool($body['enabled'] ?? null)) {
            throw ApiError::field(422, 'validation_error', 'enabled', 'Indiquez un booléen pour activer ou arrêter la journalisation détaillée.');
        }
        return self::retentionResponse($response, self::call(self::LOG_RETENTION_PATH . '/verbose', 200, $body, 30));
    }

    private static function retentionResponse(Response $response, \stdClass $status): Response
    {
        $status->levelAvailable = isset($status->level);
        return self::respond($response, $status);
    }

    public function logExcerpt(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $source = $request->getQueryParams()['source'] ?? null;
        if (!is_string($source) || !preg_match('/^[a-z0-9][a-z0-9_.:-]{0,191}$/D', $source)) {
            throw ApiError::field(422, 'validation_error', 'source', 'Identifiant de journal invalide.');
        }
        $path = '/logs/excerpt?source=' . rawurlencode($source) . self::logPageSuffix($request, '&');
        return self::respond($response, self::call($path, 200));
    }

    public function logArchive(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $file = tmpfile();
        if ($file === false) {
            throw new ApiError(503, 'logs_unavailable', 'Création de l’archive impossible.');
        }
        try {
            try {
                $status = \jeehost::requestLogArchive($file);
            } catch (\Exception) {
                $status = 0;
            }
            rewind($file);
            if ($status !== 200) {
                throw self::upstreamError($status, json_decode((string) fread($file, 8192)));
            }
            if (fread($file, 4) !== "PK\x03\x04") {
                throw self::badResponse();
            }
            rewind($file);
            $stream = new \Slim\Psr7\Stream($file);
        } catch (\Throwable $error) {
            fclose($file);
            throw $error;
        }
        return $response->withBody($stream)
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="jeehost-logs.zip"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    public function management(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        return self::respond($response, self::call('/management', 200));
    }

    public function metrics(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $query = $request->getQueryParams();
        $target = array_key_exists('target', $query) ? $query['target'] : '';
        if (!is_string($target) || strlen($target) > 512) {
            throw ApiError::field(422, 'validation_error', 'target', 'Cible de métriques invalide.');
        }
        $path = '/metrics';
        if ($target !== '') {
            $path .= '?target=' . rawurlencode($target);
        }
        $history = self::call($path, 200);
        if (!is_string($history->target ?? null) || !is_string($history->from ?? null) || !is_string($history->to ?? null)
            || !is_int($history->interval_seconds ?? null) || $history->interval_seconds < 1
            || !is_array($history->entities ?? null) || !is_array($history->points ?? null) || !is_array($history->network ?? null)) {
            throw self::badResponse();
        }
        return self::respond($response, $history);
    }

    public function storage(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        return self::respond($response, self::call('/management/storage', 200, null, 67));
    }

    public function cleanImages(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $body = self::actionBody($request, ['confirm', 'revision']);
        return self::startTask($response, '/management/storage/clean-images', 'images-clean', $body);
    }

    public function imageAction(Request $request, Response $response, array $args): Response
    {
        self::requireJeehost($request);
        $action = $args['action'];
        [$kind, $fields] = self::IMAGE_ACTIONS[$action] ?? throw new ApiError(404, 'jeehost_action_not_found', 'Action sur l’image Jeedom inconnue.');
        $body = self::actionBody($request, $fields);
        return self::startTask($response, '/management/image/' . $action, $kind, $body);
    }

    public function serviceAction(Request $request, Response $response, array $args): Response
    {
        self::requireJeehost($request);
        $service = self::serviceId($args['service']);
        $action = $args['action'];
        $fields = self::SERVICE_ACTIONS[$action] ?? throw new ApiError(404, 'jeehost_action_not_found', 'Action de service Jeehost inconnue.');
        $body = self::actionBody($request, $fields);
        return self::startTask($response, '/management/services/' . $service . '/' . $action, 'managed-service:' . $service . ':' . $action, $body);
    }

    public function serviceLogs(Request $request, Response $response, array $args): Response
    {
        self::requireJeehost($request);
        $service = self::serviceId($args['service']);
        return self::respond($response, self::call('/services/' . $service . '/logs' . self::logPageSuffix($request), 200));
    }

    public function dockerAction(Request $request, Response $response, array $args): Response
    {
        self::requireJeehost($request);
        $id = $args['id'];
        if (preg_match('/^(?:project-)?[a-f0-9]{64}$/D', $id) !== 1) {
            throw ApiError::field(422, 'validation_error', 'id', 'Identifiant Docker invalide.');
        }
        $action = $args['action'];
        $fields = match ($action) {
            'update', 'restart' => ['revision', 'confirm'],
            'policy' => ['revision', 'enabled', 'time', 'stable_hours'],
            default => throw new ApiError(404, 'jeehost_action_not_found', 'Action Docker inconnue.'),
        };
        $body = self::actionBody($request, $fields);
        return self::startTask($response, '/management/docker/' . $id . '/' . $action, 'managed-docker:' . $action, $body);
    }

    public function dockerLogs(Request $request, Response $response, array $args): Response
    {
        self::requireJeehost($request);
        $id = $args['id'];
        if (preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) {
            throw ApiError::field(422, 'validation_error', 'id', 'Identifiant Docker invalide.');
        }
        return self::respond($response, self::call('/management/docker/' . $id . '/logs' . self::logPageSuffix($request), 200));
    }

    private static function logPageSuffix(Request $request, string $separator = '?'): string
    {
        $query = $request->getQueryParams();
        $paged = $query['paged'] ?? null;
        if ($paged !== null && !in_array($paged, ['1', 1], true)) {
            throw ApiError::field(422, 'validation_error', 'paged', 'La valeur 1 est attendue.');
        }
        $before = $query['before'] ?? null;
        if ($before === null) {
            return $paged === null ? '' : $separator . 'paged=1';
        }
        if (!is_string($before) || preg_match('/\A[A-Za-z0-9_-]{1,768}\z/D', $before) !== 1) {
            throw ApiError::field(422, 'validation_error', 'before', 'Curseur de journal invalide.');
        }
        return $separator . 'paged=1&before=' . rawurlencode($before);
    }

    private static function serviceId(string $id): string
    {
        if (preg_match(\jeehost::IDENTIFIER_PATTERN, $id) !== 1) {
            throw ApiError::field(422, 'validation_error', 'service', 'Identifiant de service Jeehost invalide.');
        }
        return $id;
    }

    private static function actionBody(Request $request, array $fields): array
    {
        $body = Json::body($request, self::MAX_BODY_BYTES, true);
        if (array_diff(array_keys($body), $fields) !== []) {
            throw new ApiError(422, 'validation_error', 'Le corps contient des champs non autorisés pour cette action.');
        }
        return $body;
    }

    private static function startTask(Response $response, string $path, string $kind, array $body): Response
    {
        $data = self::call($path, 202, $body);
        if (!\jeehost::validTaskId($data->id ?? null) || ($data->kind ?? null) !== $kind) {
            throw self::badResponse();
        }
        return self::respond($response->withHeader('Location', '/api/v1/jeehost/tasks/' . $data->id), $data, 202);
    }

    public function status(Request $request, Response $response): Response
    {
        Auth::requireAdmin($request);
        $enabled = \jeehost::isDetected();
        $result = ['enabled' => $enabled];
        if ($enabled) {
            $result['sync'] = ['checks' => \jeehost::syncHealth(), 'events' => \jeehost::syncHistory()];
        }
        return self::respond($response, $result);
    }

    public function updateStatus(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        return self::respond($response, self::call('/update/status', 200));
    }

    public function checkUpdate(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        if (Json::body($request, self::MAX_BODY_BYTES, true) !== []) {
            throw new ApiError(422, 'validation_error', 'La vérification des mises à jour Jeehost attend un objet vide.');
        }
        return self::respond($response, self::call('/update/check', 202, []), 202);
    }

    public function startUpdate(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $body = Json::body($request, self::MAX_BODY_BYTES, true);
        $version = $body['version'] ?? null;
        if (count($body) !== 1 || !is_string($version) || $version === '') {
            throw ApiError::field(422, 'validation_error', 'version', 'Indiquez uniquement la version Jeehost à installer.');
        }
        $data = self::call('/update', 202, ['version' => $version]);
        return self::respond($response->withHeader('Location', '/api/v1/jeehost/update'), $data, 202);
    }

    public function settings(Request $request, Response $response, array $args): Response
    {
        self::requireJeehost($request);
        $section = $args['section'];
        $path = self::SECTIONS[$section] ?? throw new ApiError(404, 'jeehost_section_not_found', 'Réglage Jeehost inconnu.');
        $query = $request->getQueryParams();
        if (array_key_exists('zones', $query)) {
            if ($section !== 'time' || !in_array($query['zones'], ['0', '1'], true)) {
                throw ApiError::field(422, 'validation_error', 'zones', 'Utilisez 0 ou 1 uniquement pour le réglage de l’heure.');
            }
            if ($query['zones'] === '1') {
                $path .= '?zones=1';
            }
        }
        $data = self::call($path, 200);
        if ($section === 'unattended-upgrades') {
            // Expose the selector only when both sides support the write action.
            $data->frequencyEditable = ($data->frequency_editable ?? false) === true;
            unset($data->frequency_editable);
        }
        return self::respond($response, $data);
    }

    public function rebootSchedule(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        return self::respond($response, self::call(self::REBOOT_SCHEDULE_PATH, 200));
    }

    public function saveRebootSchedule(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $body = Json::body($request, self::MAX_BODY_BYTES, true);
        if (count($body) !== 4 || !is_bool($body['enabled'] ?? null)
            || !is_string($body['frequency'] ?? null) || !is_int($body['day'] ?? null)
            || !is_string($body['time'] ?? null)) {
            throw new ApiError(422, 'validation_error', 'Indiquez les champs enabled, frequency, day et time du redémarrage planifié.');
        }
        return self::respond($response, self::call(self::REBOOT_SCHEDULE_PATH, 200, $body));
    }

    public function action(Request $request, Response $response, array $args): Response
    {
        self::requireJeehost($request);
        $action = $args['action'];
        [$path, $fields, $kind] = self::ACTIONS[$action] ?? throw new ApiError(404, 'jeehost_action_not_found', 'Action Jeehost inconnue.');
        $body = self::actionBody($request, $fields);
        if ($action === 'unattended-upgrades' && (count($body) !== 1
            || (!is_bool($body['enabled'] ?? null) && !in_array($body['frequency'] ?? null, ['daily', 'weekly', 'monthly'], true)))) {
            throw new ApiError(422, 'validation_error', 'Indiquez uniquement enabled (booléen) ou frequency (daily, weekly ou monthly).');
        }
        if ($action === 'network-confirm') {
            // Apache supplies the local socket address. Host and forwarded headers are client input.
            $localIp = $request->getServerParams()['SERVER_ADDR'] ?? null;
            if (!is_string($localIp) || filter_var($localIp, FILTER_VALIDATE_IP) === false) {
                throw new ApiError(409, 'jeehost_network_access_required', 'Ouvrez Jeedom depuis l’adresse réseau à confirmer.');
            }
            $body['local_ip'] = $localIp;
        }

        if ($kind !== null) {
            return self::startTask($response, $path, $kind, $body);
        }
        $status = $action === 'network-confirm' ? 200 : 202;
        return self::respond($response, self::call($path, $status, $body), $status);
    }

    public function events(Request $request, Response $response): Response
    {
        self::requireJeehost($request);
        $data = self::call('/tasks', 200);
        $tasks = $data->tasks ?? null;
        $truncated = $data->truncated ?? null;
        if (!is_array($tasks) || count($tasks) > 100 || !is_bool($truncated)) {
            throw self::badResponse();
        }

        $events = [];
        foreach ($tasks as $task) {
            $id = $task->id ?? null;
            $kind = $task->kind ?? null;
            $status = $task->status ?? null;
            $started = $task->started_at ?? null;
            $finished = $task->finished_at ?? null;
            if (!\jeehost::validTaskId($id) || !is_string($kind) || $kind === ''
                || !in_array($status, \jeehost::TASK_STATUSES, true)
                || !is_string($started) || ($finished !== null && !is_string($finished))) {
                throw self::badResponse();
            }

            // L’historique couvre aussi les opérations locales dont les journaux ne sont pas accessibles via le Core.
            $event = ['id' => $id, 'kind' => $kind, 'status' => $status, 'started_at' => $started];
            if ($finished !== null) {
                $event['finished_at'] = $finished;
            }
            $events[] = $event;
        }
        return self::respond($response, ['events' => $events, 'truncated' => $truncated]);
    }

    public function task(Request $request, Response $response, array $args): Response
    {
        self::requireJeehost($request);
        $id = $args['id'];
        if (!\jeehost::validTaskId($id)) {
            throw ApiError::field(422, 'validation_error', 'id', 'Identifiant de tâche Jeehost invalide.');
        }
        $data = self::call('/tasks/' . $id, 200);
        if (($data->id ?? null) !== $id) {
            throw self::badResponse();
        }
        $kind = $data->kind ?? null;
        if (!is_string($kind) || !self::canReadTask($kind)) {
            throw new ApiError(404, 'task_not_found', 'Tâche Jeehost inconnue.');
        }
        return self::respond($response, $data);
    }

    private static function canReadTask(string $kind): bool
    {
        if (in_array($kind, array_column(self::ACTIONS, 2), true) || in_array($kind, array_column(self::IMAGE_ACTIONS, 0), true)
            || in_array($kind, ['managed-docker:update', 'managed-docker:restart', 'managed-docker:policy', 'images-clean'], true)) {
            return true;
        }
        return preg_match('/^managed-service:[a-z][a-z0-9-]{0,31}:([a-z]+)$/D', $kind, $matches) === 1
            && isset(self::SERVICE_ACTIONS[$matches[1]]);
    }

    private static function requireJeehost(Request $request): void
    {
        Auth::requireAdmin($request);
        if (!\jeehost::isDetected()) {
            throw new ApiError(404, 'jeehost_disabled', 'Ce Jeedom ne fonctionne pas en mode Jeehost.');
        }
    }

    private static function call(string $path, int $expectedStatus, ?array $body = null, int $timeout = 8): \stdClass
    {
        try {
            [$status, $data] = \jeehost::requestResponse($path, $body, $timeout);
        } catch (\Exception) {
            throw new ApiError(503, 'jeehost_unavailable', 'La connexion à l’API locale Jeehost est indisponible.');
        }

        if ($status === $expectedStatus && $data instanceof \stdClass) {
            return $data;
        }
        throw self::upstreamError($status, $data);
    }

    private static function upstreamError(int $status, mixed $data): ApiError
    {
        $error = $data instanceof \stdClass && ($data->error ?? null) instanceof \stdClass ? $data->error : null;
        $code = $error->code ?? null;
        $message = $error->message ?? null;
        if (is_string($message) && $message !== '') {
            if ($status === 400 && in_array($code, ['invalid_request', 'unsupported_action', 'invalid_log_cursor'], true)) {
                return new ApiError(422, 'validation_error', $message);
            }
            if ($status === 409 && in_array($code, ['busy', 'operation_conflict', 'operation_unavailable', 'observation_only', 'service_unavailable', 'logs_unavailable'], true)) {
                return new ApiError(409, $code, $message);
            }
            if ($status === 503 && in_array($code, ['settings_unavailable', 'update_unavailable', 'observation_pending', 'logs_unavailable', 'metrics_unavailable'], true)) {
                return new ApiError(503, $code, $message);
            }
            if ($status === 404 && in_array($code, ['task_not_found', 'unknown_service', 'unknown_action', 'unknown_log_source'], true)) {
                return new ApiError(404, $code, $message);
            }
        }
        if (is_string($message) && (($status === 429 && $code === 'logs_busy') || ($status === 504 && $code === 'logs_timeout'))) {
            return new ApiError($status, $code, $message);
        }
        if ($status === 404 && $code === 'not_found') {
            return new ApiError(503, 'jeehost_update_required', 'Cette version de Jeehost ne fournit pas encore cette fonctionnalité.');
        }
        if (in_array($status, [0, 401, 403], true)) {
            return new ApiError(503, 'jeehost_unavailable', 'La connexion à l’API locale Jeehost est indisponible.');
        }
        return self::badResponse();
    }

    private static function badResponse(): ApiError
    {
        return new ApiError(502, 'jeehost_bad_response', 'Réponse inattendue de l’API locale Jeehost.');
    }

    private static function respond(Response $response, array|\stdClass $data, int $status = 200): Response
    {
        return Json::respond($response, $data, $status)->withHeader('Cache-Control', 'private, no-store');
    }
}
