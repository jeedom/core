<?php
declare(strict_types=1);

namespace Jeedom\Api\Rest;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Ressource /references/completions (core/api/rest/openapi.yaml) : propositions pour compléter
 * une référence lisible `#[objet][équipement][commande]#` pendant la saisie.
 *
 * - sans paramètre : les objets ;
 * - `object` : les équipements et les scénarios de cet objet ;
 * - `object` et `eqLogic` : les commandes de cet équipement.
 *
 * Les noms sont comparés comme dans fromHumanReadable (égalité stricte du nom, « Aucun » pour
 * les éléments sans objet). Seuls les éléments que l'utilisateur du jeton peut lire sont renvoyés.
 * La référence d'un scénario suit le format du Core, `#[groupe][objet][scénario]#`.
 */
final class ReferencesController
{
    private const MAX_NAME_LENGTH = 255;

    public function completions(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $user = $request->getAttribute('user');
        $objectName = self::name($query, 'object');
        $eqLogicName = self::name($query, 'eqLogic');
        if ($eqLogicName !== null && $objectName === null) {
            throw ApiError::field(422, 'validation_error', 'object', 'L’objet est obligatoire pour lister les commandes d’un équipement.');
        }
        $items = match (true) {
            $objectName === null => self::objects($user),
            $eqLogicName === null => self::children($objectName, $user),
            default => self::commands($objectName, $eqLogicName, $user),
        };
        return Json::respond($response, ['items' => $items, 'total' => count($items)]);
    }

    /** Nom affiché pour les éléments sans objet, identique à celui de eqLogic::getHumanName. */
    public static function noObjectName(): string
    {
        return (string) __('Aucun', dirname(__DIR__, 4) . '/core/class/eqLogic.class.php');
    }

    private static function name(array $query, string $key): ?string
    {
        if (!array_key_exists($key, $query)) {
            return null;
        }
        $value = $query[$key];
        if (!is_string($value) || $value === '' || mb_strlen($value) > self::MAX_NAME_LENGTH || str_contains($value, "\0")) {
            throw ApiError::field(422, 'validation_error', $key, 'Un nom de ' . self::MAX_NAME_LENGTH . ' caractères au plus est attendu.');
        }
        return $value;
    }

    /** @return list<array<string, mixed>> */
    private static function objects(\user $user): array
    {
        $items = [];
        foreach (self::tree(null) as $object) {
            if ($object->hasRight('r', $user)) {
                $items[] = [
                    'kind' => 'object',
                    'id' => (int) $object->getId(),
                    'name' => (string) $object->getName(),
                    'reference' => null,
                ];
            }
        }
        $items[] = ['kind' => 'object', 'id' => null, 'name' => self::noObjectName(), 'reference' => null];
        return $items;
    }

    /** @return list<\jeeObject> objets dans l'ordre de l'arbre, masqués compris */
    private static function tree(?\jeeObject $parent): array
    {
        $result = [];
        foreach ((array) ($parent === null ? \jeeObject::rootObject(true, false) : $parent->getChild(false)) as $object) {
            if (is_object($object)) {
                $result[] = $object;
                array_push($result, ...self::tree($object));
            }
        }
        return $result;
    }

    /**
     * Identifiant de l'objet nommé : null pour « Aucun », false s'il est inconnu ou illisible.
     */
    private static function objectId(string $name, \user $user): int|null|false
    {
        $object = \jeeObject::byName($name);
        if (is_object($object)) {
            return $object->hasRight('r', $user) ? (int) $object->getId() : false;
        }
        return in_array($name, [self::noObjectName(), 'Aucun', 'None'], true) ? null : false;
    }

    /** @return list<array<string, mixed>> */
    private static function children(string $objectName, \user $user): array
    {
        $objectId = self::objectId($objectName, $user);
        if ($objectId === false) {
            return [];
        }
        $eqLogics = array_filter((array) \eqLogic::byObjectId($objectId, false), static fn ($eqLogic) => is_object($eqLogic) && $eqLogic->hasRight('r', $user));
        usort($eqLogics, static fn ($a, $b) => [(int) $a->getOrder(), $a->getName(), (int) $a->getId()] <=> [(int) $b->getOrder(), $b->getName(), (int) $b->getId()]);
        $scenarios = array_filter((array) \scenario::all(), static fn ($scenario) => is_object($scenario)
            && (is_numeric($scenario->getObject_id()) && (int) $scenario->getObject_id() > 0 ? (int) $scenario->getObject_id() : null) === $objectId
            && $scenario->hasRight('r', $user));
        usort($scenarios, static fn ($a, $b) => [(string) $a->getGroup(), $a->getName(), (int) $a->getId()] <=> [(string) $b->getGroup(), $b->getName(), (int) $b->getId()]);

        $items = [];
        foreach ($eqLogics as $eqLogic) {
            $items[] = [
                'kind' => 'eqLogic',
                'id' => (int) $eqLogic->getId(),
                'name' => (string) $eqLogic->getName(),
                'reference' => '#' . $eqLogic->getHumanName() . '#',
                'eqType' => (string) $eqLogic->getEqType_name(),
                'isEnable' => (bool) (int) $eqLogic->getIsEnable(),
            ];
        }
        foreach ($scenarios as $scenario) {
            $items[] = [
                'kind' => 'scenario',
                'id' => (int) $scenario->getId(),
                'name' => (string) $scenario->getName(),
                'reference' => '#' . $scenario->getHumanName(true) . '#',
                'group' => (string) $scenario->getGroup(),
                'isEnable' => (bool) (int) $scenario->getIsActive(),
            ];
        }
        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function commands(string $objectName, string $eqLogicName, \user $user): array
    {
        if (self::objectId($objectName, $user) === false) {
            return [];
        }
        $items = [];
        foreach ((array) \eqLogic::byObjectNameEqLogicName($objectName, $eqLogicName) as $eqLogic) {
            if (!is_object($eqLogic) || !$eqLogic->hasRight('r', $user)) {
                continue;
            }
            $cmds = array_filter((array) $eqLogic->getCmd(), static fn ($cmd) => is_object($cmd) && $cmd->hasRight($user));
            usort($cmds, static fn ($a, $b) => [(int) $a->getOrder(), $a->getName(), (int) $a->getId()] <=> [(int) $b->getOrder(), $b->getName(), (int) $b->getId()]);
            foreach ($cmds as $cmd) {
                $item = [
                    'kind' => 'cmd',
                    'id' => (int) $cmd->getId(),
                    'name' => (string) $cmd->getName(),
                    'reference' => '#' . $cmd->getHumanName() . '#',
                    'type' => (string) $cmd->getType(),
                    'subType' => (string) $cmd->getSubType(),
                ];
                if ((string) $cmd->getUnite() !== '') {
                    $item['unite'] = (string) $cmd->getUnite();
                }
                $items[] = $item;
            }
        }
        return $items;
    }
}
