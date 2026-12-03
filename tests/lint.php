<?php
// Verifie la syntaxe de tous les fichiers .php du projet (equivalent de "php -l" sur chaque fichier).
// Fonctionne partout : PowerShell, Ubuntu, GitHub Actions.   php tests/lint.php
$racine = dirname(__DIR__);
$erreurs = 0;
$compte = 0;

$cibles = [];

// Fichiers PHP a la racine du projet
foreach (glob("$racine/*.php") as $fichier) {
    $cibles[] = $fichier;
}

// Dossier tests/
if (is_dir("$racine/tests")) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$racine/tests", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $fichier) {
        if ($fichier->getExtension() === 'php') {
            $cibles[] = $fichier->getPathname();
        }
    }
}

foreach ($cibles as $fichier) {
    $compte++;
    $sortie = [];
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($fichier) . ' 2>&1', $sortie, $code);
    $nom = ltrim(str_replace([$racine, '\\'], ['', '/'], $fichier), '/');
    if ($code === 0) {
        echo "[ OK ] $nom\n";
    } else {
        $erreurs++;
        echo "[ECHEC] $nom\n    | " . implode("\n    | ", $sortie) . "\n";
    }
}

echo "----\n$compte fichier(s) verifie(s), $erreurs erreur(s)\n";
exit($erreurs > 0 ? 1 : 0);
