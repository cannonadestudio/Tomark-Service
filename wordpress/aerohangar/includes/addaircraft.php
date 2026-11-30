<?php
/**
 * Adding an aircraft from the browser (account page → Karta → „+ Dodaj samolot”).
 * The aircraft goes into the account's app data (aerohangar_state) as a web change: the phone app gets it on its next
 * sync (pull when the web copy is newer, or merged on top of the phone's upload – see ah_state_web_change).
 * Limit: as many aircraft as the account's plan allows (1 free; administrator / AeroHangar team without limit).
 */
defined('ABSPATH') || exit;

/** How many aircraft this account may have (null = no limit). */
function ah_aircraft_limit(int $uid): ?int
{
    if (user_can($uid, 'manage_options') || user_can($uid, 'aerohangar_view')) return null;
    $m = ah_permissions($uid)['maxAircraft'] ?? null;
    if ($m === null || $m === '') return 1;           // free: one aircraft
    return (int)$m >= 999 ? null : max(1, (int)$m);
}

/** Types for the form: [category => [id => name]], sorted by name. */
function ah_add_types(?array $s): array
{
    $cat = ah_mx_catalog($s ?? []);
    $out = [];
    foreach ($cat['types'] as $id => $t) {
        $c = ($t['category'] ?? '') === 'EASA' ? 'Samoloty EASA' : 'UL / LSA';
        $out[$c][$id] = (string)($t['name'] ?? $id);
    }
    foreach ($out as &$g) asort($g, SORT_NATURAL | SORT_FLAG_CASE);
    ksort($out);
    return $out;
}

function ah_add_aircraft_html(int $uid, string $page): string
{
    $s = ah_state_get($uid);
    $n = count(array_filter((array)($s['aircraft'] ?? []), 'is_array'));
    $lim = ah_aircraft_limit($uid);
    $h = '<div class="ahp-card"><h3>Dodaj samolot</h3>';
    if (isset($_GET['ahadd']) && $_GET['ahadd'] !== 'ok') $h .= '<p class="bad"><b>' . esc_html(sanitize_text_field(wp_unslash((string)($_GET['ahmsg'] ?? 'Nie udało się dodać samolotu.')))) . '</b></p>';
    if ($lim !== null && $n >= $lim) {
        return $h . '<p class="bad"><b>Osiągnięto limit samolotów na koncie (' . $lim . ').</b> Więcej samolotów daje wyższy plan – zobacz ⚙ USTAWIENIA → Moje AeroHangar.</p></div>';
    }
    $opt = '<option value="">– wybierz typ –</option>';
    foreach (ah_add_types($s) as $g => $types) {
        $opt .= '<optgroup label="' . esc_attr($g) . '">';
        foreach ($types as $id => $name) $opt .= '<option value="' . esc_attr($id) . '">' . esc_html($name) . '</option>';
        $opt .= '</optgroup>';
    }
    $f = fn($label, $input) => '<label class="ahx-f"><span>' . $label . '</span>' . $input . '</label>';
    $h .= '<form method="post" class="ahx-form">'
        . '<style>.ahx-form{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px 16px}.ahx-f{display:flex;flex-direction:column;gap:4px;margin:0!important;font-weight:400!important}.ahx-f span{font-weight:700;color:#0B2A5B;font-size:.92em}.ahx-f input,.ahx-f select{width:100%!important;padding:9px 11px!important;border:1px solid #B8C3D3!important;border-radius:10px!important;font-size:1em}.ahx-wide{grid-column:1/-1}.ahx-reg{text-transform:uppercase;font-weight:700;letter-spacing:.04em}</style>'
        . $f('Rejestracja *', '<input class="ahx-reg" name="reg" required maxlength="12" placeholder="np. SP-ABCD" autocomplete="off">')
        . $f('Typ samolotu *', '<select name="type" required>' . $opt . '</select>')
        . $f('Numer seryjny płatowca', '<input name="serial" maxlength="40">')
        . $f('S/N silnika', '<input name="engineSerial" maxlength="40">')
        . $f('Rok produkcji', '<input name="year" type="number" min="1900" max="' . (int)gmdate('Y') . '">')
        . $f('Nalot (h)', '<input name="hours" type="number" min="0" max="100000" step="0.1" inputmode="decimal" placeholder="0">')
        . '<div class="ahx-wide"><p class="muted" style="margin:0 0 8px">Typu nie ma na liście? Dodaj własny typ w aplikacji AeroHangar (Samolot → Typ → Własny typ) – po synchronizacji pojawi się tutaj.'
        . ' Samolot trafi do aplikacji przy najbliższej synchronizacji telefonu.</p>'
        . wp_nonce_field('ah_add_aircraft', 'ah_add_nonce', true, false)
        . '<button type="submit" class="cna-btn" name="ah_add_aircraft" value="1" style="border:0;cursor:pointer">Dodaj samolot</button> '
        . '<a href="' . esc_url(add_query_arg('ah', 'card', $page)) . '" style="margin-left:10px">Anuluj</a></div>'
        . '</form>';
    if ($lim !== null) $h .= '<p class="muted" style="margin-top:10px">Samoloty na koncie: ' . $n . ' z ' . $lim . '.</p>';
    return $h . '</div>';
}

/** Adds the aircraft; returns its id or WP_Error. */
function ah_add_aircraft(int $uid, array $in)
{
    $reg = strtoupper(preg_replace('/\s+/', '', sanitize_text_field((string)($in['reg'] ?? ''))));
    if (!preg_match('/^[A-Z0-9][A-Z0-9-]{1,11}$/', $reg)) return new WP_Error('reg', 'Wpisz rejestrację samolotu (np. SP-ABCD).');
    $s = ah_state_get($uid) ?? [];
    $list = array_filter((array)($s['aircraft'] ?? []), 'is_array');
    foreach ($list as $a) if (strtoupper((string)($a['registration'] ?? '')) === $reg) return new WP_Error('dup', "Samolot $reg jest już na Twoim koncie.");
    $lim = ah_aircraft_limit($uid);
    if ($lim !== null && count($list) >= $lim) return new WP_Error('limit', "Osiągnięto limit samolotów na koncie ($lim).");
    $type = sanitize_text_field((string)($in['type'] ?? ''));
    if (!isset(ah_mx_catalog($s)['types'][$type])) return new WP_Error('type', 'Wybierz typ samolotu z listy.');
    $year = (int)($in['year'] ?? 0);
    $hours = (float)str_replace(',', '.', (string)($in['hours'] ?? '0'));
    $ac = ['id' => wp_generate_uuid4(), 'typeId' => $type, 'registration' => $reg,
        'serial' => ah_clean_str($in['serial'] ?? '', 40), 'engineSerial' => ah_clean_str($in['engineSerial'] ?? '', 40),
        'yearBuilt' => ($year >= 1900 && $year <= (int)gmdate('Y')) ? $year : null,
        'hours' => max(0.0, min(100000.0, round($hours, 1))), 'hoursUpdatedEpochDay' => intdiv(time(), DAY_IN_SECONDS)];
    ah_state_web_change($uid, ['op' => 'aircraft_add', 'aircraftId' => $ac['id'], 'aircraft' => $ac]);
    ah_log('web', "user #$uid added aircraft $reg ($type) in the browser");
    return $ac['id'];
}

add_action('template_redirect', function () {
    if (empty($_POST['ah_add_aircraft']) || !is_user_logged_in()) return;
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash((string)($_POST['ah_add_nonce'] ?? ''))), 'ah_add_aircraft')) return;
    $uid = get_current_user_id();
    if (get_user_meta($uid, 'aerohangar_blocked', true)) return;
    $r = ah_add_aircraft($uid, wp_unslash($_POST));
    $back = function_exists('ah_login_page_url') ? ah_login_page_url() : home_url('/');
    $back = is_wp_error($r)
        ? add_query_arg(['ah' => 'add', 'ahadd' => 'err', 'ahmsg' => rawurlencode($r->get_error_message())], $back)
        : add_query_arg(['ah' => 'card', 'ac' => $r, 'ahadd' => 'ok'], $back);
    wp_safe_redirect($back);
    exit;
}, 5);
