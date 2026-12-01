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

/** Remote Config, eventos de telemetria e testes A/B. */
final class ConfigController extends Controller
{
    public function config(): Response
    {
        $env = $this->a->app->config->str('APP_ENV', 'production');
        $cur = $this->a->app->remoteConfig->current(null);
        $rows = $this->a->db->all('SELECT * FROM remote_config_versions WHERE environment = ? ORDER BY version_number DESC LIMIT 30', [$env]);
        $pretty = $cur === null ? "{}" : json_encode($cur['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $body = '<p>Ambiente <b>' . View::h($env) . '</b>. Versão em vigor: <b>v' . View::h($cur['version'] ?? '—') . '</b>. O app recebe a versão publicada mais nova compatível com a versão dele (ETag/checksum).</p>'
            . View::table($rows, [
                'version_number' => 'Versão',
                'Estado' => fn ($r) => self::stateBadge($r['status']),
                'Clientes' => fn ($r) => View::h($r['min_client_version'] . ' … ' . ($r['max_client_version'] ?? '∞')),
                'changelog' => 'Mudança', 'created_by' => 'Por',
                'Publicada' => fn ($r) => View::dt($r['published_at']),
                'Checksum' => fn ($r) => '<code>' . View::h(substr($r['checksum'], 0, 10)) . '</code>',
                '' => fn ($r) => $r['status'] === 'published' && $this->a->can('config.publish')
                    ? $this->form('config/retire', '<input type="hidden" name="version" value="' . (int) $r['version_number'] . '">', 'inline', 'Retirar (rollback)', 'ghost') : '',
            ]);
        if ($this->a->can('config.publish')) {
            $body .= '<h2>Publicar nova versão</h2><div class="card"><p class="muted">Validação no servidor: seções maintenance/features/economy/sync obrigatórias, ouro nunca creditável pelo cliente, sem segredos (o Remote Config é público). Para ligar manutenção, mude maintenance.enabled para true.</p>'
                . $this->form('config/publish', '<label>JSON</label><textarea name="payload" rows="22" required>' . View::h($pretty) . '</textarea>'
                    . '<label>Descrição da mudança</label><input name="changelog" required maxlength="500">'
                    . '<label>Versão mínima do app</label><input name="min_client" value="0.0.0" pattern="\d+\.\d+\.\d+">'
                    . '<label>Versão máxima do app (vazio = todas)</label><input name="max_client" pattern="\d+\.\d+\.\d+">', 'stack', 'Publicar') . '</div>';
        } else {
            $body .= '<h2>Conteúdo em vigor</h2><pre>' . View::h($pretty) . '</pre>';
        }
        return $this->a->render('Remote Config', $body, 'config');
    }

    public function configPublish(): Response
    {
        return $this->a->act('config.publish', 'config', function (array $f) {
            $payload = json_decode((string) ($f['payload'] ?? ''), true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                throw new AdminError('O JSON deve ser um objeto.');
            }
            $min = trim((string) ($f['min_client'] ?? '')) ?: '0.0.0';
            $max = trim((string) ($f['max_client'] ?? '')) ?: null;
            foreach (array_filter([$min, $max]) as $ver) {
                if (!preg_match('/^\d+\.\d+\.\d+$/', $ver)) {
                    throw new AdminError('Versões do app no formato 1.2.3.');
                }
            }
            $v = $this->a->app->remoteConfig->publish($payload, (string) ($f['changelog'] ?? ''), $this->a->adminLabel(), $min, $max);
            $this->a->audit('config_publish', 'config', 'v' . $v, ['checksum' => \TerraBela\Config\RemoteConfigService::checksum($payload), 'changelog' => mb_substr((string) $f['changelog'], 0, 200), 'maintenance' => $payload['maintenance']['enabled'] ?? null]);
            return "Versão $v publicada.";
        });
    }

    public function configRetire(): Response
    {
        return $this->a->act('config.publish', 'config', function (array $f) {
            $v = (int) ($f['version'] ?? 0);
            $published = (int) $this->a->db->one("SELECT COUNT(*) n FROM remote_config_versions WHERE environment = ? AND status = 'published'", [$this->a->app->config->str('APP_ENV', 'production')])['n'];
            if ($published <= 1) {
                throw new AdminError('Não é possível retirar a única versão publicada: publique a correção primeiro.');
            }
            $this->a->app->remoteConfig->retire($v);
            $this->a->audit('config_retire', 'config', 'v' . $v);
            return "Versão $v retirada. Agora vale a v" . ($this->a->app->remoteConfig->current(null)['version'] ?? '?') . '.';
        });
    }

    public function events(): Response
    {
        $name = $this->q('name');
        $since = $this->a->clock->sql(-7 * 86400);
        $counts = $this->a->db->all('SELECT event_name, COUNT(*) n, COUNT(DISTINCT player_id) players FROM game_events WHERE occurred_at >= ? GROUP BY event_name ORDER BY n DESC LIMIT 60', [$since]);
        $p = [];
        $sql = 'SELECT e.*, pl.public_id FROM game_events e JOIN players pl ON pl.id = e.player_id';
        if ($name !== '' && preg_match('/^[a-z0-9_]{1,40}$/', $name)) {
            $sql .= ' WHERE e.event_name = ?';
            $p[] = $name;
        }
        $recent = $this->a->db->all($sql . ' ORDER BY e.id DESC LIMIT 100', $p);
        $body = '<h2>Últimos 7 dias</h2>' . View::table($counts, [
                'Evento' => fn ($r) => '<a href="' . $this->url('events', ['name' => $r['event_name']]) . '">' . View::h($r['event_name']) . '</a>',
                'n' => 'Ocorrências', 'players' => 'Jogadores',
            ], 'Nenhum evento recebido ainda (o jogo envia em lote por POST /events/batch).')
            . '<h2>Recentes' . ($name !== '' ? ': ' . View::h($name) : '') . '</h2>' . View::table($recent, [
                'Quando' => fn ($r) => View::dt($r['occurred_at']),
                'event_name' => 'Evento',
                'Jogador' => fn ($r) => $this->playerLink($r['public_id']),
                'app_version' => 'Versão',
                'Propriedades' => fn ($r) => self::json($r['properties']),
            ]);
        return $this->a->render('Eventos do jogo', $body, 'events');
    }

    public function experiments(): Response
    {
        $rows = $this->a->db->all('SELECT e.*, (SELECT COUNT(*) FROM experiment_assignments a WHERE a.experiment_id = e.id) exposed FROM experiments e ORDER BY e.id DESC LIMIT 200');
        $body = View::table($rows, [
            'Experimento' => fn ($r) => '<a href="' . $this->url('experiments/' . $r['id']) . '">' . View::h($r['experiment_key']) . '</a>',
            'name' => 'Nome',
            'Variantes' => fn ($r) => View::h(implode(' / ', array_map(static fn ($v) => $v['key'] . ' ' . $v['weight'], json_decode($r['variants'], true)))),
            'Tráfego' => fn ($r) => View::h($r['traffic_percent'] . '%'),
            'exposed' => 'Expostos',
            'Estado' => fn ($r) => self::stateBadge($r['status'] === 'running' ? 'active' : $r['status']),
            'Início' => fn ($r) => View::dt($r['started_at']),
        ], 'Nenhum teste A/B ainda.');
        if ($this->a->can('experiments.manage')) {
            $sample = '[{"key":"control","weight":50,"overrides":{}},{"key":"b","weight":50,"overrides":{"features":{"store_enabled":true}}}]';
            $body .= '<h2>Novo teste A/B</h2><div class="card"><p class="muted">Nasce como rascunho. Cada variante só pode mudar <code>features</code>, <code>routes</code> e <code>tuning</code> do Remote Config; limites de economia, manutenção e sync nunca entram em teste. A divisão é fixa por jogador: quem recebeu uma variante continua nela até o fim. Ao encerrar, todos voltam ao Remote Config publicado; para adotar a vencedora, publique uma nova versão do Remote Config.</p>'
                . $this->form('experiments', '<label>Chave (usada pelo app)</label><input name="experiment_key" required pattern="[a-z][a-z0-9_]{2,47}" placeholder="loja_aberta_v1">'
                    . '<label>Nome</label><input name="name" required maxlength="120">'
                    . '<label>Hipótese e métrica de sucesso</label><input name="hypothesis" maxlength="500" placeholder="Abrir a loja aumenta compradores sem cair a retenção D1">'
                    . '<label>Percentual de jogadores no teste</label><input name="traffic_percent" type="number" min="1" max="100" value="100">'
                    . '<label>Evento de meta (opcional, nome do evento de telemetria)</label><input name="goal_event" pattern="[a-z][a-z0-9_]{1,39}" placeholder="shop_open">'
                    . '<label>Versão mínima do app</label><input name="min_client_version" value="0.0.0" pattern="\\d+(\\.\\d+){0,3}">'
                    . '<label>Variantes (JSON: key, weight, overrides)</label><textarea name="variants" rows="5" required>' . View::h($sample) . '</textarea>',
                    'stack', 'Criar rascunho') . '</div>';
        }
        return $this->a->render('Testes A/B', $body, 'experiments');
    }

    public function experimentCreate(): Response
    {
        $id = null;
        $resp = $this->a->act('experiments.manage', 'experiments', function (array $f) use (&$id) {
            $id = $this->a->app->experiments->create($f, (int) $this->a->s['id']);
            $e = $this->a->app->experiments->get($id);
            $this->a->audit('experiment_create', 'experiment', $e['experiment_key'], ['traffic_percent' => (int) $e['traffic_percent'], 'variants' => json_decode($e['variants'], true)]);
            return 'Rascunho criado. Confira as variantes e inicie.';
        });
        return $id === null ? $resp : $this->a->redirect('experiments/' . $id);
    }

    public function experiment(int $id): Response
    {
        $e = $this->a->db->one('SELECT * FROM experiments WHERE id = ?', [$id]);
        if ($e === null) {
            return $this->a->render('Teste não encontrado', '', 'experiments', 404);
        }
        $variants = json_decode($e['variants'], true);
        $body = '<div class="card">' . View::dl([
                'Chave' => $e['experiment_key'], 'Nome' => $e['name'], 'Hipótese' => $e['hypothesis'] ?? '—', 'Estado' => $e['status'],
                'Tráfego' => $e['traffic_percent'] . '%', 'Evento de meta' => $e['goal_event'] ?? '—', 'Versão mínima do app' => $e['min_client_version'],
                'Início' => View::dt($e['started_at']), 'Fim' => View::dt($e['stopped_at']), 'Vencedora' => $e['winner_variant'] ?? '—',
            ]) . '</div><h2>Variantes</h2>' . View::table($variants, [
                'key' => 'Variante', 'weight' => 'Peso',
                'Sobrescreve' => fn ($v) => '<code>' . View::h(json_encode($v['overrides'] ?: new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</code>',
            ]);
        $pct = static fn ($v) => $v === null ? '—' : number_format((float) $v, 1, ',', '.') . '%';
        $res = $this->a->app->experiments->results($id);
        $body .= '<h2>Resultados</h2><p class="muted">D1 e D7: jogou de novo entre 24 e 48 h (ou entre 7 e 8 dias) depois da primeira exposição, contando só quem já completou essa janela. Compradores: compra concedida depois da exposição. Diferenças pequenas com poucos jogadores não são conclusivas; espere algumas centenas por variante.</p>'
            . View::table($res, [
                'variant' => 'Variante', 'exposed' => 'Expostos',
                'Retenção D1' => fn ($r) => View::h($pct($r['d1_pct']) . ' de ' . $r['d1_base']),
                'Retenção D7' => fn ($r) => View::h($pct($r['d7_pct']) . ' de ' . $r['d7_base']),
                'Compradores' => fn ($r) => View::h($r['buyers'] . ' (' . $pct($r['buyers_pct']) . ')'),
                'Meta' => fn ($r) => View::h($r['converted'] === null ? '—' : $r['converted'] . ' (' . $pct($r['converted_pct']) . ')'),
            ]);
        if ($this->a->can('experiments.manage')) {
            if ($e['status'] === 'draft') {
                $body .= '<h2>Ações</h2>' . $this->form('experiments/' . $id . '/start', '', 'inline', 'Iniciar teste');
            } elseif ($e['status'] === 'running') {
                $opts = [];
                foreach ($variants as $v) {
                    $opts[$v['key']] = $v['key'];
                }
                $body .= '<h2>Encerrar</h2><div class="card"><p class="muted">Todos voltam ao Remote Config publicado. Registre a vencedora (opcional) e publique uma nova versão do Remote Config para adotá-la.</p>'
                    . $this->form('experiments/' . $id . '/stop', '<label>Vencedora</label>' . View::select('winner', $opts, null, true), 'stack', 'Encerrar teste', 'danger') . '</div>';
            }
        }
        return $this->a->render('Teste A/B ' . $e['experiment_key'], $body, 'experiments');
    }

    public function experimentAction(int $id, string $action): Response
    {
        return $this->a->act('experiments.manage', 'experiments/' . $id, function (array $f) use ($id, $action) {
            $svc = $this->a->app->experiments;
            $e = $svc->get($id);
            if ($action === 'start') {
                $svc->start($id);
                $this->a->audit('experiment_start', 'experiment', $e['experiment_key'], []);
                return 'Teste iniciado: o app recebe as variantes em /experiments.';
            }
            $winner = ($f['winner'] ?? '') === '' ? null : (string) $f['winner'];
            $svc->stop($id, $winner);
            $this->a->audit('experiment_stop', 'experiment', $e['experiment_key'], ['winner' => $winner]);
            return 'Teste encerrado.' . ($winner === null ? '' : " Vencedora: $winner. Publique o Remote Config para adotá-la.");
        });
    }
}
