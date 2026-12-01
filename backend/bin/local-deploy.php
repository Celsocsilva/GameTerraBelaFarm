<?php
declare(strict_types=1);

/**
 * Publica o backend numa pasta local (ex.: XAMPP de QA) com o mesmo conteúdo da produção.
 *
 *   php bin/local-deploy.php C:/xampp/htdocs/terrabelafarm_app                (pasta única, padrão do QA)
 *   php bin/local-deploy.php C:/xampp/htdocs/terrabelafarm_app C:/outra/pasta  (código fora da pasta pública)
 *
 * Pasta única: index.php, .htaccess e app-path.php na raiz e as pastas internas (src, bin, config,
 * database, docs, storage) ao lado. O .htaccess da raiz bloqueia essas pastas e os arquivos sensíveis;
 * cada pasta interna recebe também um .htaccess "negar tudo" (proteção dupla se o mod_rewrite cair).
 * Nunca cria, altera ou apaga o .env; não apaga nada.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/_manifest.php';

$root = dirname(__DIR__);
$public = rtrim(str_replace('\\', '/', (string) ($argv[1] ?? '')), '/');
if ($public === '') {
    fwrite(STDERR, "Uso: php bin/local-deploy.php PASTA_PUBLICA [PASTA_PRIVADA]\n");
    exit(1);
}
$private = rtrim(str_replace('\\', '/', (string) ($argv[2] ?? $public)), '/');
$single = $private === $public;
$publicName = basename($public);
$privateName = basename($private);
$denyAll = (string) file_get_contents("$root/.htaccess");

$n = 0;
foreach (tbf_manifest($root, $privateName) as $item) {
    // Pasta única: o .htaccess "negar tudo" da raiz privada não pode cobrir o da pasta pública.
    if ($single && $item['area'] === 'private' && $item['path'] === '.htaccess') {
        continue;
    }
    $target = ($item['area'] === 'public' ? $public : $private) . '/' . $item['path'];
    @mkdir(dirname($target), 0775, true);
    $tmp = $target . '.uploading';
    if (!copy($item['file'], $tmp) || !rename($tmp, $target)) {
        fwrite(STDERR, "Falhou ao copiar $target\n");
        exit(1);
    }
    $n++;
}
foreach (tbf_storage_dirs() as $d) {
    @mkdir("$private/$d", 0775, true);
}
if ($single) {
    foreach (['src', 'bin', 'config', 'database', 'docs', 'storage'] as $dir) {
        if (is_dir("$private/$dir")) {
            file_put_contents("$private/$dir/.htaccess", $denyAll);
        }
    }
    $appPath = "<?php\n// Pasta única: o código do backend fica ao lado deste arquivo (pastas internas bloqueadas no .htaccess).\nreturn __DIR__;\n";
    if (!is_file("$public/app-path.php") || file_get_contents("$public/app-path.php") !== $appPath) {
        file_put_contents("$public/app-path.php", $appPath);
        echo "app-path.php -> pasta única\n";
    }
} elseif (!is_file("$public/app-path.php")) {
    $defaultPrivate = dirname($public, 2) . '/' . $privateName;
    $content = $private === $defaultPrivate
        ? tbf_app_path_php($publicName, $privateName)
        : "<?php\nreturn " . var_export($private, true) . ";\n";
    file_put_contents("$public/app-path.php", $content);
    echo "Criado app-path.php\n";
}
echo "Copiados $n arquivos.\n  público: $public\n  código:  $private" . ($single ? " (pasta única)" : '') . "\n";
$envs = array_map('basename', array_filter(glob("$private/.env*") ?: [], static fn ($f) => !str_ends_with($f, '.example')));
echo $envs !== [] ? '  configuração: ' . implode(', ', $envs) . " (não alterada)\n" : "  .env: FALTA - crie .env.local / .env.production a partir de $private/.env.example\n";
