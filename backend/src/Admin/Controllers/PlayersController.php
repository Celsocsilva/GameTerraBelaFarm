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
use TerraBela\Core\Ids;
use TerraBela\Http\Response;
use TerraBela\LiveOps\CampaignService;
use TerraBela\LiveOps\RuleEngine;

/** Jogadores: busca, ficha, ajuste de carteira, benefício, sessões e exportação LGPD. */
final class PlayersController extends Controller
{
    public function players(): Response
    {
        $q = $this->q('q');
        $status = $this->q('status');
        $page = $this->page();
        $where = [];
        $p = [];
        if ($q !== '') {
            $bin = Ids::uuidToBin(strtolower($q));
            if ($bin !== null) {
                $where[] = 'p.public_id = ?';
                $p[] = $bin;
            } elseif (preg_match('/^[0-9a-f]{4,}$/i', $q)) {
                $where[] = 'HEX(p.public_id) LIKE ?';
                $p[] = strtoupper(str_replace('-', '', $q)) . '%';
            } else {
                $where[] = 'EXISTS (SELECT 1 FROM player_devices d WHERE d.player_id = p.id AND d.installation_id = ?)';
                $p[] = $q;
            }
        }
        if (in_array($status, ['active', 'deletion_requested', 'deleted'], true)) {
            $where[] = 'p.status = ?';
            $p[] = $status;
        }
        $rows = $this->a->db->all(
            'SELECT p.public_id, p.status, p.created_at, p.last_seen_at, p.locale, w.cash_balance, w.gold_balance,
                    (SELECT GROUP_CONCAT(DISTINCT i.provider ORDER BY i.provider) FROM player_identities i WHERE i.player_id = p.id) AS providers
               FROM players p LEFT JOIN wallets w ON w.player_id = p.id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY p.id DESC LIMIT ' . (self::PER_PAGE + 1) . ' OFFSET ' . (($page - 1) * self::PER_PAGE),
            $p
        );
        $more = count($rows) > self::PER_PAGE;
        $rows = array_slice($rows, 0, self::PER_PAGE);
        $body = '<form class="row" method="get" action="' . $this->url('players') . '">'
            . '<label>Busca<input name="q" value="' . View::h($q) . '" placeholder="player_id, início do id ou installation_id"></label>'
            . '<label>Estado' . View::select('status', ['active' => 'ativo', 'deletion_requested' => 'exclusão pedida', 'deleted' => 'excluído'], $status, true) . '</label>'
            . '<button>Filtrar</button></form><br>'
            . View::table($rows, [
                'Jogador' => fn ($r) => $this->playerLink($r['public_id']),
                'Estado' => fn ($r) => self::stateBadge($r['status']),
                'Login' => fn ($r) => View::h($r['providers'] ?? '—'),
                'Cash' => fn ($r) => View::h(number_format((int) $r['cash_balance'], 0, ',', '.')),
                'Ouro' => fn ($r) => View::h(number_format((int) $r['gold_balance'], 0, ',', '.')),
                'Idioma' => fn ($r) => View::h($r['locale'] ?? '—'),
                'Criado' => fn ($r) => View::dt($r['created_at']),
                'Último acesso' => fn ($r) => View::dt($r['last_seen_at']),
            ], 'Nenhum jogador encontrado.')
            . View::pager(fn ($n) => $this->a->view->url('players', ['q' => $q, 'status' => $status, 'page' => $n]), $page, $more);
        return $this->a->render('Jogadores', $body, 'players');
    }

    public function player(string $uuid): Response
    {
        try {
            $p = $this->playerByUuid($uuid);
        } catch (AdminError $e) {
            return $this->a->render('Jogador não encontrado', '<p><a href="' . $this->url('players') . '">Voltar</a></p>', 'players', 404);
        }
        $db = $this->a->db;
        $id = (int) $p['id'];
        $w = $db->one('SELECT * FROM wallets WHERE player_id = ?', [$id]);
        $save = $db->one('SELECT revision, schema_version, snapshot_bytes, client_saved_at, updated_at FROM player_saves WHERE player_id = ?', [$id]);
        $versions = (int) $db->one('SELECT COUNT(*) n FROM player_save_versions WHERE player_id = ?', [$id])['n'];
        $sessions = (int) $db->one('SELECT COUNT(*) n FROM player_sessions WHERE player_id = ? AND revoked_at IS NULL AND refresh_expires_at > ?', [$id, $this->a->clock->sql()])['n'];
        $consents = $db->all(
            'SELECT c.consent_type, c.granted, c.source, c.recorded_at FROM player_consents c
              WHERE c.player_id = ? AND c.id = (SELECT MAX(c2.id) FROM player_consents c2 WHERE c2.player_id = c.player_id AND c2.consent_type = c.consent_type)
              ORDER BY c.consent_type',
            [$id]
        );
        $body = '<div class="cols"><div class="card">' . View::dl([
                'player_id' => $uuid,
                'Estado' => $p['status'],
                'Criado' => View::dt($p['created_at']),
                'Último acesso' => View::dt($p['last_seen_at']),
                'Idioma' => $p['locale'],
                'Exclusão pedida em' => View::dt($p['deletion_requested_at']),
                'Sessões ativas' => $sessions,
            ]) . '</div><div class="card">' . View::dl([
                'Cash' => number_format((int) ($w['cash_balance'] ?? 0), 0, ',', '.'),
                'Ouro' => number_format((int) ($w['gold_balance'] ?? 0), 0, ',', '.'),
                'Versão da carteira' => $w['version'] ?? '—',
                'Save (revisão)' => $save === null ? 'sem save na nuvem' : $save['revision'] . ' · schema ' . $save['schema_version'] . ' · ' . number_format((int) $save['snapshot_bytes'], 0, ',', '.') . ' bytes',
                'Save atualizado' => View::dt($save['updated_at'] ?? null),
                'Versões anteriores guardadas' => $versions,
            ]) . '</div></div>';

        // Ações
        $actions = '';
        if ($this->a->can('wallet.adjust')) {
            $actions .= '<div class="card"><b>Ajustar carteira</b><p class="muted">Crédito ou débito manual lançado no ledger (source admin). Nunca deixa saldo negativo. Limite de 1.000.000 por ajuste.</p>'
                . $this->form('players/' . $uuid . '/wallet', $this->nonce()
                    . '<label>Moeda</label>' . View::select('currency', ['cash' => 'cash', 'gold' => 'ouro'], 'cash')
                    . '<label>Quantidade (negativo para debitar)</label><input name="amount" type="number" required min="-1000000" max="1000000">'
                    . '<label>Motivo (fica na auditoria)</label><input name="note" required minlength="5" maxlength="200">', 'stack', 'Lançar ajuste') . '</div>';
        }
        if ($this->a->can('players.support')) {
            $actions .= '<div class="card"><b>Conceder benefício</b><p class="muted">Fica disponível em “Recompensas” no jogo até o jogador resgatar.</p>'
                . $this->form('players/' . $uuid . '/reward', $this->nonce()
                    . '<label>Moeda</label>' . View::select('currency', ['cash' => 'cash', 'gold' => 'ouro'], 'cash')
                    . '<label>Quantidade</label><input name="amount" type="number" required min="1" max="100000">'
                    . '<label>Expira em (dias, vazio = não expira)</label><input name="days" type="number" min="1" max="365">'
                    . '<label>Motivo (fica na auditoria)</label><input name="note" required minlength="5" maxlength="200">', 'stack', 'Conceder') . '</div>'
                . '<div class="card"><b>Exportar dados (LGPD)</b><p class="muted">Arquivo JSON com tudo o que o servidor guarda sobre a conta, para atender pedido do titular. Fica registrado na auditoria.</p>'
                . $this->form('players/' . $uuid . '/export', '', 'stack', 'Baixar JSON', 'ghost') . '</div>'
                . '<div class="card"><b>Encerrar sessões</b><p class="muted">Desconecta o jogador em todos os aparelhos (ele entra de novo com o mesmo login).</p>'
                . $this->form('players/' . $uuid . '/revoke', '', 'stack', 'Encerrar sessões', 'danger') . '</div>';
        }
        if ($actions !== '') {
            $body .= '<h2>Ações</h2><div class="cols">' . $actions . '</div>';
        }

        $body .= '<h2>Logins vinculados</h2>' . View::table($db->all('SELECT provider, subject, created_at, last_used_at FROM player_identities WHERE player_id = ?', [$id]), [
                'provider' => 'Provedor',
                'Identificador' => fn ($r) => '<code>' . View::h($r['provider'] === 'guest' ? '(visitante)' : substr($r['subject'], 0, 4) . '…' . substr($r['subject'], -3)) . '</code>',
                'Vinculado' => fn ($r) => View::dt($r['created_at']),
                'Último uso' => fn ($r) => View::dt($r['last_used_at']),
            ])
            . '<h2>Aparelhos</h2>' . View::table($db->all('SELECT public_id, platform, app_version, locale, timezone, fcm_token IS NOT NULL AS has_token, last_seen_at, revoked_at FROM player_devices WHERE player_id = ? ORDER BY id DESC LIMIT 20', [$id]), [
                'Instalação' => fn ($r) => '<code>' . View::h(Ids::binToUuid($r['public_id'])) . '</code>',
                'platform' => 'Plataforma', 'app_version' => 'Versão', 'locale' => 'Idioma', 'timezone' => 'Fuso',
                'Push' => fn ($r) => $r['revoked_at'] !== null ? View::badge('removido', 'bad') : ((int) $r['has_token'] ? View::badge('token ativo', 'ok') : View::badge('sem token')),
                'Visto' => fn ($r) => View::dt($r['last_seen_at']),
            ])
            . '<h2>Consentimentos (último registro)</h2>' . View::table($consents, [
                'consent_type' => 'Tipo',
                'Valor' => fn ($r) => (int) $r['granted'] ? View::badge('sim', 'ok') : View::badge('não', 'bad'),
                'source' => 'Origem',
                'Quando' => fn ($r) => View::dt($r['recorded_at']),
            ])
            . '<h2>Ledger (últimos 50)</h2>' . $this->ledgerTable($db->all('SELECT l.*, NULL AS public_id FROM economy_ledger l WHERE l.player_id = ? ORDER BY l.id DESC LIMIT 50', [$id]), false)
            . '<h2>Compras</h2>' . $this->purchaseTable($db->all('SELECT t.*, pr.sku, NULL AS player_public FROM iap_transactions t JOIN iap_products pr ON pr.id = t.product_id WHERE t.player_id = ? ORDER BY t.id DESC LIMIT 50', [$id]), false)
            . '<h2>Direitos (entitlements)</h2>' . View::table($db->all('SELECT * FROM entitlements WHERE player_id = ? ORDER BY id DESC', [$id]), [
                'entitlement_key' => 'Direito', 'source' => 'Origem', 'source_reference' => 'Referência',
                'Concedido' => fn ($r) => View::dt($r['granted_at']),
                'Revogado' => fn ($r) => View::dt($r['revoked_at']),
            ])
            . '<h2>Benefícios</h2>' . View::table($db->all('SELECT * FROM reward_grants WHERE player_id = ? ORDER BY id DESC LIMIT 50', [$id]), [
                'rule_key' => 'Regra', 'occurrence_key' => 'Ocorrência',
                'Benefício' => fn ($r) => View::h(trim(($r['amount'] ?? '') . ' ' . ($r['currency'] ?? '') . ' ' . ($r['entitlement_key'] ?? ''))),
                'Estado' => fn ($r) => self::stateBadge($r['status']),
                'Criado' => fn ($r) => View::dt($r['created_at']),
                'Expira' => fn ($r) => View::dt($r['expires_at']),
                'Resgatado' => fn ($r) => View::dt($r['claimed_at']),
            ])
            . '<h2>Auditoria deste jogador</h2>' . $this->auditTable($db->all(
                'SELECT l.*, u.display_name FROM admin_audit_log l LEFT JOIN admin_users u ON u.id = l.admin_id WHERE l.target_type = \'player\' AND l.target_id = ? ORDER BY l.id DESC LIMIT 30',
                [$uuid]
            ));
        return $this->a->render('Jogador ' . substr($uuid, 0, 8), $body, 'players');
    }

    public function walletAdjust(string $uuid): Response
    {
        return $this->a->act('wallet.adjust', 'players/' . $uuid, function (array $f) use ($uuid) {
            $p = $this->playerByUuid($uuid);
            $currency = (string) ($f['currency'] ?? '');
            $amount = filter_var($f['amount'] ?? '', FILTER_VALIDATE_INT);
            $note = trim((string) ($f['note'] ?? ''));
            $nonce = (string) ($f['nonce'] ?? '');
            if (!in_array($currency, ['cash', 'gold'], true) || $amount === false || $amount === 0 || abs($amount) > 1_000_000) {
                throw new AdminError('Informe moeda e quantidade entre -1.000.000 e 1.000.000 (diferente de zero).');
            }
            if (mb_strlen($note) < 5 || mb_strlen($note) > 200 || !preg_match('/^[a-f0-9]{16}$/', $nonce)) {
                throw new AdminError('Motivo obrigatório (5 a 200 caracteres).');
            }
            $r = $this->a->app->ledger->post((int) $p['id'], $currency, $amount, 'admin', 'admin_adjust', 'admin:' . $this->a->s['id'], 'admin:' . $nonce);
            if (!$r['replayed']) {
                $this->a->audit('wallet_adjust', 'player', $uuid, ['currency' => $currency, 'amount' => $amount, 'balance_after' => $r['balance_after'], 'ledger_id' => $r['ledger_id'], 'note' => $note]);
            }
            return $r['replayed'] ? 'Este ajuste já tinha sido lançado (envio repetido ignorado).' : 'Ajuste lançado. Novo saldo de ' . $currency . ': ' . number_format($r['balance_after'], 0, ',', '.') . '.';
        });
    }

    public function rewardGrant(string $uuid): Response
    {
        return $this->a->act('players.support', 'players/' . $uuid, function (array $f) use ($uuid) {
            $p = $this->playerByUuid($uuid);
            $currency = (string) ($f['currency'] ?? '');
            $amount = filter_var($f['amount'] ?? '', FILTER_VALIDATE_INT);
            $days = ($f['days'] ?? '') === '' ? null : filter_var($f['days'], FILTER_VALIDATE_INT);
            $note = trim((string) ($f['note'] ?? ''));
            $nonce = (string) ($f['nonce'] ?? '');
            if (!in_array($currency, ['cash', 'gold'], true) || $amount === false || $amount < 1 || $amount > 100_000 || $days === false || ($days !== null && ($days < 1 || $days > 365))) {
                throw new AdminError('Informe moeda, quantidade (1 a 100.000) e validade (1 a 365 dias ou vazio).');
            }
            if (mb_strlen($note) < 5 || mb_strlen($note) > 200 || !preg_match('/^[a-f0-9]{16}$/', $nonce)) {
                throw new AdminError('Motivo obrigatório (5 a 200 caracteres).');
            }
            $r = $this->a->app->rewards->grant((int) $p['id'], 'support_grant', 'adm-' . $nonce, $currency, $amount, null, $days === null ? null : $days * 86400);
            if ($r['created']) {
                $this->a->audit('reward_grant', 'player', $uuid, ['currency' => $currency, 'amount' => $amount, 'days' => $days, 'reward_id' => $r['reward_id'], 'note' => $note]);
            }
            return $r['created'] ? 'Benefício concedido. O jogador resgata em Recompensas.' : 'Este benefício já tinha sido concedido (envio repetido ignorado).';
        });
    }

    public function revokeSessions(string $uuid): Response
    {
        return $this->a->act('players.support', 'players/' . $uuid, function () use ($uuid) {
            $p = $this->playerByUuid($uuid);
            $this->a->app->tokens->revokeAll((int) $p['id'], 'admin');
            $this->a->audit('player_sessions_revoked', 'player', $uuid);
            return 'Sessões encerradas.';
        });
    }

    public function playerExport(string $uuid): Response
    {
        try {
            $p = $this->playerByUuid($uuid);
        } catch (AdminError $e) {
            return $this->a->render('Jogador não encontrado', '', 'players', 404);
        }
        $data = $this->a->app->exporter->export((int) $p['id']);
        $this->a->audit('player_data_export', 'player', $uuid, ['sections' => array_keys($data)]);
        return new Response(200, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="terrabela-jogador-' . substr($uuid, 0, 8) . '.json"',
        ]);
    }
}
