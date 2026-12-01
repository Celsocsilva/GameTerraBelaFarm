<?php
declare(strict_types=1);

namespace TerraBela\Admin\View;

use TerraBela\Admin\Security\Rbac;

/**
 * Menu lateral do backoffice, em grupos. Cada item: caminho (chave "active" das telas), rótulo,
 * permissão RBAC exigida e ícone (View\Icons). Itens sem permissão não aparecem.
 */
final class Menu
{
    public const GROUPS = [
        'Visão geral' => [
            '' => ['Painel', 'view', 'dashboard'],
        ],
        'Jogadores' => [
            'players' => ['Jogadores', 'view', 'players'],
            'ledger' => ['Carteira / ledger', 'view', 'wallet'],
            'purchases' => ['Compras', 'view', 'cart'],
        ],
        'Loja' => [
            'products' => ['Produtos', 'view', 'tag'],
        ],
        'LiveOps' => [
            'config' => ['Remote Config', 'view', 'sliders'],
            'experiments' => ['Testes A/B', 'view', 'flask'],
            'campaigns' => ['Campanhas push', 'view', 'megaphone'],
            'rules' => ['Regras de benefício', 'view', 'gift'],
            'calendar' => ['Calendário', 'view', 'calendar'],
            'events' => ['Eventos', 'view', 'pulse'],
        ],
        'Administração' => [
            'audit' => ['Auditoria', 'audit.view', 'shield'],
            'users' => ['Usuários', 'users.manage', 'user-key'],
            'system' => ['Sistema e backup', 'system.manage', 'server'],
        ],
    ];

    /** Grupo e rótulo da tela ativa (para o título da barra do topo). @return array{0:string,1:string}|null */
    public static function find(string $active): ?array
    {
        foreach (self::GROUPS as $group => $items) {
            if (isset($items[$active])) {
                return [$group, $items[$active][0]];
            }
        }
        return $active === 'account' ? ['Minha conta', 'Minha conta'] : null;
    }

    /** Grupos visíveis para o papel. @return array<string,array<string,array{0:string,1:string,2:string}>> */
    public static function forRole(string $role): array
    {
        $out = [];
        foreach (self::GROUPS as $group => $items) {
            $visible = array_filter($items, static fn (array $i) => Rbac::can($role, $i[1]));
            if ($visible !== []) {
                $out[$group] = $visible;
            }
        }
        return $out;
    }
}
