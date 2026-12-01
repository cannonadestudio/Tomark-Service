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
    $per = 40;
    $items = ah_cat_items($sec, $q);
    $total = count($items);
    $pages = max(1, (int)ceil($total / $per));
    $pg = min($pages, max(1, (int)($_GET['pg'] ?? 1)));
    $items = array_slice($items, ($pg - 1) * $per, $per);
    $url = fn(array $a) => esc_url(add_query_arg(array_filter(['ah' => 'cat', 'sec' => $sec, 'q' => $q] + $a, fn($v) => $v !== '' && $v !== null), $page));

    $ic = fn($href, $sym, $title, $blank = false) => '<a class="ahk-ic" href="' . esc_url($href) . '" title="' . esc_attr($title) . '"' . ($blank ? ' target="_blank" rel="noopener"' : '') . '>' . $sym . '</a>';
    $h = '<style>
.ahk{display:grid;grid-template-columns:190px minmax(0,1fr);gap:16px;align-items:start}
.ahk-nav{background:#fff;border:1px solid #DDE3EB;border-radius:12px;padding:8px;position:sticky;top:12px;font-size:.92em}
.ahk-nav h4{margin:8px 8px 2px!important;font-size:.68em!important;letter-spacing:.08em;text-transform:uppercase;color:#8A94A3!important;line-height:1.4!important}
.ahk-nav a{display:flex;justify-content:space-between;align-items:center;gap:6px;padding:5px 8px;border-radius:7px;color:#0B2A5B!important;text-decoration:none!important;font-weight:600;line-height:1.3}
.ahk-nav a span{font-size:.8em;opacity:.65;font-weight:600}
.ahk-nav a:hover{background:#EEF3FA}.ahk-nav a.on{background:#0B2A5B;color:#fff!important}
.ahk-main{min-width:0}
.ahk-bar{display:grid;grid-template-columns:1fr auto;align-items:baseline;gap:6px 12px;margin:0 0 12px}
.ahk-bar h3{margin:0!important;font-size:1.35em;line-height:1.2}
.ahk-bar .ahk-count{color:#6B7686;font-size:.88em;white-space:nowrap;text-align:right}
.ahk-bar .ahk-s{grid-column:1/-1;position:relative}
.ahk-bar input[type=search]{width:100%;padding:9px 14px 9px 38px!important;border:1px solid #B8C3D3!important;border-radius:999px!important;font-size:1em;background:#fff}
.ahk-bar .ahk-s:before{content:"⌕";position:absolute;left:14px;top:50%;transform:translateY(-52%);color:#8A94A3;font-size:1.15em;pointer-events:none}
.ahk-main.busy .ahk-res{opacity:.45;transition:opacity .15s}
.ahk-xdata th,.ahk-xdata td{text-align:left!important;border:0!important;border-bottom:1px solid #EEF1F5!important;background:none!important}.ahk-xdata td a{color:#1E56AE!important}.ahk-xdata table{margin-left:0!important}
.ahk-main .ahd-partners{margin:6px 0 12px}
.ahk-rows{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.ahk-rows.one{grid-template-columns:1fr}
.ahk-row{display:flex;align-items:center;gap:8px;border:1px solid #DDE3EB;border-radius:10px;padding:7px 10px;background:#fff;min-width:0}
.ahk-row .n{flex:1;min-width:0}
.ahk-row .n b{display:block;color:#0B2A5B;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-size:.95em}
.ahk-row .n small{display:block;color:#55606F;font-size:.8em;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ahk-ic{display:inline-flex;flex:0 0 auto;width:30px;height:30px;border-radius:8px;background:#EEF3FA;align-items:center;justify-content:center;color:#1E56AE!important;text-decoration:none!important;font-size:.95em}
.ahk-ic:hover{background:#1E56AE;color:#fff!important}
.ahk-tag{display:inline-block;padding:0 7px;border-radius:999px;background:#E6EEF8;color:#0B2A5B;font-size:.75em;font-weight:700;margin-right:4px}
.ahk-tag.k{background:#1E56AE;color:#fff}.ahk-tag.imp{background:#C62828;color:#fff}
.ahk-x{display:block;padding:0}.ahk-x>summary{list-style:none;display:flex;align-items:center;gap:8px;padding:7px 10px;cursor:pointer}.ahk-x>summary::-webkit-details-marker{display:none}
.ahk-more{color:#8A94A3;font-size:.8em;transition:transform .15s}.ahk-x[open]{grid-column:1/-1;border-color:#1E56AE;box-shadow:0 6px 20px rgba(11,42,91,.12)}.ahk-x[open] .ahk-more{transform:rotate(180deg)}
.ahk-xin{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.1fr);gap:14px;padding:4px 12px 12px;border-top:1px solid #EEF1F5}
.ahk-xdata table{width:100%;border-collapse:collapse;font-size:.92em;margin-top:8px}.ahk-xdata th{text-align:left;color:#6B7686;font-weight:400;padding:5px 10px 5px 0;width:90px;vertical-align:top}.ahk-xdata td{padding:5px 0;color:#0B2A5B;font-weight:600}.ahk-xdata td a{color:#1E56AE}
.ahk-xbtn{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0 0}.ahk-xbtn .ahq-btn{text-decoration:none!important;display:inline-block}
.ahk-xmap iframe{width:100%;height:260px;border:0;border-radius:10px;margin-top:8px;background:#EEF3FA}
@media(max-width:760px){.ahk-xin{grid-template-columns:1fr}.ahk-xmap iframe{height:220px}}
.ahk-news{border:1px solid #DDE3EB;border-radius:10px;padding:10px 12px;margin:0 0 8px;background:#fff}
.ahk-pg{display:flex;gap:6px;flex-wrap:wrap;margin-top:12px}
.ahk-pg a,.ahk-pg span{padding:5px 10px;border-radius:8px;border:1px solid #DDE3EB;text-decoration:none!important;color:#0B2A5B!important;font-size:.9em}
.ahk-pg span{background:#0B2A5B;color:#fff!important;border-color:#0B2A5B}
.ahk-note{color:#8A94A3;font-size:.8em;margin:10px 0 0}
@media(max-width:900px){.ahk-rows{grid-template-columns:1fr}}
@media(max-width:760px){.ahk{grid-template-columns:1fr}.ahk-nav{position:static;display:flex;flex-wrap:nowrap;overflow-x:auto;gap:4px}.ahk-nav h4{display:none}.ahk-nav a{white-space:nowrap}.ahk-bar{flex-wrap:wrap}.ahk-bar h3{width:100%}}
</style><div class="ahk"><nav class="ahk-nav">';
    foreach ($secs as $g => $list) {
        $h .= '<h4>' . esc_html($g) . '</h4>';
        foreach ($list as $k => $name) $h .= '<a class="' . ($k === $sec ? 'on' : '') . '" href="' . esc_url(add_query_arg(['ah' => 'cat', 'sec' => $k], $page)) . '">' . esc_html($name) . '<span>' . count(ah_cat_items($k, '')) . '</span></a>';
    }
    $h .= '</nav><div class="ahk-main"><form method="get" class="ahk-bar" action="' . esc_url($page) . '"><h3>' . esc_html($flat[$sec]) . '</h3><span class="ahk-count">' . $total . ' ' . ($total === 1 ? 'pozycja' : 'pozycji') . '</span>';
    foreach (['page_id', 'p'] as $keep) if (isset($_GET[$keep])) $h .= '<input type="hidden" name="' . $keep . '" value="' . esc_attr(sanitize_text_field(wp_unslash($_GET[$keep]))) . '">';
    $h .= '<input type="hidden" name="ah" value="cat"><input type="hidden" name="sec" value="' . esc_attr($sec) . '">'
        . '<div class="ahk-s"><input type="search" name="q" value="' . esc_attr($q) . '" placeholder="Szukaj w: ' . esc_attr(mb_strtolower($flat[$sec])) . ' – nazwa, miasto, marka…" autocomplete="off" aria-label="Szukaj"></div>'
        . '</form><div class="ahk-res">';

    // ★ Partners AeroHangar – at the top of every contact list, the same card as on Karta (like in the app)
    if (isset(ah_cat_groups()[$sec])) $h .= ah_partners_html();
    if (!$items) {
        $h .= '<div class="ahk-row"><div class="n"><small>Brak pozycji.</small></div></div>';
    } elseif ($sec === 'bulletins') {
        $h .= '<div class="ahk-rows one">';
        foreach ($items as $b) {
            $imp = in_array($b['kind'] ?? '', ['AD', 'ASB'], true) || !empty($b['mandatory']);
            $h .= '<div class="ahk-row"><span class="ahk-tag ' . ($imp ? 'imp' : 'k') . '">' . esc_html($b['kind'] ?? '') . '</span><div class="n"><b title="' . esc_attr($b['title'] ?? '') . '">' . esc_html($b['title'] ?? '') . '</b>'
                . '<small>' . esc_html(trim(($b['date'] ?? '') . ' · ' . ($b['id'] ?? '') . ' · ' . implode(', ', (array)($b['groups'] ?? [])), ' ·')) . ($imp ? ' · obowiązkowy' : '') . '</small></div>'
                . (!empty($b['url']) ? $ic($b['url'], '↗', 'Otwórz dokument', true) : '') . '</div>';
        }
        $h .= '</div>';
    } elseif ($sec === 'types') {
        $h .= '<div class="ahk-rows">';
        foreach ($items as $t) {
            $h .= '<div class="ahk-row"><div class="n"><b>' . esc_html($t['name'] ?? '') . '</b><small>' . esc_html(implode(' · ', array_filter([($t['category'] ?? '') === 'EASA' ? 'EASA' : 'UL / LSA', (string)$t['_engine'], !empty($t['tcds']) ? 'TCDS ' . $t['tcds'] : '']))) . '</small></div></div>';
        }
        $h .= '</div>';
    } elseif ($sec === 'news') {
        foreach ($items as $n) {
            $h .= '<div class="ahk-news"><b style="color:#0B2A5B">' . esc_html(ah_l10n($n['title'] ?? '')) . '</b> <small class="muted">' . esc_html($n['date'] ?? '') . '</small>'
                . '<p style="margin:4px 0 0">' . nl2br(esc_html(ah_l10n($n['text'] ?? ''))) . '</p>'
                . (!empty($n['url']) ? '<p style="margin:4px 0 0"><a href="' . esc_url($n['url']) . '" target="_blank" rel="noopener">więcej ↗</a></p>' : '') . '</div>';
        }
    } else {
        $h .= '<div class="ahk-rows">';
        foreach ($items as $c) {
            $city = trim(implode(', ', array_filter([(string)($c['city'] ?? ''), (string)($c['country'] ?? '')])));
            $tip = trim(implode(' · ', array_filter([(string)($c['address'] ?? ''), implode(', ', array_slice((array)($c['brands'] ?? []), 0, 8)), wp_trim_words((string)($c['note'] ?? ''), 30)])));
            $addr = trim(implode(', ', array_filter([(string)($c['address'] ?? ''), (string)($c['country'] ?? '')])));
            $q = isset($c['lat'], $c['lon']) ? $c['lat'] . ',' . $c['lon'] : trim(($c['name'] ?? '') . ' ' . ($addr !== '' ? $addr : $city));
            $maps = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($q);
            $embed = 'https://www.google.com/maps?q=' . rawurlencode($q) . '&z=13&hl=pl&output=embed';
            $kv = fn($k, $v) => $v === '' ? '' : '<tr><th>' . esc_html($k) . '</th><td>' . $v . '</td></tr>';
            $h .= '<details class="ahk-row ahk-x"><summary title="' . esc_attr($tip) . '"><div class="n"><b>' . esc_html($c['name'] ?? '') . '</b><small>' . esc_html(implode(' · ', array_filter([ah_cat_kind_label((string)($c['kind'] ?? '')), $city]))) . '</small></div>'
                . (!empty($c['phone']) ? $ic('tel:' . preg_replace('/[^0-9+]/', '', (string)$c['phone']), '☎', 'Zadzwoń: ' . $c['phone']) : '')
                . (!empty($c['email']) && is_email($c['email']) ? $ic('mailto:' . $c['email'], '✉', 'E-mail: ' . $c['email']) : '')
                . (!empty($c['web']) ? $ic((string)$c['web'], '↗', 'Strona', true) : '')
                . '<span class="ahk-more" aria-hidden="true">▾</span></summary>'
                . '<div class="ahk-xin"><div class="ahk-xdata"><table>'
                . $kv('Rodzaj', esc_html(ah_cat_kind_label((string)($c['kind'] ?? ''))))
                . $kv('Adres', esc_html($addr !== '' ? $addr : $city))
                . $kv('Telefon', !empty($c['phone']) ? '<a href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', (string)$c['phone'])) . '">' . esc_html($c['phone']) . '</a>' : '')
                . $kv('E-mail', !empty($c['email']) && is_email($c['email']) ? '<a href="mailto:' . esc_attr($c['email']) . '">' . esc_html($c['email']) . '</a>' : '')
                . $kv('Strona', !empty($c['web']) ? '<a href="' . esc_url($c['web']) . '" target="_blank" rel="noopener">' . esc_html(preg_replace('#^https?://(www\.)?#', '', rtrim((string)$c['web'], '/'))) . '</a>' : '')
                . $kv(in_array($c['kind'] ?? '', ['ame', 'aemc', 'examiner', 'instructor', 'school'], true) ? 'Zakres' : 'Marki', implode('', array_map(fn($x) => '<span class="ahk-tag">' . esc_html($x) . '</span>', array_slice((array)($c['brands'] ?? []), 0, 12))))
                . $kv('Uwagi', esc_html(wp_trim_words((string)($c['note'] ?? ''), 60)))
                . '</table><p class="ahk-xbtn">' . (!empty($c['phone']) ? '<a class="ahq-btn" href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', (string)$c['phone'])) . '">Zadzwoń</a>' : '')
                . '<a class="ahq-btn g" href="' . esc_url($maps) . '" target="_blank" rel="noopener">Otwórz w Google Maps ↗</a></p></div>'
                . '<div class="ahk-xmap"><iframe data-src="' . esc_url($embed) . '" title="Mapa: ' . esc_attr($c['name'] ?? '') . '" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe></div></div></details>';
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
    $h .= '</div><p class="ahk-note">Tylko do odczytu – te same dane co w aplikacji AeroHangar. Kliknij kontakt, żeby zobaczyć adres, dane i mapę.</p></div></div>'
        // the map loads only when a contact is opened; one contact open at a time
        . '<script>(function(){var f=document.querySelector(".ahk-bar"),i=f&&f.querySelector("input[name=q]"),m=document.querySelector(".ahk-main");if(!i)return;var t=0,n=0;'
        . 'function bind(){document.querySelectorAll(".ahk-x").forEach(function(d){if(d.dataset.b)return;d.dataset.b=1;d.addEventListener("toggle",function(){if(!d.open)return;var fr=d.querySelector("iframe[data-src]");if(fr){fr.src=fr.dataset.src;fr.removeAttribute("data-src")}document.querySelectorAll(".ahk-x[open]").forEach(function(o){if(o!==d)o.open=false});d.scrollIntoView({block:"nearest",behavior:"smooth"})})})}'
        . 'function go(){var u=new URL(f.action,location.href);new FormData(f).forEach(function(v,k){if(v!=="")u.searchParams.set(k,v)});var my=++n;m.classList.add("busy");fetch(u,{credentials:"same-origin"}).then(function(r){return r.text()}).then(function(x){if(my!==n)return;var d=new DOMParser().parseFromString(x,"text/html"),r=d.querySelector(".ahk-res"),c=d.querySelector(".ahk-count");if(r)document.querySelector(".ahk-res").replaceWith(r);if(c)document.querySelector(".ahk-count").textContent=c.textContent;history.replaceState(null,"",u);bind()}).finally(function(){if(my===n)m.classList.remove("busy")})}'
        . 'i.addEventListener("input",function(){clearTimeout(t);t=setTimeout(go,300)});f.addEventListener("submit",function(e){e.preventDefault();clearTimeout(t);go()});bind()})();</script>'
        . '<script>document.querySelectorAll(".ahk-x").forEach(function(d){if(d.dataset.b)return;d.dataset.b=1;d.addEventListener("toggle",function(){if(!d.open)return;var f=d.querySelector("iframe[data-src]");if(f){f.src=f.dataset.src;f.removeAttribute("data-src")}document.querySelectorAll(".ahk-x[open]").forEach(function(o){if(o!==d)o.open=false});d.scrollIntoView({block:"nearest",behavior:"smooth"})})});</script>';
    return '<div class="ahp-card">' . $h . '</div>';
}
