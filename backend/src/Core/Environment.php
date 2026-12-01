<?php
declare(strict_types=1);

namespace TerraBela\Core;

/**
 * Escolhe o arquivo de configuração do ambiente, para a MESMA pasta funcionar no QA e na produção
 * (publicação por zip): `.env.local`, `.env.staging`, `.env.production` ficam lado a lado.
 *
 * Ordem: variável TBF_ENV (SetEnv no .htaccess ou no painel) > endereço do site (config/environments.php)
 * > na linha de comando, Windows = local e Linux = production. Se o `.env.<ambiente>` não existir, usa `.env`.
 * Todos os `.env*` são bloqueados pelo .htaccess.
 */
final class Environment
{
    public const NAMES = ['local', 'staging', 'production'];

    public static function detect(string $appDir, ?string $host = null): string
    {
        $forced = strtolower(trim((string) getenv('TBF_ENV')));
        if (in_array($forced, self::NAMES, true)) {
            return $forced;
        }
        $host = strtolower(trim((string) ($host ?? ($_SERVER['HTTP_HOST'] ?? ''))));
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        if ($host !== '') {
            $map = is_file($appDir . '/config/environments.php') ? require $appDir . '/config/environments.php' : [];
            foreach ((array) $map as $env => $patterns) {
                foreach ((array) $patterns as $pattern) {
                    if (fnmatch(strtolower((string) $pattern), $host)) {
                        // O Host vem do navegador: "local" só vale para quem está na própria máquina ou na
                        // rede interna. Na produção (atrás da Cloudflare) o IP é público e cai em produção.
                        if ($env === 'local' && !self::isPrivateClient()) {
                            return 'production';
                        }
                        return (string) $env;
                    }
                }
            }
            return 'production';
        }
        return PHP_OS_FAMILY === 'Windows' ? 'local' : 'production';
    }

    private static function isPrivateClient(): bool
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip === '') {
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** Caminho do .env a carregar para o ambiente. */
    public static function envFile(string $appDir, ?string $env = null): string
    {
        $env ??= self::detect($appDir);
        $specific = $appDir . '/.env.' . $env;
        return is_file($specific) ? $specific : $appDir . '/.env';
    }
}
