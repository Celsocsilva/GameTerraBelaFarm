<?php
declare(strict_types=1);

namespace TerraBela\Admin\Controllers;

use TerraBela\Admin\Http\AdminApp;
use TerraBela\Admin\Http\AdminError;
use TerraBela\Admin\Security\AdminAuth;
use TerraBela\Admin\View\View;
use TerraBela\Http\ApiException;
use TerraBela\Http\Response;

/** Entrada no backoffice: login com bloqueio e rate limit, 2FA TOTP, link de configuração de senha e saída. */
final class AuthController
{
    public function __construct(private AdminApp $a)
    {
    }

    public function loginForm(?string $error = null, string $email = ''): Response
    {
        if ($error !== null) {
            $this->a->showMessage('error', $error);
        }
        $next = (string) ($this->a->req->query['next'] ?? $this->a->req->form()['next'] ?? '');
        $body = '<form method="post" class="stack" action="' . View::h($this->a->view->url('login')) . '">'
            . '<input type="hidden" name="next" value="' . View::h(preg_match('#^[a-z0-9/_-]{0,120}$#i', $next) ? $next : '') . '">'
            . '<label for="email">E-mail</label><input id="email" name="email" type="email" autocomplete="username" required value="' . View::h($email) . '">'
            . '<label for="password">Senha</label><input id="password" name="password" type="password" autocomplete="current-password" required>'
            . '<button>Entrar</button></form>';
        return $this->a->render('Entrar', $body, '', $error === null ? 200 : 401);
    }

    public function loginPost(): Response
    {
        $f = $this->a->req->form();
        $email = mb_substr(trim((string) ($f['email'] ?? '')), 0, 191);
        try {
            $this->a->app->limiter->hit('admin_login', $this->a->req->ip, $this->a->app->config->int('RATE_ADMIN_LOGIN_PER_MINUTE', 10), 60);
        } catch (ApiException $e) {
            $this->a->audit('login_rate_limited', 'admin_user', $email, null);
            return $this->loginForm('Muitas tentativas deste endereço. Aguarde um minuto.', $email);
        }
        try {
            $r = $this->a->auth->login($email, (string) ($f['password'] ?? ''), $this->a->req->ip, $this->a->req->header('user-agent'));
        } catch (AdminError $e) {
            $this->a->audit('login_failed', 'admin_user', $email, ['reason' => $e->getMessage()], $e->adminId);
            return $this->loginForm($e->getMessage(), $email);
        }
        $this->a->startSession($r['token']);
        $this->a->audit($r['mfa_required'] ? 'login_password_ok' : 'login_ok', 'admin_user', (string) $r['admin_id'], null, $r['admin_id']);
        $next = (string) ($f['next'] ?? '');
        if ($r['mfa_required']) {
            return $this->a->redirect('mfa');
        }
        return $this->a->redirect(preg_match('#^[a-z0-9/_-]{1,120}$#i', $next) && !str_starts_with($next, '/') ? $next : '');
    }

    public function mfaForm(): Response
    {
        $body = '<p class="muted">Digite o código de 6 dígitos do aplicativo autenticador.</p>'
            . '<form method="post" class="stack" action="' . View::h($this->a->view->url('mfa')) . '">' . $this->a->view->csrf($this->a->s)
            . '<label for="code">Código</label><input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required autofocus>'
            . '<button>Confirmar</button></form>'
            . '<form method="post" action="' . View::h($this->a->view->url('logout')) . '">' . $this->a->view->csrf($this->a->s) . '<button class="link">Cancelar e sair</button></form>';
        return $this->a->render('Verificação em duas etapas', $body);
    }

    public function mfaPost(): Response
    {
        try {
            $token = $this->a->auth->verifyMfa($this->a->s, (string) ($this->a->req->form()['code'] ?? ''));
        } catch (AdminError $e) {
            $this->a->audit('mfa_failed', 'admin_user', (string) $this->a->s['id']);
            $this->a->showMessage('error', $e->getMessage());
            return str_contains($e->getMessage(), 'bloqueado') ? $this->a->render('Bloqueado', '<p><a href="' . View::h($this->a->view->url('login')) . '">Voltar ao login</a></p>', '', 401) : $this->mfaForm();
        }
        $this->a->startSession($token);
        $this->a->audit('login_ok', 'admin_user', (string) $this->a->s['id'], ['mfa' => true]);
        return $this->a->redirect('');
    }

    public function logout(): Response
    {
        $this->a->auth->revoke((int) $this->a->s['session_id']);
        $this->a->audit('logout', 'admin_user', (string) $this->a->s['id']);
        $this->a->endSession();
        return $this->a->redirect('login');
    }

    public function setupForm(string $token, ?string $error = null): Response
    {
        $u = $this->a->auth->setupUser($token);
        if ($u === null) {
            return $this->a->render('Link inválido', '<p>Este link de configuração é inválido, já foi usado ou expirou. Peça um novo a um administrador.</p>', '', 404);
        }
        if ($error !== null) {
            $this->a->showMessage('error', $error);
        }
        $body = '<p>Olá, <b>' . View::h($u['display_name']) . '</b> (' . View::h($u['email']) . '). Defina sua senha de acesso ao backoffice.</p>'
            . '<p class="muted">Mínimo de ' . AdminAuth::MIN_PASSWORD . ' caracteres. Use um gerenciador de senhas. Depois do primeiro login, ative a verificação em duas etapas em “Minha conta”.</p>'
            . '<form method="post" class="stack" action="' . View::h($this->a->view->url('setup')) . '">'
            . '<input type="hidden" name="token" value="' . View::h($token) . '">'
            . '<input type="text" name="username" value="' . View::h($u['email']) . '" autocomplete="username" hidden>'
            . '<label for="p1">Nova senha</label><input id="p1" name="password" type="password" minlength="' . AdminAuth::MIN_PASSWORD . '" autocomplete="new-password" required>'
            . '<label for="p2">Repita a senha</label><input id="p2" name="confirm" type="password" autocomplete="new-password" required>'
            . '<button>Salvar senha</button></form>';
        return $this->a->render('Configurar acesso', $body, '', $error === null ? 200 : 422);
    }

    public function setupPost(): Response
    {
        $f = $this->a->req->form();
        $token = (string) ($f['token'] ?? '');
        try {
            $this->a->app->limiter->hit('admin_setup', $this->a->req->ip, 10, 60);
            $u = $this->a->auth->completeSetup($token, (string) ($f['password'] ?? ''), (string) ($f['confirm'] ?? ''));
        } catch (AdminError $e) {
            return $this->setupForm($token, $e->getMessage());
        } catch (ApiException) {
            return $this->setupForm($token, 'Muitas tentativas. Aguarde um minuto.');
        }
        $this->a->audit('setup_completed', 'admin_user', (string) $u['id'], null, (int) $u['id']);
        $this->a->setFlash('ok', 'Senha definida. Entre com seu e-mail e a nova senha.');
        return $this->a->redirect('login');
    }
}
