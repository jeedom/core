<?php
declare(strict_types=1);

use Jeedom\Api\Rest\ApiError;
use Jeedom\Api\Rest\ReferencesController;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

function __(string $text, string $file = ''): string
{
    return $text;
}

final class user
{
    public function __construct(public string $login) {}
}

/** Droit de lecture refusé à l'utilisateur « restreint » pour les éléments nommés « Privé… ». */
function readable(string $name, user $user): bool
{
    return $user->login !== 'restreint' || !str_starts_with($name, 'Privé');
}

final class jeeObject
{
    /** @var list<jeeObject> */
    public static array $all = [];

    public function __construct(private int $id, private string $name, private ?int $father = null) {}
    public static function byName(string $name): ?self
    {
        foreach (self::$all as $object) {
            if ($object->name === $name) return $object;
        }
        return null;
    }
    public static function rootObject(bool $all, bool $visible): array
    {
        return array_values(array_filter(self::$all, static fn ($object) => $object->father === null));
    }
    public function getChild(bool $visible): array
    {
        return array_values(array_filter(self::$all, fn ($object) => $object->father === $this->id));
    }
    public function getId(): int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function hasRight(string $right, user $user): bool { return readable($this->name, $user); }
}

final class eqLogic
{
    /** @var list<eqLogic> */
    public static array $all = [];
    /** @var list<cmd> */
    public array $cmds = [];

    public function __construct(private int $id, private string $name, private ?int $objectId, private int $order = 0, private bool $enabled = true) {}
    public static function byObjectId(?int $objectId, bool $onlyEnable): array
    {
        return array_values(array_filter(self::$all, static fn ($eqLogic) => $eqLogic->objectId === $objectId));
    }
    public static function byObjectNameEqLogicName(string $objectName, string $name): array
    {
        $object = jeeObject::byName($objectName);
        $objectId = $objectName === 'Aucun' ? null : $object?->getId();
        if ($objectName !== 'Aucun' && $object === null) return [];
        return array_values(array_filter(self::$all, static fn ($eqLogic) => $eqLogic->name === $name && $eqLogic->objectId === $objectId));
    }
    public function getId(): int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getOrder(): int { return $this->order; }
    public function getEqType_name(): string { return 'virtual'; }
    public function getIsEnable(): int { return (int) $this->enabled; }
    public function getCmd(): array { return $this->cmds; }
    public function hasRight(string $right, user $user): bool { return readable($this->name, $user); }
    public function getHumanName(): string
    {
        $object = array_values(array_filter(jeeObject::$all, fn ($object) => $object->getId() === $this->objectId))[0] ?? null;
        return '[' . ($object?->getName() ?? 'Aucun') . '][' . $this->name . ']';
    }
}

final class cmd
{
    public function __construct(private int $id, private string $name, private eqLogic $eqLogic, private string $type = 'info', private string $unite = '', private int $order = 0) {}
    public function getId(): int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getOrder(): int { return $this->order; }
    public function getType(): string { return $this->type; }
    public function getSubType(): string { return $this->type === 'info' ? 'numeric' : 'other'; }
    public function getUnite(): string { return $this->unite; }
    public function hasRight(user $user): bool { return readable($this->name, $user); }
    public function getHumanName(): string { return $this->eqLogic->getHumanName() . '[' . $this->name . ']'; }
}

final class scenario
{
    /** @var list<scenario> */
    public static array $all = [];

    public function __construct(private int $id, private string $name, private mixed $objectId, private string $group = '') {}
    public static function all(): array { return self::$all; }
    public function getId(): int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getGroup(): string { return $this->group; }
    public function getObject_id(): mixed { return $this->objectId; }
    public function getIsActive(): int { return 1; }
    public function hasRight(string $right, user $user): bool { return readable($this->name, $user); }
    public function getHumanName(bool $complete): string
    {
        $object = array_values(array_filter(jeeObject::$all, fn ($object) => $object->getId() === $this->objectId))[0] ?? null;
        return '[' . ($this->group !== '' ? $this->group : 'Aucun') . '][' . ($object?->getName() ?? 'Aucun') . '][' . $this->name . ']';
    }
}

function expectSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': ' . var_export($actual, true));
    }
}

function expectError(int $status, string $code, callable $call): void
{
    try {
        $call();
    } catch (ApiError $error) {
        expectSame($status, $error->status, 'Statut HTTP de ' . $code);
        expectSame($code, $error->errorCode, 'Code de l’erreur');
        return;
    }
    throw new RuntimeException('Erreur attendue : ' . $code);
}

function completions(array $query = [], string $login = 'admin'): array
{
    $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/references/completions')
        ->withAttribute('user', new user($login))
        ->withQueryParams($query);
    $response = (new ReferencesController())->completions($request, (new ResponseFactory())->createResponse());
    $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    expectSame(count($body['items']), $body['total'], 'Total cohérent');
    return $body['items'];
}

$maison = new jeeObject(1, 'Maison');
$salon = new jeeObject(2, 'Salon', 1);
$prive = new jeeObject(3, 'Privé');
jeeObject::$all = [$maison, $salon, $prive];
$lampe = new eqLogic(10, 'Lampe', 2, 1);
$thermo = new eqLogic(11, 'Thermomètre', 2, 0, false);
$orphelin = new eqLogic(12, 'Sans pièce', null);
$secret = new eqLogic(13, 'Privé capteur', 2, 2);
eqLogic::$all = [$lampe, $thermo, $orphelin, $secret];
$lampe->cmds = [new cmd(100, 'Off', $lampe, 'action', '', 2), new cmd(101, 'Etat', $lampe, 'info', '', 1), new cmd(102, 'Privé code', $lampe)];
$thermo->cmds = [new cmd(110, 'Température', $thermo, 'info', '°C')];
scenario::$all = [new scenario(20, 'Réveil', 2, 'Matin'), new scenario(21, 'Global', null), new scenario(22, 'Ancien', '-1'), new scenario(23, 'Privé scénario', 2)];

// Objets : ordre de l'arbre, puis « Aucun ».
expectSame([
    ['kind' => 'object', 'id' => 1, 'name' => 'Maison', 'reference' => null],
    ['kind' => 'object', 'id' => 2, 'name' => 'Salon', 'reference' => null],
    ['kind' => 'object', 'id' => 3, 'name' => 'Privé', 'reference' => null],
    ['kind' => 'object', 'id' => null, 'name' => 'Aucun', 'reference' => null],
], completions(), 'Objets');
expectSame(['Maison', 'Salon', 'Aucun'], array_column(completions([], 'restreint'), 'name'), 'Objets illisibles exclus');

// Équipements puis scénarios d'un objet.
$children = completions(['object' => 'Salon']);
expectSame(['eqLogic:Thermomètre', 'eqLogic:Lampe', 'eqLogic:Privé capteur', 'scenario:Privé scénario', 'scenario:Réveil'],
    array_map(static fn ($item) => $item['kind'] . ':' . $item['name'], $children), 'Équipements triés puis scénarios');
expectSame(['kind' => 'eqLogic', 'id' => 11, 'name' => 'Thermomètre', 'reference' => '#[Salon][Thermomètre]#', 'eqType' => 'virtual', 'isEnable' => false],
    $children[0], 'Équipement');
expectSame('#[Matin][Salon][Réveil]#', $children[4]['reference'], 'Référence de scénario au format du Core');
expectSame(['Thermomètre', 'Lampe', 'Réveil'], array_column(completions(['object' => 'Salon'], 'restreint'), 'name'), 'Enfants illisibles exclus');
expectSame(['Sans pièce', 'Ancien', 'Global'], array_column(completions(['object' => 'Aucun']), 'name'), 'Éléments sans objet');
expectSame([], completions(['object' => 'Cuisine']), 'Objet inconnu');
expectSame([], completions(['object' => 'Privé'], 'restreint'), 'Objet illisible');

// Commandes d'un équipement.
$cmds = completions(['object' => 'Salon', 'eqLogic' => 'Lampe']);
expectSame(['Privé code', 'Etat', 'Off'], array_column($cmds, 'name'), 'Commandes triées');
expectSame(['kind' => 'cmd', 'id' => 101, 'name' => 'Etat', 'reference' => '#[Salon][Lampe][Etat]#', 'type' => 'info', 'subType' => 'numeric'], $cmds[1], 'Commande');
expectSame('°C', completions(['object' => 'Salon', 'eqLogic' => 'Thermomètre'])[0]['unite'], 'Unité');
expectSame(['Etat', 'Off'], array_column(completions(['object' => 'Salon', 'eqLogic' => 'Lampe'], 'restreint'), 'name'), 'Commandes illisibles exclues');
expectSame([], completions(['object' => 'Salon', 'eqLogic' => 'Privé capteur'], 'restreint'), 'Équipement illisible');
expectSame([], completions(['object' => 'Maison', 'eqLogic' => 'Lampe']), 'Équipement d’un autre objet');

// Paramètres invalides.
expectError(422, 'validation_error', fn () => completions(['eqLogic' => 'Lampe']));
expectError(422, 'validation_error', fn () => completions(['object' => '']));
expectError(422, 'validation_error', fn () => completions(['object' => ['Salon']]));
expectError(422, 'validation_error', fn () => completions(['object' => str_repeat('a', 256)]));

echo "Complétion des références : OK\n";
