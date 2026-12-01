<?php
declare(strict_types=1);

namespace TerraBela\Admin\View;

/**
 * Ícones do backoffice: SVG inline em traço (24x24, stroke currentColor), sem fonte nem CDN.
 * Um <svg> com <symbol>s vai uma vez por página; cada ícone é um <use href="#i-nome">.
 */
final class Icons
{
    private const PATHS = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        'players' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.3-5.5 6.5-5.5s5.9 1.9 6.5 5.5"/><circle cx="17.5" cy="9" r="2.5"/><path d="M17 14.6c2.4.2 4 1.8 4.5 4.4"/>',
        'wallet' => '<path d="M4 7.5V6a2 2 0 0 1 2-2h11v3.5"/><rect x="3" y="7.5" width="18" height="12.5" rx="2"/><path d="M16 12.5h5v3.5h-5a1.75 1.75 0 0 1 0-3.5z"/>',
        'cart' => '<path d="M3 4h2.2l2.1 10.2a1.5 1.5 0 0 0 1.5 1.2h8.4a1.5 1.5 0 0 0 1.5-1.1L20.5 8H6.1"/><circle cx="9.5" cy="19.5" r="1.4"/><circle cx="17" cy="19.5" r="1.4"/>',
        'tag' => '<path d="M3.5 12.6V4.5a1 1 0 0 1 1-1h8.1l8 8a1.4 1.4 0 0 1 0 2l-7.1 7.1a1.4 1.4 0 0 1-2 0z"/><circle cx="8.2" cy="8.2" r="1.6"/>',
        'sliders' => '<path d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1"/><circle cx="15" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/>',
        'flask' => '<path d="M9.5 3h5M10.5 3v6.2L5 18.4A1.7 1.7 0 0 0 6.5 21h11a1.7 1.7 0 0 0 1.5-2.6l-5.5-9.2V3"/><path d="M7.6 15h8.8"/>',
        'megaphone' => '<path d="M4 10v4a1 1 0 0 0 1 1h2.5l7.5 4V5L7.5 9H5a1 1 0 0 0-1 1z"/><path d="M8 15l1.2 4.2a1.2 1.2 0 0 0 2.3-.6L11 16.5"/><path d="M18.5 9.5a3.5 3.5 0 0 1 0 5"/>',
        'gift' => '<rect x="3.5" y="8" width="17" height="4" rx="1"/><path d="M5 12v7.5a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V12M12 8v12.5"/><path d="M12 8C9.5 8 7.5 7 7.5 5.3S9.6 3 12 8zM12 8c2.5 0 4.5-1 4.5-2.7S14.4 3 12 8z"/>',
        'calendar' => '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/><path d="M8 14h2M12 14h2M8 17.5h2"/>',
        'pulse' => '<path d="M3 12h4l2.5-6 4 12 2.5-6H21"/>',
        'shield' => '<path d="M12 3l7.5 3v5.6c0 4.5-3.2 8.2-7.5 9.4-4.3-1.2-7.5-4.9-7.5-9.4V6z"/><path d="M8.8 12.2l2.2 2.2 4.4-4.6"/>',
        'user-key' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.3-5.5 6.5-5.5 1.3 0 2.5.3 3.5.9"/><circle cx="17" cy="15" r="2.3"/><path d="M17 17.3V21M17 19.5h1.8"/>',
        'server' => '<rect x="3.5" y="4" width="17" height="7" rx="1.5"/><rect x="3.5" y="13" width="17" height="7" rx="1.5"/><path d="M7.5 7.5h.01M7.5 16.5h.01M11 7.5h6M11 16.5h6"/>',
        'user' => '<circle cx="12" cy="8.5" r="3.8"/><path d="M4.5 20.5c.8-3.9 3.8-6 7.5-6s6.7 2.1 7.5 6"/>',
        'logout' => '<path d="M14 4h4.5a1.5 1.5 0 0 1 1.5 1.5v13a1.5 1.5 0 0 1-1.5 1.5H14"/><path d="M10 16.5L5.5 12 10 7.5M5.5 12H15"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'chevrons-left' => '<path d="M12.5 17l-5-5 5-5M18 17l-5-5 5-5"/>',
        'clock' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
        'database' => '<ellipse cx="12" cy="6" rx="7.5" ry="2.8"/><path d="M4.5 6v12c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8V6M4.5 12c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8"/>',
        'chevron-down' => '<path d="M6.5 9.5L12 15l5.5-5.5"/>',
        'leaf' => '<path d="M5 19c0-8 5-13.5 15-14-0.3 9.8-5.8 15-14 15z"/><path d="M5 19c3-4 6-6.5 10-8.5"/>',
    ];

    /** Todos os ícones como <symbol>, para incluir uma vez no corpo da página. */
    public static function sprite(): string
    {
        $out = '<svg xmlns="http://www.w3.org/2000/svg" class="sprite" aria-hidden="true">';
        foreach (self::PATHS as $name => $paths) {
            $out .= '<symbol id="i-' . $name . '" viewBox="0 0 24 24">' . $paths . '</symbol>';
        }
        return $out . '</svg>';
    }

    public static function icon(string $name, string $class = 'ico'): string
    {
        $name = isset(self::PATHS[$name]) ? $name : 'dashboard';
        return '<svg class="' . View::h($class) . '" aria-hidden="true" focusable="false"><use href="#i-' . $name . '"/></svg>';
    }
}
