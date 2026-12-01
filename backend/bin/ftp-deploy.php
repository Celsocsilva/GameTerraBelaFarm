<?php
declare(strict_types=1);

/**
 * Publica o backend por FTPS na hospedagem compartilhada (passo 6b do DEPLOY.md), sem SSH.
 *
 *   php bin/ftp-deploy.php              simulação: mostra o que subiria, não conecta
 *   php bin/ftp-deploy.php --go         envia os arquivos
 *   php bin/ftp-deploy.php --go --migrate [--admin-email=E --admin-name=N]
 *                                       envia, roda o instalador de uso único (migrations) e confere a limpeza
 *   php bin/ftp-deploy.php --check      só conecta e confere as pastas e o .env no servidor
 *
 * Configuração em backend/deploy.local.json (ignorado pelo Git; modelo em deploy.local.example.json).
 * Senha: campo "password", variável TBF_FTP_PASSWORD ou digitada na hora.
 *
 * Garantias: nunca envia nem apaga .env; nunca sobrescreve um app-path.php existente; não apaga
 * arquivos do servidor (exceto o instalador temporário); cada arquivo sobe com nome temporário e é
 * renomeado no fim, para a API não ler um arquivo pela metade.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/_manifest.php';

$root = dirname(__DIR__);
$opts = getopt('', ['go', 'check', 'migrate', 'admin-email:', 'admin-name:', 'insecure-plain-ftp', 'config:']);
$go = isset($opts['go']);
$check = isset($opts['check']);
$migrate = isset($opts['migrate']);
$cfgFile = $opts['config'] ?? "$root/deploy.local.json";

function out(string $s): void
{
    fwrite(STDOUT, $s . "\n");
}

function fail(string $s): never
{
    fwrite(STDERR, "ERRO: $s\n");
    exit(1);
}

if (!is_file($cfgFile)) {
    fail("Falta $cfgFile. Copie deploy.local.example.json para deploy.local.json e preencha host/usuário.");
}
$cfg = json_decode((string) file_get_contents($cfgFile), true);
if (!is_array($cfg)) {
    fail("$cfgFile não é um JSON válido.");
}
$host = (string) ($cfg['host'] ?? '');
$port = (int) ($cfg['port'] ?? 21);
$user = (string) ($cfg['user'] ?? '');
$remoteRoot = rtrim((string) ($cfg['remote_root'] ?? ''), '/');
$publicDir = trim((string) ($cfg['public_dir'] ?? 'public_html/terrabelafarm_app'), '/');
// Padrão: pasta única (código ao lado do index.php, pastas internas bloqueadas pelo .htaccess), igual ao QA.
$privateDir = trim((string) ($cfg['private_dir'] ?? $publicDir), '/');
$baseUrl = rtrim((string) ($cfg['base_url'] ?? 'https://skyplan.com.br/terrabelafarm_app'), '/');
$single = $privateDir === $publicDir;
$publicName = basename($publicDir);
$privateName = basename($privateDir);

$items = tbf_manifest($root, $privateName);
if ($single) {
    // O .htaccess "negar tudo" da raiz privada não pode cobrir o .htaccess público (derrubaria a API).
    $items = array_values(array_filter($items, static fn (array $it) => !($it['area'] === 'private' && $it['path'] === '.htaccess')));
}
$remote = static fn (string $area, string $path): string =>
    ($remoteRoot === '' ? '' : $remoteRoot . '/') . ($area === 'public' ? $publicDir : $privateDir) . '/' . $path;

out("Destino: $user@$host:$port");
out("  público: $publicDir   privado: $privateDir   URL: $baseUrl");
out('  ' . count($items) . ' arquivos no pacote (sem .env, logs, cache, testes, credenciais)');

if (!$go && !$check) {
    foreach ($items as $it) {
        out(sprintf('  %-7s %s', $it['area'], $remote($it['area'], $it['path'])));
    }
    out('  app-path.php: só é criado se ainda não existir no servidor');
    out('Simulação apenas. Para enviar: php bin/ftp-deploy.php --go' . ($migrate ? ' --migrate' : ''));
    exit(0);
}
if ($host === '' || $user === '') {
    fail('Preencha "host" e "user" em deploy.local.json.');
}

$password = (string) ($cfg['password'] ?? '');
if ($password === '') {
    $password = (string) getenv('TBF_FTP_PASSWORD');
}
if ($password === '') {
    fwrite(STDOUT, "Senha FTP de $user: ");
    $password = rtrim((string) fgets(STDIN), "\r\n");
}

$plain = isset($opts['insecure-plain-ftp']);
$ftp = $plain ? @ftp_connect($host, $port, 30) : @ftp_ssl_connect($host, $port, 30);
if ($ftp === false) {
    fail("Não conectou em $host:$port.");
}
if (!@ftp_login($ftp, $user, $password)) {
    fail('Login recusado.' . ($plain ? '' : ' Se o servidor não aceita FTPS, rode com --insecure-plain-ftp (a senha vai sem criptografia).'));
}
unset($password);
@ftp_set_option($ftp, FTP_USEPASVADDRESS, false);
ftp_pasv($ftp, true);
out('Conectado' . ($plain ? ' (FTP SEM criptografia)' : ' (FTPS)') . '. Pasta inicial: ' . ftp_pwd($ftp));

$exists = static fn (string $path): bool => @ftp_size($ftp, $path) >= 0;
$isDir = static function (string $path) use ($ftp): bool {
    $cur = ftp_pwd($ftp);
    if (@ftp_chdir($ftp, '/' . ltrim($path, '/')) || @ftp_chdir($ftp, $path)) {
        ftp_chdir($ftp, $cur);
        return true;
    }
    return false;
};
$made = [];
$mkdirs = static function (string $dir) use ($ftp, $isDir, &$made): void {
    $acc = '';
    foreach (explode('/', trim($dir, '/')) as $part) {
        $acc = $acc === '' ? (str_starts_with($dir, '/') ? "/$part" : $part) : "$acc/$part";
        if (isset($made[$acc])) {
            continue;
        }
        if (!$isDir($acc) && @ftp_mkdir($ftp, $acc) === false) {
            fail("Não criou a pasta $acc.");
        }
        $made[$acc] = true;
    }
};
$put = static function (string $local, string $target) use ($ftp): void {
    $tmp = $target . '.uploading';
    if (!@ftp_put($ftp, $tmp, $local, FTP_BINARY)) {
        fail("Falhou ao enviar $target.");
    }
    if (!@ftp_rename($ftp, $tmp, $target)) {
        @ftp_delete($ftp, $target);
        if (!@ftp_rename($ftp, $tmp, $target)) {
            @ftp_delete($ftp, $tmp);
            fail("Falhou ao renomear $tmp.");
        }
    }
};
$putString = static function (string $content, string $target) use ($put): void {
    $f = tempnam(sys_get_temp_dir(), 'tbf');
    file_put_contents($f, $content);
    try {
        $put($f, $target);
    } finally {
        @unlink($f);
    }
};

$pubRoot = ($remoteRoot === '' ? '' : "$remoteRoot/") . $publicDir;
$privRoot = ($remoteRoot === '' ? '' : "$remoteRoot/") . $privateDir;
$parentPublic = dirname($pubRoot);
if ($parentPublic !== '.' && !$isDir($parentPublic)) {
    fail("A pasta $parentPublic não existe no servidor. Confira remote_root/public_dir em deploy.local.json.");
}
$hasEnv = $exists("$privRoot/.env") || $exists("$privRoot/.env.production");
$hasAppPath = $exists("$pubRoot/app-path.php");
out('  .env no servidor: ' . ($hasEnv ? 'sim (não será tocado)' : 'NÃO ENCONTRADO'));
out('  app-path.php: ' . ($hasAppPath ? 'sim (não será tocado)' : 'não existe, será criado'));

if ($check) {
    ftp_close($ftp);
    exit(0);
}

$n = 0;
foreach ($items as $it) {
    $target = $remote($it['area'], $it['path']);
    $mkdirs(dirname($target));
    $put($it['file'], $target);
    $n++;
    if ($n % 20 === 0) {
        out("  $n/" . count($items));
    }
}
foreach (tbf_storage_dirs() as $d) {
    $mkdirs("$privRoot/$d");
    @ftp_chmod($ftp, 0755, "$privRoot/$d");
}
if ($single) {
    $deny = (string) file_get_contents("$root/.htaccess");
    foreach (['src', 'bin', 'config', 'database', 'docs', 'storage'] as $dir) {
        $putString($deny, "$privRoot/$dir/.htaccess");
    }
    $putString("<?php
// Pasta única: o código do backend fica ao lado deste arquivo (pastas internas bloqueadas no .htaccess).
return __DIR__;
", "$pubRoot/app-path.php");
} elseif (!$hasAppPath) {
    $putString(tbf_app_path_php($publicName, $privateName), "$pubRoot/app-path.php");
}
out("Enviados $n arquivos.");

if (!$hasEnv) {
    out('ATENÇÃO: falta o .env.production (ou .env) em ' . $privRoot . '. Envie o .env.production do QA antes de usar a API.');
    if ($migrate) {
        out('Migrations não rodadas: sem .env o instalador não acessa o banco.');
        $migrate = false;
    }
}

if ($migrate) {
    $hex = bin2hex(random_bytes(8));
    $token = bin2hex(random_bytes(24));
    $installer = "$pubRoot/install_$hex.php";
    $tokenPath = "$pubRoot/install_token.txt";
    $putString($token, $tokenPath);
    $put("$root/deploy/web_install.php", $installer);
    $query = ['token' => $token];
    if (isset($opts['admin-email'])) {
        $query['admin_email'] = (string) $opts['admin-email'];
        $query['admin_name'] = (string) ($opts['admin-name'] ?? '');
    }
    $url = "$baseUrl/install_$hex.php?" . http_build_query($query);
    out('Rodando o instalador (migrations)...');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    out("HTTP $code");
    out(trim((string) $body));
    foreach ([$installer, $tokenPath] as $left) {
        if ($exists($left)) {
            @ftp_delete($ftp, $left);
            out(($exists($left) ? 'NÃO CONSEGUI APAGAR ' : 'Apagado resto: ') . $left);
        }
    }
}
ftp_close($ftp);

$ch = curl_init("$baseUrl/api/v1/health");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
$health = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
out("health: HTTP $code " . trim((string) $health));
exit($code === 200 ? 0 : 2);
