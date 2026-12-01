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

/** Economia: ledger, compras e catálogo de produtos. */
final class EconomyController extends Controller
{
    public function ledger(): Response
    {
        $currency = $this->q('currency');
        $source = $this->q('source');
        $reason = $this->q('reason');
        $page = $this->page();
        $where = [];
        $p = [];
        if (in_array($currency, ['cash', 'gold'], true)) {
            $where[] = 'l.currency = ?';
            $p[] = $currency;
        }
        if (in_array($source, ['client', 'iap', 'reward', 'admin', 'system'], true)) {
            $where[] = 'l.source = ?';
            $p[] = $source;
        }
        if ($reason !== '' && preg_match('/^[a-z0-9_]{1,40}$/', $reason)) {
            $where[] = 'l.reason = ?';
            $p[] = $reason;
        }
        $rows = $this->a->db->all(
            'SELECT l.*, pl.public_id FROM economy_ledger l JOIN players pl ON pl.id = l.player_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY l.id DESC LIMIT ' . (self::PER_PAGE + 1) . ' OFFSET ' . (($page - 1) * self::PER_PAGE),
            $p
        );
        $more = count($rows) > self::PER_PAGE;
        $since = $this->a->clock->sql(-86400);
        $totals = $this->a->db->all(
            'SELECT currency, source, SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS credit, SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END) AS debit, COUNT(*) AS n
               FROM economy_ledger WHERE created_at >= ? GROUP BY currency, source ORDER BY currency, source',
            [$since]
        );
        $body = '<h2>Últimas 24 horas por moeda e origem</h2>' . View::table($totals, [
                'currency' => 'Moeda', 'source' => 'Origem',
                'Créditos' => fn ($r) => View::h(number_format((int) $r['credit'], 0, ',', '.')),
                'Débitos' => fn ($r) => View::h(number_format((int) $r['debit'], 0, ',', '.')),
                'n' => 'Lançamentos',
            ], 'Sem lançamentos nas últimas 24 horas.')
            . '<h2>Lançamentos</h2><form class="row" method="get" action="' . $this->url('ledger') . '">'
            . '<label>Moeda' . View::select('currency', ['cash' => 'cash', 'gold' => 'ouro'], $currency, true) . '</label>'
            . '<label>Origem' . View::select('source', ['client' => 'cliente', 'iap' => 'compra', 'reward' => 'benefício', 'admin' => 'admin', 'system' => 'sistema'], $source, true) . '</label>'
            . '<label>Motivo<input name="reason" value="' . View::h($reason) . '" placeholder="ex.: harvest_sale"></label><button>Filtrar</button></form><br>'
            . $this->ledgerTable(array_slice($rows, 0, self::PER_PAGE), true)
            . View::pager(fn ($n) => $this->a->view->url('ledger', ['currency' => $currency, 'source' => $source, 'reason' => $reason, 'page' => $n]), $page, $more)
            . '<p class="muted">Limites de crédito do cliente (cash por operação/dia) vêm do Remote Config. Ouro nunca é creditado pelo cliente. Política: docs/ECONOMY_POLICY.md.</p>';
        return $this->a->render('Carteira e ledger', $body, 'ledger');
    }

    public function purchases(): Response
    {
        $state = $this->q('state');
        $page = $this->page();
        $where = [];
        $p = [];
        if (in_array($state, ['pending', 'granted', 'canceled', 'refunded'], true)) {
            $where[] = 't.state = ?';
            $p[] = $state;
        }
        if ($this->q('shortfall') === '1') {
            $where[] = 't.refund_shortfall > 0';
        }
        $rows = $this->a->db->all(
            'SELECT t.*, pr.sku, pl.public_id AS player_public FROM iap_transactions t JOIN iap_products pr ON pr.id = t.product_id JOIN players pl ON pl.id = t.player_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY t.id DESC LIMIT ' . (self::PER_PAGE + 1) . ' OFFSET ' . (($page - 1) * self::PER_PAGE),
            $p
        );
        $more = count($rows) > self::PER_PAGE;
        $summary = $this->a->db->all('SELECT state, COUNT(*) n FROM iap_transactions GROUP BY state');
        $body = '<div class="grid">';
        foreach ($summary as $s) {
            $body .= View::kpi($s['state'], (int) $s['n']);
        }
        $body .= '</div><br><form class="row" method="get" action="' . $this->url('purchases') . '">'
            . '<label>Estado' . View::select('state', ['pending' => 'pendente', 'granted' => 'concedida', 'canceled' => 'cancelada', 'refunded' => 'reembolsada'], $state, true) . '</label>'
            . '<label>Reembolso sem saldo' . View::select('shortfall', ['1' => 'só com falta de saldo'], $this->q('shortfall'), true) . '</label>'
            . '<button>Filtrar</button></form><br>'
            . $this->purchaseTable(array_slice($rows, 0, self::PER_PAGE), true)
            . View::pager(fn ($n) => $this->a->view->url('purchases', ['state' => $state, 'page' => $n]), $page, $more)
            . '<p class="muted">Reembolsos chegam pela notificação RTDN da Google. O benefício é descontado até o saldo disponível; o que faltar aparece como “faltou” para análise (o saldo nunca fica negativo).</p>';
        return $this->a->render('Compras e reembolsos', $body, 'purchases');
    }

    public function products(): Response
    {
        $rows = $this->a->db->all('SELECT * FROM iap_products ORDER BY sku, benefit_version DESC');
        $body = View::table($rows, [
            'sku' => 'SKU', 'product_type' => 'Tipo', 'benefit_version' => 'Versão',
            'Benefício' => fn ($r) => self::json($r['benefit']),
            'Ativo' => fn ($r) => (int) $r['active'] ? View::badge('ativo', 'ok') : View::badge('inativo'),
            'Criado' => fn ($r) => View::dt($r['created_at']),
            '' => fn ($r) => (int) $r['active'] && $this->a->can('products.manage') ? $this->form('products/' . $r['id'] . '/deactivate', '', 'inline', 'Desativar', 'ghost') : '',
        ], 'Nenhum produto cadastrado.');
        if ($this->a->can('products.manage')) {
            $body .= '<h2>Nova versão de produto</h2><div class="card"><p class="muted">O SKU precisa existir no Google Play Console. Cadastrar uma nova versão desativa as anteriores do mesmo SKU; compras antigas mantêm o benefício da versão em que foram feitas.</p>'
                . $this->form('products', '<label>SKU</label><input name="sku" required pattern="[a-z0-9_.]{1,100}" placeholder="gold_pack_small">'
                    . '<label>Tipo</label>' . View::select('product_type', ['consumable' => 'consumível (pode comprar de novo)', 'non_consumable' => 'não consumível (uma vez)'], 'consumable')
                    . '<label>Benefício (JSON)</label><textarea name="benefit" rows="3" required>{"currency":"gold","amount":100}</textarea>'
                    . '<p class="muted">Formatos aceitos: {"currency":"gold","amount":100} e/ou {"entitlements":["remove_ads"]}.</p>', 'stack', 'Cadastrar versão') . '</div>';
        }
        return $this->a->render('Produtos da loja', $body, 'products');
    }

    public function productAdd(): Response
    {
        return $this->a->act('products.manage', 'products', function (array $f) {
            $sku = trim((string) ($f['sku'] ?? ''));
            $type = (string) ($f['product_type'] ?? '');
            if (!preg_match('/^[a-z0-9_.]{1,100}$/', $sku) || !in_array($type, ['consumable', 'non_consumable'], true)) {
                throw new AdminError('SKU (a-z, 0-9, _ e .) e tipo obrigatórios.');
            }
            $benefit = json_decode((string) ($f['benefit'] ?? ''), true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($benefit) || array_diff(array_keys($benefit), ['currency', 'amount', 'entitlements'])) {
                throw new AdminError('Benefício aceita só currency, amount e entitlements.');
            }
            $hasCurrency = isset($benefit['currency']) || isset($benefit['amount']);
            if ($hasCurrency && (!in_array($benefit['currency'] ?? null, ['cash', 'gold'], true) || !is_int($benefit['amount'] ?? null) || $benefit['amount'] < 1 || $benefit['amount'] > 10_000_000)) {
                throw new AdminError('currency deve ser cash ou gold e amount inteiro de 1 a 10.000.000.');
            }
            $ents = $benefit['entitlements'] ?? [];
            if (!is_array($ents) || !array_is_list($ents) || array_filter($ents, fn ($e) => !is_string($e) || !preg_match('/^[a-z0-9_.]{1,64}$/', $e))) {
                throw new AdminError('entitlements deve ser lista de chaves (a-z, 0-9, _ e .).');
            }
            if (!$hasCurrency && $ents === []) {
                throw new AdminError('O produto precisa dar moeda e/ou direito.');
            }
            $v = $this->a->db->tx(function ($db) use ($sku, $type, $benefit) {
                $row = $db->one("SELECT COALESCE(MAX(benefit_version), 0) AS v FROM iap_products WHERE platform = 'google_play' AND sku = ? FOR UPDATE", [$sku]);
                $db->exec("UPDATE iap_products SET active = 0 WHERE platform = 'google_play' AND sku = ?", [$sku]);
                $v = (int) $row['v'] + 1;
                $db->insert(
                    "INSERT INTO iap_products (platform, sku, product_type, benefit_version, benefit, active, created_at) VALUES ('google_play', ?, ?, ?, ?, 1, ?)",
                    [$sku, $type, $v, json_encode($benefit), $this->a->clock->sql()]
                );
                return $v;
            });
            $this->a->audit('product_version', 'product', $sku, ['version' => $v, 'type' => $type, 'benefit' => $benefit]);
            return "Produto $sku versão $v ativo.";
        });
    }

    public function productDeactivate(int $id): Response
    {
        return $this->a->act('products.manage', 'products', function () use ($id) {
            $p = $this->a->db->one('SELECT sku, benefit_version FROM iap_products WHERE id = ?', [$id]);
            if ($p === null) {
                throw new AdminError('Produto não encontrado.');
            }
            $this->a->db->exec('UPDATE iap_products SET active = 0 WHERE id = ?', [$id]);
            $this->a->audit('product_deactivate', 'product', $p['sku'], ['version' => (int) $p['benefit_version']]);
            return 'Produto desativado: novas compras deste SKU serão recusadas até cadastrar uma versão ativa.';
        });
    }
}
