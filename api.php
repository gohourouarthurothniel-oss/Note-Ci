<?php
declare(strict_types=1);

// api.php - API du bloc-notes (Dev C : Prince Alexandre)
//
// GET    api.php          liste des notes
// GET    api.php?id=...   une note
// POST   api.php          creer une note   {"title": "...", "content": "..."}
// PUT    api.php?id=...   modifier une note {"title": "...", "content": "..."}
// DELETE api.php?id=...   supprimer une note
//
// Une note : {"id", "title", "content", "updatedAt"}
// id et updatedAt sont generes par le serveur.
// En cas d'erreur : {"error": "message"} avec le code HTTP correspondant.

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Africa/Abidjan');

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const DATA_DIR    = __DIR__ . '/data';
const DATA_FILE   = DATA_DIR . '/notes.json';
const MAX_TITLE   = 200;
const MAX_CONTENT = 10000;
const MAX_BODY    = 65536;

function respond(int $status, $payload): void
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function fail(int $status, string $message): void
{
    respond($status, ['error' => $message]);
}

set_error_handler(function (int $severity, string $message, string $file, int $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(function (Throwable $e) {
    error_log('[api.php] ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
    fail(500, 'Erreur interne du serveur.');
});

function textLength(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

// cree data/ et notes.json s'ils n'existent pas
function initStorage(): void
{
    if (!is_dir(DATA_DIR) && !mkdir(DATA_DIR, 0775, true) && !is_dir(DATA_DIR)) {
        throw new RuntimeException('Impossible de creer le dossier data/.');
    }
    if (!file_exists(DATA_FILE)) {
        file_put_contents(DATA_FILE, '[]', LOCK_EX);
    }
}

// lit, modifie et ecrit notes.json avec un seul verrou
// $fn recoit les notes et retourne [code HTTP, reponse, sauvegarder ou non]
function withNotes(bool $write, callable $fn): void
{
    $fh = fopen(DATA_FILE, 'c+');
    if ($fh === false) {
        throw new RuntimeException('Ouverture de notes.json impossible.');
    }

    try {
        if (!flock($fh, $write ? LOCK_EX : LOCK_SH)) {
            throw new RuntimeException('Verrouillage de notes.json impossible.');
        }

        $raw   = trim((string) stream_get_contents($fh));
        $notes = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($notes)) {
            throw new RuntimeException('notes.json est corrompu.');
        }
        $notes = array_values($notes);

        [$status, $payload, $save] = $fn($notes);

        if ($write && $save) {
            $json = json_encode(
                array_values($notes),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            if ($json === false) {
                throw new RuntimeException('Encodage JSON impossible.');
            }
            rewind($fh);
            ftruncate($fh, 0);
            if (fwrite($fh, $json) !== strlen($json)) {
                throw new RuntimeException('Ecriture incomplete de notes.json.');
            }
            fflush($fh);
        }
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    respond($status, $payload);
}

// lit le corps de la requete et retourne [title, content]
function readInput(): array
{
    $raw = file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
    if ($raw === false || $raw === '') {
        fail(400, 'Corps de requete vide.');
    }
    if (strlen($raw) > MAX_BODY) {
        fail(413, 'Requete trop volumineuse.');
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fail(400, 'Corps JSON invalide.');
    }

    $title   = $data['title'] ?? null;
    $content = $data['content'] ?? '';
    if (!is_string($title) || !is_string($content)) {
        fail(422, 'Les champs "title" et "content" doivent etre du texte.');
    }

    $title = trim($title);
    if ($title === '') {
        fail(422, 'Le titre est obligatoire.');
    }
    if (textLength($title) > MAX_TITLE) {
        fail(422, 'Le titre depasse ' . MAX_TITLE . ' caracteres.');
    }
    if (textLength($content) > MAX_CONTENT) {
        fail(422, 'Le contenu depasse ' . MAX_CONTENT . ' caracteres.');
    }

    return [$title, $content];
}

function findIndex(array $notes, string $id): ?int
{
    foreach ($notes as $i => $note) {
        if (isset($note['id']) && $note['id'] === $id) {
            return $i;
        }
    }
    return null;
}

initStorage();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$id = null;
if (isset($_GET['id'])) {
    if (!is_string($_GET['id']) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $_GET['id'])) {
        fail(400, 'Identifiant invalide.');
    }
    $id = $_GET['id'];
}

switch ($method) {
    case 'GET':
        withNotes(false, function (array &$notes) use ($id) {
            if ($id === null) {
                return [200, $notes, false];
            }
            $i = findIndex($notes, $id);
            return $i === null
                ? [404, ['error' => 'Note introuvable.'], false]
                : [200, $notes[$i], false];
        });
        break;

    case 'POST':
        if ($id !== null) {
            fail(400, 'POST ne prend pas d\'identifiant.');
        }
        [$title, $content] = readInput();
        withNotes(true, function (array &$notes) use ($title, $content) {
            $note = [
                'id'        => 'note_' . time() . '_' . bin2hex(random_bytes(3)),
                'title'     => $title,
                'content'   => $content,
                'updatedAt' => date('Y-m-d H:i'),
            ];
            array_unshift($notes, $note);
            return [201, $note, true];
        });
        break;

    case 'PUT':
        if ($id === null) {
            fail(400, 'Identifiant manquant (api.php?id=...).');
        }
        [$title, $content] = readInput();
        withNotes(true, function (array &$notes) use ($id, $title, $content) {
            $i = findIndex($notes, $id);
            if ($i === null) {
                return [404, ['error' => 'Note introuvable.'], false];
            }
            $note = [
                'id'        => $id,
                'title'     => $title,
                'content'   => $content,
                'updatedAt' => date('Y-m-d H:i'),
            ];
            array_splice($notes, $i, 1);
            array_unshift($notes, $note);
            return [200, $note, true];
        });
        break;

    case 'DELETE':
        if ($id === null) {
            fail(400, 'Identifiant manquant (api.php?id=...).');
        }
        withNotes(true, function (array &$notes) use ($id) {
            $i = findIndex($notes, $id);
            if ($i === null) {
                return [404, ['error' => 'Note introuvable.'], false];
            }
            array_splice($notes, $i, 1);
            return [200, ['success' => true, 'id' => $id], true];
        });
        break;

    default:
        header('Allow: GET, POST, PUT, DELETE');
        fail(405, 'Methode non autorisee.');
}