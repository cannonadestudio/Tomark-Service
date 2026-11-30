<?php
/**
 * The app's bottom bar on the account page: Karta · Instrukcja · Serwis · Biuletyny · Kontakty – with the same
 * functions as in the AeroHangar app:
 *  - Instrukcja: speeds (own values can be set), aircraft data from the type (TCDS, POH), own notes,
 *  - Serwis: inspections with status, „Wykonane” (date, hours, note), history, checklist, own log entries,
 *  - Biuletyny: bulletins of the aircraft, mark done / not applicable / undo,
 *  - Kontakty: services, manufacturers, dealers, schools, examiners, AMEs (Katalog).
 * Every change is a web change of the account's app data (ah_state_web_change) – the phone gets it at its next sync.
 */
defined('ABSPATH') || exit;

/* ---------------------------------------------------------------- changes (same data as the app) */

function ah_app_state_op(array &$s, array $op): void
{
    $aid = (string)($op['aircraftId'] ?? '');
    switch ($op['op'] ?? '') {
        case 'complete_add':
            $c = (array)($op['completion'] ?? []);
            if (($c['id'] ?? '') === '') return;
            $s['completions'] = array_values(array_filter((array)($s['completions'] ?? []), fn($x) => ($x['id'] ?? '') !== $c['id']));
            $s['completions'][] = $c;
            // inspection done at more hours than the aircraft has → hours go up, like in the app
            foreach ((array)($s['aircraft'] ?? []) as $i => $a) {
                if (($a['id'] ?? '') === $aid && (float)($c['hours'] ?? 0) > (float)($a['hours'] ?? 0)) {
                    $s['aircraft'][$i]['hours'] = (float)$c['hours'];
                    $s['aircraft'][$i]['hoursUpdatedEpochDay'] = (int)($c['epochDay'] ?? ah_today_day());
                }
            }
            return;
        case 'complete_delete':
            $s['completions'] = array_values(array_filter((array)($s['completions'] ?? []), fn($x) => ($x['id'] ?? '') !== ($op['id'] ?? '')));
            return;
        case 'log_save':
            $e = (array)($op['entry'] ?? []);
            if (($e['id'] ?? '') === '') return;
            $s['logEntries'] = array_values(array_filter((array)($s['logEntries'] ?? []), fn($x) => ($x['id'] ?? '') !== $e['id']));
            $s['logEntries'][] = $e;
            return;
        case 'log_delete':
            $s['logEntries'] = array_values(array_filter((array)($s['logEntries'] ?? []), fn($x) => ($x['id'] ?? '') !== ($op['id'] ?? '')));
            return;
        case 'notes_set':
            foreach ((array)($s['aircraft'] ?? []) as $i => $a) if (($a['id'] ?? '') === $aid) $s['aircraft'][$i]['notes'] = (string)($op['notes'] ?? '');
            return;
        case 'speed_set':
            foreach ((array)($s['aircraft'] ?? []) as $i => $a) {
                if (($a['id'] ?? '') !== $aid) continue;
                $ov = (array)($a['speedOverrides'] ?? []);
                if ($op['value'] === null) unset($ov[$op['key']]); else $ov[$op['key']] = (float)$op['value'];
                $s['aircraft'][$i]['speedOverrides'] = $ov ?: new stdClass();
            }
            return;
    }
}

function ah_app_new_id(): string
{
    return wp_generate_uuid4();
}

function ah_app_day(string $ymd): ?int
{
    $t = DateTime::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('UTC'));
    return $t ? intdiv($t->getTimestamp(), DAY_IN_SECONDS) : null;
}

function ah_app_ymd(int $day): string
{
    return gmdate('Y-m-d', $day * DAY_IN_SECONDS);
}

/** POST from the tabs (nonce ah_app_<uid>). */
add_action('template_redirect', function () {
    if (empty($_POST['ah_app']) || !is_user_logged_in()) return;
    $uid = get_current_user_id();
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string)($_POST['ah_app_nonce'] ?? ''))), 'ah_app_' . $uid)) return;
    if (get_user_meta($uid, 'aerohangar_blocked', true)) return;
    $in = wp_unslash($_POST);
    $aid = sanitize_text_field((string)($in['aid'] ?? ''));
    [$s, $a] = ah_chk_aircraft($uid, $aid);
    $msg = 'Zapisano. Aplikacja dostanie zmianę przy najbliższej synchronizacji.';
    if ($a) {
        $num = fn($k) => ($v = trim(str_replace(',', '.', (string)($in[$k] ?? '')))) === '' ? null : (float)$v;
        switch ((string)$in['ah_app']) {
            case 'complete':
                $day = ah_app_day((string)($in['date'] ?? '')) ?? ah_today_day();
                $h = $num('hours') ?? (float)($a['hours'] ?? 0);
                $c = ['id' => ah_app_new_id(), 'aircraftId' => $aid, 'taskId' => sanitize_text_field((string)($in['task'] ?? '')), 'epochDay' => $day,
                    'hours' => max(0, round($h, 1)), 'note' => ah_clean_str($in['note'] ?? '', 600)];
                if (($due = $num('due')) !== null) $c['dueAtHours'] = $due;
                if ($c['taskId'] !== '') ah_state_web_change($uid, ['op' => 'complete_add', 'aircraftId' => $aid, 'completion' => $c]);
                $msg = 'Przegląd zapisany jako wykonany.';
                break;
            case 'complete_delete':
                ah_state_web_change($uid, ['op' => 'complete_delete', 'aircraftId' => $aid, 'id' => sanitize_text_field((string)($in['id'] ?? ''))]);
                $msg = 'Wpis usunięty.';
                break;
            case 'log_save':
                $title = ah_clean_str($in['title'] ?? '', 120);
                if ($title === '') { $msg = 'Wpisz, co zostało zrobione.'; break; }
                $e = ['id' => sanitize_text_field((string)($in['id'] ?? '')) ?: ah_app_new_id(), 'aircraftId' => $aid, 'epochDay' => ah_app_day((string)($in['date'] ?? '')) ?? ah_today_day(),
                    'title' => $title, 'note' => ah_clean_str($in['note'] ?? '', 600)];
                if (($h = $num('hours')) !== null) $e['hours'] = max(0, round($h, 1));
                ah_state_web_change($uid, ['op' => 'log_save', 'aircraftId' => $aid, 'entry' => $e]);
                break;
            case 'log_delete':
                ah_state_web_change($uid, ['op' => 'log_delete', 'aircraftId' => $aid, 'id' => sanitize_text_field((string)($in['id'] ?? ''))]);
                $msg = 'Wpis usunięty.';
                break;
            case 'notes':
                ah_state_web_change($uid, ['op' => 'notes_set', 'aircraftId' => $aid, 'notes' => ah_clean_str($in['notes'] ?? '', 5000)]);
                break;
            case 'speed':
                $key = sanitize_text_field((string)($in['key'] ?? ''));
                $v = !empty($in['reset']) ? null : $num('value');
                if ($key !== '' && ($v === null || ($v > 0 && $v < 2000))) ah_state_web_change($uid, ['op' => 'speed_set', 'aircraftId' => $aid, 'key' => $key, 'value' => $v]);
                break;
            case 'bstatus':
                $st = (string)($in['status'] ?? '');
                $op = ['op' => 'status', 'aircraftId' => $aid, 'bulletinId' => sanitize_text_field((string)($in['bid'] ?? '')), 'status' => in_array($st, ['DONE', 'NA'], true) ? $st : null,
                    'epochDay' => ah_app_day((string)($in['date'] ?? '')) ?? ah_today_day(), 'hours' => $num('hours'), 'note' => ah_clean_str($in['note'] ?? '', 600)];
                if ($op['bulletinId'] !== '') ah_state_web_change($uid, $op);
                $msg = $op['status'] === null ? 'Status biuletynu cofnięty.' : 'Biuletyn oznaczony.';
                break;
        }
    }
    // back to the same page (the form posts to itself, so the referer cannot be used)
    $back = remove_query_arg(['ahmsg'], set_url_scheme('//' . sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'] ?? '')) . esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'))));
    $back = wp_validate_redirect($back, home_url('/'));
    wp_safe_redirect(add_query_arg('ahmsg', rawurlencode($msg), $back) . (isset($in['anchor']) ? '#' . sanitize_key($in['anchor']) : ''));
    exit;
}, 5);

/* ---------------------------------------------------------------- helpers for the tabs */

/** [state, selected aircraft, list] for the tabs; null aircraft = none yet. */
function ah_app_pick(int $uid): array
{
    $s = ah_state_get($uid) ?? [];
    $list = array_values(array_filter((array)($s['aircraft'] ?? []), 'is_array'));
    $want = sanitize_text_field((string)($_GET['ac'] ?? ($s['selectedId'] ?? '')));
    $a = $list[0] ?? null;
    foreach ($list as $x) if (($x['id'] ?? '') === $want) $a = $x;
    return [$s, $a, $list];
}

function ah_app_head(array $a, array $list, string $page, string $tab): string
{
    $h = '';
    if (count($list) > 1) {
        $h .= '<form method="get" class="ahq-pick" action="' . esc_url($page) . '">';
        foreach (['page_id'] as $k) if (isset($_GET[$k])) $h .= '<input type="hidden" name="' . $k . '" value="' . esc_attr(sanitize_text_field(wp_unslash($_GET[$k]))) . '">';
        $h .= '<input type="hidden" name="ah" value="' . esc_attr($tab) . '"><select name="ac" onchange="this.form.submit()">';
        foreach ($list as $x) $h .= '<option value="' . esc_attr($x['id'] ?? '') . '"' . selected($x['id'] ?? '', $a['id'] ?? '', false) . '>' . esc_html($x['registration'] ?? '?') . '</option>';
        $h .= '</select></form>';
    }
    if (!empty($_GET['ahmsg'])) $h .= '<p class="ok" style="margin:0 0 10px"><b>' . esc_html(sanitize_text_field(wp_unslash((string)$_GET['ahmsg']))) . '</b></p>';
    return $h;
}

function ah_app_form(int $uid, array $a, string $act, string $inner, string $anchor = ''): string
{
    return '<form method="post" class="ahq-form">' . wp_nonce_field('ah_app_' . $uid, 'ah_app_nonce', false, false)
        . '<input type="hidden" name="ah_app" value="' . esc_attr($act) . '"><input type="hidden" name="aid" value="' . esc_attr($a['id'] ?? '') . '">'
        . ($anchor !== '' ? '<input type="hidden" name="anchor" value="' . esc_attr($anchor) . '">' : '') . $inner . '</form>';
}

function ah_app_no_aircraft(string $page): string
{
    return '<div class="ahp-card"><p>Nie masz jeszcze samolotu na koncie.</p><p><a class="cna-btn" href="' . esc_url(add_query_arg('ah', 'add', $page)) . '">+ Dodaj samolot</a></p></div>';
}

function ah_app_css(): string
{
    return '<style>
.ahq-pick{margin:0 0 12px}.ahq-pick select{padding:8px 12px;border:1px solid #1E56AE;border-radius:10px;font-weight:700;color:#0B2A5B}
.ahq-card{background:#fff;border:1px solid #DDE3EB;border-radius:16px;padding:14px 16px;margin:0 0 14px}
.ahq-card h3{margin:0 0 10px}
.ahq-row{display:flex;align-items:center;gap:12px;padding:10px 0;border-bottom:1px solid #EEF1F5}.ahq-row:last-child{border-bottom:0}
.ahq-row .t{flex:1;min-width:0}.ahq-row .t b{color:#0B2A5B}.ahq-row .t small{display:block;color:#55606F}
.ahq-st{display:inline-block;padding:3px 10px;border-radius:999px;color:#fff;font-weight:700;font-size:.8em;white-space:nowrap}
.ahq-form{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:8px 0 0}
.ahq-form label{display:flex;flex-direction:column;gap:3px;font-size:.85em;color:#55606F;margin:0!important;font-weight:400!important}
.ahq-form input,.ahq-form textarea,.ahq-form select{padding:8px 10px!important;border:1px solid #B8C3D3!important;border-radius:10px!important;font-size:1em}
.ahq-form textarea{width:100%;min-height:110px}
.ahq-form .w{flex:1 1 220px}
.ahq-btn{border:0;cursor:pointer;background:#0B2A5B;color:#fff;border-radius:999px;padding:9px 16px;font-weight:700}
.ahq-btn.g{background:#fff;color:#0B2A5B;border:1px solid #0B2A5B}.ahq-btn.r{background:#fff;color:#B3261E;border:1px solid #B3261E}
.ahq-det{border:1px solid #DDE3EB;border-radius:14px;margin:0 0 10px;background:#fff}
.ahq-det>summary{list-style:none;cursor:pointer;display:flex;align-items:center;gap:12px;padding:12px 14px}.ahq-det>summary::-webkit-details-marker{display:none}
.ahq-det>summary .t{flex:1;min-width:0}.ahq-det>summary .t b{color:#0B2A5B}.ahq-det>summary .t small{display:block;color:#55606F}
.ahq-det .in{padding:0 14px 14px;border-top:1px solid #EEF1F5}
.ahq-kv{width:100%;border-collapse:collapse}.ahq-kv th{text-align:left;font-weight:400;color:#55606F;padding:6px 10px 6px 0;width:45%;border-bottom:1px solid #EEF1F5;vertical-align:top}.ahq-kv td{padding:6px 0;font-weight:700;color:#0B2A5B;border-bottom:1px solid #EEF1F5}
.ahq-kv small{display:block;font-weight:400;color:#8A94A3}
.ahq-filter{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 12px}.ahq-filter a{padding:6px 12px;border-radius:999px;border:1px solid #B8C3D3;color:#0B2A5B!important;text-decoration:none!important;font-weight:700;font-size:.9em}.ahq-filter a.on{background:#0B2A5B;color:#fff!important;border-color:#0B2A5B}
/* bottom bar like in the app */
.ahb{position:sticky;bottom:0;z-index:40;display:grid;grid-template-columns:repeat(5,1fr);background:#fff;border-top:1px solid #DDE3EB;box-shadow:0 -4px 16px rgba(11,42,91,.08);margin:18px -4px 0;padding:6px 4px calc(6px + env(safe-area-inset-bottom));border-radius:16px 16px 0 0}
.ahb a{display:flex;flex-direction:column;align-items:center;gap:3px;padding:6px 2px;color:#55606F!important;text-decoration:none!important;font-weight:600;font-size:.85em;position:relative}
.ahb a .ic{display:flex;align-items:center;justify-content:center;width:64px;height:32px;border-radius:999px}
.ahb a svg{width:24px;height:24px;fill:currentColor}
.ahb a.on{color:#0B2A5B!important}.ahb a.on .ic{background:#DCE7F7}
.ahb .badge{position:absolute;top:0;left:calc(50% + 4px);background:#C62828;color:#fff;border-radius:999px;font-size:.72em;font-weight:800;padding:1px 6px;min-width:18px;text-align:center}
@media(max-width:520px){.ahb a{font-size:.72em}.ahb a .ic{width:52px}}
</style>';
}

/* ---------------------------------------------------------------- bottom bar */

function ah_app_bar(int $uid, string $tab, string $page): string
{
    [$s, $a] = ah_app_pick($uid);
    $badge = 0;
    if ($a) $badge = count(ah_open_bulletins($a, $s, ah_mx_catalog($s)));
    $ac = $a ? ['ac' => $a['id']] : [];
    $ic = [
        'card' => '<path d="M3 13h8V3H3v10zm0 8h8v-6H3v6zm10 0h8V11h-8v10zm0-18v6h8V3h-8z"/>',
        'man' => '<path d="M21 5c-1.11-.35-2.33-.5-3.5-.5-1.95 0-4.05.4-5.5 1.5-1.45-1.1-3.55-1.5-5.5-1.5S2.45 4.9 1 6v14.65c0 .25.25.5.5.5.1 0 .15-.05.25-.05C3.1 20.45 5.05 20 6.5 20c1.95 0 4.05.4 5.5 1.5 1.35-.85 3.8-1.5 5.5-1.5 1.65 0 3.35.3 4.75 1.05.1.05.15.05.25.05.25 0 .5-.25.5-.5V6c-.6-.45-1.25-.75-2-1zm0 13.5c-1.1-.35-2.3-.5-3.5-.5-1.7 0-4.15.65-5.5 1.5V8c1.35-.85 3.8-1.5 5.5-1.5 1.2 0 2.4.15 3.5.5v11.5z"/>',
        'svc' => '<path d="M22.7 19l-9.1-9.1c.9-2.3.4-5-1.5-6.9-2-2-5-2.4-7.4-1.3L9 6 6 9 1.6 4.7C.4 7.1.9 10.1 2.9 12.1c1.9 1.9 4.6 2.4 6.9 1.5l9.1 9.1c.4.4 1 .4 1.4 0l2.3-2.3c.5-.4.5-1.1.1-1.4z"/>',
        'bul' => '<path d="M12 22c1.1 0 2-.9 2-2h-4c0 1.1.89 2 2 2zm6-6v-5c0-3.07-1.64-5.64-4.5-6.32V4c0-.83-.67-1.5-1.5-1.5s-1.5.67-1.5 1.5v.68C7.63 5.36 6 7.92 6 11v5l-2 2v1h16v-1l-2-2z"/>',
        'cat' => '<path d="M20 0H4v2h16V0zM4 24h16v-2H4v2zM20 4H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm-8 2.75c1.24 0 2.25 1.01 2.25 2.25s-1.01 2.25-2.25 2.25S9.75 10.24 9.75 9 10.76 6.75 12 6.75zM17 17H7v-1.5c0-1.67 3.33-2.5 5-2.5s5 .83 5 2.5V17z"/>',
    ];
    $items = ['card' => 'Karta', 'man' => 'Instrukcja', 'svc' => 'Serwis', 'bul' => 'Biuletyny', 'cat' => 'Kontakty'];
    $h = '<nav class="ahb" aria-label="AeroHangar">';
    foreach ($items as $k => $label) {
        $q = ['ah' => $k] + $ac;
        if ($k === 'cat') $q = ['ah' => 'cat', 'sec' => 'c_service'];
        $on = $tab === $k || ($k === 'svc' && $tab === 'check');
        $h .= '<a class="' . ($on ? 'on' : '') . '" href="' . esc_url(add_query_arg($q, $page)) . '"><span class="ic"><svg viewBox="0 0 24 24" aria-hidden="true">' . $ic[$k] . '</svg></span>'
            . ($k === 'bul' && $badge ? '<span class="badge">' . $badge . '</span>' : '') . esc_html($label) . '</a>';
    }
    return $h . '</nav>';
}

/* ---------------------------------------------------------------- Instrukcja */

function ah_tab_manual(int $uid, string $page): string
{
    [$s, $a, $list] = ah_app_pick($uid);
    if (!$a) return ah_app_no_aircraft($page);
    $cat = ah_mx_catalog($s);
    $type = $cat['types'][$a['typeId'] ?? ''] ?? null;
    $h = ah_app_head($a, $list, $page, 'man');
    $h .= '<div class="ahq-card"><h3>' . esc_html(($a['registration'] ?? '') . ' · ' . ($type['name'] ?? '')) . '</h3><p class="muted" style="margin:0">Twój POH/AFM w PDF otwierasz w aplikacji (Instrukcja → Mój POH). Wiążąca jest zawsze AFM Twojego samolotu.</p></div>';

    // speeds with own values
    $ov = (array)($a['speedOverrides'] ?? []);
    $rows = '';
    foreach ((array)($type['speeds'] ?? []) as $sp) {
        if (!is_array($sp) || !isset($sp['key'])) continue;
        $key = (string)$sp['key'];
        $unit = (string)($sp['unit'] ?? 'kmh');
        $def = isset($sp['value']) && is_numeric($sp['value']) ? (float)$sp['value'] : null;
        $own = isset($ov[$key]) && is_numeric($ov[$key]) ? (float)$ov[$key] : null;
        $v = $own ?? $def;
        $ul = $unit === 'kt' ? 'kt' : ($unit === 'mph' ? 'mph' : 'km/h');
        [$kmh, $kt] = $v !== null ? ah_speed_units($v, $unit) : [null, null];
        $rows .= '<details class="ahq-det" id="sp-' . esc_attr($key) . '"><summary><div class="t"><b>' . esc_html(ah_l10n($sp['label'] ?? $key)) . '</b>'
            . ($own !== null ? '<small style="color:#1E56AE">Twoja wartość</small>' : '') . '</div><b style="color:#0B2A5B;white-space:nowrap">'
            . ($v !== null ? esc_html(round($kmh) . ' km/h · ' . round($kt) . ' kt') : '—') . '</b> ✎</summary><div class="in">'
            . '<p class="muted" style="margin:8px 0 0">' . ($def !== null ? 'Wartość domyślna: ' . esc_html(ah_fmt_h($def) . ' ' . $ul) . '. ' : '') . 'Źródło: ' . esc_html((string)($sp['source'] ?? '–')) . '</p>'
            . ah_app_form($uid, $a, 'speed', '<input type="hidden" name="key" value="' . esc_attr($key) . '"><label>Wartość z AFM (' . esc_html($ul) . ')<input name="value" type="number" step="0.1" min="1" value="' . esc_attr($own !== null ? (string)$own : '') . '"></label>'
                . '<button class="ahq-btn" type="submit">Zapisz</button>' . ($own !== null ? ' <button class="ahq-btn g" type="submit" name="reset" value="1">Przywróć domyślną</button>' : ''), 'sp-' . $key)
            . '</div></details>';
    }
    if ($rows !== '') $h .= '<div class="ahq-card"><h3>Prędkości (IAS)</h3>' . $rows . '</div>';

    // aircraft data from the type
    foreach ((array)($type['manual'] ?? []) as $sec) {
        $tr = '';
        foreach ((array)($sec['items'] ?? []) as $mi) $tr .= '<tr><th>' . esc_html(ah_l10n($mi['label'] ?? '')) . '</th><td>' . esc_html(ah_l10n($mi['value'] ?? '')) . (!empty($mi['source']) ? '<small>' . esc_html($mi['source']) . '</small>' : '') . '</td></tr>';
        if ($tr !== '') $h .= '<div class="ahq-card"><h3>' . esc_html(ah_l10n($sec['title'] ?? '')) . '</h3><table class="ahq-kv">' . $tr . '</table></div>';
    }

    // notes
    $h .= '<div class="ahq-card" id="notes"><h3>Moje notatki</h3>' . ah_app_form($uid, $a, 'notes', '<textarea name="notes" placeholder="Np. ustawienia, uwagi do lotu, telefon do hangaru…">' . esc_textarea((string)($a['notes'] ?? '')) . '</textarea><button class="ahq-btn" type="submit">Zapisz notatki</button>', 'notes') . '</div>';
    return $h;
}

/* ---------------------------------------------------------------- Serwis */

function ah_tab_service(int $uid, string $page): string
{
    [$s, $a, $list] = ah_app_pick($uid);
    if (!$a) return ah_app_no_aircraft($page);
    $cat = ah_mx_catalog($s);
    $type = $cat['types'][$a['typeId'] ?? ''] ?? null;
    $eng = ah_mx_engine($a, $type, $cat['engines']);
    $h = ah_app_head($a, $list, $page, 'svc');
    $h .= '<div class="ahq-card"><h3>' . esc_html(($a['registration'] ?? '') . ' · ' . ah_fmt_h((float)($a['hours'] ?? 0)) . ' h') . '</h3><p class="muted" style="margin:0">Silnik: ' . esc_html($eng['name'] ?? '–') . '. Nalot zmieniasz w „✎ Edytuj” na Karcie albo w aplikacji.</p></div>';

    $today = ah_today_day();
    $hours = (float)($a['hours'] ?? 0);
    $comps = array_values(array_filter((array)($s['completions'] ?? []), fn($c) => ($c['aircraftId'] ?? '') === ($a['id'] ?? '')));
    foreach (ah_mx_compute($a, $s, $cat) as $d) {
        $t = $d['task'];
        $tid = (string)($t['id'] ?? '');
        [$label, $col] = ah_status_look($d['status']);
        $iv = trim(implode(' / ', array_filter([isset($t['intervalHours']) ? ah_fmt_h((float)$t['intervalHours']) . ' h' : '', isset($t['intervalMonths']) ? (int)$t['intervalMonths'] . ' mies.' : '', isset($t['oneTimeAtHours']) ? 'jednorazowo przy ' . ah_fmt_h((float)$t['oneTimeAtHours']) . ' h' : ''])));
        $due = [];
        if ($d['dueHours'] !== null) $due[] = 'przy ' . ah_fmt_h((float)$d['dueHours']) . ' h' . ($d['remH'] !== null ? ' (' . ($d['remH'] >= 0 ? 'za ' . ah_fmt_h($d['remH']) : ah_fmt_h(-$d['remH']) . ' po terminie') . ' h)' : '');
        if ($d['dueDay'] !== null) $due[] = 'do ' . ah_day_str($d['dueDay']);
        $last = $d['last'] ? 'ostatnio ' . ah_day_str((int)$d['last']['epochDay']) . ' przy ' . ah_fmt_h((float)$d['last']['hours']) . ' h' : 'brak wpisu o wykonaniu';
        $hist = '';
        foreach ($comps as $c) if (($c['taskId'] ?? '') === $tid) {
            $hist .= '<div class="ahq-row"><div class="t"><b>' . esc_html(ah_day_str((int)$c['epochDay'])) . ' · ' . esc_html(ah_fmt_h((float)$c['hours'])) . ' h</b>' . (!empty($c['note']) ? '<small>' . esc_html($c['note']) . '</small>' : '') . '</div>'
                . ah_app_form($uid, $a, 'complete_delete', '<input type="hidden" name="id" value="' . esc_attr($c['id'] ?? '') . '"><button class="ahq-btn r" type="submit" onclick="return confirm(\'Usunąć ten wpis?\')">Usuń</button>', 't-' . $tid) . '</div>';
        }
        $items = ah_mx_items($t, $d['dueHours']);
        $h .= '<details class="ahq-det" id="t-' . esc_attr($tid) . '"' . (in_array($d['status'], ['OVERDUE', 'DUE'], true) ? ' open' : '') . '><summary><div class="t"><b>' . esc_html(ah_l10n($t['title'] ?? $tid)) . '</b>'
            . '<small>' . esc_html(implode(' · ', array_filter([$iv, implode(', ', $due), $last]))) . '</small></div><span class="ahq-st" style="background:' . $col . '">' . esc_html($label) . '</span></summary><div class="in">'
            . '<h4 style="margin:10px 0 0">Oznacz jako wykonany</h4>'
            . ah_app_form($uid, $a, 'complete', '<input type="hidden" name="task" value="' . esc_attr($tid) . '">' . ($d['dueHours'] !== null ? '<input type="hidden" name="due" value="' . esc_attr((string)$d['dueHours']) . '">' : '')
                . '<label>Data<input type="date" name="date" value="' . esc_attr(ah_app_ymd($today)) . '"></label><label>Nalot (h)<input type="number" step="0.1" min="0" name="hours" value="' . esc_attr(rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.')) . '"></label>'
                . '<label class="w">Uwagi<input name="note" maxlength="600"></label><button class="ahq-btn" type="submit">Wykonane</button>', 't-' . $tid)
            . ($items ? '<p style="margin:10px 0 0"><a class="ahq-btn g" style="display:inline-block;text-decoration:none" href="' . esc_url(add_query_arg(['ah' => 'check', 'ac' => $a['id'] ?? '', 'task' => $tid], $page)) . '">Checklista (' . count($items) . ' pozycji)</a></p>' : '')
            . ($hist !== '' ? '<h4 style="margin:12px 0 0">Historia</h4>' . $hist : '') . '</div></details>';
    }

    // own log
    $logs = array_values(array_filter((array)($s['logEntries'] ?? []), fn($e) => ($e['aircraftId'] ?? '') === ($a['id'] ?? '')));
    usort($logs, fn($x, $y) => (int)$y['epochDay'] <=> (int)$x['epochDay']);
    $h .= '<div class="ahq-card" id="log"><h3>Dziennik prac (opony, akumulator, naprawy…)</h3>';
    foreach ($logs as $e) {
        $h .= '<div class="ahq-row"><div class="t"><b>' . esc_html($e['title'] ?? '') . '</b><small>' . esc_html(ah_day_str((int)$e['epochDay']) . (isset($e['hours']) ? ' · ' . ah_fmt_h((float)$e['hours']) . ' h' : '') . (!empty($e['note']) ? ' · ' . $e['note'] : '')) . '</small></div>'
            . ah_app_form($uid, $a, 'log_delete', '<input type="hidden" name="id" value="' . esc_attr($e['id'] ?? '') . '"><button class="ahq-btn r" type="submit" onclick="return confirm(\'Usunąć ten wpis?\')">Usuń</button>', 'log') . '</div>';
    }
    if (!$logs) $h .= '<p class="muted">Brak wpisów.</p>';
    $h .= '<h4 style="margin:12px 0 0">Nowy wpis</h4>' . ah_app_form($uid, $a, 'log_save', '<label class="w">Co zrobiono<input name="title" required maxlength="120" placeholder="np. wymiana opony przedniej"></label><label>Data<input type="date" name="date" value="' . esc_attr(ah_app_ymd($today)) . '"></label><label>Nalot (h)<input type="number" step="0.1" min="0" name="hours"></label><label class="w">Uwagi<input name="note" maxlength="600"></label><button class="ahq-btn" type="submit">Dodaj</button>', 'log') . '</div>';
    return $h;
}

/* ---------------------------------------------------------------- Biuletyny */

function ah_tab_bulletins(int $uid, string $page): string
{
    [$s, $a, $list] = ah_app_pick($uid);
    if (!$a) return ah_app_no_aircraft($page);
    $cat = ah_mx_catalog($s);
    $h = ah_app_head($a, $list, $page, 'bul');
    $feed = (array)(ah_json_file('bulletins')['bulletins'] ?? []);
    $groups = ah_bulletin_groups($a, $cat);
    $all = [];
    foreach ((array)($s['ownBulletins'] ?? []) as $o) if (($o['aircraftId'] ?? '') === ($a['id'] ?? '') && isset($o['bulletin']['id'])) $all[$o['bulletin']['id']] = $o['bulletin'] + ['own' => true];
    foreach ($feed as $b) if (isset($b['id']) && !isset($all[$b['id']]) && array_intersect(ah_bulletin_groups_of($b), $groups)) $all[$b['id']] = $b;
    $st = [];
    foreach ((array)($s['bulletinStatus'] ?? []) as $x) if (($x['aircraftId'] ?? '') === ($a['id'] ?? '')) $st[$x['bulletinId'] ?? ''] = $x;
    $f = sanitize_key($_GET['f'] ?? 'open');
    $isOpen = fn($b) => !isset($st[$b['id']]) && ($b['kind'] ?? '') !== 'DOC' && !(($b['kind'] ?? '') === 'SIB' && ($b['mandatory'] ?? null) === false);
    $show = array_filter($all, fn($b) => $f === 'all' ? true : ($f === 'done' ? isset($st[$b['id']]) : $isOpen($b)));
    usort($show, fn($x, $y) => strcmp((string)($y['date'] ?? ''), (string)($x['date'] ?? '')));
    $cnt = ['open' => count(array_filter($all, $isOpen)), 'done' => count($st), 'all' => count($all)];
    $h .= '<nav class="ahq-filter">';
    foreach (['open' => 'Do sprawdzenia', 'done' => 'Załatwione', 'all' => 'Wszystkie'] as $k => $v) $h .= '<a class="' . ($k === $f ? 'on' : '') . '" href="' . esc_url(add_query_arg(['ah' => 'bul', 'ac' => $a['id'], 'f' => $k], $page)) . '">' . esc_html($v) . ' (' . $cnt[$k] . ')</a>';
    $h .= '</nav>';
    if (!$show) $h .= '<div class="ahq-card"><p class="ok" style="margin:0">✓ Nic tu nie ma.</p></div>';
    $today = ah_today_day();
    foreach (array_slice($show, 0, 150) as $b) {
        $bid = (string)$b['id'];
        $x = $st[$bid] ?? null;
        $imp = in_array($b['kind'] ?? '', ['AD', 'ASB'], true) || !empty($b['mandatory']);
        $chip = $x ? ['DONE' => ['Wykonany', '#2E7D32'], 'NA' => ['Nie dotyczy', '#6B7686']][$x['status']] ?? ['?', '#6B7686'] : [($imp ? 'Obowiązkowy' : 'Do sprawdzenia'), $imp ? '#C62828' : '#1E56AE'];
        $sid = 'b-' . substr(md5($bid), 0, 10);
        $h .= '<details class="ahq-det" id="' . $sid . '"><summary><div class="t"><b><span class="ahd-kind' . ($imp ? ' imp' : '') . '" style="margin-right:6px">' . esc_html($b['kind'] ?? '') . '</span>' . esc_html($b['title'] ?? $bid) . '</b>'
            . '<small>' . esc_html(trim(($b['date'] ?? '') . ' · ' . $bid . (!empty($b['own']) ? ' · własny' : ''), ' ·')) . ($x ? ' · ' . esc_html(ah_day_str((int)$x['epochDay'])) : '') . '</small></div><span class="ahq-st" style="background:' . $chip[1] . '">' . esc_html($chip[0]) . '</span></summary><div class="in">'
            . (!empty($b['url']) ? '<p style="margin:10px 0 0"><a href="' . esc_url($b['url']) . '" target="_blank" rel="noopener">Otwórz dokument ↗</a></p>' : '')
            . ($x && !empty($x['note']) ? '<p class="muted">Uwagi: ' . esc_html($x['note']) . '</p>' : '')
            . ($x
                ? ah_app_form($uid, $a, 'bstatus', '<input type="hidden" name="bid" value="' . esc_attr($bid) . '"><input type="hidden" name="status" value=""><button class="ahq-btn g" type="submit">Cofnij status</button>', $sid)
                : ah_app_form($uid, $a, 'bstatus', '<input type="hidden" name="bid" value="' . esc_attr($bid) . '"><label>Data<input type="date" name="date" value="' . esc_attr(ah_app_ymd($today)) . '"></label><label>Nalot (h)<input type="number" step="0.1" min="0" name="hours"></label><label class="w">Uwagi<input name="note" maxlength="600"></label>'
                    . '<button class="ahq-btn" type="submit" name="status" value="DONE">Wykonany</button><button class="ahq-btn g" type="submit" name="status" value="NA">Nie dotyczy</button>', $sid))
            . '</div></details>';
    }
    if (count($show) > 150) $h .= '<p class="muted">… i jeszcze ' . (count($show) - 150) . ' – zawęź listę filtrem.</p>';
    return $h;
}
