<?php
// Tests unitaires et fonctionnels pour le projet NoteCi (bloc-notes).
// php tests/run.php
// Code de sortie 0 = tout est vert, 1 = au moins un test echoue.

$echecs = 0;
$total = 0;

function verifier(string $nom, bool $condition, string $detail = ''): void
{
    global $echecs, $total;
    $total++;
    if ($condition) {
        echo "[ OK ] $nom\n";
    } else {
        $echecs++;
        echo "[ECHEC] $nom" . ($detail !== '' ? " : $detail" : '') . "\n";
    }
}

$racine = dirname(__DIR__);
$dataDir = "$racine/data";
$notesFile = "$dataDir/notes.example.json";

// Sauvegarde de notes.json pour restaurer après les tests en écriture.
$notesOriginal = file_exists($notesFile) ? file_get_contents($notesFile) : '[]';

function restaurerNotes(string $contenu): void
{
    global $notesFile;
    file_put_contents($notesFile, $contenu);
}

// Copie api.php dans un dossier temporaire, remplace php://input par php://stdin
// (CLI-compatible) et DATA_DIR par un dossier temporaire.
// Retourne le chemin de la copie et du dossier de donnees.
function preparerApiTest(): array
{
    global $racine;

    $tmp = sys_get_temp_dir() . '/noteci_test_' . bin2hex(random_bytes(4));
    mkdir($tmp, 0777, true);
    $dataTmp = $tmp . '/data';
    mkdir($dataTmp, 0777, true);

    $src = file_get_contents("$racine/api.php");
    // CLI : php://input n'existe pas, on utilise php://stdin.
    $src = str_replace("file_get_contents('php://input'", "file_get_contents('php://stdin'", $src);
    // Dossier de donnees temporaire.
    $src = str_replace("const DATA_DIR    = __DIR__ . '/data';", "const DATA_DIR    = '" . str_replace('\\', '/', $dataTmp) . "';", $src);

    $dst = "$tmp/api.php";
    file_put_contents($dst, $src);

    return [$dst, $dataTmp, $tmp];
}

// Appelle la copie de api.php dans un sous-processus avec la methode, l'id et le corps donnes.
// Retourne ['code' => int, 'body' => string, 'stderr' => string].
function appelerApi(string $apiPath, string $methode, ?string $id = null, ?array $body = null): array
{
    $wrapper = tempnam(sys_get_temp_dir(), 'noteci_api_') . '.php';
    $inputFile = null;

    if ($body !== null) {
        $inputFile = tempnam(sys_get_temp_dir(), 'noteci_input_') . '.json';
        file_put_contents($inputFile, json_encode($body));
    }

    $get = $id !== null ? "['id' => " . var_export($id, true) . "]" : '[]';
    $apiPathEscaped = str_replace('\\', '/', $apiPath);

    $code = '<?php
        $_SERVER["REQUEST_METHOD"] = ' . var_export($methode, true) . ';
        $_SERVER["SERVER_PROTOCOL"] = "HTTP/1.1";
        $_SERVER["CONTENT_TYPE"] = "application/json";
        $_GET = ' . $get . ';
        require ' . var_export($apiPathEscaped, true) . ';
    ';

    file_put_contents($wrapper, $code);

    $descriptors = [
        0 => $inputFile ? ["file", $inputFile, "r"] : ["file", "php://stdin", "r"],
        1 => ["pipe", "w"],
        2 => ["pipe", "w"],
    ];

    $proc = proc_open('"' . PHP_BINARY . '" "' . $wrapper . '"', $descriptors, $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    @unlink($wrapper);
    @unlink($inputFile);

    $result = ['code' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    $jsonStart = strpos($stdout, "\r\n\r\n");
    if ($jsonStart === false) {
        $jsonStart = strpos($stdout, "\n\n");
    }
    $result['body'] = $jsonStart !== false ? substr($stdout, $jsonStart + 4) : trim($stdout);

    return $result;
}

function extraitJson(string $corps): ?array
{
    $corps = trim($corps);
    if ($corps === '') {
        return null;
    }
    return json_decode($corps, true);
}

// ---------------------------------------------------------------------------
// 1. Structure du projet
// ---------------------------------------------------------------------------

verifier('api.php existe a la racine', is_file("$racine/api.php"));
verifier('le dossier data/ existe', is_dir($dataDir));
verifier('notes.json existe', is_file($notesFile));

// ---------------------------------------------------------------------------
// 2. notes.json est un JSON valide
// ---------------------------------------------------------------------------

$notesJson = file_get_contents($notesFile);
$notes = json_decode($notesJson, true);
verifier('notes.json est un JSON valide', $notes !== null, json_last_error_msg());
verifier('notes.json contient un tableau', is_array($notes));

if (is_array($notes)) {
    $valide = true;
    foreach ($notes as $i => $note) {
        if (!isset($note['id'], $note['title'], $note['content'], $note['updatedAt'])) {
            $valide = false;
            break;
        }
    }
    verifier('chaque note a id, title, content, updatedAt', $valide);
}

// ---------------------------------------------------------------------------
// 3. Syntaxe de tous les fichiers PHP du projet
// ---------------------------------------------------------------------------

$phpFiles = [];
foreach (glob("$racine/*.php") as $f) {
    $phpFiles[] = $f;
}
if (is_dir("$racine/tests")) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$racine/tests", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() === 'php') {
            $phpFiles[] = $f->getPathname();
        }
    }
}
foreach ($phpFiles as $fichier) {
    $sortie = [];
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($fichier) . ' 2>&1', $sortie, $code);
    $nom = ltrim(str_replace([$racine, '\\'], ['', '/'], $fichier), '/');
    verifier("syntaxe PHP valide : $nom", $code === 0, implode("\n", $sortie));
}

// ---------------------------------------------------------------------------
// 4. Tests fonctionnels de l'API (api.php en sous-processus)
// ---------------------------------------------------------------------------

[$apiPath, $dataTmp, $tmpDir] = preparerApiTest();

// Copier notes.json original dans le dossier de donnees temporaire.
file_put_contents("$dataTmp/notes.json", $notesOriginal);

// 4.1 GET liste des notes
$r = appelerApi($apiPath, 'GET');
$d = extraitJson($r['body']);
verifier('GET liste renvoie un tableau', is_array($d), $r['body']);
if (is_array($d)) {
    verifier('GET liste contient ' . count($d) . ' note(s)', count($d) === count($notes));
}

// 4.2 GET note inexistante
$r = appelerApi($apiPath, 'GET', 'note_inexistante');
$d = extraitJson($r['body']);
verifier('GET note inexistante retourne une erreur', is_array($d) && isset($d['error']), $r['body']);

// 4.3 POST creer une note
$r = appelerApi($apiPath, 'POST', null, ['title' => 'Note de test', 'content' => 'Contenu de test']);
$d = extraitJson($r['body']);
$noteCree = is_array($d) && !isset($d['error']) ? $d : null;
verifier('POST cree une note avec id et titre', $noteCree !== null && isset($noteCree['id']) && $noteCree['title'] === 'Note de test', $r['body']);

$idNote = $noteCree['id'] ?? null;

// 4.4 GET la note créée
if ($idNote !== null) {
    $r = appelerApi($apiPath, 'GET', $idNote);
    $d = extraitJson($r['body']);
    verifier('GET note créée retourne la bonne note', is_array($d) && isset($d['id']) && $d['id'] === $idNote && $d['title'] === 'Note de test', $r['body']);
}

// 4.5 PUT modifier la note créée
if ($idNote !== null) {
    $r = appelerApi($apiPath, 'PUT', $idNote, ['title' => 'Titre modifie', 'content' => 'Contenu modifie']);
    $d = extraitJson($r['body']);
    verifier('PUT modifie la note', is_array($d) && isset($d['id']) && $d['id'] === $idNote && $d['title'] === 'Titre modifie', $r['body']);
}

// 4.6 DELETE la note créée
if ($idNote !== null) {
    $r = appelerApi($apiPath, 'DELETE', $idNote);
    $d = extraitJson($r['body']);
    verifier('DELETE supprime la note', is_array($d) && isset($d['success']) && $d['success'] === true, $r['body']);

    // Verifier que la note est bien supprimée
    $r = appelerApi($apiPath, 'GET', $idNote);
    $d = extraitJson($r['body']);
    verifier('GET note supprimée retourne une erreur', is_array($d) && isset($d['error']), $r['body']);
}

// 4.7 POST avec titre vide doit échouer
$r = appelerApi($apiPath, 'POST', null, ['title' => '', 'content' => 'x']);
$d = extraitJson($r['body']);
verifier('POST titre vide retourne une erreur', is_array($d) && isset($d['error']), $r['body']);

// 4.8 GET avec id invalide doit échouer
$r = appelerApi($apiPath, 'GET', 'invalide!!');
$d = extraitJson($r['body']);
verifier('GET id invalide retourne une erreur', is_array($d) && isset($d['error']), $r['body']);

// Nettoyage du dossier temporaire.
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
    if ($f->isDir()) {
        @rmdir($f->getPathname());
    } else {
        @unlink($f->getPathname());
    }
}
@rmdir($tmpDir);

// ---------------------------------------------------------------------------
// Restaurer notes.json à son état original
// ---------------------------------------------------------------------------

restaurerNotes($notesOriginal);

// ---------------------------------------------------------------------------
echo "----\n";
echo ($total - $echecs) . "/$total tests reussis\n";
exit($echecs > 0 ? 1 : 0);
