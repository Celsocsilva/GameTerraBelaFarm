<?php
declare(strict_types=1);

namespace TerraBela\Admin\Http;

use TerraBela\Admin\Controllers\AuthController;
use TerraBela\Admin\Security\AdminAuth;
use TerraBela\Admin\Security\Rbac;
use TerraBela\Admin\View\View;

use TerraBela\App;
use TerraBela\Core\Clock;
use TerraBela\Core\Db;
use TerraBela\Http\ApiException;
use TerraBela\Http\Request;
use TerraBela\Http\Response;

/**
 * Backoffice web em /admin servido pelo mesmo index.php da API.
 * Segurança: sessão em cookie HttpOnly+Secure+SameSite=Strict, CSRF em todo POST, RBAC por rota,
 * rate limit e bloqueio no login, 2FA TOTP opcional, CSP com nonce (sem JS), auditoria de cada ação.
 */
final class AdminApp
{
    public const COOKIE = 'tbf_admin';
    private const FLASH = 'tbf_admin_flash';

    public readonly AdminAuth $auth;
    public readonly Db $db;
    public readonly Clock $clock;
    private Router $router;

    // Estado da requisição atual
    public Request $req;
    public View $view;
    /** @var array<string,mixed>|null */
    public ?array $s = null;
    private ?array $flash = null;
    /** @var list<string> */
    private array $cookies = [];

    public function __construct(public readonly App $app)
    {
        $this->db = $app->db;
        $this->clock = $app->clock;
        $this->auth = new AdminAuth(
            $app->db,
            $app->clock,
            $app->config->str('APP_KEY'),
            60 * $app->config->int('ADMIN_IDLE_MINUTES', 30),
            3600 * $app->config->int('ADMIN_SESSION_HOURS', 12),
        );
        $this->router = new Router($this);
    }

    public function handle(Request $req): Response
    {
        $this->req = $req;
        $this->view = new View($req->basePath, bin2hex(random_bytes(12)));
        $this->s = null;
        $this->cookies = [];
        $this->flash = $this->readFlash();
        try {
            $resp = $this->dispatch($req);
        } catch (\Throwable $e) {
            $this->app->log->error('admin_unhandled', ['type' => get_class($e), 'msg' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
            $resp = $this->render('Erro', '<p>Erro interno. A ocorrência foi registrada no log.</p>', '', 500);
        }
        $resp->cookies = array_merge($resp->cookies, $this->cookies);
        $resp->headers += [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'nonce-" . $this->view->nonce . "'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
        return $resp;
    }

    private function dispatch(Request $req): Response
    {
        $sub = trim(substr($req->path, strlen('/admin')), '/');
        $post = $req->method === 'POST';
        if (!in_array($req->method, ['GET', 'POST'], true)) {
            return $this->render('Método não permitido', '', '', 405);
        }
        if ($post && !$this->sameOrigin($req)) {
            return $this->render('Requisição recusada', '<p>Origem inválida.</p>', '', 403);
        }

        // Rotas sem sessão completa
        if ($sub === 'login') {
            return $post ? $this->authPages()->loginPost() : $this->authPages()->loginForm();
        }
        if ($sub === 'setup') {
            return $post ? $this->authPages()->setupPost() : $this->authPages()->setupForm((string) ($req->query['token'] ?? ''));
        }

        $this->s = $this->auth->session($req->cookie(self::COOKIE));
        if ($this->s === null) {
            return $post ? $this->redirect('login') : $this->redirect('login', $sub === '' ? [] : ['next' => $sub]);
        }
        if ($post) {
            $csrf = (string) ($req->form()['_csrf'] ?? '');
            if (!hash_equals($this->s['csrf_token'], $csrf)) {
                $this->audit('csrf_rejected', null, null, ['path' => $sub]);
                return $this->render('Sessão expirada', '<p>O formulário expirou. <a href="' . View::h($this->view->url($sub)) . '">Recarregue a página</a> e tente de novo.</p>', '', 403);
            }
        }
        if ((int) $this->s['mfa_passed'] !== 1) {
            if ($sub === 'mfa') {
                return $post ? $this->authPages()->mfaPost() : $this->authPages()->mfaForm();
            }
            if ($sub === 'logout' && $post) {
                return $this->authPages()->logout();
            }
            return $this->redirect('mfa');
        }
        if ($sub === 'logout' && $post) {
            return $this->authPages()->logout();
        }
        if ($sub === 'mfa') {
            return $this->redirect('');
        }
        if ($sub === 'nav' && $post) {
            return $this->setNavPreference();
        }
        return $this->router->route($sub, $post);
    }

    /** Recusa POST de outro site quando o navegador informa a origem (o cookie SameSite=Strict e o CSRF já cobrem o resto). */
    private function sameOrigin(Request $req): bool
    {
        $origin = $req->header('origin');
        if ($origin === null || $origin === 'null') {
            return true;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        return is_string($host) && strcasecmp($host, (string) $req->header('host')) === 0
            || is_string($host) && strcasecmp($host, (string) ($req->header('x-forwarded-host') ?? '')) === 0;
    }

    // ---------------------------------------------------------------- utilidades para as páginas

    public function render(string $title, string $body, string $active = '', int $status = 200): Response
    {
        if ($this->s !== null && (int) $this->s['mfa_passed'] === 1) {
            $this->view->context = $this->topbarInfo();
        }
        return new Response($status, $this->view->page($title, $body, $this->s, $active, $this->flash));
    }

    public function redirect(string $path, array $query = []): Response
    {
        return new Response(303, '', ['Location' => $this->view->url($path, $query)]);
    }

    public function can(string $perm): bool
    {
        return $this->s !== null && Rbac::can($this->s['role'], $perm);
    }

    public function forbidden(): Response
    {
        $this->audit('forbidden', null, null, ['path' => $this->req->path]);
        return $this->render('Sem permissão', '<p>Seu papel não permite esta ação.</p>', '', 403);
    }

    /** Executa uma ação POST com RBAC, mensagem de resultado e redirecionamento (PRG). */
    public function act(string $perm, string $back, callable $fn): Response
    {
        if (!$this->can($perm)) {
            return $this->forbidden();
        }
        try {
            $msg = $fn($this->req->form());
            $this->setFlash('ok', is_string($msg) ? $msg : 'Feito.');
        } catch (AdminError | \InvalidArgumentException | ApiException $e) {
            $this->setFlash('error', $e->getMessage());
        } catch (\JsonException $e) {
            $this->setFlash('error', 'JSON inválido: ' . $e->getMessage());
        }
        return $this->redirect($back);
    }

    /** @param array<string,mixed>|null $details */
    public function audit(string $action, ?string $targetType, ?string $targetId, ?array $details = null, ?int $adminId = null): void
    {
        $this->db->insert(
            'INSERT INTO admin_audit_log (admin_id, action, target_type, target_id, details, ip_hash, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$adminId ?? ($this->s === null ? null : (int) $this->s['id']), $action, $targetType, $targetId,
             $details === null ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
             $this->auth->ipHash($this->req->ip), $this->clock->sql()]
        );
    }

    public function adminLabel(): string
    {
        return 'admin:' . ($this->s['email'] ?? '?');
    }

    private function cookie(string $name, string $value, int $maxAge): string
    {
        $path = ($this->req->basePath === '' ? '' : $this->req->basePath) . '/admin';
        return $name . '=' . rawurlencode($value) . '; Path=' . $path . '; Max-Age=' . $maxAge . '; HttpOnly; SameSite=Strict'
            . ($this->req->secure || $this->app->config->str('APP_ENV', 'production') !== 'local' ? '; Secure' : '');
    }

    /** Dados da barra do topo: ambiente, última migration, jogadores ativos hoje e o menu recolhido ou não. @return array<string,mixed> */
    private function topbarInfo(): array
    {
        $info = ['env' => $this->app->config->str('APP_ENV', 'production'), 'collapsed' => $this->navCollapsed(), 'schema' => null, 'active_today' => null];
        try {
            $info['schema'] = $this->db->one('SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1')['version'] ?? null;
            $info['active_today'] = (int) ($this->db->one('SELECT COUNT(*) AS n FROM players WHERE last_seen_at >= ?', [gmdate('Y-m-d 00:00:00')])['n'] ?? 0);
            if ($this->can('system.manage')) {
                $info['pending_migrations'] = (new \TerraBela\Ops\Migrator($this->db, TBF_APP_DIR . '/database/migrations'))->pending();
            }
        } catch (\Throwable) {
            // A barra do topo nunca derruba a tela.
        }
        return $info;
    }

    /** Telas de entrada (login, 2FA, link de configuração, saída). */
    private function authPages(): AuthController
    {
        return new AuthController($this);
    }

    /** Mensagem para a tela renderizada agora (sem redirecionar). */
    public function showMessage(string $type, string $text): void
    {
        $this->flash = ['type' => $type, 'text' => $text];
    }

    /** Encerra a sessão no navegador (o registro no banco é revogado por quem chama). */
    public function endSession(): void
    {
        $this->cookies[] = $this->cookie(self::COOKIE, '', 0);
        $this->s = null;
    }

    public function startSession(string $token): void
    {
        $this->setSession($token);
    }

    /** Recolher/expandir o menu lateral: grava a preferência (cookie não sensível) e volta para a mesma tela. */
    private function setNavPreference(): Response
    {
        $f = $this->req->form();
        $this->cookies[] = $this->cookie('tbf_admin_nav', ($f['collapsed'] ?? '') === '1' ? 'collapsed' : 'expanded', 365 * 86400);
        $back = (string) ($f['back'] ?? '');
        return $this->redirect(preg_match('#^[a-z0-9/_-]{0,120}$#i', $back) ? $back : '');
    }

    /** Preferência visual do operador (menu lateral recolhido), lida do cookie não sensível. */
    public function navCollapsed(): bool
    {
        return $this->req->cookie('tbf_admin_nav') === 'collapsed';
    }

    private function setSession(string $token): void
    {
        $this->cookies[] = $this->cookie(self::COOKIE, $token, 3600 * $this->app->config->int('ADMIN_SESSION_HOURS', 12));
    }

    public function setFlash(string $type, string $text): void
    {
        $data = base64_encode(json_encode(['type' => $type, 'text' => mb_substr($text, 0, 600)], JSON_UNESCAPED_UNICODE));
        $this->cookies[] = $this->cookie(self::FLASH, $data . '.' . hash_hmac('sha256', 'flash|' . $data, $this->app->config->str('APP_KEY')), 120);
    }

    private function readFlash(): ?array
    {
        $raw = $this->req->cookie(self::FLASH);
        if ($raw === null) {
            return null;
        }
        $this->cookies[] = $this->cookie(self::FLASH, '', 0);
        $parts = explode('.', $raw, 2);
        if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', 'flash|' . $parts[0], $this->app->config->str('APP_KEY')), $parts[1])) {
            return null;
        }
        $f = json_decode((string) base64_decode($parts[0], true), true);
        return is_array($f) && isset($f['type'], $f['text']) ? $f : null;
    }

    /** Link absoluto de configuração para mostrar uma única vez a quem criou o usuário. */
    public function setupLink(string $token): string
    {
        $base = rtrim((string) ($this->app->config->optional('APP_URL') ?? ''), '/');
        if ($base === '') {
            $host = (string) ($this->req->header('host') ?? 'localhost');
            $base = ($this->req->secure ? 'https://' : 'http://') . $host . $this->req->basePath;
        }
        return $base . '/admin/setup?token=' . $token;
    }
}
