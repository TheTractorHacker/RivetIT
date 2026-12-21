<?php

namespace ITFlow\Reports\Widgets;

/** Turns WidgetRegistry::data() output into escaped HTML. Everything user-controlled goes through esc(). */
final class WidgetRenderer
{
    /** A stored date or date-time in the company's own format; a passed due date says so. Returns HTML. */
    private static function when(string $value, bool $due): string
    {
        $t = strtotime($value);
        if ($t === false) {
            return self::esc($value);
        }
        $format = (string) ($GLOBALS['config_date_format'] ?? '') ?: 'Y-m-d';
        if (strlen($value) > 10) {
            $format .= ' ' . ((string) ($GLOBALS['config_time_format'] ?? '') ?: 'H:i');
        }
        $late = $due && $t < (strlen($value) > 10 ? time() : strtotime('today'));

        return self::esc(date($format, $t)) . ($late ? ' <span class="badge text-bg-danger ms-1">Overdue</span>' : '');
    }

    private static function esc($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A small canvas Chart.js (already loaded on every agent page, see includes/footer.php) will pick up via
     * its `.dash-chartjs` class - initialized client-side (js/dashboard_widget_charts.js) so the color theme
     * (js/chart_theme.js) and dark mode apply the same way they do to every other chart in the app. */
    private static function chartCanvas(array $payload): string
    {
        return '<div style="position:relative;height:180px"><canvas class="dash-chartjs" data-chart="'
            . self::esc(json_encode($payload, JSON_UNESCAPED_SLASHES)) . '"></canvas></div>';
    }

    public static function render(?array $d, ?string $chart = null): string
    {
        if ($d === null) {
            return '<div class="text-muted">Not available.</div>';
        }
        switch ($d['type']) {
            case 'stat':
                return '<div class="display-6 fw-bold">' . self::esc($d['value']) . '</div><div class="text-muted">' . self::esc($d['caption'] ?? '') . '</div>';
            case 'bars':
                if (empty($d['items'])) {
                    return '<div class="text-muted">' . self::esc($d['empty'] ?? 'Nothing to show.') . '</div>';
                }
                if ($chart === 'bar' || $chart === 'pie') {
                    return self::chartCanvas(['type' => $chart, 'labels' => array_column($d['items'], 'label'),
                        'datasets' => [['label' => '', 'data' => array_column($d['items'], 'value')]]]);
                }
                $max = max(1, max(array_column($d['items'], 'value')));
                $h = '';
                foreach ($d['items'] as $i) {
                    $w = (int) round($i['value'] / $max * 100);
                    // 'display' is an already-formatted string (e.g. currency) shown in place of the raw value;
                    // the raw numeric 'value' still drives the bar's width.
                    $shown = $i['display'] ?? (string) (int) $i['value'];
                    $h .= '<div class="d-flex align-items-center mb-1"><div class="text-truncate" style="width:38%" title="' . self::esc($i['label']) . '">' . self::esc($i['label']) . '</div>'
                        . '<div class="flex-fill px-2"><div class="progress" style="height:.6rem"><div class="progress-bar" role="progressbar" style="width:' . $w . '%"></div></div></div>'
                        . '<div class="text-end fw-bold" style="min-width:2.5rem">' . self::esc($shown) . '</div></div>';
                }
                return $h;
            case 'table':
                if (empty($d['rows'])) {
                    return '<div class="text-muted">' . self::esc($d['empty'] ?? 'Nothing to show.') . '</div>';
                }
                $h = '<div class="table-responsive-sm"><table class="table table-sm mb-0 rwg-table" style="min-width:26rem"><thead><tr>';
                foreach ($d['columns'] as $c) {
                    $h .= '<th>' . self::esc($c) . '</th>';
                }
                $h .= '</tr></thead><tbody>';
                foreach ($d['rows'] as $r) {
                    $h .= '<tr>';
                    foreach ($r['cells'] as $n => $cell) {
                        // A cell is normally a plain scalar; ['text'=>..., 'badge'=>'success'|'danger'|...] renders
                        // as a small Bootstrap badge instead (e.g. a priority or status label).
                        if (is_array($cell) && isset($cell['text'])) {
                            $txt = '<span class="badge text-bg-' . self::esc($cell['badge'] ?? 'secondary') . '">' . self::esc($cell['text']) . '</span>';
                        } else {
                            $txt = self::esc($cell);
                            // Only same-site relative links are ever emitted.
                            if ($n === 0 && !empty($r['href']) && strpos($r['href'], '/agent/') === 0) {
                                $txt = '<a href="' . self::esc($r['href']) . '">' . $txt . '</a>';
                            }
                        }
                        // Short identifiers (ticket numbers, types) and timestamps stay on one line; long subjects wrap.
                        $isWhen = is_string($cell) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $cell) === 1;
                        if ($isWhen) {
                            $txt = self::when($cell, (string) ($d['columns'][$n] ?? '') === 'Due');
                        }
                        $nowrap = ($n === 0 || $isWhen) ? ' class="text-nowrap"' : '';
                        $h .= '<td' . $nowrap . '>' . $txt . '</td>';
                    }
                    $h .= '</tr>';
                }
                return $h . '</tbody></table></div>';
            case 'series':
                if ($chart === 'line') {
                    return self::chartCanvas(['type' => 'line', 'labels' => $d['labels'], 'datasets' => [
                        ['label' => $d['a_label'], 'data' => $d['a']],
                        ['label' => $d['b_label'], 'data' => $d['b']],
                    ]]);
                }
                $max = max(1, max(array_merge($d['a'], $d['b'])));
                $n = count($d['labels']);
                $w = 600; $hgt = 120; $bw = $w / max(1, $n);
                $svg = '<svg viewBox="0 0 ' . $w . ' ' . ($hgt + 16) . '" class="w-100" role="img" aria-label="' . self::esc($d['a_label'] . ' versus ' . $d['b_label']) . '">';
                for ($i = 0; $i < $n; $i++) {
                    $ah = $d['a'][$i] / $max * $hgt;
                    $bh = $d['b'][$i] / $max * $hgt;
                    $x = $i * $bw;
                    $svg .= '<rect x="' . round($x + 1, 1) . '" y="' . round($hgt - $ah, 1) . '" width="' . round($bw / 2 - 1.5, 1) . '" height="' . round($ah, 1) . '" fill="#0d6efd"><title>' . self::esc($d['labels'][$i] . ': ' . $d['a_label'] . ' ' . $d['a'][$i]) . '</title></rect>';
                    $svg .= '<rect x="' . round($x + $bw / 2, 1) . '" y="' . round($hgt - $bh, 1) . '" width="' . round($bw / 2 - 1.5, 1) . '" height="' . round($bh, 1) . '" fill="#198754"><title>' . self::esc($d['labels'][$i] . ': ' . $d['b_label'] . ' ' . $d['b'][$i]) . '</title></rect>';
                }
                $svg .= '<line x1="0" y1="' . $hgt . '" x2="' . $w . '" y2="' . $hgt . '" stroke="#adb5bd" stroke-width="1"/>';
                $svg .= '</svg>';
                return $svg . '<div class="d-flex justify-content-between small text-muted"><span>' . self::esc($d['labels'][0] ?? '') . '</span><span>' . self::esc($d['labels'][$n - 1] ?? '') . '</span></div><div class="small text-muted"><span style="color:#0d6efd">&#9632;</span> ' . self::esc($d['a_label']) . ' (' . array_sum($d['a']) . ') &nbsp; <span style="color:#198754">&#9632;</span> ' . self::esc($d['b_label']) . ' (' . array_sum($d['b']) . ')</div>';
            case 'multiseries':
                // Three or more datasets over the same labels (e.g. Cash Flow's Income/LY Income/Projected/Expense) -
                // always a Chart.js canvas; a hand-rolled fallback for an arbitrary number of series isn't worth it.
                if (empty(array_filter($d['series'], fn ($s) => array_sum($s['data']) != 0))) {
                    return '<div class="text-muted">' . self::esc($d['empty'] ?? 'Nothing to show.') . '</div>';
                }
                return self::chartCanvas(['type' => $chart === 'line' ? 'line' : 'bar', 'labels' => $d['labels'],
                    'datasets' => array_map(static fn ($s) => ['label' => $s['label'], 'data' => $s['data']], $d['series'])]);
        }
        return '';
    }
}
