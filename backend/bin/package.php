<?php
declare(strict_types=1);

/**
 * Monta o pacote de publicação para hospedagem compartilhada (sem Composer, sem SSH):
 *   dist/terrabelafarm-backend-AAAAMMDD.zip
 *     public_html/terrabelafarm_app/   -> enviar para a pasta pública (index.php, .htaccess, app-path.php)
 *     terrabelafarm_app/           -> enviar para FORA do public_html (código, migrations, .env.example)
 * O pacote nunca inclui .env, logs, cache, testes nem credenciais.
 * Uso: php bin/package.php [nome_da_pasta_publica] [nome_da_pasta_privada]
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
$publicName = $argv[1] ?? 'terrabelafarm_app';
$privateName = $argv[2] ?? 'terrabelafarm_app';
$dist = $root . '/dist';
@mkdir($dist, 0775, true);
$zipFile = $dist . '/terrabelafarm-backend-' . gmdate('Ymd') . '.zip';
@unlink($zipFile);
$zip = new ZipArchive();
if ($zip->open($zipFile, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "Não foi possível criar $zipFile\n");
    exit(1);
}
$pub = "public_html/$publicName/";
$priv = "$privateName/";
require __DIR__ . '/_manifest.php';
$count = 0;
foreach (tbf_manifest($root, $privateName) as $item) {
    $zip->addFile($item['file'], ($item['area'] === 'public' ? $pub : $priv) . $item['path']);
    $count += $item['area'] === 'private' ? 1 : 0;
}
$zip->addFromString($pub . 'app-path.php', tbf_app_path_php($publicName, $privateName));
foreach (tbf_storage_dirs() as $d) {
    $zip->addEmptyDir($priv . $d);
}
$zip->close();
echo "Pacote: $zipFile ($count arquivos de código)\n";
