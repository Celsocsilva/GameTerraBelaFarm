<?php
declare(strict_types=1);

// Inicialização comum dos scripts de linha de comando / cron.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';

function tbf_config(): TerraBela\Core\Config
{
    // TBF_ENV_FILE (testes) > .env do ambiente (TBF_ENV ou Windows=local / Linux=production) > .env
    $env = getenv('TBF_ENV_FILE') ?: TerraBela\Core\Environment::envFile(dirname(__DIR__));
    return TerraBela\Core\Config::load($env);
}

function tbf_app(): TerraBela\App
{
    return new TerraBela\App(tbf_config());
}
