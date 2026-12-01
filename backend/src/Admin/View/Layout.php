<?php
declare(strict_types=1);

namespace TerraBela\Admin\View;

use TerraBela\Admin\Security\Rbac;

/**
 * Moldura das páginas do backoffice: menu lateral flutuante (recolhe/expande, gaveta no celular),
 * barra do topo fixa (título, ambiente, versão do banco, ativos hoje, hora de Brasília, menu do usuário)
 * e a área de conteúdo. Sem sessão completa (login/2FA/configuração) usa o cartão simples.
 * Sem JavaScript (regra de segurança do backoffice): recolher/expandir é um formulário POST com CSRF que grava
 * a preferência e volta para a mesma tela; a gaveta do celular é só CSS. O CSS fica em assets/admin.css e entra
 * inline com o nonce da CSP (a pasta pública segue com 3 arquivos).
 */
final class Layout
{
    private static ?string $css = null;

    /**
     * @param array<string,mixed>|null $s sessão
     * @param array{env?:string,schema?:?string,active_today?:?int,collapsed?:bool} $ctx
     */
    public static function render(View $v, string $title, string $body, ?array $s, string $active, ?array $flash, array $ctx): string
    {
        $h = [View::class, 'h'];
        $msg = $flash === null ? '' : '<div class="flash ' . $h($flash['type']) . '" role="status">' . $h($flash['text']) . '</div>';
        $full = $s !== null && (int) $s['mfa_passed'] === 1;
        $head = '<!doctype html><html lang="pt-BR"' . ($full && !empty($ctx['collapsed']) ? ' class="nav-collapsed"' : '') . '><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">'
            . '<title>' . $h($title) . ' · TerraBela Backoffice</title><style nonce="' . $h($v->nonce) . '">' . self::asset('css') . '</style></head>';
        if (!$full) {
            return $head . '<body class="bare">' . Icons::sprite() . '<main class="bare-card">' . self::brand($v)
                . '<h1>' . $h($title) . '</h1>' . $msg . $body . '</main></body></html>';
        }
        $collapsed = !empty($ctx['collapsed']);
        return $head . '<body class="app">' . Icons::sprite()
            . '<input type="checkbox" id="navDrawer" class="drawer-state" aria-hidden="true" tabindex="-1">'
            . self::sidebar($v, $s, $active, $collapsed)
            . '<label class="backdrop" for="navDrawer" aria-hidden="true"></label>'
            . self::topbar($v, $title, $s, $active, $ctx)
            . '<main class="content" id="conteudo">' . self::updateBanner($v, $s, $ctx) . $msg . $body . '</main></body></html>';
    }

    private static function brand(View $v): string
    {
        return '<a class="brand" href="' . View::h($v->url('')) . '"><span class="logo">' . Icons::icon('leaf') . '</span>'
            . '<span class="brand-text"><b>TerraBela Farm</b><small>Backoffice</small></span></a>';
    }

    /** @param array<string,mixed> $s */
    private static function sidebar(View $v, array $s, string $active, bool $collapsed): string
    {
        $h = [View::class, 'h'];
        $out = '<aside class="sidebar" id="sidebar" aria-label="Menu principal"><div class="sb-head">' . self::brand($v) . '</div><nav class="sb-nav">';
        foreach (Menu::forRole((string) $s['role']) as $group => $items) {
            $out .= '<div class="sb-group"><p class="sb-title">' . $h($group) . '</p><ul>';
            foreach ($items as $path => [$label, , $icon]) {
                $on = $path === $active;
                $out .= '<li><a class="sb-link' . ($on ? ' on' : '') . '" href="' . $h($v->url($path)) . '" title="' . $h($label) . '"'
                    . ($on ? ' aria-current="page"' : '') . '>' . Icons::icon($icon) . '<span class="sb-label">' . $h($label) . '</span></a></li>';
            }
            $out .= '</ul></div>';
        }
        $label = $collapsed ? 'Expandir menu' : 'Recolher menu';
        return $out . '</nav><div class="sb-foot"><form method="post" action="' . $h($v->url('nav')) . '">' . $v->csrf($s)
            . '<input type="hidden" name="collapsed" value="' . ($collapsed ? '0' : '1') . '"><input type="hidden" name="back" value="' . $h($active) . '">'
            . '<button class="sb-toggle" aria-expanded="' . ($collapsed ? 'false' : 'true') . '" title="' . $label . '">'
            . Icons::icon('chevrons-left') . '<span class="sb-label">' . $label . '</span></button></form></div></aside>';
    }

    /** @param array<string,mixed> $s @param array<string,mixed> $ctx */
    private static function topbar(View $v, string $title, array $s, string $active, array $ctx): string
    {
        $h = [View::class, 'h'];
        $group = Menu::find($active)[0] ?? 'TerraBela Farm';
        $env = (string) ($ctx['env'] ?? 'production');
        $envLabel = ['production' => 'Produção', 'staging' => 'Homologação', 'local' => 'QA local'][$env] ?? $env;
        $info = '<span class="chip env-' . $h($env) . '" title="Ambiente do servidor">' . Icons::icon('server') . $h($envLabel) . '</span>';
        if (!empty($ctx['schema'])) {
            $info .= '<span class="chip opt" title="Última migration aplicada no banco">' . Icons::icon('database') . $h(preg_replace('/^(\d+)_.*/', 'schema $1', (string) $ctx['schema'])) . '</span>';
        }
        if (isset($ctx['active_today'])) {
            $info .= '<span class="chip opt" title="Jogadores com atividade hoje (UTC)">' . Icons::icon('players') . $h(number_format((int) $ctx['active_today'], 0, ',', '.')) . ' ativos hoje</span>';
        }
        $info .= '<span class="chip" title="Horário de Brasília">' . Icons::icon('clock') . $h(View::dt(gmdate('Y-m-d H:i:s'))) . '</span>';

        $name = (string) $s['display_name'];
        $role = Rbac::ROLES[$s['role']] ?? (string) $s['role'];
        $user = '<details class="usermenu"><summary aria-label="Menu do usuário"><span class="avatar">' . $h(self::initials($name)) . '</span>'
            . '<span class="um-name">' . $h($name) . '<small>' . $h($role) . '</small></span>' . Icons::icon('chevron-down') . '</summary>'
            . '<div class="um-pop" role="menu"><div class="um-head"><b>' . $h($name) . '</b><small>' . $h($s['email'] ?? '') . '</small>' . View::badge($role) . '</div>'
            . '<a class="um-item" role="menuitem" href="' . $h($v->url('account')) . '">' . Icons::icon('user') . 'Minha conta</a>'
            . '<form method="post" action="' . $h($v->url('logout')) . '">' . $v->csrf($s)
            . '<button class="um-item um-out" role="menuitem">' . Icons::icon('logout') . 'Sair</button></form></div></details>';

        return '<header class="topbar"><label class="tb-menu" for="navDrawer" title="Abrir menu" aria-label="Abrir menu">'
            . Icons::icon('menu') . '</label><div class="tb-title"><small>' . $h($group) . '</small><h1>' . $h($title) . '</h1></div>'
            . '<div class="tb-info">' . $info . '</div>' . $user . '</header>';
    }

    /** Aviso para quem administra o sistema: há atualização de banco esperando, com o botão de aplicar. */
    private static function updateBanner(View $v, array $s, array $ctx): string
    {
        $pending = $ctx['pending_migrations'] ?? [];
        if (!is_array($pending) || $pending === []) {
            return '';
        }
        $n = count($pending);
        return '<div class="update-banner" role="alert">' . Icons::icon('database')
            . '<div><b>' . ($n === 1 ? 'Há 1 atualização de banco de dados pendente' : "Há $n atualizações de banco de dados pendentes") . '</b>'
            . '<small>' . View::h(implode(', ', $pending)) . ' · um backup é feito antes de aplicar.</small></div>'
            . '<form method="post" action="' . View::h($v->url('system/migrate')) . '">' . $v->csrf($s)
            . '<button>Atualizar banco agora</button></form></div>';
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = mb_substr($parts[0] ?? '?', 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';
        return mb_strtoupper($first . $last);
    }

    private static function asset(string $kind): string
    {
        if (self::$css === null) {
            // Dentro de <style> nunca pode aparecer o fechamento da própria tag.
            self::$css = str_ireplace('</style', '', (string) @file_get_contents(__DIR__ . '/assets/admin.' . $kind));
        }
        return self::$css;
    }
}
