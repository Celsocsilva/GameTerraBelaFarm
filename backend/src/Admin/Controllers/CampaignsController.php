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

/** Campanhas push e calendário de LiveOps. */
final class CampaignsController extends Controller
{
    public function campaignRow(): array
    {
        return [
            'Campanha' => fn ($r) => '<a href="' . $this->url('campaigns/' . $r['id']) . '">' . View::h($r['name']) . '</a>',
            'Tipo' => fn ($r) => View::h($r['category'] === 'promotional' ? 'promocional' : 'operacional'),
            'Estado' => fn ($r) => self::stateBadge($r['status']),
            'Agendada' => fn ($r) => View::dt($r['scheduled_at']),
            'Público' => fn ($r) => View::h($r['audience_count']),
            'Enviados' => fn ($r) => View::h($r['sent_count'] . ' / falhas ' . $r['failed_count'] . ' / pulados ' . $r['skipped_count']),
        ];
    }

    public function campaigns(): Response
    {
        $rows = $this->a->db->all('SELECT * FROM notification_campaigns ORDER BY id DESC LIMIT 100');
        $body = View::table($rows, $this->campaignRow(), 'Nenhuma campanha ainda.');
        if ($this->a->can('campaigns.manage')) {
            $routes = array_combine(CampaignService::ROUTES, CampaignService::ROUTES);
            $body .= '<h2>Nova campanha</h2><div class="card"><p class="muted">Promocional só vai para quem aceitou (opt-in) e no máximo ' . (int) $this->a->app->config->int('PUSH_PROMO_WEEKLY_CAP', 3) . ' por semana. Operacional vai para todos que não recusaram. A permissão do sistema do celular sempre é respeitada. Nunca coloque dados pessoais no texto.</p>'
                . $this->form('campaigns', '<label>Nome interno</label><input name="name" required maxlength="120">'
                    . '<label>Tipo</label>' . View::select('category', ['operational' => 'operacional (avisos do jogo, benefícios)', 'promotional' => 'promocional (ofertas)'], 'operational')
                    . '<label>Título (até 65)</label><input name="title" required maxlength="65">'
                    . '<label>Texto (até 240)</label><textarea name="body" rows="3" required maxlength="240"></textarea>'
                    . '<label>Abrir na tela</label>' . View::select('route', $routes, 'farm')
                    . '<label>Idioma (vazio = todos)</label>' . View::select('locale', ['pt_BR' => 'pt_BR', 'es' => 'es', 'en' => 'en'], null, true)
                    . '<label>Plataforma (vazio = todas)</label>' . View::select('platform', ['android' => 'Android', 'ios' => 'iOS'], null, true)
                    . '<label>Só quem está sem jogar há pelo menos N dias (vazio = todos)</label><input name="inactive_days_min" type="number" min="1" max="365">',
                    'stack', 'Criar rascunho') . '</div>';
        }
        return $this->a->render('Campanhas push', $body, 'campaigns');
    }

    public function campaignCreate(): Response
    {
        $id = null;
        $resp = $this->a->act('campaigns.manage', 'campaigns', function (array $f) use (&$id) {
            $id = $this->a->app->campaigns->create($f, (int) $this->a->s['id']);
            $c = $this->a->app->campaigns->get($id);
            $this->a->audit('campaign_create', 'campaign', $c['public_id'], ['name' => $c['name'], 'category' => $c['category']]);
            return 'Rascunho criado. Confira o público estimado e agende.';
        });
        return $id === null ? $resp : $this->a->redirect('campaigns/' . $id);
    }

    public function campaign(int $id): Response
    {
        try {
            $c = $this->a->app->campaigns->get($id);
        } catch (\InvalidArgumentException) {
            return $this->a->render('Campanha não encontrada', '', 'campaigns', 404);
        }
        $svc = $this->a->app->campaigns;
        $outbox = $this->a->db->all('SELECT status, COUNT(*) n FROM notification_outbox WHERE campaign_id = ? GROUP BY status', [$id]);
        $errors = $this->a->db->all("SELECT last_error, COUNT(*) n FROM notification_outbox WHERE campaign_id = ? AND last_error IS NOT NULL GROUP BY last_error ORDER BY n DESC LIMIT 10", [$id]);
        $opened = (int) $this->a->db->one('SELECT COUNT(*) n FROM notification_events WHERE campaign_id = ?', [$c['public_id']])['n'];
        $body = '<div class="cols"><div class="card">' . View::dl([
                'Id' => $c['public_id'], 'Tipo' => $c['category'], 'Estado' => $c['status'],
                'Título' => $c['title'], 'Texto' => $c['body'], 'Rota' => $c['route'],
                'Idioma' => $c['locale'] ?? 'todos', 'Plataforma' => $c['platform'] ?? 'todas',
                'Inativos há (dias)' => $c['inactive_days_min'] ?? 'qualquer',
                'Agendada (Brasília)' => View::dt($c['scheduled_at']), 'Expira' => View::dt($c['expires_at']),
                'Iniciada' => View::dt($c['started_at']), 'Concluída' => View::dt($c['completed_at']),
            ]) . '</div><div class="card">' . View::dl([
                'Público estimado agora' => in_array($c['status'], ['draft', 'scheduled'], true) ? $svc->estimate($id) . ' instalações' : '—',
                'Público congelado' => $c['audience_count'],
                'Aceitos pelo FCM' => $c['sent_count'] . ' (aceite não prova entrega)',
                'Falhas' => $c['failed_count'], 'Pulados' => $c['skipped_count'],
                'Aberturas' => $opened,
            ]);
        foreach ($outbox as $o) {
            $body .= View::badge($o['status'] . ': ' . $o['n']) . ' ';
        }
        $body .= '</div></div>';
        if ($errors) {
            $body .= '<h2>Erros</h2>' . View::table($errors, ['last_error' => 'Erro', 'n' => 'Qtd.']);
        }
        if ($this->a->can('campaigns.manage')) {
            $body .= '<h2>Ações</h2><div class="cols">';
            if ($c['status'] === 'draft') {
                $body .= '<div class="card"><b>Agendar</b>' . $this->form('campaigns/' . $id . '/schedule',
                    '<label>Quando (horário de Brasília)</label><input type="datetime-local" name="when" required value="' . gmdate('Y-m-d\TH:i', $this->a->clock->now() - 3 * 3600 + 600) . '">'
                    . '<label>Expira (opcional; depois disso não envia)</label><input type="datetime-local" name="expires">', 'stack', 'Agendar envio') . '</div>';
            }
            $body .= '<div class="card"><b>Envio de teste</b><p class="muted">Para um aparelho (id da instalação na tela do jogador). Não conta nos números.</p>'
                . $this->form('campaigns/' . $id . '/test', '<label>Instalação</label><input name="device" required pattern="[0-9a-f-]{36}">', 'stack', 'Enviar teste', 'ghost') . '</div>';
            if (in_array($c['status'], ['draft', 'scheduled', 'sending'], true)) {
                $body .= '<div class="card"><b>Cancelar</b><p class="muted">Pendências da fila são descartadas.</p>' . $this->form('campaigns/' . $id . '/cancel', '', 'stack', 'Cancelar campanha', 'danger') . '</div>';
            }
            $body .= '</div>';
        }
        return $this->a->render('Campanha: ' . $c['name'], $body, 'campaigns');
    }

    public function campaignAction(int $id, string $action): Response
    {
        return $this->a->act('campaigns.manage', 'campaigns/' . $id, function (array $f) use ($id, $action) {
            $svc = $this->a->app->campaigns;
            $c = $svc->get($id);
            switch ($action) {
                case 'schedule':
                    $when = self::localToUtc((string) ($f['when'] ?? ''));
                    $exp = self::localToUtc((string) ($f['expires'] ?? ''));
                    if ($when === null || $when < $this->a->clock->sql(-300)) {
                        throw new AdminError('Informe uma data/hora futura.');
                    }
                    if ($exp !== null && $exp <= $when) {
                        throw new AdminError('A expiração deve ser depois do envio.');
                    }
                    $svc->schedule($id, $when, $exp);
                    $this->a->audit('campaign_schedule', 'campaign', $c['public_id'], ['scheduled_at' => $when, 'expires_at' => $exp, 'estimate' => $svc->estimate($id)]);
                    return 'Campanha agendada. O cron envia no horário (a cada execução, em lotes).';
                case 'cancel':
                    $svc->cancel($id);
                    $this->a->audit('campaign_cancel', 'campaign', $c['public_id']);
                    return 'Campanha cancelada.';
                default:
                    $res = $svc->sendTest($id, strtolower(trim((string) ($f['device'] ?? ''))));
                    $this->a->audit('campaign_test', 'campaign', $c['public_id'], ['result' => $res['result']]);
                    if ($res['result'] !== 'sent') {
                        throw new AdminError('Teste não enviado: ' . $res['result'] . ' ' . ($res['error'] ?? ''));
                    }
                    return 'Teste aceito pelo FCM.';
            }
        });
    }

    public function calendar(): Response
    {
        $now = $this->a->clock->sql();
        $upcoming = $this->a->db->all("SELECT * FROM notification_campaigns WHERE status IN ('scheduled','sending') ORDER BY COALESCE(scheduled_at, started_at) LIMIT 100");
        $recent = $this->a->db->all("SELECT * FROM notification_campaigns WHERE status IN ('completed','canceled') AND completed_at >= ? ORDER BY completed_at DESC LIMIT 30", [$this->a->clock->sql(-14 * 86400)]);
        $rules = $this->a->db->all("SELECT * FROM reward_rules WHERE status = 'active' ORDER BY rule_key");
        $days = [];
        foreach ($upcoming as $c) {
            $days[substr(View::dt($c['scheduled_at'] ?? $c['started_at']), 0, 10)][] = $c;
        }
        $body = '<h2>Próximos envios</h2>';
        if ($days === []) {
            $body .= '<p class="muted">Nada agendado.</p>';
        }
        foreach ($days as $d => $list) {
            $body .= '<h3>' . View::h($d) . '</h3>' . View::table($list, $this->campaignRow());
        }
        $body .= '<h2>Regras ativas (rodam a cada hora)</h2>' . View::table($rules, [
                'Regra' => fn ($r) => '<a href="' . $this->url('rules/' . $r['id']) . '">' . View::h($r['rule_key'] . ' v' . $r['version']) . '</a>',
                'description' => 'Descrição', 'occurrence' => 'Frequência',
                'Última execução' => fn ($r) => View::dt($r['last_run_at']),
            ], 'Nenhuma regra ativa.')
            . '<h2>Concluídas nos últimos 14 dias</h2>' . View::table($recent, $this->campaignRow(), 'Nenhuma.')
            . '<p class="muted">Horários em Brasília. Agora: ' . View::h(View::dt($now)) . '.</p>';
        return $this->a->render('Calendário LiveOps', $body, 'calendar');
    }
}
