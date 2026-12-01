<?php
declare(strict_types=1);

namespace TerraBela\Admin\View;


/** Componentes HTML do backoffice gerados no servidor (tudo escapado por h()); a moldura fica em Layout. */
final class View
{
    /** Informações da barra do topo e preferência do menu (montadas pelo AdminApp a cada tela com sessão). @var array<string,mixed> */
    public array $context = [];

    public function __construct(public readonly string $base, public readonly string $nonce)
    {
    }

    public static function h(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function url(string $path = '', array $query = []): string
    {
        $u = $this->base . '/admin' . ($path === '' ? '/' : '/' . ltrim($path, '/'));
        return $query ? $u . '?' . http_build_query($query) : $u;
    }

    /** @param array<string,mixed>|null $s sessão */
    public function page(string $title, string $body, ?array $s, string $active = '', ?array $flash = null): string
    {
        return Layout::render($this, $title, $body, $s, $active, $flash, $this->context);
    }

    public function csrf(?array $s): string
    {
        return $s === null ? '' : '<input type="hidden" name="_csrf" value="' . self::h($s['csrf_token']) . '">';
    }

    /** @param list<array<string,mixed>> $rows @param array<string,string|callable> $cols chave => rótulo, ou rótulo => fn(row): string HTML */
    public static function table(array $rows, array $cols, string $empty = 'Nada por aqui ainda.'): string
    {
        if ($rows === []) {
            return '<p class="muted">' . self::h($empty) . '</p>';
        }
        $out = '<div class="scroll"><table><thead><tr>';
        foreach ($cols as $k => $c) {
            $out .= '<th>' . self::h(is_callable($c) ? $k : $c) . '</th>';
        }
        $out .= '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $out .= '<tr>';
            foreach ($cols as $k => $c) {
                $out .= '<td>' . (is_callable($c) ? $c($r) : self::h($r[$k] ?? '')) . '</td>';
            }
            $out .= '</tr>';
        }
        return $out . '</tbody></table></div>';
    }

    /** @param array<string,mixed> $kv */
    public static function dl(array $kv): string
    {
        $out = '<dl>';
        foreach ($kv as $k => $v) {
            $out .= '<dt>' . self::h($k) . '</dt><dd>' . self::h($v ?? '—') . '</dd>';
        }
        return $out . '</dl>';
    }

    public static function kpi(string $label, int|float|string $value, string $hint = ''): string
    {
        return '<div class="kpi"><span>' . self::h($label) . '</span><b>' . self::h(is_int($value) ? number_format($value, 0, ',', '.') : $value) . '</b>'
            . ($hint === '' ? '' : '<small>' . self::h($hint) . '</small>') . '</div>';
    }

    public static function badge(string $text, string $kind = ''): string
    {
        return '<span class="badge ' . self::h($kind) . '">' . self::h($text) . '</span>';
    }

    /** Gráfico de barras SVG no servidor (sem JS). @param array<string,int> $series data => valor */
    public static function bars(array $series, string $label): string
    {
        $w = 600;
        $hgt = 140;
        $n = max(1, count($series));
        $max = max(1, ...array_values($series ?: [0]));
        $bw = $w / $n;
        $svg = '<figure class="chart"><figcaption>' . self::h($label) . ' <small>(máx. ' . self::h(number_format($max, 0, ',', '.')) . ')</small></figcaption>'
            . '<svg viewBox="0 0 ' . $w . ' ' . ($hgt + 18) . '" role="img" aria-label="' . self::h($label) . '">';
        $i = 0;
        foreach ($series as $date => $v) {
            $bh = $v === 0 ? 0 : max(2, (int) round($hgt * $v / $max));
            $x = round($i * $bw + 1, 1);
            $svg .= '<rect x="' . $x . '" y="' . ($hgt - $bh) . '" width="' . round(max(1, $bw - 2), 1) . '" height="' . $bh . '" class="bar"><title>'
                . self::h($date . ': ' . $v) . '</title></rect>';
            if ($i === 0 || $i === $n - 1 || $i === intdiv($n, 2)) {
                $svg .= '<text x="' . $x . '" y="' . ($hgt + 14) . '" class="axis">' . self::h(substr((string) $date, 5)) . '</text>';
            }
            $i++;
        }
        return $svg . '<line x1="0" y1="' . $hgt . '" x2="' . $w . '" y2="' . $hgt . '" class="base"/></svg></figure>';
    }

    public static function pager(callable $url, int $page, bool $hasNext): string
    {
        $out = '<div class="pager">';
        if ($page > 1) {
            $out .= '<a href="' . self::h($url($page - 1)) . '">← Anterior</a>';
        }
        $out .= '<span>Página ' . $page . '</span>';
        if ($hasNext) {
            $out .= '<a href="' . self::h($url($page + 1)) . '">Próxima →</a>';
        }
        return $out . '</div>';
    }

    public static function select(string $name, array $options, ?string $selected, bool $blank = false): string
    {
        $out = '<select name="' . self::h($name) . '">' . ($blank ? '<option value="">—</option>' : '');
        foreach ($options as $v => $label) {
            $out .= '<option value="' . self::h($v) . '"' . ((string) $v === (string) $selected ? ' selected' : '') . '>' . self::h($label) . '</option>';
        }
        return $out . '</select>';
    }

    /** Datas UTC do banco exibidas no horário de Brasília (UTC-3, sem horário de verão desde 2019). */
    public static function dt(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '—';
        }
        return gmdate('d/m/Y H:i', (int) strtotime($utc . ' UTC') - 3 * 3600);
    }
}
