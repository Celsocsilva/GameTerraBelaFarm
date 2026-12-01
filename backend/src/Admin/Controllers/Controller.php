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

/**
 * Base dos controladores do backoffice: utilidades comuns às telas (links, filtros, formulários com CSRF,
 * tabelas reutilizadas). Toda ação de escrita passa por AdminApp::act (RBAC + PRG) e grava auditoria.
 */
abstract class Controller
{
    protected const PER_PAGE = 50;

    public function __construct(protected AdminApp $a)
    {
    }

    protected function url(string $path, array $q = []): string
    {
        return View::h($this->a->view->url($path, $q));
    }

    protected function q(string $k, string $default = ''): string
    {
        $v = $this->a->req->query[$k] ?? $default;
        return is_string($v) ? trim($v) : $default;
    }

    protected function page(): int
    {
        return max(1, min(1000, (int) $this->q('page', '1')));
    }

    protected function form(string $action, string $inner, string $class = 'stack', string $button = 'Salvar', string $btnClass = ''): string
    {
        return '<form method="post" class="' . $class . '" action="' . $this->url($action) . '">' . $this->a->view->csrf($this->a->s) . $inner
            . '<button' . ($btnClass === '' ? '' : ' class="' . $btnClass . '"') . '>' . View::h($button) . '</button></form>';
    }

    protected function nonce(): string
    {
        return '<input type="hidden" name="nonce" value="' . bin2hex(random_bytes(8)) . '">';
    }

    /** @return array<string,mixed> */
    protected function playerByUuid(string $uuid): array
    {
        $bin = Ids::uuidToBin($uuid);
        $p = $bin === null ? null : $this->a->db->one('SELECT * FROM players WHERE public_id = ?', [$bin]);
        if ($p === null) {
            throw new AdminError('Jogador não encontrado.');
        }
        return $p;
    }

    protected function playerLink(?string $bin): string
    {
        if ($bin === null) {
            return '—';
        }
        $uuid = Ids::binToUuid($bin);
        return '<a href="' . $this->url('players/' . $uuid) . '"><code>' . View::h(substr($uuid, 0, 8)) . '…</code></a>';
    }

    protected static function json(?string $raw): string
    {
        if ($raw === null) {
            return '—';
        }
        $d = json_decode($raw, true);
        return '<code>' . View::h(json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</code>';
    }

    protected static function stateBadge(string $s): string
    {
        $kind = match ($s) {
            'granted', 'active', 'sent', 'completed', 'published', 'available', 'claimed' => 'ok',
            'refunded', 'failed', 'canceled', 'disabled', 'retired', 'deleted', 'expired' => 'bad',
            'pending', 'scheduled', 'sending', 'paused', 'draft', 'deletion_requested' => 'warn',
            default => '',
        };
        return View::badge($s, $kind);
    }

    /** "2026-12-01T10:00" no horário de Brasília → DATETIME UTC. */
    protected static function localToUtc(string $v): ?string
    {
        if ($v === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $v, new \DateTimeZone('America/Sao_Paulo'));
        if ($d === false) {
            throw new AdminError('Data/hora inválida.');
        }
        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    protected function ledgerTable(array $rows, bool $withPlayer): string
    {
        $cols = [];
        if ($withPlayer) {
            $cols['Jogador'] = fn ($r) => $this->playerLink($r['public_id']);
        }
        return View::table($rows, $cols + [
            'Quando' => fn ($r) => View::dt($r['created_at']),
            'Moeda' => fn ($r) => View::h($r['currency']),
            'Valor' => fn ($r) => '<b>' . View::h(((int) $r['amount'] > 0 ? '+' : '') . number_format((int) $r['amount'], 0, ',', '.')) . '</b>',
            'Saldo depois' => fn ($r) => View::h(number_format((int) $r['balance_after'], 0, ',', '.')),
            'source' => 'Origem', 'reason' => 'Motivo', 'reference' => 'Referência',
        ], 'Nenhum lançamento.');
    }

    protected function purchaseTable(array $rows, bool $withPlayer): string
    {
        $cols = ['Quando' => fn ($r) => View::dt($r['created_at'])];
        if ($withPlayer) {
            $cols['Jogador'] = fn ($r) => $this->playerLink($r['player_public']);
        }
        return View::table($rows, $cols + [
            'sku' => 'Produto',
            'Estado' => fn ($r) => self::stateBadge($r['state']),
            'Finalização' => fn ($r) => View::h($r['finalize_status'] . ($r['finalize_attempts'] > 0 ? ' (' . $r['finalize_attempts'] . ' tent.)' : '')),
            'order_id' => 'Pedido Google',
            'Concedida' => fn ($r) => View::dt($r['granted_at']),
            'Reembolso' => fn ($r) => $r['refunded_at'] === null ? '—' : View::h(View::dt($r['refunded_at']) . ' · descontado ' . (int) $r['refund_clawback'] . ((int) $r['refund_shortfall'] > 0 ? ' · faltou ' . (int) $r['refund_shortfall'] : '')),
        ], 'Nenhuma compra.');
    }

    protected function auditTable(array $rows): string
    {
        return View::table($rows, [
            'Quando' => fn ($r) => View::dt($r['created_at']),
            'Quem' => fn ($r) => View::h($r['display_name'] ?? 'sistema/anônimo'),
            'action' => 'Ação',
            'Alvo' => fn ($r) => $r['target_type'] === 'player' && $r['target_id'] !== null
                ? '<a href="' . $this->url('players/' . $r['target_id']) . '">jogador ' . View::h(substr($r['target_id'], 0, 8)) . '</a>'
                : View::h(trim(($r['target_type'] ?? '') . ' ' . ($r['target_id'] ?? ''))),
            'Detalhes' => fn ($r) => self::json($r['details']),
        ], 'Nada registrado.');
    }
}
