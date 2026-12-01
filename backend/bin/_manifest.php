<?php
declare(strict_types=1);

/**
 * Lista única dos arquivos publicados no servidor, usada por package.php (zip) e ftp-deploy.php (FTPS).
 * Cada item: ['area' => 'public'|'private', 'path' => caminho remoto relativo à área,
 *             'file' => arquivo local]  ou  ['content' => texto gerado].
 * Nunca entram: .env, logs, cache, testes, credenciais, dist, ferramentas de deploy.
 */
function tbf_manifest(string $root, string $privateName = 'terrabelafarm_app'): array
{
    $items = [];
    $items[] = ['area' => 'public', 'path' => 'index.php', 'file' => "$root/public/index.php"];
    $items[] = ['area' => 'public', 'path' => '.htaccess', 'file' => "$root/public/.htaccess"];

    $skip = ['bin/package.php', 'bin/ftp-deploy.php', 'bin/local-deploy.php'];
    foreach (['src', 'bin', 'database', 'config', 'docs'] as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($it as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);
        foreach ($files as $path) {
            $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
            if (in_array($rel, $skip, true) || preg_match('/(\.(log|env)|deploy\.local\.json)$/', $rel)) {
                continue;
            }
            $items[] = ['area' => 'private', 'path' => $rel, 'file' => $path];
        }
    }
    foreach (['.htaccess', '.env.example', 'README.md', 'DEPLOY.md'] as $f) {
        if (is_file("$root/$f")) {
            $items[] = ['area' => 'private', 'path' => $f, 'file' => "$root/$f"];
        }
    }
    $items[] = ['area' => 'private', 'path' => 'storage/.htaccess', 'file' => "$root/.htaccess"];
    if (is_file("$root/storage/backups/.htaccess")) {
        $items[] = ['area' => 'private', 'path' => 'storage/backups/.htaccess', 'file' => "$root/storage/backups/.htaccess"];
    }
    return $items;
}

/** Conteúdo padrão do app-path.php: public_html/<pub> sobe 2 níveis até a pasta do usuário. */
function tbf_app_path_php(string $publicName, string $privateName): string
{
    return "<?php\n// Pasta privada do backend (fora do public_html).\n// public_html/$publicName -> sobe 2 níveis até a pasta do usuário -> $privateName\nreturn dirname(__DIR__, 2) . '/$privateName';\n";
}

/** Pastas que precisam existir (e ter escrita) no servidor. */
function tbf_storage_dirs(): array
{
    return ['storage', 'storage/logs', 'storage/cache', 'storage/backups'];
}
