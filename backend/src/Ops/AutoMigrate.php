<?php
declare(strict_types=1);

namespace TerraBela\Ops;

use TerraBela\Core\Clock;
use TerraBela\Core\Config;
use TerraBela\Core\Db;

/**
 * Atualização automática do banco depois de publicar (zip/FTP): na primeira requisição com migrations
 * novas na pasta, faz backup e aplica as pendentes. Nas outras requisições o custo é ler um arquivo
 * (assinatura da lista de migrations em storage/cache), sem tocar no banco.
 *
 * Se falhar, registra em storage/cache/migrate-last.json (aparece em Sistema e backup no backoffice),
 * não tenta de novo a cada acesso e o site segue no ar; o botão "Aplicar agora" do backoffice repete.
 * Desligar: AUTO_MIGRATE=0 no .env.
 */
final class AutoMigrate
{
    public const RESULT_FILE = 'migrate-last.json';

    /** @return bool false = outra requisição está migrando agora (responder 503 e tentar de novo) */
    public static function ensure(string $appDir, Config $config): bool
    {
        if (!$config->bool('AUTO_MIGRATE', true)) {
            return true;
        }
        $cache = self::storage($appDir, $config) . '/cache';
        $files = glob($appDir . '/database/migrations/*.sql') ?: [];
        sort($files);
        // A assinatura inclui ambiente e banco: um storage/cache copiado de outro servidor (zip do QA)
        // nunca vale para este.
        $signature = sha1(implode('|', [
            $config->str('APP_ENV', 'production'),
            $config->str('DB_HOST', 'localhost'),
            $config->optional('DB_NAME') ?? '',
            ...array_map('basename', $files),
        ]));
        $done = @file_get_contents($cache . '/schema.sig');
        $failed = @file_get_contents($cache . '/schema.failed');
        if ($done === $signature || $failed === $signature) {
            return true;
        }
        $result = self::run($appDir, $config);
        if (!empty($result['locked'])) {
            return false;
        }
        @mkdir($cache, 0775, true);
        @file_put_contents($cache . '/' . ($result['ok'] ? 'schema.sig' : 'schema.failed'), $signature, LOCK_EX);
        if ($result['ok']) {
            @unlink($cache . '/schema.failed');
        }
        return true;
    }

    /** Executa agora (automático ou botão do backoffice) e guarda o resultado. @return array<string,mixed> */
    public static function run(string $appDir, Config $config, ?Db $db = null): array
    {
        $storage = self::storage($appDir, $config);
        $result = ['ok' => false, 'at' => gmdate('Y-m-d H:i:s'), 'applied' => [], 'skipped' => [], 'backup' => null, 'error' => null, 'locked' => false];
        try {
            $db ??= Db::fromConfig($config);
            $backups = new BackupService(
                $db,
                new Clock(),
                $config->optional('BACKUP_DIR') ?? $storage . '/backups',
                $config->int('BACKUP_KEEP', 14),
                $config->optional('BACKUP_ENCRYPTION_KEY'),
            );
            $r = (new Migrator($db, $appDir . '/database/migrations', $backups))->run(true, 0);
            $result = array_merge($result, $r, ['ok' => !$r['locked']]);
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
            error_log('[terrabela] auto-migrate falhou: ' . $e->getMessage());
        }
        if (!$result['locked']) {
            @mkdir($storage . '/cache', 0775, true);
            @file_put_contents($storage . '/cache/' . self::RESULT_FILE, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        }
        return $result;
    }

    /** @return array<string,mixed>|null último resultado gravado */
    public static function last(string $appDir, Config $config): ?array
    {
        $raw = @file_get_contents(self::storage($appDir, $config) . '/cache/' . self::RESULT_FILE);
        $data = $raw === false ? null : json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    private static function storage(string $appDir, Config $config): string
    {
        return $config->optional('STORAGE_DIR') ?? $appDir . '/storage';
    }
}
