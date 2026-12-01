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

/** Regras de benefício (dry run, execução, ativação e pausa). */
final class RulesController extends Controller
{
    public function rules(): Response
    {
        $rows = $this->a->db->all('SELECT * FROM reward_rules ORDER BY rule_key, version DESC LIMIT 200');
        $body = View::table($rows, [
            'Regra' => fn ($r) => '<a href="' . $this->url('rules/' . $r['id']) . '">' . View::h($r['rule_key'] . ' v' . $r['version']) . '</a>',
            'description' => 'Descrição',
            'Benefício' => fn ($r) => View::h(trim(($r['amount'] ?? '') . ' ' . ($r['currency'] ?? '') . ' ' . ($r['entitlement_key'] ?? ''))),
            'occurrence' => 'Frequência',
            'Estado' => fn ($r) => self::stateBadge($r['status']),
            'Última execução' => fn ($r) => View::dt($r['last_run_at']),
        ], 'Nenhuma regra ainda.');
        if ($this->a->can('rules.manage')) {
            $help = '';
            foreach (RuleEngine::CONDITION_TYPES as $k => $d) {
                $help .= '<li><code>' . View::h($k) . '</code>: ' . View::h($d) . '</li>';
            }
            $body .= '<h2>Nova regra (ou nova versão de uma existente)</h2><div class="card"><p class="muted">A versão nova nasce pausada e aposenta a anterior. Teste com “Simular” antes de ativar. Ativa, roda pelo cron no máximo 1 vez por hora; cada jogador recebe no máximo uma vez por ocorrência (uma vez, por dia, semana ou mês).</p>'
                . $this->form('rules', '<label>Chave</label><input name="rule_key" required pattern="[a-z][a-z0-9_]{2,47}" placeholder="welcome_back_7d">'
                    . '<label>Descrição</label><input name="description" required maxlength="200">'
                    . '<label>Condições (JSON, todas precisam valer)</label><textarea name="conditions" rows="4" required>[{"type":"inactive_days_gte","days":7}]</textarea>'
                    . '<ul class="muted">' . $help . '</ul>'
                    . '<label>Frequência</label>' . View::select('occurrence', ['once' => 'uma vez por jogador', 'day' => 'por dia', 'week' => 'por semana', 'month' => 'por mês'], 'once')
                    . '<label>Moeda</label>' . View::select('currency', ['cash' => 'cash', 'gold' => 'ouro'], 'cash', true)
                    . '<label>Quantidade</label><input name="amount" type="number" min="1" max="1000000">'
                    . '<label>Direito (opcional)</label><input name="entitlement_key" pattern="[a-z0-9_.]{1,64}">'
                    . '<label>Expira em horas (vazio = não expira)</label><input name="expires_hours" type="number" min="1" max="8760">'
                    . '<label>Máximo de jogadores por execução</label><input name="max_grants_per_run" type="number" min="1" max="100000" value="1000">'
                    . '<label>Avisar com a campanha operacional (id numérico, opcional)</label><input name="notify_campaign_id" type="number" min="1">',
                    'stack', 'Criar versão') . '</div>';
        }
        return $this->a->render('Regras de benefício', $body, 'rules');
    }

    public function ruleCreate(): Response
    {
        $id = null;
        $resp = $this->a->act('rules.manage', 'rules', function (array $f) use (&$id) {
            if (($f['notify_campaign_id'] ?? '') !== '') {
                $c = $this->a->db->one('SELECT category FROM notification_campaigns WHERE id = ?', [(int) $f['notify_campaign_id']]);
                if ($c === null || $c['category'] !== 'operational') {
                    throw new AdminError('O aviso precisa ser uma campanha operacional existente.');
                }
            }
            $id = $this->a->app->rules->createVersion($f, (int) $this->a->s['id']);
            $r = $this->a->db->one('SELECT rule_key, version, conditions FROM reward_rules WHERE id = ?', [$id]);
            $this->a->audit('rule_version', 'rule', $r['rule_key'], ['version' => (int) $r['version'], 'conditions' => json_decode($r['conditions'], true)]);
            return 'Versão criada (pausada). Simule e depois ative.';
        });
        return $id === null ? $resp : $this->a->redirect('rules/' . $id);
    }

    public function rule(int $id): Response
    {
        $r = $this->a->db->one('SELECT * FROM reward_rules WHERE id = ?', [$id]);
        if ($r === null) {
            return $this->a->render('Regra não encontrada', '', 'rules', 404);
        }
        $body = '<div class="card">' . View::dl([
                'Chave' => $r['rule_key'] . ' v' . $r['version'], 'Descrição' => $r['description'], 'Estado' => $r['status'],
                'Condições' => json_encode(json_decode($r['conditions'], true), JSON_UNESCAPED_UNICODE),
                'Frequência' => $r['occurrence'],
                'Benefício' => trim(($r['amount'] ?? '') . ' ' . ($r['currency'] ?? '') . ' ' . ($r['entitlement_key'] ?? '')),
                'Expira em (h)' => $r['expires_hours'] ?? 'não expira',
                'Máx. por execução' => $r['max_grants_per_run'],
                'Campanha de aviso' => $r['notify_campaign_id'] ?? '—',
                'Concedidos no total' => (int) $this->a->db->one('SELECT COUNT(*) n FROM reward_grants WHERE rule_key = ?', [$r['rule_key']])['n'],
            ]) . '</div>';
        if ($this->a->can('rules.manage') && $r['status'] !== 'retired') {
            $body .= '<h2>Ações</h2><div class="row">' . $this->form('rules/' . $id . '/dryrun', '', 'inline', 'Simular (não concede)', 'ghost') . ' ';
            $body .= $r['status'] === 'active'
                ? $this->form('rules/' . $id . '/pause', '', 'inline', 'Pausar', 'danger')
                : $this->form('rules/' . $id . '/activate', '', 'inline', 'Ativar');
            $body .= ' ' . $this->form('rules/' . $id . '/run', '', 'inline', 'Executar agora', 'ghost') . '</div>';
        }
        $body .= '<h2>Execuções</h2>' . View::table($this->a->db->all('SELECT * FROM rule_executions WHERE rule_id = ? ORDER BY id DESC LIMIT 50', [$id]), [
            'Quando' => fn ($x) => View::dt($x['started_at']),
            'Tipo' => fn ($x) => (int) $x['dry_run'] ? View::badge('simulação') : View::badge('real', 'ok'),
            'eligible_count' => 'Elegíveis', 'granted_count' => 'Concedidos',
        ], 'Ainda não executada.');
        return $this->a->render('Regra ' . $r['rule_key'], $body, 'rules');
    }

    public function ruleAction(int $id, string $action): Response
    {
        return $this->a->act('rules.manage', 'rules/' . $id, function () use ($id, $action) {
            $r = $this->a->db->one('SELECT rule_key, version, status FROM reward_rules WHERE id = ?', [$id]);
            if ($r === null || $r['status'] === 'retired') {
                throw new AdminError('Regra inexistente ou aposentada.');
            }
            $eng = $this->a->app->rules;
            if ($action === 'activate' || $action === 'pause') {
                $eng->setStatus($id, $action === 'activate' ? 'active' : 'paused');
                $this->a->audit('rule_' . $action, 'rule', $r['rule_key'], ['version' => (int) $r['version']]);
                return $action === 'activate' ? 'Regra ativa: o cron executa no máximo 1 vez por hora.' : 'Regra pausada.';
            }
            $res = $eng->run($id, $action === 'dryrun');
            $this->a->audit($action === 'dryrun' ? 'rule_dry_run' : 'rule_run', 'rule', $r['rule_key'], $res + ['version' => (int) $r['version']]);
            return $action === 'dryrun' ? "Simulação: {$res['eligible']} jogadores elegíveis agora (nada foi concedido)." : "Executada: {$res['granted']} benefícios concedidos de {$res['eligible']} elegíveis.";
        });
    }
}
