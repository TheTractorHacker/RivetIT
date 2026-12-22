<?php
/*
 * One list pattern for every Security and Configuration page: tab bar with counts, filter bar (search + selects), removable filter chips, sortable sticky header,
 * pagination, an empty state and an expandable detail row. It sits on the same helpers the Assets list uses (rivet_sortable_th, rivet_filter_chip, rivet_url_without,
 * .table-sticky-head), so the two lists look and behave alike. Sorting, filtering and paging are done here on the rows the page already read from RivetCore
 * (a few hundred at most), so no Core route changes and the page URL stays shareable.
 */

require_once __DIR__ . '/list_ui.php';

/**
 * A row's own value for a column or filter: the callable's result, or the array key.
 *
 * @param array<string,mixed> $row
 */
function rivetSecListVal(array $row, mixed $get): string
{
    return (string) (is_callable($get) ? $get($row) : ($row[$get] ?? ''));
}

/**
 * Read the request, filter, sort and page the rows.
 *
 * @param array{rows:list<array<string,mixed>>,filters?:array<string,array<string,mixed>>,search?:callable,sort?:array{0:string,1:string},cols:array<string,array<string,mixed>>,per?:int,base:string,keep?:array<string,scalar>} $o
 * @return array{rows:list<array<string,mixed>>,total:int,all:int,page:int,pages:int,per:int,q:string,active:array<string,string>,sort:string,order:string,options:array<string,array<string,string>>}
 */
function rivetSecListRun(array $o): array
{
    global $sort, $order, $url_query_strings_sort;
    $rows = $o['rows'];
    $q = isset($_GET['q']) && is_string($_GET['q']) ? trim(mb_substr($_GET['q'], 0, 100)) : '';
    $options = [];
    $active = [];
    foreach ($o['filters'] ?? [] as $key => $f) {
        $opts = $f['options'] ?? null;
        if ($opts === null) {   // derived from the rows: every value that occurs
            $opts = [];
            foreach ($rows as $r) {
                $v = rivetSecListVal($r, $f['get']);
                if ($v !== '') {
                    $opts[$v] = isset($f['label_of']) ? (string) $f['label_of']($v, $r) : ucfirst(str_replace('_', ' ', $v));
                }
            }
            asort($opts, SORT_NATURAL | SORT_FLAG_CASE);
        }
        $options[$key] = $opts;
        $cur = isset($_GET[$key]) && is_string($_GET[$key]) ? $_GET[$key] : '';
        if ($cur !== '' && isset($opts[$cur])) {
            $active[$key] = $cur;
        }
    }
    $all = count($rows);
    $rows = array_values(array_filter($rows, static function (array $r) use ($o, $q, $active): bool {
        foreach ($active as $key => $want) {
            if (rivetSecListVal($r, $o['filters'][$key]['get']) !== $want) {
                return false;
            }
        }

        return $q === '' || !isset($o['search']) || mb_stripos((string) $o['search']($r), $q) !== false;
    }));
    $sort = isset($_GET['sort']) && is_string($_GET['sort']) && isset($o['cols'][$_GET['sort']]['sort']) ? $_GET['sort'] : ($o['sort'][0] ?? '');
    $order = isset($_GET['order']) && is_string($_GET['order']) ? (strtoupper($_GET['order']) === 'DESC' ? 'DESC' : 'ASC') : ($o['sort'][1] ?? 'ASC');
    if ($sort !== '' && isset($o['cols'][$sort]['sort'])) {
        $g = $o['cols'][$sort]['sort'];
        $dir = $order === 'DESC' ? -1 : 1;
        usort($rows, static function (array $a, array $b) use ($g, $dir): int {
            $x = is_callable($g) ? $g($a) : ($a[$g] ?? '');
            $y = is_callable($g) ? $g($b) : ($b[$g] ?? '');
            $blank = static fn ($v): bool => $v === '' || $v === null;
            if ($blank($x) !== $blank($y)) {
                return $blank($x) ? 1 : -1;   // blanks last in both directions
            }

            return $dir * (is_numeric($x) && is_numeric($y) ? $x <=> $y : strnatcasecmp((string) $x, (string) $y));
        });
    }
    $get = $_GET;
    unset($get['sort'], $get['order'], $get['page']);
    $url_query_strings_sort = http_build_query($get);
    $per = max(5, (int) ($o['per'] ?? 15));
    $total = count($rows);
    $pages = max(1, (int) ceil($total / $per));
    $page = isset($_GET['page']) && is_string($_GET['page']) && ctype_digit($_GET['page']) ? min($pages, max(1, (int) $_GET['page'])) : 1;

    return ['rows' => array_slice($rows, ($page - 1) * $per, $per), 'total' => $total, 'all' => $all, 'page' => $page, 'pages' => $pages, 'per' => $per, 'q' => $q, 'active' => $active, 'sort' => $sort, 'order' => $order, 'options' => $options];
}

/** The filter bar, the active-filter chips and the result count. */
function rivetSecListBar(array $o, array $run): string
{
    $n = rmmH((string) ($GLOBALS['csp_nonce'] ?? ''));
    $f = '<form method="get" action="' . rmmH($o['base']) . '" class="secx-filterbar" role="search">';
    foreach (($o['keep'] ?? []) as $k => $v) {
        if ($v !== '' && $v !== 0 && $v !== null) {
            $f .= '<input type="hidden" name="' . rmmH((string) $k) . '" value="' . rmmH((string) $v) . '">';
        }
    }
    if (isset($o['search'])) {
        $f .= '<div class="input-group input-group-sm secx-search"><span class="input-group-text"><i class="fas fa-search" aria-hidden="true"></i></span><input type="search" class="form-control" name="q" value="' . rmmH($run['q']) . '" placeholder="' . rmmH((string) ($o['search_hint'] ?? 'Search')) . '" aria-label="Search" maxlength="100"></div>';
    }
    foreach ($o['filters'] ?? [] as $key => $flt) {
        $f .= '<label class="secx-filter" for="sl_' . rmmH($key) . '"><span class="visually-hidden">' . rmmH($flt['label']) . '</span><select class="form-select form-select-sm" id="sl_' . rmmH($key) . '" name="' . rmmH($key) . '" data-sec-autosubmit><option value="">' . rmmH($flt['all'] ?? ('Any ' . strtolower($flt['label']))) . '</option>';
        foreach ($run['options'][$key] as $v => $label) {
            $f .= '<option value="' . rmmH((string) $v) . '"' . (($run['active'][$key] ?? '') === (string) $v ? ' selected' : '') . '>' . rmmH((string) $label) . '</option>';
        }
        $f .= '</select></label>';
    }
    $f .= '<button class="btn btn-sm btn-primary"><i class="fas fa-filter me-1" aria-hidden="true"></i>Filter</button></form>';
    $chips = '';
    if ($run['q'] !== '') {
        $chips .= rivet_filter_chip('Search: ' . rmmH($run['q']), rivet_url_without('q'));
    }
    foreach ($run['active'] as $key => $v) {
        $chips .= rivet_filter_chip(rmmH($o['filters'][$key]['label']) . ': ' . rmmH((string) $run['options'][$key][$v]), rivet_url_without($key));
    }
    foreach ($o['extra_chips'] ?? [] as $label => $href) {
        $chips .= rivet_filter_chip(rmmH((string) $label), (string) $href);
    }
    $from = $run['total'] === 0 ? 0 : ($run['page'] - 1) * $run['per'] + 1;
    $count = $run['total'] === 0 ? 'No matches' : 'Showing ' . $from . '-' . min($run['total'], $run['page'] * $run['per']) . ' of ' . $run['total'] . ($run['total'] !== $run['all'] ? ' (' . $run['all'] . ' in all)' : '');
    $clear = $chips !== '' ? ' <a class="small ms-1" href="' . rmmH($o['base'] . ($o['keep'] ?? [] ? '?' . http_build_query(array_filter($o['keep'], static fn ($v): bool => $v !== '' && $v !== 0 && $v !== null)) : '')) . '">Clear all</a>' : '';

    return $f . '<div class="secx-chiprow" aria-live="polite">' . $chips . $clear . '<span class="secx-count">' . rmmH($count) . '</span></div>';
}

/** Page numbers with the first, the last and a window around the current one. */
function rivetSecListPager(array $run): string
{
    if ($run['pages'] < 2) {
        return '';
    }
    $get = $_GET;
    $link = static function (int $p, string $label, bool $on = false, bool $off = false) use ($get): string {
        $get['page'] = $p;

        return '<li class="page-item' . ($on ? ' active' : '') . ($off ? ' disabled' : '') . '"><a class="page-link" href="?' . rmmH(http_build_query($get)) . '"' . ($on ? ' aria-current="page"' : '') . ($off ? ' tabindex="-1" aria-disabled="true"' : '') . '>' . $label . '</a></li>';
    };
    $o = '<nav aria-label="Pages"><ul class="pagination pagination-sm justify-content-center mt-3 mb-0">' . $link(max(1, $run['page'] - 1), '<i class="fas fa-chevron-left" aria-hidden="true"></i><span class="visually-hidden">Previous</span>', false, $run['page'] === 1);
    $last = 0;
    for ($p = 1; $p <= $run['pages']; ++$p) {
        if ($p === 1 || $p === $run['pages'] || abs($p - $run['page']) <= 2) {
            if ($last && $p - $last > 1) {
                $o .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            }
            $o .= $link($p, (string) $p, $p === $run['page']);
            $last = $p;
        }
    }

    return $o . $link(min($run['pages'], $run['page'] + 1), '<i class="fas fa-chevron-right" aria-hidden="true"></i><span class="visually-hidden">Next</span>', false, $run['page'] === $run['pages']) . '</ul></nav>';
}

/**
 * The whole list. Columns: key => ['label'=>, 'cell'=>fn(row)=>html, 'sort'=>key|fn (omit for not sortable), 'class'=>, 'th_class'=>]. `detail` (fn(row)=>html) adds an expand button.
 * `empty` = [icon, title, text, actionsHtml] is shown when there are no rows at all; a filter that matches nothing says so and keeps the bar.
 *
 * @param array<string,mixed> $o
 */
function rivetSecList(array $o): string
{
    $run = rivetSecListRun($o);
    $bar = $run['all'] > 0 ? rivetSecListBar($o, $run) : '';
    if ($run['all'] === 0) {
        $e = $o['empty'] ?? ['inbox', 'Nothing here yet', ''];

        return rivetSecEmpty($e[0], $e[1], $e[2] ?? '', $e[3] ?? '') . rivetSecListJs();
    }
    $detail = isset($o['detail']);
    $head = '<tr>' . ($detail ? '<th class="secx-tog" aria-hidden="true"></th>' : '');
    foreach ($o['cols'] as $key => $c) {
        $head .= isset($c['sort']) ? rivet_sortable_th(rmmH($c['label']), $key, (string) ($c['th_class'] ?? '')) : '<th class="' . rmmH((string) ($c['th_class'] ?? '')) . '">' . rmmH($c['label']) . '</th>';
    }
    $head .= '</tr>';
    $span = count($o['cols']) + ($detail ? 1 : 0);
    $body = '';
    foreach ($run['rows'] as $i => $r) {
        $id = 'secd_' . substr(md5((string) ($o['base'] ?? '') . $run['page'] . '_' . $i), 0, 8);
        $open = !empty($o['open']);
        $body .= '<tr class="secx-row' . ($open ? ' is-open' : '') . '">' . ($detail ? '<td class="secx-tog"><button type="button" class="secx-expand" aria-expanded="' . ($open ? 'true' : 'false') . '" aria-controls="' . $id . '" title="Show details"><i class="fas fa-chevron-right" aria-hidden="true"></i><span class="visually-hidden">Show details</span></button></td>' : '');
        foreach ($o['cols'] as $c) {
            $body .= '<td class="' . rmmH((string) ($c['class'] ?? '')) . '" data-label="' . rmmH((string) $c['label']) . '">' . $c['cell']($r) . '</td>';
        }
        $body .= '</tr>';
        if ($detail) {
            $body .= '<tr class="secx-detail" id="' . $id . '"' . ($open ? '' : ' hidden') . '><td colspan="' . $span . '"><div class="secx-detail-body">' . $o['detail']($r) . '</div></td></tr>';
        }
    }
    if ($run['rows'] === []) {
        $body = '<tr><td colspan="' . $span . '" class="text-center text-secondary py-4">Nothing matches these filters.</td></tr>';
    }

    return $bar . '<div class="card"><div class="table-responsive table-sticky-head secx-sticky"><table class="table table-vcenter card-table secx-table secx-list secx-cards"><thead>' . $head . '</thead><tbody>' . $body . '</tbody></table></div></div>'
        . rivetSecListPager($run) . rivetSecListJs();
}

/** The one script the lists need: expand a row, submit a filter when a select changes. Printed once per page. */
function rivetSecListJs(): string
{
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;

    return '<script nonce="' . rmmH((string) ($GLOBALS['csp_nonce'] ?? '')) . '">(function(){document.addEventListener("click",function(e){var b=e.target.closest(".secx-expand");if(!b)return;var r=document.getElementById(b.getAttribute("aria-controls"));if(!r)return;var open=r.hidden;r.hidden=!open;b.setAttribute("aria-expanded",open?"true":"false");b.closest("tr").classList.toggle("is-open",open);});'
        // delegated, so a select printed after this script (the New deployment form) submits too
        . 'document.addEventListener("change",function(e){var s=e.target.closest("[data-sec-autosubmit]");if(s&&s.form)s.form.submit();});})();</script>';
}

/**
 * Key/value pairs as a detail block. Values are HTML (the caller escapes); an empty value is skipped.
 *
 * @param array<string,string> $pairs
 */
function rivetSecDetailGrid(array $pairs, string $extraHtml = ''): string
{
    $o = '<dl class="secx-dl">';
    foreach ($pairs as $k => $v) {
        if ($v !== '') {
            $o .= '<div><dt>' . rmmH((string) $k) . '</dt><dd>' . $v . '</dd></div>';
        }
    }

    return $o . '</dl>' . $extraHtml;
}

/**
 * The tab bar of a Security or Configuration page: the manifest's tabs the user may see, the current one marked, a count badge where one is known.
 *
 * @param array<string,int|null> $counts tab id => count (a missing or null count shows no badge)
 */
function rivetSecTabs(string $entry, array $counts = []): string
{
    require_once __DIR__ . '/nav_manifest.php';
    $loc = rivetNavLocate(basename((string) ($_SERVER['PHP_SELF'] ?? '')), $_GET);
    $label = static fn (array $t): string => (string) $t['label'];
    $tabs = [];
    foreach (rivetNavResolve() as $hub) {
        foreach ($hub['entries'] as $e) {
            if ($e['id'] === $entry) {
                $tabs = $e['tabs'];
            }
        }
    }
    if (count($tabs) < 2) {
        return '';
    }
    if ($entry === 'security') {   // results first, setup last
        $tabs[] = ['id' => 'apps', 'label' => 'Apps to update'];
        $order = array_flip(['overview', 'apps', 'findings', 'threats', 'clamav', 'quarantine', 'scans', 'agents', 'wazuh']);
        usort($tabs, static fn (array $a, array $b): int => ($order[$a['id']] ?? 99) <=> ($order[$b['id']] ?? 99));
    }
    $carry = isset($_GET['client_id']) && is_string($_GET['client_id']) && ctype_digit($_GET['client_id']) && (int) $_GET['client_id'] > 0 ? '?client_id=' . (int) $_GET['client_id'] : '';
    $o = '<nav class="secx-tabs" aria-label="' . rmmH(ucfirst($entry)) . ' sections"><ul>';
    foreach ($tabs as $t) {
        $url = rivetNavUrl($entry, $t['id']);
        if ($url === null) {
            continue;
        }
        $on = $loc !== null && $loc[0] === $entry && $loc[1] === $t['id'];
        $n = $counts[$t['id']] ?? null;
        $o .= '<li><a class="secx-tab' . ($on ? ' is-active' : '') . '" href="' . rmmH($url . $carry) . '"' . ($on ? ' aria-current="page"' : '') . '>' . rmmH($label($t)) . ($n !== null && $n > 0 ? '<span class="secx-tab-n">' . (int) $n . '</span>' : '') . '</a></li>';
    }

    // on a narrow screen the row scrolls: start it with the open tab in view
    return $o . '</ul></nav><script nonce="' . rmmH((string) ($GLOBALS['csp_nonce'] ?? '')) . '">(function(){var n=document.currentScript.previousElementSibling,a=n&&n.querySelector(".is-active");if(!a)return;'
        . 'var nr=n.getBoundingClientRect(),ar=a.getBoundingClientRect();n.scrollLeft+=ar.left-nr.left-(n.clientWidth-ar.width)/2;})();</script>';
}

/**
 * A row's actions as one "Actions" menu, so the last column stays narrow. Each item is already-built HTML (a form with its button, or a link); a form's own button keeps its class.
 *
 * @param list<string> $items
 */
function rivetSecActionMenu(array $items, string $label = 'Actions'): string
{
    $items = array_values(array_filter($items, static fn (string $i): bool => $i !== ''));
    if ($items === []) {
        return '';
    }

    return '<div class="dropdown secx-menu"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-boundary="window" aria-expanded="false">' . rmmH($label) . '</button><div class="dropdown-menu dropdown-menu-end p-2 secx-menu-pop">'
        . implode('', array_map(static fn (string $i): string => '<div class="secx-menu-item">' . $i . '</div>', $items)) . '</div></div>';
}
