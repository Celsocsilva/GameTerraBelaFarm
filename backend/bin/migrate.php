<?php
declare(strict_types=1);

/**
 * Aplica as migrations pendentes de database/migrations em ordem (backup antes, retomada segura).
 * Uso: php bin/migrate.php [--status] [--no-backup]
 * Sem SSH não precisa rodar nada: a primeira requisição depois de publicar aplica sozinha (Ops\AutoMigrate).
 */
require __DIR__ . '/_cli.php';

$config = tbf_config();
$db = TerraBela\Core\Db::fromConfig($config);
$app = dirname(__DIR__);
$backups = new TerraBela\Ops\BackupService($db, new TerraBela\Core\Clock(), $config->optional('BACKUP_DIR') ?? ($config->optional('STORAGE_DIR') ?? $app . '/storage') . '/backups', $config->int('BACKUP_KEEP', 14), $config->optional('BACKUP_ENCRYPTION_KEY'));
$migrator = new TerraBela\Ops\Migrator($db, $app . '/database/migrations', $backups);
$applied = $migrator->applied();
if (in_array('--status', $argv, true)) {
    foreach ($migrator->available() as $v) {
        echo '  ' . (isset($applied[$v]) ? 'ok     ' : 'pending') . " $v
";
    }
    exit(0);
}
$r = $migrator->run(!in_array('--no-backup', $argv, true), 30);
if ($r['locked']) {
    fwrite(STDERR, "Outra atualização está em andamento.
");
    exit(1);
}
if ($r['backup']) {
    echo "  backup  {$r['backup']}
";
}
foreach ($r['skipped'] as $s) {
    echo "  pulado  $s
";
}
foreach ($migrator->available() as $v) {
    echo '  ' . (in_array($v, $r['applied'], true) ? 'apply  ' : 'ok     ') . " $v
";
}
echo "Concluído.
";
