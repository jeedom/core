<?php
declare(strict_types=1);

namespace Jeedom\Api\Rest;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Designs (planHeader) et éléments posés (plan). Les réglages de widget et les dimensions
 * d'un élément sont dans display (context = design).
 * Droits repris de plan.ajax.php : lecture avec le droit r, écriture admin et droit w.
 */
final class DesignsController
{
    private const TYPES = ['eqLogic', 'cmd', 'scenario', 'summary', 'plan', 'text', 'chart', 'sankey', 'indicators', 'statusTable', 'shortcut', 'actionGroup', 'section', 'break'];
    private const CONFIG_TYPES = ['chart', 'sankey', 'indicators', 'statusTable', 'shortcut', 'actionGroup'];
    private const TYPES_WITHOUT_TARGET = [...self::CONFIG_TYPES, 'text', 'section', 'break'];
    private const GRID_ONLY_TYPES = ['section', 'break'];
    private const WATCH_SUBTYPES = ['active' => 'binary', 'inactive' => 'binary', 'below' => 'numeric', 'above' => 'numeric', 'equals' => 'string'];
    private const SANKEY_PERIODS = ['live', '24h', '7d', '30d', '1y', 'today', 'month', 'year'];
    private const SANKEY_MODES = ['delta', 'sum', 'avg'];
    private const CHART_PERIODS = ['1h', '24h', '7d', '30d', '1y'];
    private const DESIGN_FIELDS = ['name', 'icon', 'order', 'width', 'height', 'backgroundColor', 'backgroundTransparent'];
    private const IMAGES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif'];
    private const MAX_IMAGE = 5000000;
    private const MAX_ITEMS = 1000;
    private const MAX_COLUMNS = 12;

    public function list(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $items = [];
        foreach ((array) \planHeader::all() as $design) {
            if ($design->hasRight('r', $user)) {
                $items[] = self::summary($design);
            }
        }
        return Json::respond($response, ['items' => $items, 'total' => count($items)]);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        return Json::respond($response, self::toArray(self::find($request, $args['id'], 'r')));
    }

    public function create(Request $request, Response $response): Response
    {
        Auth::requireAdmin($request);
        $body = self::designBody(Json::body($request), true);
        if (!array_key_exists('name', $body)) {
            throw ApiError::field(422, 'validation_error', 'name', 'Ce champ est obligatoire.');
        }
        $design = new \planHeader();
        self::applyDesign($design, $body);
        return Json::respond($response, self::toArray($design), 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'w');
        $body = self::designBody(Json::body($request));
        if ($body === []) {
            throw new ApiError(422, 'validation_error', 'Au moins un champ est attendu.');
        }
        self::applyDesign($design, $body);
        return Json::respond($response, self::toArray($design));
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        self::find($request, $args['id'], 'w')->remove();
        return $response->withStatus(204);
    }

    public function copy(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'w');
        $body = Json::body($request);
        if (array_diff(array_keys($body), ['name']) !== []) {
            throw ApiError::field(422, 'validation_error', (string) array_key_first(array_diff_key($body, ['name' => 1])), 'Champ inconnu.');
        }
        $name = self::name($body['name'] ?? null);
        try {
            $copy = $design->copy($name);
        } catch (\Exception $e) {
            throw new ApiError(422, 'validation_error', $e->getMessage());
        }
        return Json::respond($response, self::toArray(\planHeader::byId($copy->getId())), 201);
    }

    public function background(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'r');
        $path = $design->getImagePath();
        if ($path === null || !is_file($path)) {
            throw new ApiError(404, 'design_not_found', 'Ce design n\'a pas d\'image de fond.');
        }
        $type = array_search($design->getImage('type'), self::IMAGES, true) ?: 'image/jpeg';
        $response->getBody()->write((string) file_get_contents($path));
        return $response->withHeader('Content-Type', $type);
    }

    public function replaceBackground(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'w');
        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $bytes = $stream->read(self::MAX_IMAGE + 1);
        while (strlen($bytes) <= self::MAX_IMAGE && !$stream->eof()) {
            $chunk = $stream->read(self::MAX_IMAGE + 1 - strlen($bytes));
            if ($chunk === '') {
                break;
            }
            $bytes .= $chunk;
        }
        if (strlen($bytes) > self::MAX_IMAGE) {
            throw new ApiError(413, 'validation_error', 'Le fichier est trop gros (5 Mo au plus).');
        }
        // Le type est lu dans le contenu, jamais dans l'en-tête ni le nom de fichier.
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);
        $extension = is_array($info) ? (self::IMAGES[$info['mime']] ?? null) : null;
        if ($extension === null || !isset(self::IMAGES[strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]))])) {
            throw new ApiError(415, 'validation_error', 'Une image PNG, JPEG ou GIF est attendue.');
        }
        // Écrire et enregistrer la nouvelle image avant de supprimer l'ancienne : un échec garde l'image en place.
        $previous = $design->getImagePath();
        $design->setImage('type', $extension);
        $design->setImage('size', [$info[0], $info[1]]);
        $design->setImage('sha512', hash('sha512', $bytes));
        $path = $design->getImagePath();
        // Même empreinte et même type : le fichier en place a déjà ce contenu.
        if (!($path === $previous && is_file($path)) && file_put_contents($path, $bytes) === false) {
            throw new ApiError(500, 'internal_error', 'Impossible d\'enregistrer l\'image.');
        }
        try {
            $design->save();
        } catch (\Throwable $e) {
            if ($path !== $previous && is_file($path)) {
                unlink($path);
            }
            throw $e;
        }
        if ($previous !== null && $previous !== $path && is_file($previous)) {
            unlink($previous);
        }
        return Json::respond($response, self::toArray($design));
    }

    public function deleteBackground(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'w');
        $design->removeImage();
        $design->save();
        return $response->withStatus(204);
    }

    public function createItem(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'w');
        $body = Json::body($request, 1048576, preserveObjects: true);
        self::checkFields($body, ['type', 'target_id', 'position', 'columns', 'text', 'display', ...self::CONFIG_TYPES], '');
        $type = $body['type'] ?? null;
        if (!in_array($type, self::TYPES, true)) {
            throw ApiError::field(422, 'validation_error', 'type', 'Type d\'élément non pris en charge.');
        }
        $grid = self::isGrid($design);
        if (in_array($type, self::GRID_ONLY_TYPES, true)) {
            if (!$grid) {
                throw ApiError::field(422, 'validation_error', 'type', 'Cet élément est réservé aux designs en grille.');
            }
            self::checkFields($body, $type === 'section' ? ['type', 'text'] : ['type'], '');
        }
        if (!$grid && !array_key_exists('position', $body)) {
            throw ApiError::field(422, 'validation_error', 'position', 'Ce champ est obligatoire.');
        }
        self::validateColumns($body, $grid);
        $plan = new \plan();
        $plan->setPlanHeader_id($design->getId());
        $plan->setLink_type($type);
        if ($type === 'text' || $type === 'section') {
            if (!array_key_exists('text', $body)) {
                throw ApiError::field(422, 'validation_error', 'text', 'Ce champ est obligatoire.');
            }
        } elseif (in_array($type, self::CONFIG_TYPES, true)) {
            if (!array_key_exists($type, $body)) {
                throw ApiError::field(422, 'validation_error', $type, 'Ce champ est obligatoire.');
            }
        } elseif (!in_array($type, self::TYPES_WITHOUT_TARGET, true)) {
            $plan->setLink_id(self::target($type, $body['target_id'] ?? null, $request));
        }
        $display = array_key_exists('display', $body) ? self::display($body['display']) : null;
        self::applyItem($plan, $body, $display, $request);
        return Json::respond($response, self::item($plan, \display::byPlanIds([(int) $plan->getId()])), 201);
    }

    public function updateItem(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'w');
        $plan = self::findItem($design, $args['itemId']);
        $body = Json::body($request, 1048576, preserveObjects: true);
        $type = $plan->getLink_type();
        if ($type === 'break') {
            throw ApiError::field(422, 'validation_error', 'type', 'Un retour à la ligne ne possède pas de réglages.');
        }
        $fields = $type === 'section' ? ['text'] : ['position', 'columns', 'text', 'display', ...self::CONFIG_TYPES];
        self::checkFields($body, $fields, '');
        if ($body === []) {
            throw new ApiError(422, 'validation_error', 'Au moins un champ est attendu.');
        }
        self::validateColumns($body, self::isGrid($design));
        if (array_key_exists('text', $body) && $type !== 'text' && $type !== 'section') {
            throw ApiError::field(422, 'validation_error', 'text', 'Seul un texte ou un titre de section a un texte.');
        }
        $display = array_key_exists('display', $body) ? self::display($body['display']) : null;
        self::applyItem($plan, $body, $display, $request);
        return Json::respond($response, self::item($plan, \display::byPlanIds([(int) $plan->getId()])));
    }

    public function moveItems(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'w');
        $body = Json::body($request, 1048576, preserveObjects: true);
        self::checkFields($body, ['items'], '');
        $moves = $body['items'] ?? null;
        if (!is_array($moves) || $moves === [] || count($moves) > self::MAX_ITEMS) {
            throw ApiError::field(422, 'validation_error', 'items', 'Une liste de 1 à 1 000 éléments est attendue.');
        }
        $plans = [];
        foreach ((array) $design->getPlan() as $plan) {
            $plans[(int) $plan->getId()] = $plan;
        }
        $positions = [];
        foreach ($moves as $index => $move) {
            $field = 'items.' . $index;
            if (!$move instanceof \stdClass) {
                throw ApiError::field(422, 'validation_error', $field, 'Un objet JSON est attendu.');
            }
            $move = (array) $move;
            self::checkFields($move, ['id', 'position'], $field . '.');
            $id = $move['id'] ?? null;
            if (!is_int($id) || !isset($plans[$id]) || isset($positions[$id])) {
                throw ApiError::field(422, 'validation_error', $field . '.id', 'Élément inconnu de ce design ou en double.');
            }
            if (in_array($plans[$id]->getLink_type(), self::GRID_ONLY_TYPES, true)) {
                throw ApiError::field(422, 'validation_error', $field . '.position', 'Cet élément se place dans l’ordre de la grille.');
            }
            $positions[$id] = self::position($move['position'] ?? null, $field . '.position');
        }
        // Tout est validé avant la première écriture : tout ou rien.
        foreach ($positions as $id => $position) {
            $plans[$id]->setPosition('top', $position['top']);
            $plans[$id]->setPosition('left', $position['left']);
            $plans[$id]->save();
        }
        return $response->withStatus(204);
    }

    public function deleteItem(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'w');
        self::findItem($design, $args['itemId'])->remove();
        return $response->withStatus(204);
    }

    public function orderItems(Request $request, Response $response, array $args): Response
    {
        $design = self::find($request, $args['id'], 'w');
        if (!self::isGrid($design)) {
            throw ApiError::field(422, 'validation_error', 'ids', 'Cet ordre est réservé aux designs en grille.');
        }
        $body = Json::body($request, preserveObjects: true);
        self::checkFields($body, ['ids'], '');
        $ids = $body['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_ITEMS) {
            throw ApiError::field(422, 'validation_error', 'ids', 'Une liste de 1 à 1 000 identifiants est attendue.');
        }
        $plans = (array) $design->getPlan();
        $known = array_fill_keys(array_map(static fn ($plan) => (int) $plan->getId(), $plans), true);
        $seen = [];
        foreach ($ids as $index => $id) {
            if (!is_int($id) || !isset($known[$id]) || isset($seen[$id])) {
                throw ApiError::field(422, 'validation_error', 'ids.' . $index, 'Élément inconnu de ce design ou en double.');
            }
            $seen[$id] = true;
        }
        // Les éléments omis conservent leur ordre relatif, y compris ceux ajoutés depuis le chargement.
        foreach (self::gridPlans($design, $plans) as $plan) {
            $id = (int) $plan->getId();
            if (!isset($seen[$id])) {
                $ids[] = $id;
            }
        }
        $design->setConfiguration('gridItemOrder', $ids);
        $design->save();
        return $response->withStatus(204);
    }

    private static function isGrid(\planHeader $design): bool
    {
        return $design->getConfiguration('layout') === 'grid';
    }

    private static function gridPlans(\planHeader $design, array $plans): array
    {
        $ranks = array_flip((array) $design->getConfiguration('gridItemOrder', []));
        usort($plans, static function ($a, $b) use ($ranks): int {
            $left = (int) $a->getId();
            $right = (int) $b->getId();
            return ($ranks[$left] ?? PHP_INT_MAX) <=> ($ranks[$right] ?? PHP_INT_MAX) ?: $left <=> $right;
        });
        return $plans;
    }

    private static function validateColumns(array $body, bool $grid): void
    {
        if (!array_key_exists('columns', $body)) {
            return;
        }
        if (!$grid) {
            throw ApiError::field(422, 'validation_error', 'columns', 'Ce champ est réservé aux designs en grille.');
        }
        if (!is_int($body['columns']) || $body['columns'] < 1 || $body['columns'] > self::MAX_COLUMNS) {
            throw ApiError::field(422, 'validation_error', 'columns', 'Un entier de 1 à 12 est attendu.');
        }
    }

    private static function find(Request $request, string $id, string $right): \planHeader
    {
        if ($right === 'w') {
            Auth::requireAdmin($request);
        }
        $design = ctype_digit($id) ? \planHeader::byId((int) $id) : null;
        if (!is_object($design)) {
            throw new ApiError(404, 'design_not_found', 'Design inconnu.');
        }
        if (!$design->hasRight($right, $request->getAttribute('user'))) {
            throw new ApiError(403, 'forbidden', 'Droit insuffisant sur ce design.');
        }
        return $design;
    }

    private static function findItem(\planHeader $design, string $id): \plan
    {
        $plan = ctype_digit($id) ? \plan::byId((int) $id) : null;
        if (!is_object($plan) || (int) $plan->getPlanHeader_id() !== (int) $design->getId()) {
            throw new ApiError(404, 'design_not_found', 'Élément inconnu dans ce design.');
        }
        return $plan;
    }

    private static function target(string $type, mixed $id, Request $request): int
    {
        if (!is_int($id) || $id < 1) {
            throw ApiError::field(422, 'validation_error', 'target_id', 'Un identifiant entier positif est attendu.');
        }
        $user = $request->getAttribute('user');
        $target = match ($type) {
            'eqLogic' => \eqLogic::byId($id),
            'cmd' => \cmd::byId($id),
            'scenario' => \scenario::byId($id),
            'summary' => \jeeObject::byId($id),
            'plan' => \planHeader::byId($id),
        };
        if (!is_object($target) || ($type === 'plan' && !$target->hasRight('r', $user))) {
            throw ApiError::field(422, 'validation_error', 'target_id', 'Cible inconnue.');
        }
        return $id;
    }

    private static function applyItem(\plan $plan, array $body, ?array $display, Request $request): void
    {
        if (array_key_exists('chart', $body)) {
            if ($plan->getLink_type() !== 'chart') {
                throw ApiError::field(422, 'validation_error', 'chart', 'Seul un élément graphique a des réglages de graphique.');
            }
            $plan->setDisplay('chart', self::chart($body['chart'], (array) $plan->getDisplay('chart', [])));
        }
        if (array_key_exists('sankey', $body)) {
            if ($plan->getLink_type() !== 'sankey') {
                throw ApiError::field(422, 'validation_error', 'sankey', 'Seul un élément Sankey a des réglages de Sankey.');
            }
            $plan->setDisplay('sankey', self::sankey($body['sankey'], (array) $plan->getDisplay('sankey', [])));
        }
        if (array_key_exists('indicators', $body)) {
            if ($plan->getLink_type() !== 'indicators') {
                throw ApiError::field(422, 'validation_error', 'indicators', 'Seul un élément Indicateurs a ces réglages.');
            }
            $plan->setDisplay('indicators', self::indicators($body['indicators'], (array) $plan->getDisplay('indicators', [])));
        }
        if (array_key_exists('statusTable', $body)) {
            if ($plan->getLink_type() !== 'statusTable') {
                throw ApiError::field(422, 'validation_error', 'statusTable', 'Seul un Tableau d’états a ces réglages.');
            }
            $plan->setDisplay('statusTable', self::statusTable($body['statusTable'], (array) $plan->getDisplay('statusTable', [])));
        }
        if (array_key_exists('shortcut', $body)) {
            $type = $plan->getLink_type();
            if ($type !== 'shortcut' && $type !== 'plan') {
                throw ApiError::field(422, 'validation_error', 'shortcut', 'Seul un raccourci a ces réglages.');
            }
            $previous = $type === 'plan' ? ['designId' => (int) $plan->getLink_id()] : (array) $plan->getDisplay('shortcut', []);
            $config = self::shortcut($body['shortcut'], $previous, (int) $plan->getPlanHeader_id(), $request);
            $plan->setDisplay('shortcut', $config);
            $plan->setLink_type('shortcut');
        }
        if (array_key_exists('actionGroup', $body)) {
            if ($plan->getLink_type() !== 'actionGroup') {
                throw ApiError::field(422, 'validation_error', 'actionGroup', 'Seul un groupe d’actions a ces réglages.');
            }
            $plan->setDisplay('actionGroup', self::actionGroup($body['actionGroup'], (array) $plan->getDisplay('actionGroup', [])));
        }
        if ((array_key_exists('shortcut', $body) || array_key_exists('actionGroup', $body))
            && strlen(json_encode($plan->getDisplay(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 65535) {
            throw ApiError::field(422, 'validation_error', $plan->getLink_type(), 'Les réglages dépassent la taille acceptée par Jeedom.');
        }
        if (array_key_exists('position', $body)) {
            $position = self::position($body['position'], 'position');
            $plan->setPosition('top', $position['top']);
            $plan->setPosition('left', $position['left']);
        }
        if (array_key_exists('columns', $body)) {
            $plan->setConfiguration('gridColumns', $body['columns']);
        }
        if (array_key_exists('text', $body)) {
            $text = $body['text'];
            if ($plan->getLink_type() === 'section') {
                if (!is_string($text) || trim($text) === '' || mb_strlen(trim($text)) > 100) {
                    throw ApiError::field(422, 'validation_error', 'text', 'Un titre non vide de 100 caractères au plus est attendu.');
                }
                $text = trim($text);
            } elseif (!is_string($text) || mb_strlen($text) > 1000) {
                throw ApiError::field(422, 'validation_error', 'text', 'Un texte de 1 000 caractères au plus est attendu.');
            }
            $plan->setDisplay('text', $text);
        }
        $plan->save();
        if (array_key_exists('display', $body)) {
            \display::replaceForPlan((int) $plan->getId(), (string) $plan->getLink_type(), (int) $plan->getLink_id(), $display);
        }
    }

    private static function buttonFields(array $data, string $field): array
    {
        if (!is_string($data['label'] ?? null) || mb_strlen(trim($data['label'])) > 100) {
            throw ApiError::field(422, 'validation_error', $field . '.label', 'Un libellé de 100 caractères au plus est attendu.');
        }
        if (!is_string($data['icon'] ?? null) || !preg_match('/\A[a-zA-Z0-9:_-]{0,80}\z/', $data['icon'])) {
            throw ApiError::field(422, 'validation_error', $field . '.icon', 'Une icône valide est attendue.');
        }
        return ['label' => trim($data['label']), 'icon' => $data['icon']];
    }

    private static function shortcut(mixed $value, array $previous, int $designId, Request $request): array
    {
        if (!$value instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', 'shortcut', 'Un objet JSON est attendu.');
        }
        $data = (array) $value;
        $kind = $data['kind'] ?? null;
        $key = match ($kind) {
            'design' => 'designId',
            'page' => 'page',
            'external' => 'url',
            default => throw ApiError::field(422, 'validation_error', 'shortcut.kind', 'Destination inconnue.'),
        };
        self::checkFields($data, ['kind', 'label', 'icon', $key], 'shortcut.');
        $destination = $data[$key] ?? null;
        if ($kind === 'design') {
            if (!is_int($destination) || $destination < 1 || ($destination === $designId && $destination !== ($previous['designId'] ?? null))) {
                throw ApiError::field(422, 'validation_error', 'shortcut.designId', 'Choisissez un autre design.');
            }
            if ($destination !== ($previous['designId'] ?? null)) {
                $design = \planHeader::byId($destination);
                if (!is_object($design) || !$design->hasRight('r', $request->getAttribute('user'))) {
                    throw ApiError::field(422, 'validation_error', 'shortcut.designId', 'Cible inconnue.');
                }
            }
        } elseif ($kind === 'page') {
            if (!is_string($destination) || strlen($destination) > 512 || !preg_match('~\A/[a-zA-Z][^\x00-\x20\x7f\\\\]*\z~', $destination)) {
                throw ApiError::field(422, 'validation_error', 'shortcut.page', 'Choisissez une page Jeedom.');
            }
        } else {
            if (!is_string($destination) || strlen($destination) > 2048 || filter_var($destination, FILTER_VALIDATE_URL) === false
                || !preg_match('~\Ahttps?://~i', $destination) || parse_url($destination, PHP_URL_USER) !== null
                || parse_url($destination, PHP_URL_PASS) !== null || str_contains($destination, '\\')) {
                throw ApiError::field(422, 'validation_error', 'shortcut.url', 'Une adresse HTTP ou HTTPS sans identifiants est attendue.');
            }
        }
        return self::buttonFields($data, 'shortcut') + ['kind' => $kind, $key => $destination];
    }

    private static function actionGroup(mixed $value, array $previous): array
    {
        if (!$value instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', 'actionGroup', 'Un objet JSON est attendu.');
        }
        $data = (array) $value;
        self::checkFields($data, ['label', 'icon', 'confirm', 'steps'], 'actionGroup.');
        $button = self::buttonFields($data, 'actionGroup');
        if ($button['label'] === '') {
            throw ApiError::field(422, 'validation_error', 'actionGroup.label', 'Le libellé est obligatoire.');
        }
        if (!is_bool($data['confirm'] ?? null)) {
            throw ApiError::field(422, 'validation_error', 'actionGroup.confirm', 'Un booléen est attendu.');
        }
        $steps = $data['steps'] ?? null;
        if (!is_array($steps) || count($steps) < 1 || count($steps) > 20) {
            throw ApiError::field(422, 'validation_error', 'actionGroup.steps', 'Choisissez entre 1 et 20 actions.');
        }
        $known = (array) ($previous['steps'] ?? []);
        $validated = [];
        foreach ($steps as $index => $step) {
            $field = 'actionGroup.steps.' . $index;
            if (!$step instanceof \stdClass) {
                throw ApiError::field(422, 'validation_error', $field, 'Un objet JSON est attendu.');
            }
            $entry = (array) $step;
            self::checkFields($entry, ['cmdId', 'options'], $field . '.');
            $id = $entry['cmdId'] ?? null;
            if (!is_int($id) || $id < 1) {
                throw ApiError::field(422, 'validation_error', $field . '.cmdId', 'Une commande action est attendue.');
            }
            if (array_key_exists('options', $entry)) {
                if (!$entry['options'] instanceof \stdClass) {
                    throw ApiError::field(422, 'validation_error', $field . '.options', 'Un objet JSON est attendu.');
                }
                $entry['options'] = (array) $entry['options'];
            }
            $cmd = \cmd::byId($id);
            if (!is_object($cmd) || $cmd->getType() !== 'action') {
                if (in_array($entry, $known, true)) {
                    $validated[] = $entry;
                    continue;
                }
                throw ApiError::field(422, 'validation_error', $field . '.cmdId', 'Une commande action est attendue.');
            }
            $options = CmdsController::execOptions($cmd, $entry['options'] ?? [], $field . '.options');
            $required = $cmd->getSubType() === 'message' ? 'message' : $cmd->getSubType();
            if (in_array($required, ['slider', 'color', 'select', 'message'], true)
                && (!array_key_exists($required, $options) || ($required === 'message' && trim($options[$required]) === ''))) {
                throw ApiError::field(422, 'validation_error', $field . '.options.' . $required, 'Renseignez le paramètre de cette commande.');
            }
            foreach (['select' => 512, 'title' => 200, 'message' => 1000] as $key => $max) {
                if (isset($options[$key]) && mb_strlen($options[$key]) > $max) {
                    throw ApiError::field(422, 'validation_error', $field . '.options.' . $key, 'Texte trop long.');
                }
            }
            $validated[] = ['cmdId' => $id] + ($options === [] ? [] : ['options' => $options]);
        }
        return $button + ['confirm' => $data['confirm'], 'steps' => $validated];
    }

    private static function statusTable(mixed $value, array $previous): array
    {
        if (!$value instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', 'statusTable', 'Un objet JSON est attendu.');
        }
        $data = (array) $value;
        self::checkFields($data, ['title', 'items'], 'statusTable.');
        if (!is_string($data['title'] ?? null) || mb_strlen($data['title']) > 100) {
            throw ApiError::field(422, 'validation_error', 'statusTable.title', 'Un titre de 100 caractères au plus est attendu.');
        }
        $items = $data['items'] ?? null;
        if (!is_array($items) || $items === [] || count($items) > 50) {
            throw ApiError::field(422, 'validation_error', 'statusTable.items', 'Choisissez entre 1 et 50 états.');
        }
        $known = array_column((array) ($previous['items'] ?? []), null, 'cmdId');
        $seen = [];
        foreach ($items as $index => $item) {
            $field = 'statusTable.items.' . $index;
            if (!$item instanceof \stdClass) {
                throw ApiError::field(422, 'validation_error', $field, 'Un objet JSON est attendu.');
            }
            $entry = (array) $item;
            self::checkFields($entry, ['cmdId', 'label', 'watch'], $field . '.');
            $id = $entry['cmdId'] ?? null;
            if (!is_int($id) || $id < 1 || isset($seen[$id])) {
                throw ApiError::field(422, 'validation_error', $field . '.cmdId', 'Chaque état a sa propre commande d’information.');
            }
            $seen[$id] = true;
            if (array_key_exists('label', $entry) && (!is_string($entry['label']) || mb_strlen($entry['label']) > 80)) {
                throw ApiError::field(422, 'validation_error', $field . '.label', 'Un libellé de 80 caractères au plus est attendu.');
            }
            $cmd = \cmd::byId($id);
            $info = is_object($cmd) && $cmd->getType() === 'info';
            $old = (array) ($known[$id] ?? []);
            if (!$info && $old === []) {
                throw ApiError::field(422, 'validation_error', $field . '.cmdId', 'Une commande d’information est attendue.');
            }
            if (array_key_exists('watch', $entry)) {
                $watch = self::statusWatch($entry['watch'], $field . '.watch');
                $subType = $info ? $cmd->getSubType() : null;
                if ($subType !== self::WATCH_SUBTYPES[$watch['operator']] && $watch != (array) ($old['watch'] ?? [])) {
                    throw ApiError::field(422, 'validation_error', $field . '.watch', 'La règle de surveillance ne correspond pas au type de commande.');
                }
                $entry['watch'] = $watch;
            }
            $data['items'][$index] = $entry;
        }
        return $data;
    }

    private static function statusWatch(mixed $value, string $field): array
    {
        if (!$value instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', $field, 'Un objet JSON est attendu.');
        }
        $watch = (array) $value;
        $operator = $watch['operator'] ?? null;
        if (!is_string($operator) || !isset(self::WATCH_SUBTYPES[$operator])) {
            throw ApiError::field(422, 'validation_error', $field . '.operator', 'Comparaison de surveillance inconnue.');
        }
        $subType = self::WATCH_SUBTYPES[$operator];
        self::checkFields($watch, $subType === 'binary' ? ['operator'] : ['operator', 'value'], $field . '.');
        $comparison = $watch['value'] ?? null;
        if ($subType === 'numeric' && ((!is_int($comparison) && !is_float($comparison)) || !is_finite($comparison))) {
            throw ApiError::field(422, 'validation_error', $field . '.value', 'Un nombre fini est attendu.');
        }
        if ($subType === 'string') {
            if (!is_string($comparison) || trim($comparison) === '' || mb_strlen(trim($comparison)) > 100) {
                throw ApiError::field(422, 'validation_error', $field . '.value', 'Une valeur de 1 à 100 caractères est attendue.');
            }
            $watch['value'] = trim($comparison);
        }
        return $watch;
    }

    private static function indicators(mixed $value, array $previous): array
    {
        if (!$value instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', 'indicators', 'Un objet JSON est attendu.');
        }
        $data = (array) $value;
        self::checkFields($data, ['title', 'items'], 'indicators.');
        if (!is_string($data['title'] ?? null) || mb_strlen($data['title']) > 100) {
            throw ApiError::field(422, 'validation_error', 'indicators.title', 'Un titre de 100 caractères au plus est attendu.');
        }
        $items = $data['items'] ?? null;
        if (!is_array($items) || $items === [] || count($items) > 12) {
            throw ApiError::field(422, 'validation_error', 'indicators.items', 'Choisissez entre 1 et 12 indicateurs.');
        }
        $known = array_column((array) ($previous['items'] ?? []), null, 'cmdId');
        $seen = [];
        foreach ($items as $index => $item) {
            $field = 'indicators.items.' . $index;
            if (!$item instanceof \stdClass) {
                throw ApiError::field(422, 'validation_error', $field, 'Un objet JSON est attendu.');
            }
            $entry = (array) $item;
            self::checkFields($entry, ['cmdId', 'label', 'sparkline', 'threshold'], $field . '.');
            $id = $entry['cmdId'] ?? null;
            if (!is_int($id) || $id < 1 || isset($seen[$id])) {
                throw ApiError::field(422, 'validation_error', $field . '.cmdId', 'Chaque indicateur a sa propre commande d’information.');
            }
            $seen[$id] = true;
            if (array_key_exists('label', $entry) && (!is_string($entry['label']) || mb_strlen($entry['label']) > 80)) {
                throw ApiError::field(422, 'validation_error', $field . '.label', 'Un libellé de 80 caractères au plus est attendu.');
            }
            if (array_key_exists('sparkline', $entry) && !is_bool($entry['sparkline'])) {
                throw ApiError::field(422, 'validation_error', $field . '.sparkline', 'Un booléen est attendu.');
            }
            $old = (array) ($known[$id] ?? []);
            $cmd = \cmd::byId($id);
            $info = is_object($cmd) && $cmd->getType() === 'info';
            $subType = $info ? $cmd->getSubType() : null;
            if (!$info && !isset($known[$id])) {
                throw ApiError::field(422, 'validation_error', $field . '.cmdId', 'Une commande d’information est attendue.');
            }
            if (($entry['sparkline'] ?? false) && !($old['sparkline'] ?? false)
                && (!in_array($subType, ['numeric', 'binary'], true) || !$cmd->getIsHistorized())) {
                throw ApiError::field(422, 'validation_error', $field . '.sparkline', 'La mini-courbe nécessite une commande numérique ou binaire historisée.');
            }
            if (array_key_exists('threshold', $entry)) {
                $entry['threshold'] = self::indicatorThreshold($entry['threshold'], $field . '.threshold');
                if ($subType !== 'numeric' && $entry['threshold'] != (array) ($old['threshold'] ?? [])) {
                    throw ApiError::field(422, 'validation_error', $field . '.threshold', 'Le seuil nécessite une commande numérique.');
                }
            }
            $data['items'][$index] = $entry;
        }
        return $data;
    }

    private static function indicatorThreshold(mixed $value, string $field): array
    {
        if (!$value instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', $field, 'Un objet JSON est attendu.');
        }
        $threshold = (array) $value;
        self::checkFields($threshold, ['operator', 'value', 'tone'], $field . '.');
        if (!in_array($threshold['operator'] ?? null, ['below', 'above'], true)
            || !in_array($threshold['tone'] ?? null, ['warning', 'danger', 'success'], true)
            || (!is_int($threshold['value'] ?? null) && !is_float($threshold['value'] ?? null)) || !is_finite($threshold['value'])) {
            throw ApiError::field(422, 'validation_error', $field, 'Le seuil doit avoir un sens, une valeur numérique et une couleur valides.');
        }
        return $threshold;
    }

    private static function chart(mixed $value, array $previous): array
    {
        if (!$value instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', 'chart', 'Un objet JSON est attendu.');
        }
        $data = (array) $value;
        self::checkFields($data, ['commands', 'period', 'title', 'showLegend'], 'chart.');
        if (!is_array($data['commands'] ?? null) || $data['commands'] === []) {
            throw ApiError::field(422, 'validation_error', 'chart.commands', 'Sélectionnez au moins une commande historisée.');
        }
        if (!in_array($data['period'] ?? null, self::CHART_PERIODS, true)) {
            throw ApiError::field(422, 'validation_error', 'chart.period', 'Période inconnue.');
        }
        if (!is_string($data['title'] ?? null) || mb_strlen($data['title']) > 100) {
            throw ApiError::field(422, 'validation_error', 'chart.title', 'Un titre de 100 caractères au plus est attendu.');
        }
        if (!is_bool($data['showLegend'] ?? null)) {
            throw ApiError::field(422, 'validation_error', 'chart.showLegend', 'Un booléen est attendu.');
        }
        $seen = [];
        foreach ($data['commands'] as $id) {
            if (!is_int($id) || $id < 1 || isset($seen[$id])) {
                throw ApiError::field(422, 'validation_error', 'chart.commands', 'Des identifiants entiers, positifs et uniques sont attendus.');
            }
            $seen[$id] = true;
            if (in_array($id, $previous['commands'] ?? [], true)) {
                continue;
            }
            $cmd = \cmd::byId($id);
            if (!is_object($cmd) || $cmd->getType() !== 'info' || !in_array($cmd->getSubType(), ['numeric', 'binary'], true) || !$cmd->getIsHistorized()) {
                throw ApiError::field(422, 'validation_error', 'chart.commands', 'Seules les commandes numériques ou binaires historisées sont acceptées.');
            }
        }
        return $data;
    }

    /**
     * Valide un diagramme de Sankey (DesignSankey) : nœuds uniques, flux entre nœuds connus,
     * sans boucle ni circuit, une commande info numérique historisée par flux. Une commande
     * déjà enregistrée n'est pas revérifiée, comme pour `chart`.
     */
    private static function sankey(mixed $value, array $previous): array
    {
        if (!$value instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', 'sankey', 'Un objet JSON est attendu.');
        }
        $data = json_decode((string) json_encode($value), true);
        self::checkFields($data, ['nodes', 'flows', 'period', 'mode', 'title'], 'sankey.');
        $nodes = $data['nodes'] ?? null;
        if (!is_array($nodes) || !array_is_list($nodes) || count($nodes) < 2 || count($nodes) > 30) {
            throw ApiError::field(422, 'validation_error', 'sankey.nodes', 'Entre 2 et 30 nœuds sont attendus.');
        }
        $ids = [];
        foreach ($nodes as $node) {
            if (!is_array($node) || array_diff(array_keys($node), ['id', 'label']) !== [] || !is_string($node['id'] ?? null)
                || !preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $node['id']) || isset($ids[$node['id']])
                || !is_string($node['label'] ?? null) || $node['label'] === '' || mb_strlen($node['label']) > 50) {
                throw ApiError::field(422, 'validation_error', 'sankey.nodes', 'Chaque nœud a un identifiant unique (lettres, chiffres, - ou _) et un libellé de 50 caractères au plus.');
            }
            $ids[$node['id']] = [];
        }
        $flows = $data['flows'] ?? null;
        if (!is_array($flows) || !array_is_list($flows) || $flows === [] || count($flows) > 50) {
            throw ApiError::field(422, 'validation_error', 'sankey.flows', 'Entre 1 et 50 flux sont attendus.');
        }
        $previousCmds = array_column((array) ($previous['flows'] ?? []), 'cmdId');
        $cmds = [];
        foreach ($flows as $flow) {
            if (!is_array($flow) || array_diff(array_keys($flow), ['source', 'target', 'cmdId']) !== []
                || !is_string($flow['source'] ?? null) || !is_string($flow['target'] ?? null)
                || !isset($ids[$flow['source']], $ids[$flow['target']]) || $flow['source'] === $flow['target']) {
                throw ApiError::field(422, 'validation_error', 'sankey.flows', 'Chaque flux relie deux nœuds différents du schéma.');
            }
            $id = $flow['cmdId'] ?? null;
            if (!is_int($id) || $id < 1 || isset($cmds[$id])) {
                throw ApiError::field(422, 'validation_error', 'sankey.flows', 'Chaque flux a sa propre commande.');
            }
            $cmds[$id] = true;
            if (!in_array($id, $previousCmds, true)) {
                $cmd = \cmd::byId($id);
                if (!is_object($cmd) || $cmd->getType() !== 'info' || $cmd->getSubType() !== 'numeric' || !$cmd->getIsHistorized()) {
                    throw ApiError::field(422, 'validation_error', 'sankey.flows', 'Seules les commandes numériques historisées sont acceptées.');
                }
            }
            $ids[$flow['source']][] = $flow['target'];
        }
        // Parcours en profondeur : un nœud retrouvé sur le chemin en cours ferme un circuit.
        $state = [];
        $visit = static function (string $node) use (&$visit, &$state, $ids): void {
            $state[$node] = 1;
            foreach ($ids[$node] as $next) {
                if (($state[$next] ?? 0) === 1) {
                    throw ApiError::field(422, 'validation_error', 'sankey.flows', 'Les flux ne doivent pas former de circuit.');
                }
                if (!isset($state[$next])) {
                    $visit($next);
                }
            }
            $state[$node] = 2;
        };
        foreach (array_keys($ids) as $node) {
            if (!isset($state[$node])) {
                $visit((string) $node);
            }
        }
        if (!in_array($data['period'] ?? null, self::SANKEY_PERIODS, true)) {
            throw ApiError::field(422, 'validation_error', 'sankey.period', 'Période inconnue.');
        }
        if (array_key_exists('mode', $data) && !in_array($data['mode'], self::SANKEY_MODES, true)) {
            throw ApiError::field(422, 'validation_error', 'sankey.mode', 'Valeurs possibles : delta, sum, avg.');
        }
        if (!is_string($data['title'] ?? null) || mb_strlen($data['title']) > 100) {
            throw ApiError::field(422, 'validation_error', 'sankey.title', 'Un titre de 100 caractères au plus est attendu.');
        }
        return $data;
    }

    /** @return array{top: int, left: int} */
    private static function position(mixed $value, string $field): array
    {
        $value = $value instanceof \stdClass ? (array) $value : $value;
        if (!is_array($value) || array_keys($value) != ['top', 'left'] && array_keys($value) != ['left', 'top']) {
            throw ApiError::field(422, 'validation_error', $field, 'Un objet {top, left} est attendu.');
        }
        foreach (['top', 'left'] as $key) {
            if (!is_int($value[$key]) || $value[$key] < 0) {
                throw ApiError::field(422, 'validation_error', $field . '.' . $key, 'Un entier positif ou nul est attendu.');
            }
        }
        return ['top' => $value['top'], 'left' => $value['left']];
    }

    private static function display(mixed $value): ?array
    {
        if (!$value instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', 'display', 'Un objet JSON est attendu.');
        }
        $data = (array) $value;
        self::checkFields($data, ['template', 'template_parameters'], 'display.');
        $template = $data['template'] ?? null;
        if ($template !== null && (!is_string($template) || trim($template) === '' || mb_strlen($template) > 127)) {
            throw ApiError::field(422, 'validation_error', 'display.template', 'Une clé de rendu de 1 à 127 caractères est attendue.');
        }
        if (array_key_exists('template_parameters', $data) && !$data['template_parameters'] instanceof \stdClass) {
            throw ApiError::field(422, 'validation_error', 'display.template_parameters', 'Un objet JSON est attendu.');
        }
        return $data;
    }

    private static function designBody(array $body, bool $creating = false): array
    {
        $fields = $creating ? [...self::DESIGN_FIELDS, 'layout'] : self::DESIGN_FIELDS;
        if ($unknown = array_diff(array_keys($body), $fields)) {
            throw ApiError::field(422, 'validation_error', (string) reset($unknown), 'Champ inconnu ou non modifiable.');
        }
        if (array_key_exists('layout', $body) && !in_array($body['layout'], ['free', 'grid'], true)) {
            throw ApiError::field(422, 'validation_error', 'layout', 'Valeurs possibles : free, grid.');
        }
        if (array_key_exists('name', $body)) {
            $body['name'] = self::name($body['name']);
        }
        if (array_key_exists('icon', $body) && !is_string($body['icon'])) {
            throw ApiError::field(422, 'validation_error', 'icon', 'Un texte est attendu.');
        }
        if (array_key_exists('order', $body) && !is_int($body['order'])) {
            throw ApiError::field(422, 'validation_error', 'order', 'Un entier est attendu.');
        }
        foreach (['width', 'height'] as $field) {
            if (array_key_exists($field, $body) && (!is_int($body[$field]) || $body[$field] < 1)) {
                throw ApiError::field(422, 'validation_error', $field, 'Un entier positif est attendu.');
            }
        }
        if (array_key_exists('backgroundColor', $body) && (!is_string($body['backgroundColor']) || !preg_match('/^#[0-9a-fA-F]{6}$/', $body['backgroundColor']))) {
            throw ApiError::field(422, 'validation_error', 'backgroundColor', 'Une couleur #rrggbb est attendue.');
        }
        if (array_key_exists('backgroundTransparent', $body) && !is_bool($body['backgroundTransparent'])) {
            throw ApiError::field(422, 'validation_error', 'backgroundTransparent', 'Un booléen est attendu.');
        }
        return $body;
    }

    private static function name(mixed $name): string
    {
        if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 127) {
            throw ApiError::field(422, 'validation_error', 'name', 'Un texte non vide de 127 caractères au plus est attendu.');
        }
        return trim($name);
    }

    private static function applyDesign(\planHeader $design, array $body): void
    {
        $map = ['icon' => 'icon', 'layout' => 'layout', 'width' => 'desktopSizeX', 'height' => 'desktopSizeY', 'backgroundColor' => 'backgroundColor'];
        foreach ($map as $field => $key) {
            if (array_key_exists($field, $body)) {
                $design->setConfiguration($key, $body[$field]);
            }
        }
        if (array_key_exists('backgroundTransparent', $body)) {
            $design->setConfiguration('backgroundTransparent', $body['backgroundTransparent'] ? 1 : 0);
        }
        if (array_key_exists('name', $body)) {
            $design->setName($body['name']);
        }
        if (array_key_exists('order', $body)) {
            $design->setOrder($body['order']);
        }
        try {
            $design->save();
        } catch (\Exception $e) {
            throw new ApiError(422, 'validation_error', $e->getMessage());
        }
    }

    private static function checkFields(array $data, array $allowed, string $prefix): void
    {
        $unknown = array_diff(array_keys($data), $allowed);
        if ($unknown !== []) {
            throw ApiError::field(422, 'validation_error', $prefix . reset($unknown), 'Champ inconnu ou non modifiable.');
        }
    }

    private static function summary(\planHeader $design): array
    {
        return [
            'id' => (int) $design->getId(),
            'name' => (string) $design->getName(),
            'icon' => (string) $design->getConfiguration('icon', ''),
            'order' => (int) $design->getOrder(),
        ];
    }

    private static function toArray(\planHeader $design): array
    {
        $grid = self::isGrid($design);
        $plans = (array) $design->getPlan();
        if ($grid) {
            $plans = self::gridPlans($design, $plans);
        }
        $displays = \display::byPlanIds(array_map(static fn ($plan) => (int) $plan->getId(), $plans));
        $path = $design->getImagePath();
        return self::summary($design) + [
            'layout' => $grid ? 'grid' : 'free',
            'width' => max(1, (int) $design->getConfiguration('desktopSizeX', 500)),
            'height' => max(1, (int) $design->getConfiguration('desktopSizeY', 500)),
            'backgroundColor' => (string) $design->getConfiguration('backgroundColor', '#ffffff'),
            'backgroundTransparent' => (bool) $design->getConfiguration('backgroundTransparent', 1),
            'hasBackground' => $path !== null && is_file($path),
            'items' => array_map(static fn ($plan) => self::item($plan, $displays), $plans),
        ];
    }

    /** @param array<int, \display> $displays */
    private static function item(\plan $plan, array $displays): array
    {
        $type = (string) $plan->getLink_type();
        $item = [
            'id' => (int) $plan->getId(),
            'type' => $type,
            'target_id' => in_array($type, self::TYPES_WITHOUT_TARGET, true) ? null : (int) $plan->getLink_id(),
            'position' => ['top' => (int) $plan->getPosition('top', 0), 'left' => (int) $plan->getPosition('left', 0)],
            'supported' => in_array($type, self::TYPES, true),
        ];
        $columns = $plan->getConfiguration('gridColumns');
        if (is_int($columns) && $columns >= 1 && $columns <= self::MAX_COLUMNS) {
            $item['columns'] = $columns;
        }
        if ($type === 'text' || $type === 'section') {
            $item['text'] = (string) $plan->getDisplay('text', '');
        }
        if (in_array($type, self::CONFIG_TYPES, true)) {
            $item[$type] = $plan->getDisplay($type);
        }
        $row = $displays[(int) $plan->getId()] ?? null;
        if ($row !== null) {
            $item['display'] = ['template' => $row->getTemplate(), 'template_parameters' => $row->getTemplateParameters()];
        }
        return $item;
    }
}
