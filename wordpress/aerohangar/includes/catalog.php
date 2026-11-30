<?php
/**
 * „Katalog” – read-only view of the data the app shows (bulletins, aircraft types, notices) and the contacts
 * (services, manufacturers, dealers, schools, examiners, AMEs…), on the account page, for every account.
 * Nothing can be added or changed here; the back office („Baza AeroHangar”) stays for the administrator and editors.
 */
defined('ABSPATH') || exit;

function ah_cat_sections(): array
{
    return [
        'Dane w aplikacji' => [
            'bulletins' => 'Biuletyny',
            'types' => 'Typy samolotów',
            'news' => 'Komunikaty',
        ],
        'Kontakty' => [
            'c_service' => 'Serwisy',
            'c_maker' => 'Producenci',
            'c_dealer' => 'Dealerzy',
            'c_mech' => 'Mechanicy',
            'c_instr' => 'Instruktorzy',
            'c_school' => 'Szkoły lotnicze',
            'c_exam' => 'Egzaminatorzy',
            'c_ame' => 'Lekarze orzecznicy',
            'c_aemc' => 'Centra medyczne',
        ],
    ];
}

/** Contact group → [kinds, data file]. */
function ah_cat_groups(): array
{
    return [
        'c_service' => [['rotax_service', 'rotax_distributor', 'maintenance'], 'contacts'],
        'c_maker' => [['manufacturer'], 'contacts'],
        'c_dealer' => [['dealer'], 'contacts'],
        'c_mech' => [['mechanic'], 'contacts'],
        'c_instr' => [['instructor'], 'contacts'],
        'c_school' => [['school'], 'contacts'],
        'c_exam' => [['examiner'], 'examiners'],
        'c_ame' => [['ame'], 'examiners'],
        'c_aemc' => [['aemc'], 'contacts'],
    ];
}

function ah_cat_kind_label(string $k): string
{
    return ['dealer' => 'Dealer', 'manufacturer' => 'Producent', 'rotax_service' => 'Serwis Rotax', 'rotax_distributor' => 'Dystrybutor Rotax',
        'maintenance' => 'Organizacja obsługowa', 'mechanic' => 'Mechanik', 'instructor' => 'Instruktor', 'school' => 'Szkoła lotnicza',
        'examiner' => 'Egzaminator', 'ame' => 'Lekarz orzecznik (AME)', 'aemc' => 'Centrum medycyny lotniczej (AeMC)'][$k] ?? $k;
}

/** Items of a section (already filtered by the search text). */
function ah_cat_items(string $sec, string $q): array
{
    $has = function (array $parts) use ($q): bool {
        if ($q === '') return true;
        $hay = mb_strtolower(implode(' ', array_map(fn($p) => is_array($p) ? implode(' ', array_map('strval', array_filter($p, 'is_scalar'))) : (string)$p, $parts)));
        foreach (preg_split('/\s+/u', mb_strtolower($q)) as $w) if ($w !== '' && mb_strpos($hay, $w) === false) return false;
        return true;
    };
    if ($sec === 'bulletins') {
        $b = (array)(ah_json_file('bulletins')['bulletins'] ?? []);
        $b = array_values(array_filter($b, fn($x) => is_array($x) && $has([$x['id'] ?? '', $x['title'] ?? '', $x['kind'] ?? '', $x['groups'] ?? []])));
        usort($b, fn($x, $y) => strcmp((string)($y['date'] ?? ''), (string)($x['date'] ?? '')));
        return $b;
    }
    if ($sec === 'types') {
        $cat = ah_mx_catalog([]);
        $t = array_values(array_filter($cat['types'], fn($x) => $has([$x['name'] ?? '', $x['family'] ?? '', $x['category'] ?? '', $x['tcds'] ?? ''])));
        usort($t, fn($x, $y) => strnatcasecmp((string)($x['name'] ?? ''), (string)($y['name'] ?? '')));
        foreach ($t as &$x) $x['_engine'] = ah_l10n($cat['engines'][$x['engine'] ?? '']['name'] ?? ($x['engine'] ?? ''));
        return $t;
    }
    if ($sec === 'news') {
        $n = (array)(ah_json_file('news')['messages'] ?? []);
        return array_values(array_filter($n, fn($x) => is_array($x) && $has([ah_l10n($x['title'] ?? ''), ah_l10n($x['text'] ?? '')])));
    }
    $g = ah_cat_groups()[$sec] ?? null;
    if (!$g) return [];
    $c = (array)(ah_json_file($g[1])['contacts'] ?? []);
    $c = array_values(array_filter($c, fn($x) => is_array($x) && in_array($x['kind'] ?? '', $g[0], true)
        && $has([$x['name'] ?? '', $x['city'] ?? '', $x['country'] ?? '', $x['address'] ?? '', $x['brands'] ?? [], $x['note'] ?? ''])));
    // partners are shown above every contact list (like in the app), not inside it
    $c = array_values(array_filter($c, fn($x) => !ah_partner_active($x)));
    usort($c, fn($x, $y) => strnatcasecmp((string)($x['name'] ?? ''), (string)($y['name'] ?? '')));
    return $c;
}

function ah_catalog_html(string $page): string
{
    $secs = ah_cat_sections();
    $flat = array_merge(...array_values($secs));
    $sec = sanitize_key($_GET['sec'] ?? 'bulletins');
    if (!isset($flat[$sec])) $sec = 'bulletins';
    $q = trim(sanitize_text_field(wp_unslash((string)($_GET['q'] ?? ''))));
    $per = 30;
    $items = ah_cat_items($sec, $q);
    $total = count($items);
    $pages = max(1, (int)ceil($total / $per));
    $pg = min($pages, max(1, (int)($_GET['pg'] ?? 1)));
    $items = array_slice($items, ($pg - 1) * $per, $per);
    $url = fn(array $a) => esc_url(add_query_arg(array_filter(['ah' => 'cat', 'sec' => $sec, 'q' => $q] + $a, fn($v) => $v !== '' && $v !== null), $page));

    $h = '<style>
.ahk{display:grid;grid-template-columns:230px 1fr;gap:18px;align-items:start}
.ahk-nav{background:#fff;border:1px solid #DDE3EB;border-radius:14px;padding:10px;position:sticky;top:12px}
.ahk-nav h4{margin:10px 8px 4px;font-size:.72em;letter-spacing:.08em;text-transform:uppercase;color:#6B7686}
.ahk-nav a{display:flex;justify-content:space-between;padding:8px 10px;border-radius:9px;color:#0B2A5B!important;text-decoration:none!important;font-weight:600}
.ahk-nav a:hover{background:#EEF3FA}.ahk-nav a.on{background:#0B2A5B;color:#fff!important}
.ahk-main{min-width:0}
.ahk-bar{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px}
.ahk-bar input{flex:1 1 260px;min-width:0;padding:10px 12px!important;border:1px solid #B8C3D3!important;border-radius:10px!important}
.ahk-bar button{border:0;cursor:pointer}
.ahk-count{color:#6B7686;font-size:.9em;margin:0 0 10px}
.ahk-list{display:grid;gap:10px}
.ahk-item{background:#fff;border:1px solid #DDE3EB;border-radius:12px;padding:12px 14px}
.ahk-item .t{font-weight:700;color:#0B2A5B}
.ahk-item .m{color:#55606F;font-size:.9em;margin-top:3px;display:flex;flex-wrap:wrap;gap:4px 12px}
.ahk-item .m a{color:#1E56AE}
.ahk-tag{display:inline-block;padding:1px 8px;border-radius:999px;background:#E6EEF8;color:#0B2A5B;font-size:.78em;font-weight:700;margin-right:4px}
.ahk-tag.k{background:#1E56AE;color:#fff}
.ahk-main .ahd-partners{margin:0 0 16px}
.ahk-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:10px}
.ahk-pg{display:flex;gap:6px;flex-wrap:wrap;margin-top:14px}
.ahk-pg a,.ahk-pg span{padding:6px 11px;border-radius:8px;border:1px solid #DDE3EB;text-decoration:none!important;color:#0B2A5B!important}
.ahk-pg span{background:#0B2A5B;color:#fff!important;border-color:#0B2A5B}
.ahk-note{color:#6B7686;font-size:.85em;margin-top:12px}
@media(max-width:760px){.ahk{grid-template-columns:1fr}.ahk-nav{position:static;display:flex;flex-wrap:nowrap;overflow-x:auto;gap:4px}.ahk-nav h4{display:none}.ahk-nav a{white-space:nowrap}}
</style><div class="ahk"><nav class="ahk-nav">';
    foreach ($secs as $g => $list) {
        $h .= '<h4>' . esc_html($g) . '</h4>';
        foreach ($list as $k => $name) $h .= '<a class="' . ($k === $sec ? 'on' : '') . '" href="' . esc_url(add_query_arg(['ah' => 'cat', 'sec' => $k], $page)) . '">' . esc_html($name) . '</a>';
    }
    $h .= '</nav><div class="ahk-main"><h3 style="margin-top:0">' . esc_html($flat[$sec]) . '</h3>'
        . '<form method="get" class="ahk-bar" action="' . esc_url($page) . '">';
    foreach (['page_id', 'p'] as $keep) if (isset($_GET[$keep])) $h .= '<input type="hidden" name="' . $keep . '" value="' . esc_attr(sanitize_text_field(wp_unslash($_GET[$keep]))) . '">';
    $h .= '<input type="hidden" name="ah" value="cat"><input type="hidden" name="sec" value="' . esc_attr($sec) . '">'
        . '<input type="search" name="q" value="' . esc_attr($q) . '" placeholder="Szukaj…" autocomplete="off"><button class="cna-btn" type="submit">Szukaj</button>'
        . ($q !== '' ? '<a href="' . esc_url(add_query_arg(['ah' => 'cat', 'sec' => $sec], $page)) . '" style="align-self:center">wyczyść</a>' : '')
        . '</form><p class="ahk-count">' . $total . ' ' . ($total === 1 ? 'pozycja' : 'pozycji') . ($q !== '' ? ' dla „' . esc_html($q) . '”' : '') . '</p>';

    // ★ Partners AeroHangar – at the top of every contact list, the same card as on Karta (like in the app)
    if (isset(ah_cat_groups()[$sec])) $h .= ah_partners_html();
    if (!$items) {
        $h .= '<div class="ahk-item">Brak pozycji.</div>';
    } elseif ($sec === 'bulletins') {
        $h .= '<div class="ahk-list">';
        foreach ($items as $b) {
            $h .= '<div class="ahk-item"><div class="t"><span class="ahk-tag k">' . esc_html($b['kind'] ?? '') . '</span>' . esc_html($b['title'] ?? '') . '</div><div class="m">'
                . '<span>' . esc_html($b['date'] ?? '') . '</span><span>' . esc_html($b['id'] ?? '') . '</span>'
                . (!empty($b['mandatory']) ? '<span style="color:#B3261E;font-weight:700">obowiązkowy</span>' : '')
                . '<span>' . implode('', array_map(fn($g) => '<span class="ahk-tag">' . esc_html($g) . '</span>', (array)($b['groups'] ?? []))) . '</span>'
                . (!empty($b['url']) ? '<a href="' . esc_url($b['url']) . '" target="_blank" rel="noopener">dokument ↗</a>' : '') . '</div></div>';
        }
        $h .= '</div>';
    } elseif ($sec === 'types') {
        $h .= '<div class="ahk-grid">';
        foreach ($items as $t) {
            $h .= '<div class="ahk-item"><div class="t">' . esc_html($t['name'] ?? '') . '</div><div class="m">'
                . '<span class="ahk-tag">' . esc_html(($t['category'] ?? '') === 'EASA' ? 'EASA' : 'UL / LSA') . '</span>'
                . ($t['_engine'] ? '<span>' . esc_html($t['_engine']) . '</span>' : '')
                . (!empty($t['tcds']) ? '<span>TCDS ' . esc_html($t['tcds']) . '</span>' : '') . '</div></div>';
        }
        $h .= '</div>';
    } elseif ($sec === 'news') {
        $h .= '<div class="ahk-list">';
        foreach ($items as $n) {
            $h .= '<div class="ahk-item"><div class="t">' . esc_html(ah_l10n($n['title'] ?? '')) . '</div><div class="m"><span>' . esc_html($n['date'] ?? '') . '</span></div>'
                . '<p style="margin:6px 0 0">' . nl2br(esc_html(ah_l10n($n['text'] ?? ''))) . '</p>'
                . (!empty($n['url']) ? '<p style="margin:4px 0 0"><a href="' . esc_url($n['url']) . '" target="_blank" rel="noopener">więcej ↗</a></p>' : '') . '</div>';
        }
        $h .= '</div>';
    } else {
        $h .= '<div class="ahk-grid">';
        foreach ($items as $c) {
            $where = trim(implode(', ', array_filter([$c['address'] ?? ($c['city'] ?? ''), $c['country'] ?? ''])));
            $star = ah_partner_active($c);
            $h .= '<div class="ahk-item' . ($star ? ' star' : '') . '"><div class="t">' . ($star ? '<span class="ahk-star" title="Polecany partner AeroHangar">★</span> ' : '') . esc_html($c['name'] ?? '') . '</div><div class="m">' . ($star ? '<span class="ahk-tag ahk-pro">Polecany</span>' : '') . '<span class="ahk-tag">' . esc_html(ah_cat_kind_label((string)($c['kind'] ?? ''))) . '</span>'
                . ($where !== '' ? '<span>' . esc_html($where) . '</span>' : '') . '</div><div class="m">'
                . (!empty($c['phone']) ? '<a href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', (string)$c['phone'])) . '">' . esc_html($c['phone']) . '</a>' : '')
                . (!empty($c['email']) && is_email($c['email']) ? '<a href="mailto:' . esc_attr($c['email']) . '">' . esc_html($c['email']) . '</a>' : '')
                . (!empty($c['web']) ? '<a href="' . esc_url($c['web']) . '" target="_blank" rel="noopener">strona ↗</a>' : '') . '</div>'
                . (!empty($c['brands']) ? '<div class="m">' . implode('', array_map(fn($x) => '<span class="ahk-tag">' . esc_html($x) . '</span>', array_slice((array)$c['brands'], 0, 8))) . '</div>' : '')
                . (!empty($c['note']) ? '<div class="m">' . esc_html(wp_trim_words((string)$c['note'], 40)) . '</div>' : '') . '</div>';
        }
        $h .= '</div>';
    }
    if ($pages > 1) {
        $h .= '<nav class="ahk-pg">';
        for ($i = 1; $i <= $pages; $i++) {
            if ($pages > 12 && $i > 2 && $i < $pages - 1 && abs($i - $pg) > 2) { if ($i === 3 || $i === $pages - 2) $h .= '<a style="border:0">…</a>'; continue; }
            $h .= $i === $pg ? '<span>' . $i . '</span>' : '<a href="' . $url(['pg' => $i]) . '">' . $i . '</a>';
        }
        $h .= '</nav>';
    }
    $h .= '<p class="ahk-note">Widok tylko do odczytu – te same dane widzisz w aplikacji AeroHangar. Błąd albo brakujący wpis? Napisz do administratora AeroHangar.</p></div></div>';
    return '<div class="ahp-card">' . $h . '</div>';
}
