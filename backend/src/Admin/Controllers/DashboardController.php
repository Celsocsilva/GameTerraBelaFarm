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

/** Painel com indicadores e recálculo das métricas. */
final class DashboardController extends Controller
{
    public function dashboard(): Response
    {
        $db = $this->a->db;
        $c = $this->a->clock;
        $n = fn (string $sql, array $p = []) => (int) ($db->one($sql, $p)['n'] ?? 0);
        $m = $this->a->app->metrics;
        $kpis = View::kpi('Jogadores', $n("SELECT COUNT(*) n FROM players WHERE status <> 'deleted'"))
            . View::kpi('Ativos 24 h', $n('SELECT COUNT(*) n FROM players WHERE last_seen_at >= ?', [$c->sql(-86400)]))
            . View::kpi('Ativos 7 dias', $n('SELECT COUNT(*) n FROM players WHERE last_seen_at >= ?', [$c->sql(-7 * 86400)]))
            . View::kpi('Novos hoje (UTC)', $n('SELECT COUNT(*) n FROM players WHERE created_at >= ?', [gmdate('Y-m-d 00:00:00', $c->now())]))
            . View::kpi('Saves na nuvem', $n('SELECT COUNT(*) n FROM player_saves'))
            . View::kpi('Compras 30 dias', $n('SELECT COUNT(*) n FROM iap_transactions WHERE granted_at >= ?', [$c->sql(-30 * 86400)]))
            . View::kpi('Reembolsos 30 dias', $n('SELECT COUNT(*) n FROM iap_transactions WHERE refunded_at >= ?', [$c->sql(-30 * 86400)]))
            . View::kpi('Compras a finalizar', $n("SELECT COUNT(*) n FROM iap_transactions WHERE finalize_status = 'pending'"), 'acknowledge/consume na Google')
            . View::kpi('Push enviados 7 dias', $n("SELECT COUNT(*) n FROM notification_outbox WHERE status = 'sent' AND sent_at >= ?", [$c->sql(-7 * 86400)]))
            . View::kpi('Benefícios resgatados 7 dias', $n('SELECT COUNT(*) n FROM reward_grants WHERE claimed_at >= ?', [$c->sql(-7 * 86400)]));
        $last = $db->one('SELECT MAX(computed_at) AS t FROM daily_metrics');
        $schema = $db->one('SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1');
        $maint = $this->a->app->remoteConfig->value('maintenance.enabled', false) === true;
        $body = ($maint ? '<div class="flash error">Modo manutenção LIGADO no Remote Config: o jogo está bloqueado para os jogadores.</div>' : '')
            . '<div class="grid">' . $kpis . '</div>'
            . '<h2>Últimos 30 dias</h2><div class="cols">'
            . View::bars($m->series('dau', 30), 'Jogadores ativos por dia (DAU)')
            . View::bars($m->series('new_players', 30), 'Novos jogadores')
            . View::bars($m->series('iap_granted', 30), 'Compras confirmadas')
            . View::bars($m->series('push_opened', 30), 'Push abertos')
            . View::bars($m->series('gold_source', 30), 'Ouro creditado')
            . View::bars($m->series('gold_sink', 30), 'Ouro gasto')
            . '</div>'
            . '<h2>Retenção por coorte</h2>'
            . View::table($m->retention(14), [
                'cohort' => 'Coorte (UTC)', 'size' => 'Jogadores',
                'D1' => fn ($r) => $r['d1'] === null ? '—' : View::h($r['d1'] . '%'),
                'D7' => fn ($r) => $r['d7'] === null ? '—' : View::h($r['d7'] . '%'),
                'D30' => fn ($r) => $r['d30'] === null ? '—' : View::h($r['d30'] . '%'),
            ], 'Sem coortes ainda.')
            . '<h2>Sistema</h2><div class="card">' . View::dl([
                'Ambiente' => $this->a->app->config->str('APP_ENV', 'production'),
                'Schema do banco' => $schema['version'] ?? '—',
                'Métricas atualizadas em' => View::dt($last['t'] ?? null) . ' (o cron recalcula hoje e ontem a cada execução)',
                'Remote Config publicado' => 'v' . ($this->a->app->remoteConfig->current(null)['version'] ?? '—'),
                'Crash/ANR' => 'Android Vitals no Google Play Console (o backend não recebe crash)',
            ])
            . ($this->a->can('rules.manage') ? $this->form('metrics/recompute', '', 'inline', 'Recalcular métricas (30 dias)', 'ghost') : '')
            . '</div>';
        return $this->a->render('Painel', $body, '');
    }

    public function recompute(): Response
    {
        return $this->a->act('rules.manage', '', function () {
            $rows = $this->a->app->metrics->recompute(29);
            $this->a->audit('metrics_recompute', null, null, ['rows' => $rows]);
            return "Métricas recalculadas ($rows linhas).";
        });
    }
}
