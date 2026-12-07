<?php
declare(strict_types=1);

use Jeedom\Api\Rest\ApiError;
use Jeedom\Api\Rest\ObjectsController;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

final class user
{
    public function __construct(private string $profile) {}
    public function getProfils(): string { return $this->profile; }
}

final class jeeObject
{
    /** @var array<int, jeeObject> */
    public static array $objects = [];
    public bool $readable = true;
    /** @var array<string, string> */
    public array $image = [];
    /** @var list<array{string, string}> */
    public array $saved = [];

    public function __construct(private int $id) {}
    public static function byId(mixed $id): ?self { return self::$objects[(int) $id] ?? null; }
    public function getId(): int { return $this->id; }
    public function getFather_id(): ?int { return null; }
    public function hasRight(string $right, mixed $user): bool { return $this->readable; }
    public function getImage(string $key = '', mixed $default = ''): mixed { return $this->image[$key] ?? $default; }

    public function getImgLink(): string
    {
        return ($this->image['sha512'] ?? '') === '' ? '' : 'data/object/object' . $this->id . '-' . $this->image['sha512'] . '.' . $this->image['type'];
    }

    public function saveImage(string $path, string $extension): string
    {
        $this->saved[] = [file_get_contents($path), $extension];
        $this->image = ['type' => ltrim($extension, '.'), 'sha512' => hash('sha512', (string) file_get_contents($path))];
        return $path;
    }
}

final class jeedom
{
    public static string $tmp;
    public static function getTmpFolder(string $plugin = ''): string
    {
        $path = self::$tmp . '/' . $plugin;
        is_dir($path) || mkdir($path, 0777, true);
        return $path;
    }
    public static function toHumanReadable(mixed $value): mixed { return $value; }
}

final class utils
{
    const IMAGE_EXTENSIONS = ['.jpg', '.jpeg', '.png', '.gif', '.svg', '.webp'];
    const IMAGE_MAX_SIZE = 5000000;

    public static function o2a(jeeObject $object): array
    {
        return ['id' => $object->getId(), 'name' => 'Salon', 'image' => $object->image];
    }

    public static function checkUploadedImage(string $filename, string $path): string
    {
        $extension = strtolower((string) strrchr($filename, '.'));
        if (!in_array($extension, self::IMAGE_EXTENSIONS, true)) {
            throw new Exception('Extension', 415);
        }
        return $extension;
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

function request(string $method, string $path, string $profile = 'admin', array $headers = [], array $query = [])
{
    $request = (new ServerRequestFactory())->createServerRequest($method, '/api/v1' . $path)
        ->withAttribute('user', new user($profile))
        ->withQueryParams($query);
    foreach ($headers as $name => $value) {
        $request = $request->withHeader($name, $value);
    }
    return $request;
}

function response(): ResponseInterface
{
    return (new ResponseFactory())->createResponse();
}

$root = dirname(__DIR__, 2);
jeedom::$tmp = sys_get_temp_dir() . '/jeedom-rest-object-images-' . bin2hex(random_bytes(8));
mkdir(jeedom::$tmp);
$controller = new ObjectsController();
$object = new jeeObject(4242);
jeeObject::$objects[4242] = $object;
$stored = null;

try {
    // Galerie : liste triée par catégorie, identifiants réutilisables.
    $list = json_decode((string) $controller->backgrounds(request('GET', '/objects/backgrounds', 'user'), response())->getBody(), true, 512, JSON_THROW_ON_ERROR);
    expectSame(true, $list['total'] > 0 && $list['total'] === count($list['items']), 'Galerie non vide');
    expectSame(true, in_array(['id' => 'salon/salon_1.jpg', 'category' => 'salon', 'name' => 'salon_1'], $list['items'], true), 'Image de salon listée');
    $categories = array_column($list['items'], 'category');
    $sorted = $categories;
    sort($sorted);
    expectSame($sorted, $categories, 'Galerie triée par catégorie');

    // Image de la galerie : en-têtes, 304, miniature.
    $image = $controller->background(request('GET', '/objects/backgrounds/salon/salon_1.jpg', 'user'), response(), ['category' => 'salon', 'file' => 'salon_1.jpg']);
    expectSame('image/jpeg', $image->getHeaderLine('Content-Type'), 'Type de l’image de la galerie');
    expectSame(filesize($root . '/core/img/object_background/salon/salon_1.jpg'), strlen((string) $image->getBody()), 'Image d’origine servie entière');
    $etag = $image->getHeaderLine('ETag');
    $again = $controller->background(request('GET', '/objects/backgrounds/salon/salon_1.jpg', 'user', ['If-None-Match' => $etag]), response(), ['category' => 'salon', 'file' => 'salon_1.jpg']);
    expectSame(304, $again->getStatusCode(), 'Image de la galerie inchangée');
    if (function_exists('imagecreatefromstring')) {
        $thumb = $controller->background(request('GET', '/objects/backgrounds/salon/salon_1.jpg', 'user', [], ['size' => 'thumbnail']), response(), ['category' => 'salon', 'file' => 'salon_1.jpg']);
        $size = getimagesizefromstring((string) $thumb->getBody());
        expectSame([320, 'image/jpeg'], [$size[0], $size['mime']], 'Miniature de 320 px');
    }
    expectError(422, 'validation_error', fn () => $controller->background(request('GET', '/x', 'user', [], ['size' => 'big']), response(), ['category' => 'salon', 'file' => 'salon_1.jpg']));
    foreach ([['..', 'salon_1.jpg'], ['salon', '../../../../index.php'], ['salon', 'absente.jpg'], ['salon', 'salon_1.php'], ['', 'salon_1.jpg']] as [$category, $file]) {
        expectError(404, 'object_background_not_found', fn () => $controller->background(request('GET', '/x', 'user'), response(), ['category' => $category, 'file' => $file]));
    }

    // Objet sans image.
    expectError(404, 'object_image_not_found', fn () => $controller->image(request('GET', '/objects/4242/image', 'user'), response(), ['id' => '4242']));
    expectError(404, 'object_not_found', fn () => $controller->image(request('GET', '/objects/9/image', 'user'), response(), ['id' => '9']));

    // Appliquer une image de la galerie : administrateurs seulement, chemin contrôlé.
    $json = fn (string $profile, string $body) => request('PUT', '/objects/4242/image', $profile, ['Content-Type' => 'application/json'])
        ->withBody((new StreamFactory())->createStream($body));
    expectError(403, 'forbidden', fn () => $controller->uploadImage($json('user', '{"background":"salon/salon_1.jpg"}'), response(), ['id' => '4242']));
    expectError(404, 'object_background_not_found', fn () => $controller->uploadImage($json('admin', '{"background":"../../../index.php"}'), response(), ['id' => '4242']));
    expectError(404, 'object_background_not_found', fn () => $controller->uploadImage($json('admin', '{"background":"/etc/passwd"}'), response(), ['id' => '4242']));
    expectError(422, 'validation_error', fn () => $controller->uploadImage($json('admin', '{"background":""}'), response(), ['id' => '4242']));
    expectSame([], $object->saved, 'Aucune image enregistrée après un refus');
    $saved = json_decode((string) $controller->uploadImage($json('admin', '{"background":"salon/salon_1.jpg"}'), response(), ['id' => '4242'])->getBody(), true, 512, JSON_THROW_ON_ERROR);
    expectSame(['.jpg'], array_column($object->saved, 1), 'Extension passée à saveImage');
    expectSame(file_get_contents($root . '/core/img/object_background/salon/salon_1.jpg'), $object->saved[0][0], 'Contenu de l’image de la galerie');
    expectSame(['type' => 'jpg', 'sha512' => $object->image['sha512']], $saved['image'], 'Objet renvoyé avec sa nouvelle image');

    // Envoi de fichier (mode existant).
    $upload = tempnam(jeedom::$tmp, 'upload');
    file_put_contents($upload, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    $multipart = request('PUT', '/objects/4242/image')->withUploadedFiles(['file' => new UploadedFile($upload, 'plan.svg', 'image/svg+xml', filesize($upload), UPLOAD_ERR_OK)]);
    $controller->uploadImage($multipart, response(), ['id' => '4242']);
    expectSame('.svg', $object->saved[1][1], 'Image envoyée enregistrée');

    // Lecture de l'image de l'objet.
    $stored = $root . '/' . $object->getImgLink();
    file_put_contents($stored, $object->saved[1][0]);
    $read = $controller->image(request('GET', '/objects/4242/image', 'user'), response(), ['id' => '4242']);
    expectSame('image/svg+xml', $read->getHeaderLine('Content-Type'), 'Type de l’image de l’objet');
    expectSame('"' . $object->image['sha512'] . '"', $read->getHeaderLine('ETag'), 'ETag = sha512');
    expectSame(true, str_contains($read->getHeaderLine('Content-Security-Policy'), 'sandbox'), 'SVG servi sans script');
    expectSame($object->saved[1][0], (string) $read->getBody(), 'Contenu de l’image de l’objet');
    $cached = $controller->image(request('GET', '/objects/4242/image', 'user', ['If-None-Match' => '"x", "' . $object->image['sha512'] . '"']), response(), ['id' => '4242']);
    expectSame([304, ''], [$cached->getStatusCode(), (string) $cached->getBody()], 'Image de l’objet inchangée');
    $object->readable = false;
    expectError(403, 'forbidden', fn () => $controller->image(request('GET', '/objects/4242/image', 'user'), response(), ['id' => '4242']));

    echo "Images des objets : OK\n";
} finally {
    if ($stored !== null) {
        @unlink($stored);
    }
    exec('rm -rf ' . escapeshellarg(jeedom::$tmp));
}
