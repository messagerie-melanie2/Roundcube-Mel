<?php
function listJavaScriptFiles($dir) {
    $js_files = [];
    
    $files = scandir($dir);
    foreach ($files as $file) {
        if ($file == "." || $file == "..") {
            continue;
        }
        $path = $dir . '/' . $file;
        if (is_dir($path)) {
            $js_files = array_merge($js_files, listJavaScriptFiles($path));
        } elseif (pathinfo($path, PATHINFO_EXTENSION) == 'js') {
            $js_files[] = $path;
        }
    }

    return $js_files;
}

require_once __DIR__.'/plugins/bnum/program/BnumImportMap.php';

/**
 * Indique si l'import map de `bnum` versionne déjà les imports de ce fichier.
 *
 * L'import map couvre tout `plugins/` (voir `BnumImportMap::DIRECTORIES`), hors dossiers ignorés
 * et `.min.js`. Un import déjà versionné ici par `?v=` ne correspondrait à aucune clé de l'import
 * map et chargerait le module sous une seconde URL (donc deux instances) dès que ce jeton diffère
 * de celui de PHP.
 *
 * @param string $file              Chemin du fichier, préfixé par $plugins_directory
 * @param string $plugins_directory Dossier `plugins` parcouru par ce script, sans slash final
 *
 * @return bool true si l'import map couvre ce fichier
 */
function is_covered_by_import_map(string $file, string $plugins_directory): bool {
    $relative = substr($file, strlen($plugins_directory) + 1);

    if (str_ends_with($relative, '.min.js')) return false;

    return count(array_intersect(explode('/', $relative), BnumImportMap::IGNORED_DIRECTORIES)) === 0;
}

/**
 * Génère l'import map des modules JavaScript, lue ensuite par `bnum` à la place d'un scan à chaque requête.
 *
 * Le fichier est nommé d'après la version : `bnum` ne lit que celui de sa propre version. Les fichiers
 * des builds précédents sont supprimés. Le préfixe d'URL des assets (`/`, `/recette/`…) n'est pas connu
 * du build : il reste un marqueur, remplacé à l'exécution.
 *
 * @param string $version Jeton complet (ex. `26.11.20261217132800`), identique à `Version::VERSION.Version::BUILD`
 *
 * @return string[] Modules déclarés, chemins relatifs à la racine (ex. `plugins/x/js/a.js`)
 *
 * @throws RuntimeException Si la carte est vide ou si le fichier ne peut pas être écrit
 */
function write_import_map(string $version): array {
    echo "[build]Génération de l'import map.....\n";

    $import_map = new BnumImportMap(
        BnumImportMap::DIRECTORIES,
        __DIR__,
        $version,
        fn(string $path): string => BnumImportMap::ASSET_PREFIX_PLACEHOLDER . $path
    );

    $modules = array_map(
        fn(string $url): string => substr($url, strlen(BnumImportMap::ASSET_PREFIX_PLACEHOLDER)),
        array_keys($import_map->build_map())
    );
    $tag = $import_map->render();
    $target = BnumImportMap::generated_path(__DIR__.'/plugins/bnum', $version);

    if ($tag === '' || $target === null) {
        throw new RuntimeException("[build]Import map vide ou version invalide ($version) : aucun module ESM trouvé");
    }

    $directory = dirname($target);
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException("[build]Impossible de créer le dossier $directory");
    }

    // Écriture atomique : un worker PHP qui lit pendant le build ne voit jamais un fichier tronqué
    $temporary = $target.'.tmp';
    if (file_put_contents($temporary, $tag) === false || !rename($temporary, $target)) {
        throw new RuntimeException("[build]Impossible d'écrire l'import map $target");
    }

    foreach (glob($directory.'/importmap.*.html') ?: [] as $old_file) {
        if ($old_file !== $target) unlink($old_file);
    }

    return $modules;
}

/** Préfixes (relatifs à la racine) jamais minifiés : code amont figé, bibliothèques tierces, bundle déjà minifié par Rollup. */
const MINIFY_EXCLUDED_PREFIXES = [
    'plugins/calendar/',
    'plugins/tasklist/',
    'plugins/libcalendaring/',
    'plugins/libkolab/',
    'plugins/pdfviewer/',
    'skins/mel_elastic/design-system/',
];

/** Options d'esbuild : espaces et syntaxe seulement (les identifiants gardent leur nom), accents conservés. */
const ESBUILD_OPTIONS = ['--minify-whitespace', '--minify-syntax', '--charset=utf8', '--loader=js', '--log-level=error'];

/**
 * Exécute une commande sans passer par un shell.
 *
 * @param string[] $command Commande et arguments
 * @param string   $input   Contenu envoyé sur l'entrée standard
 *
 * @return array{code: int, stdout: string, stderr: string}|null null si la commande n'a pas pu démarrer
 */
function run_command(array $command, string $input = ''): ?array {
    $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (!is_resource($process)) return null;

    @fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'code' => proc_close($process),
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
}

/**
 * Cherche un esbuild utilisable : npm d'abord, puis un binaire. Rien n'est téléchargé ni installé.
 *
 * Ordre : `node_modules/.bin/esbuild`, `npx --no-install`, `$BNUM_ESBUILD_BIN`, `bin/esbuild`, `esbuild` du PATH.
 *
 * @return string[]|null Commande (nom et arguments initiaux), ou null si aucun outil ne répond
 */
function find_esbuild(): ?array {
    $candidates = [
        'npm (node_modules local)' => [__DIR__.'/node_modules/.bin/esbuild'],
        'npm (npx, sans installation)' => ['npx', '--no-install', 'esbuild'],
    ];

    $configured_binary = getenv('BNUM_ESBUILD_BIN');
    if (is_string($configured_binary) && $configured_binary !== '') {
        $candidates['binaire (BNUM_ESBUILD_BIN)'] = [$configured_binary];
    }

    $candidates['binaire (bin/esbuild)'] = [__DIR__.'/bin/esbuild'];
    $candidates['binaire (PATH)'] = ['esbuild'];

    foreach ($candidates as $label => $command) {
        if (str_contains($command[0], '/') && !is_executable($command[0])) continue;

        $result = run_command([...$command, '--version']);
        $version = $result === null ? '' : trim($result['stdout']);

        if ($result !== null && $result['code'] === 0 && preg_match('/^\d+\.\d+\.\d+/', $version) === 1) {
            echo "[build]esbuild $version trouvé : $label\n";
            return $command;
        }
    }

    return null;
}

/**
 * Indique si un fichier JavaScript peut être minifié.
 *
 * @param string $relative_path Chemin relatif à la racine
 *
 * @return bool false pour les `.min.js`, les dossiers ignorés par l'import map et les préfixes exclus
 */
function is_minifiable(string $relative_path): bool {
    if (!str_ends_with($relative_path, '.js') || str_ends_with($relative_path, '.min.js')) return false;
    if (count(array_intersect(explode('/', $relative_path), BnumImportMap::IGNORED_DIRECTORIES)) > 0) return false;

    foreach (MINIFY_EXCLUDED_PREFIXES as $prefix) {
        if (str_starts_with($relative_path, $prefix)) return false;
    }

    return true;
}

/**
 * Écrit un fichier de façon atomique (fichier temporaire puis renommage), en gardant ses droits.
 *
 * @param string $path    Fichier à écrire
 * @param string $content Contenu
 *
 * @return bool true si le fichier a été écrit
 */
function write_file_atomically(string $path, string $content): bool {
    $temporary = $path.'.tmp';
    $mode = file_exists($path) ? fileperms($path) : false;

    if (file_put_contents($temporary, $content) === false) return false;
    if ($mode !== false) chmod($temporary, $mode & 0777);
    if (rename($temporary, $path)) return true;

    unlink($temporary);

    return false;
}

/**
 * Minifie le JavaScript avec esbuild, sans jamais interrompre le build : un fichier en échec reste tel quel.
 *
 * - Modules ESM : réécrits **en place** (même URL, donc une seule instance avec l'import map).
 * - Scripts classiques : un `.min.js` à côté, que le core choisit seul hors `devel_mode` (`file_mod`).
 *
 * À lancer sur un arbre fraîchement construit : les sources sont réécrites (modules) ou doublées (scripts).
 *
 * @param string[] $command      Commande esbuild (voir `find_esbuild()`)
 * @param string[] $module_paths Modules ESM relatifs à la racine (voir `write_import_map()`)
 * @param string[] $plugin_files Tous les `.js` de `plugins/`, chemins absolus
 *
 * @return array{minified: int, failed: int, bytes_before: int, bytes_after: int}
 */
function minify_scripts(array $command, array $module_paths, array $plugin_files): array {
    $root = __DIR__.'/';
    $modules = [];
    $targets = [];

    foreach ($module_paths as $relative_path) {
        if (!is_minifiable($relative_path)) continue;

        $modules[$root.$relative_path] = true;
        $targets[$root.$relative_path] = $root.$relative_path;
    }

    foreach ($plugin_files as $file) {
        if (isset($modules[$file]) || !is_minifiable(substr($file, strlen($root)))) continue;

        $targets[$file] = substr($file, 0, -3).'.min.js';
    }

    echo '[build]Minification de '.count($targets)." fichiers.....\n";

    $summary = ['minified' => 0, 'failed' => 0, 'bytes_before' => 0, 'bytes_after' => 0];

    foreach ($targets as $source => $destination) {
        $content = file_get_contents($source);
        if (!is_string($content) || $content === '') continue;

        $result = run_command([...$command, ...ESBUILD_OPTIONS], $content);

        if ($result === null || $result['code'] !== 0 || trim($result['stdout']) === '') {
            $reason = $result === null ? 'commande non démarrée' : strtok(trim($result['stderr']), "\n");
            echo "###[build]Minification impossible, fichier laissé tel quel : $source ($reason)\n";
            ++$summary['failed'];
            continue;
        }

        if (!write_file_atomically($destination, $result['stdout'])) {
            echo "###[build]Impossible d'écrire le fichier minifié $destination\n";
            ++$summary['failed'];
            continue;
        }

        ++$summary['minified'];
        $summary['bytes_before'] += strlen($content);
        $summary['bytes_after'] += strlen($result['stdout']);
    }

    return $summary;
}

/**
 * Retire le jeton de version posé par un précédent passage de ce script.
 *
 * Rend le script idempotent : relancé sur un arbre déjà stampé, il ne laisse pas d'ancien jeton.
 *
 * @param string $content      Contenu du fichier JavaScript
 * @param string $last_version Jeton à retirer (ex. `26.11.20261217132805`)
 *
 * @return string Contenu sans l'en-tête `//?v=` ni les `?v=` d'imports
 */
function remove_js_version(string $content, string $last_version): string {
    $content = preg_replace('/\A\/\/\?v=[^\n]*\n?/', '', $content, 1) ?? $content;

    return str_replace("?v=$last_version", '', $content);
}

/**
 * Écrit `version.php` (version applicative et jeton de build).
 *
 * @param string $base_version  Version applicative (ex. `26.11`)
 * @param string $build_version Jeton de build (ex. `20261217132800`)
 *
 * @throws RuntimeException Si le fichier ne peut pas être écrit
 */
function write_version_file(string $base_version, string $build_version): void {
    $written = file_put_contents(__DIR__.'/version.php', "<?php
class Version {
  /**
   * Version number
   */
  const VERSION = \"$base_version\";

  /**
   * Build
   */
  const BUILD = \"$build_version\";
}

if (isset(\$_GET['version'])) {
    echo 'Version : ' . Version::VERSION . ' | Build : ' . Version::BUILD;
  }
");

    if ($written === false) {
        throw new RuntimeException("[build]Impossible d'écrire version.php : les balises PHP et les JavaScript auraient des jetons différents");
    }
}

/**
 * Applique le jeton de version aux fichiers JavaScript.
 *
 * @param string[] $files             Fichiers à traiter
 * @param string   $regex_import      Expression repérant les `import`
 * @param string   $version           Jeton complet (ex. `26.11.20261217132800`)
 * @param string   $plugins_directory Dossier `plugins` parcouru, sans slash final
 *
 * @return int Nombre de fichiers lus ou écrits en échec
 */
function update_js_version($files, $regex_import, $version, string $plugins_directory = ''): int {
    echo "[build]Passage des scripts en version $version.....\n";
    $errors = 0;
    foreach ($files as $value) {
        // Lire le contenu du fichier JavaScript
        $fileContent = file_get_contents($value);

        if ($fileContent !== false) {
            $write = true;
            if (strpos($value, '/always_load/load_module.js') !== false) {
                $last_version = explode("\n", $fileContent)[0];
                if (strpos($last_version, '//?v=') !== false) {
                    $last_version = str_replace('//?v=', '', $last_version);
                }
                else $last_version = null;
                
                if ($last_version)
                {
                    $fileContent = str_replace("const VERSION = '$last_version", "const VERSION = '$version", $fileContent);
                    $fileContent = str_replace("const VERSION = \"$last_version", "const VERSION = \"$version", $fileContent);
                    $fileContent = str_replace("//?v=$last_version", "//?v=$version", $fileContent);
                }
                else {
                    $fileContent = "//?v=$version\n$fileContent";
                    $fileContent = str_replace("const VERSION = 'X.X.X", "const VERSION = '$version", $fileContent);
                    $fileContent = str_replace("const VERSION = \"X.X.X", "const VERSION = \"$version", $fileContent);
                }
            }
            elseif (strpos($value, 'sw.js') !== false) {
                $fileContent = str_replace("const version = 'X.X.X", "const version = '$version", $fileContent);
            }
            else {
                $last_version = explode("\n", $fileContent)[0];
                if (strpos($last_version, '//?v=') !== false) {
                    $last_version = str_replace('//?v=', '', $last_version);
                }
                else $last_version = null;

                if (is_covered_by_import_map($value, $plugins_directory)) {
                    // L'import map pose le jeton : ici les imports restent nus. On ne retire qu'un ancien stampage.
                    if ($last_version === null) $write = false;
                    else $fileContent = remove_js_version($fileContent, trim($last_version));
                }
                elseif ($last_version !== null) {
                    $fileContent = str_replace("?v=$last_version", "?v=$version", $fileContent);
                }
                else {
                    $matches = null;
                    preg_match_all($regex_import, $fileContent, $matches);
                    $matches = $matches[0];
    
                    if ($matches !== null && count($matches) > 0) {
                        for ($i=0, $len = count($matches); $i < $len; ++$i) { 
                            if (strpos($matches[$i], '.js') !== false) {
                                $old = $matches[$i];
                                $matches[$i] = str_replace('.js', ".js?v=$version", $matches[$i]);
                                $fileContent = str_replace($old, $matches[$i], $fileContent);
                            }
                        }

                        //$fileContent = minify_js($fileContent);
        
                        $fileContent = "//?v=$version\n$fileContent";
                    }
                    else $write = false;
                }
            }

            // Écrire le contenu modifié dans le fichier (remplace le contenu existant)
            if ($write) {
                if (file_put_contents($value, $fileContent) === false) {
                    echo "###[build]Impossible d'écrire dans le fichier JavaScript $value\n";
                    ++$errors;
                }
            }
        } else {
            echo "###[build]Impossible de lire le fichier JavaScript $value\n";
            ++$errors;
        }
    }

    return $errors;
}

function minify_js($text) {
    $regex = '/(\/\/.*?$|\/\*[\s\S]*?\*\/)/m';

    $text = preg_replace($regex, '', $text); //Supprime les commentaires
    // $text = preg_replace('/\r|\n/', '', $text); //Supprime les retours à la ligne
    // $text = preg_replace('/\s+/', ' ', $text); //Supprime les espaces multiples
    // $text = preg_replace('/([^\s;{}])(\s*[\r\n]+\s*)([^\s;{}])/', '$1;$3', $text);

    return $text;
}

echo "[build]Démarrage de l'écriture des version....\n";

// Spécifiez le répertoire racine de votre projet ici
$projectDirectory = __DIR__.'/plugins';
$import_regex = '/(import[ \n\t]*([\'"])([^\'"\n]+)(?:[\'"]))|(import([ \n\t]*(?:[^ \n\t\{\}]+[ \n\t]*,?)?(?:[ \n\t]*\{(?:[ \n\t]*[^ \n\t"\'\{\}]+[ \n\t]*,?)+\})?[ \n\t]*)from[ \n\t]*([\'"])([^\'"\n]+)(?:[\'"]))/';
include_once 'version.php';
$base_version = Version::VERSION;
$build_version = date('YmdHis');
$version = "$base_version.$build_version";

// version.php en premier : si son écriture échoue, aucun JavaScript n'est modifié et le déploiement
// s'arrête, au lieu de laisser des jetons JS différents de celui que PHP lit (balises, import map).
echo "Update version script...";
write_version_file($base_version, $build_version);

$plugin_files = listJavaScriptFiles($projectDirectory);
$files = $plugin_files;
$files[] = __DIR__.'/sw.js';
$errors = update_js_version($files, $import_regex, $version, $projectDirectory);

if ($errors > 0) {
    throw new RuntimeException("[build]$errors fichier(s) JavaScript non traité(s) : jetons de version incohérents, déploiement à interrompre");
}

// Après les JS : le scan détecte les modules d'après leur contenu final
$modules = write_import_map($version);
echo '[build]Import map : '.count($modules)." modules\n";

// Minification en dernier (l'import map a lu le contenu des modules). Jamais bloquante : sans outil, rien n'est fait.
if (getenv('BNUM_NO_MINIFY') === '1') {
    echo "[build]JavaScript non minifié (BNUM_NO_MINIFY=1)\n";
}
else {
    $minifier = find_esbuild();

    if ($minifier === null) {
        echo "[build]JavaScript non minifié : esbuild introuvable (npm, puis binaire)\n";
    }
    else {
        $summary = minify_scripts($minifier, $modules, $plugin_files);
        echo sprintf(
            "[build]Minification : %d fichiers, %.0f Ko -> %.0f Ko, %d échec(s)\n",
            $summary['minified'],
            $summary['bytes_before'] / 1024,
            $summary['bytes_after'] / 1024,
            $summary['failed']
        );
    }
}

echo "[build]Fin de l'écriture !\n";

?>

