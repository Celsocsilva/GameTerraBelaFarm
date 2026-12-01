<?php
declare(strict_types=1);

namespace TerraBela\Admin\Controllers;

use TerraBela\Admin\Http\AdminApp;
use TerraBela\Admin\Http\AdminError;
use TerraBela\Admin\Security\AdminAuth;
use TerraBela\Admin\Security\Rbac;
use TerraBela\Admin\Security\Totp;
use TerraBela\Admin\View\View;
use TerraBela\Core\Clock;
use TerraBela\Core\Environment;
use TerraBela\Ops\AutoMigrate;
use TerraBela\Ops\Migrator;
use TerraBela\Core\Ids;
use TerraBela\Http\Response;
use TerraBela\LiveOps\CampaignService;
use TerraBela\LiveOps\RuleEngine;

/** Sistema e backup, auditoria, usuários do backoffice e conta do operador. */
final class SystemController extends Controller
{
    public function system(): Response
    {
        $b = $this->a->app->backups;
        $list = $b->list();
        $db = $this->a->db;
        $sizes = $db->all('SELECT TABLE_NAME t, TABLE_ROWS r, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1024) kb FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC LIMIT 12');
        $body = '<div class="cols"><div class="card">' . View::dl([
                'Backups guardados' => count($list) . ' (mantém os ' . $this->a->app->config->int('BACKUP_KEEP', 14) . ' mais novos)',
                'Último backup' => $list === [] ? 'nenhum ainda' : View::dt($list[0]['created_at']),
                'Automático' => $this->a->app->config->bool('BACKUP_ENABLED', true) ? 'sim, 1 por dia pelo cron' : 'desligado (BACKUP_ENABLED=0)',
                'Criptografia' => $this->a->app->config->optional('BACKUP_ENCRYPTION_KEY') === null ? 'não (arquivo fica fora do public_html)' : 'AES-256-GCM',
                'PHP' => PHP_VERSION,
                'Banco' => $db->one('SELECT VERSION() v')['v'],
            ]) . $this->form('system/backup', '', 'inline', 'Fazer backup agora') . '</div>'
            . '<div class="card"><b>Restaurar</b><p class="muted">Restauração não é feita pela web (risco de apagar dados por engano). Procedimento em DEPLOY.md: baixe o arquivo por FTP de <code>terrabelafarm_app/storage/backups/</code>, importe no phpMyAdmin num banco vazio, confira e só então troque o DB_NAME do .env. Teste de restauração automatizado roda a cada versão (tests/run.php).</p></div></div>'
            . $this->schemaCard()
            . '<h2>Backups</h2>' . View::table($list, [
                'file' => 'Arquivo',
                'Tamanho' => fn ($r) => View::h(number_format($r['bytes'] / 1024, 1, ',', '.') . ' KB'),
                'Criado' => fn ($r) => View::dt($r['created_at']),
            ], 'Nenhum backup ainda.')
            . '<h2>Maiores tabelas</h2>' . View::table($sizes, ['t' => 'Tabela', 'r' => 'Linhas (aprox.)', 'kb' => 'KB']);
        return $this->a->render('Sistema e backup', $body, 'system');
    }

    /** Situação do banco: migrations aplicadas/pendentes e a última atualização automática. */
    private function schemaCard(): string
    {
        $app = $this->a->app;
        $migrator = new Migrator($this->a->db, TBF_APP_DIR . '/database/migrations');
        $applied = $migrator->applied();
        $pending = $migrator->pending();
        $last = AutoMigrate::last(TBF_APP_DIR, $app->config);
        $rows = array_map(static fn (string $v) => ['v' => $v, 'at' => $applied[$v] ?? null], $migrator->available());
        $lastText = 'ainda não rodou neste servidor';
        if ($last !== null) {
            $lastText = View::dt((string) $last['at']) . ' — ' . ($last['ok'] ? 'ok' : 'FALHOU: ' . (string) $last['error'])
                . ($last['applied'] ? ' · aplicadas: ' . implode(', ', $last['applied']) : '')
                . ($last['skipped'] ? ' · já existiam: ' . count($last['skipped']) . ' comando(s)' : '')
                . ($last['backup'] ? ' · backup ' . $last['backup'] : '');
        }
        return '<h2>Banco de dados</h2><div class="cols"><div class="card">' . View::dl([
                'Ambiente' => $app->config->str('APP_ENV', 'production') . ' (arquivo ' . basename(Environment::envFile(TBF_APP_DIR)) . ')',
                'Migrations' => count($applied) . ' aplicadas, ' . count($pending) . ' pendente(s)',
                'Atualização automática' => $app->config->bool('AUTO_MIGRATE', true) ? 'ligada (na 1ª requisição depois de publicar, com backup antes)' : 'desligada (AUTO_MIGRATE=0)',
                'Última execução' => $lastText,
            ])
            . ($pending === [] ? '<p class="muted">Banco em dia.</p>' : $this->form('system/migrate', '', 'inline', 'Aplicar ' . count($pending) . ' migration(s) agora'))
            . '</div><div>' . View::table($rows, [
                'v' => 'Migration',
                'Situação' => fn ($r) => $r['at'] === null ? View::badge('pendente', 'warn') : View::badge('aplicada', 'ok'),
                'Quando' => fn ($r) => $r['at'] === null ? '—' : View::h(View::dt($r['at'])),
            ]) . '</div></div>';
    }

    public function migrateNow(): Response
    {
        return $this->a->act('system.manage', 'system', function () {
            $r = AutoMigrate::run(TBF_APP_DIR, $this->a->app->config, $this->a->db);
            $this->a->audit('schema_migrated', 'schema', null, ['ok' => $r['ok'], 'applied' => $r['applied'], 'skipped' => count($r['skipped']), 'backup' => $r['backup'], 'error' => $r['error']]);
            if (!$r['ok']) {
                throw new AdminError($r['locked'] ? 'Outra atualização está em andamento. Tente em instantes.' : 'Falhou: ' . (string) $r['error']);
            }
            return $r['applied'] === [] ? 'Nada pendente.' : 'Aplicadas: ' . implode(', ', $r['applied']) . ($r['backup'] ? " (backup {$r['backup']})" : '') . '.';
        });
    }

    public function backupNow(): Response
    {
        return $this->a->act('system.manage', 'system', function () {
            $r = $this->a->app->backups->create();
            $this->a->audit('backup_created', 'backup', $r['file'], ['rows' => $r['rows'], 'bytes' => $r['bytes'], 'sha256' => $r['sha256']]);
            return "Backup criado: {$r['file']} ({$r['tables']} tabelas, {$r['rows']} linhas, {$r['seconds']} s).";
        });
    }

    public function audit(): Response
    {
        $action = $this->q('action');
        $admin = $this->q('admin');
        $page = $this->page();
        $where = [];
        $p = [];
        if ($action !== '' && preg_match('/^[a-z_]{1,48}$/', $action)) {
            $where[] = 'l.action = ?';
            $p[] = $action;
        }
        if ($admin !== '' && ctype_digit($admin)) {
            $where[] = 'l.admin_id = ?';
            $p[] = (int) $admin;
        }
        $rows = $this->a->db->all(
            'SELECT l.*, u.display_name FROM admin_audit_log l LEFT JOIN admin_users u ON u.id = l.admin_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY l.id DESC LIMIT ' . (self::PER_PAGE + 1) . ' OFFSET ' . (($page - 1) * self::PER_PAGE),
            $p
        );
        $actions = array_column($this->a->db->all('SELECT DISTINCT action FROM admin_audit_log ORDER BY action'), 'action');
        $users = [];
        foreach ($this->a->db->all('SELECT id, display_name FROM admin_users ORDER BY display_name') as $u) {
            $users[$u['id']] = $u['display_name'];
        }
        $body = '<form class="row" method="get" action="' . $this->url('audit') . '">'
            . '<label>Ação' . View::select('action', array_combine($actions, $actions) ?: [], $action, true) . '</label>'
            . '<label>Operador' . View::select('admin', $users, $admin, true) . '</label><button>Filtrar</button></form><br>'
            . $this->auditTable(array_slice($rows, 0, self::PER_PAGE))
            . View::pager(fn ($n) => $this->a->view->url('audit', ['action' => $action, 'admin' => $admin, 'page' => $n]), $page, count($rows) > self::PER_PAGE);
        return $this->a->render('Auditoria', $body, 'audit');
    }

    public function users(?string $link = null, ?string $linkFor = null): Response
    {
        $rows = $this->a->db->all('SELECT * FROM admin_users ORDER BY id');
        $me = (int) $this->a->s['id'];
        $body = '';
        if ($link !== null) {
            $body .= '<div class="flash secret"><b>Link de configuração para ' . View::h($linkFor) . '</b> (válido por 72 h, uso único; aparece só agora, entregue por um canal privado):<br><code>' . View::h($link) . '</code></div>';
        }
        $body .= View::table($rows, [
            'display_name' => 'Nome', 'email' => 'E-mail',
            'Papel' => fn ($r) => View::h(Rbac::ROLES[$r['role']] ?? $r['role']),
            'Estado' => fn ($r) => self::stateBadge($r['status']) . ($r['password_hash'] === null ? ' ' . View::badge('aguardando senha', 'warn') : ''),
            '2FA' => fn ($r) => (int) $r['totp_enabled'] ? View::badge('ativo', 'ok') : View::badge('não'),
            'Último login' => fn ($r) => View::dt($r['last_login_at']),
            '' => fn ($r) => (int) $r['id'] === $me ? '<span class="muted">você</span>'
                : ($r['status'] === 'active' ? $this->form('users/' . $r['id'] . '/disable', '', 'inline', 'Desativar', 'danger') : $this->form('users/' . $r['id'] . '/enable', '', 'inline', 'Reativar', 'ghost'))
                    . ' ' . $this->form('users/' . $r['id'] . '/reset', '', 'inline', 'Novo link de senha', 'ghost'),
        ]);
        $body .= '<h2>Novo operador</h2><div class="card"><p class="muted">O usuário define a própria senha pelo link gerado (a senha nunca passa por você).</p>'
            . $this->form('users', '<label>Nome</label><input name="display_name" required maxlength="80"><label>E-mail</label><input name="email" type="email" required>'
                . '<label>Papel</label>' . View::select('role', Rbac::ROLES, 'read'), 'stack', 'Criar e gerar link') . '</div>';
        return $this->a->render('Usuários do backoffice', $body, 'users');
    }

    public function userCreate(): Response
    {
        $f = $this->a->req->form();
        try {
            $r = $this->a->auth->createUser((string) ($f['email'] ?? ''), (string) ($f['display_name'] ?? ''), (string) ($f['role'] ?? ''));
        } catch (AdminError $e) {
            $this->a->setFlash('error', $e->getMessage());
            return $this->a->redirect('users');
        }
        $this->a->audit('admin_user_create', 'admin_user', (string) $r['id'], ['email' => strtolower(trim((string) $f['email'])), 'role' => $f['role']]);
        return $this->users($this->a->setupLink($r['token']), strtolower(trim((string) $f['email'])));
    }

    public function userAction(int $id, string $action): Response
    {
        $u = $this->a->db->one('SELECT id, email FROM admin_users WHERE id = ?', [$id]);
        if ($u === null || $id === (int) $this->a->s['id']) {
            $this->a->setFlash('error', 'Não é possível alterar este usuário (você não pode desativar a si mesmo).');
            return $this->a->redirect('users');
        }
        if ($action === 'reset') {
            $token = $this->a->auth->resetSetup($id);
            $this->a->audit('admin_user_reset', 'admin_user', (string) $id);
            return $this->users($this->a->setupLink($token), $u['email']);
        }
        if ($action === 'disable') {
            $admins = (int) $this->a->db->one("SELECT COUNT(*) n FROM admin_users WHERE role = 'admin' AND status = 'active' AND id <> ?", [$id])['n'];
            if ($admins === 0) {
                $this->a->setFlash('error', 'Precisa sobrar pelo menos um administrador ativo.');
                return $this->a->redirect('users');
            }
        }
        $this->a->auth->setStatus($id, $action === 'disable' ? 'disabled' : 'active');
        $this->a->audit('admin_user_' . $action, 'admin_user', (string) $id);
        $this->a->setFlash('ok', $action === 'disable' ? 'Usuário desativado e sessões encerradas.' : 'Usuário reativado.');
        return $this->a->redirect('users');
    }

    public function account(?string $pendingSecret = null): Response
    {
        $s = $this->a->s;
        $body = '<div class="card">' . View::dl(['Nome' => $s['display_name'], 'E-mail' => $s['email'], 'Papel' => Rbac::ROLES[$s['role']] ?? $s['role'], 'Verificação em duas etapas' => (int) $s['totp_enabled'] ? 'ativa' : 'desligada']) . '</div>'
            . '<div class="cols"><div class="card"><h2>Trocar senha</h2>' . $this->form('account/password',
                '<input type="text" name="username" value="' . View::h($s['email']) . '" autocomplete="username" hidden>'
                . '<label>Senha atual</label><input type="password" name="current" autocomplete="current-password" required>'
                . '<label>Nova senha (mín. ' . AdminAuth::MIN_PASSWORD . ')</label><input type="password" name="password" minlength="' . AdminAuth::MIN_PASSWORD . '" autocomplete="new-password" required>'
                . '<label>Repita</label><input type="password" name="confirm" autocomplete="new-password" required>', 'stack', 'Trocar senha') . '</div>'
            . '<div class="card"><h2>Verificação em duas etapas (TOTP)</h2>';
        if ($pendingSecret !== null) {
            $body .= '<p>No aplicativo autenticador (Google Authenticator, Microsoft Authenticator, Authy, 1Password), escolha <b>inserir chave de configuração</b> e informe:</p>'
                . '<div class="flash secret"><code>' . View::h(trim(chunk_split($pendingSecret, 4, ' '))) . '</code><br><small>Conta: ' . View::h($s['email']) . ' · baseado em tempo</small></div>'
                . '<p class="muted">URI para gerenciadores que aceitam colar: <code>' . View::h(Totp::uri($pendingSecret, $s['email'])) . '</code></p>'
                . $this->form('account/totp-confirm', '<label>Código de 6 dígitos que apareceu no app</label><input name="code" inputmode="numeric" required>', 'stack', 'Confirmar e ativar');
        } elseif ((int) $s['totp_enabled']) {
            $body .= '<p>Ativa. Cada login pede o código do aplicativo.</p>' . $this->form('account/totp-disable', '<label>Senha para desligar</label><input type="password" name="password" required>', 'stack', 'Desligar 2FA', 'danger');
        } else {
            $body .= '<p class="muted">Recomendado para todos os operadores, obrigatório na prática para administradores.</p>' . $this->form('account/totp-start', '', 'stack', 'Configurar 2FA');
        }
        $body .= '</div></div>';
        return $this->a->render('Minha conta', $body, 'account');
    }

    public function accountAction(string $action): Response
    {
        $f = $this->a->req->form();
        $s = $this->a->s;
        try {
            switch ($action) {
                case 'password':
                    $this->a->auth->changePassword($s, (string) ($f['current'] ?? ''), (string) ($f['password'] ?? ''), (string) ($f['confirm'] ?? ''));
                    $this->a->audit('password_changed', 'admin_user', (string) $s['id']);
                    $this->a->setFlash('ok', 'Senha trocada. Outras sessões foram encerradas.');
                    break;
                case 'totp-start':
                    $secret = $this->a->auth->totpStart($s);
                    $this->a->audit('totp_setup_started', 'admin_user', (string) $s['id']);
                    $this->a->s['totp_enabled'] = 0;
                    return $this->account($secret);
                case 'totp-confirm':
                    $this->a->auth->totpConfirm($s, (string) ($f['code'] ?? ''));
                    $this->a->audit('totp_enabled', 'admin_user', (string) $s['id']);
                    $this->a->setFlash('ok', '2FA ativado. Os próximos logins vão pedir o código.');
                    break;
                default:
                    $this->a->auth->totpDisable($s, (string) ($f['password'] ?? ''));
                    $this->a->audit('totp_disabled', 'admin_user', (string) $s['id']);
                    $this->a->setFlash('ok', '2FA desligado.');
            }
        } catch (AdminError $e) {
            $this->a->audit('account_action_failed', 'admin_user', (string) $s['id'], ['action' => $action]);
            $this->a->setFlash('error', $e->getMessage());
        }
        return $this->a->redirect('account');
    }
}
