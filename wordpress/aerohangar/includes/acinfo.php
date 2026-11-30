<?php
/**
 * Karta samolotu on the account page – basic data like in the app: photo, aircraft data, the most important speeds
 * (kt / km/h) and the link to the latest flights on Flightradar24.
 * Photo: the owner's own photo (uploaded when adding / editing the aircraft, kept in WordPress media) or, when there is
 * none, a public photo of that registration from Planespotters.net (with the photographer's credit and link, as their
 * terms ask). Speeds: the type's speeds with the owner's corrections from the app (aircraft.speedOverrides).
 */
defined('ABSPATH') || exit;

/** Own photo (attachment id) per aircraft id. */
function ah_ac_photo_id(int $uid, string $aid): int
{
    $m = get_user_meta($uid, 'aerohangar_ac_photos', true);
    return is_array($m) ? (int)($m[$aid] ?? 0) : 0;
}

/** Saves an uploaded photo for an aircraft; returns true or WP_Error. */
function ah_ac_photo_save(int $uid, string $aid, string $field = 'photo')
{
    if (empty($_FILES[$field]['name'])) return true;
    if (!empty($_FILES[$field]['error'])) return new WP_Error('photo', 'Nie udało się wysłać zdjęcia.');
    if ((int)$_FILES[$field]['size'] > 2 * MB_IN_BYTES) return new WP_Error('photo', 'Zdjęcie jest za duże (najwyżej 2 MB).');
    $ft = wp_check_filetype_and_ext($_FILES[$field]['tmp_name'], $_FILES[$field]['name']);
    if (!in_array($ft['type'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) return new WP_Error('photo', 'Zdjęcie musi być w formacie JPG, PNG albo WEBP.');
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $id = media_handle_upload($field, 0, ['post_author' => $uid, 'post_title' => 'AeroHangar – zdjęcie samolotu']);
    if (is_wp_error($id)) return new WP_Error('photo', 'Nie udało się zapisać zdjęcia.');
    return ah_ac_photo_set($uid, $aid, (int)$id);
}

/** Photo from a link (https, JPG/PNG/WEBP, up to 2 MB) – downloaded once and kept in WordPress media. */
function ah_ac_photo_from_url(int $uid, string $aid, string $url)
{
    $url = esc_url_raw(trim($url), ['https', 'http']);
    if ($url === '' || !wp_http_validate_url($url)) return new WP_Error('photo', 'Link do zdjęcia jest nieprawidłowy.');
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $tmp = download_url($url, 20);
    if (is_wp_error($tmp)) return new WP_Error('photo', 'Nie udało się pobrać zdjęcia z tego linku.');
    if (filesize($tmp) > 2 * MB_IN_BYTES) { @unlink($tmp); return new WP_Error('photo', 'Zdjęcie z linku jest za duże (najwyżej 2 MB).'); }
    $mime = (string)wp_get_image_mime($tmp);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? '';
    if ($ext === '') { @unlink($tmp); return new WP_Error('photo', 'Pod tym linkiem nie ma zdjęcia JPG, PNG ani WEBP.'); }
    $id = media_handle_sideload(['name' => 'samolot-' . sanitize_file_name($aid) . '.' . $ext, 'tmp_name' => $tmp], 0, 'AeroHangar – zdjęcie samolotu', ['post_author' => $uid]);
    if (is_wp_error($id)) { @unlink($tmp); return new WP_Error('photo', 'Nie udało się zapisać zdjęcia.'); }
    return ah_ac_photo_set($uid, $aid, (int)$id);
}

function ah_ac_photo_set(int $uid, string $aid, int $id)
{
    $m = get_user_meta($uid, 'aerohangar_ac_photos', true);
    $m = is_array($m) ? $m : [];
    if (!empty($m[$aid]) && (int)get_post_field('post_author', (int)$m[$aid]) === $uid) wp_delete_attachment((int)$m[$aid], true);
    $m[$aid] = (int)$id;
    update_user_meta($uid, 'aerohangar_ac_photos', $m);
    return true;
}

/** Author / source shown under the own photo (optional). */
function ah_ac_photo_credit(int $uid, string $aid, ?string $set = null): string
{
    $m = get_user_meta($uid, 'aerohangar_ac_photo_credit', true);
    $m = is_array($m) ? $m : [];
    if ($set !== null) {
        $set = mb_substr(sanitize_text_field($set), 0, 120);
        if ($set === '') unset($m[$aid]); else $m[$aid] = $set;
        update_user_meta($uid, 'aerohangar_ac_photo_credit', $m);
    }
    return (string)($m[$aid] ?? '');
}

function ah_ac_photo_remove(int $uid, string $aid): void
{
    $m = get_user_meta($uid, 'aerohangar_ac_photos', true);
    if (!is_array($m) || empty($m[$aid])) return;
    if ((int)get_post_field('post_author', (int)$m[$aid]) === $uid) wp_delete_attachment((int)$m[$aid], true);
    unset($m[$aid]);
    update_user_meta($uid, 'aerohangar_ac_photos', $m);
}

/** Public photo of a registration from Planespotters.net (cached a week; null when there is none). */
function ah_planespotters(string $reg): ?array
{
    $reg = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $reg));
    if ($reg === '') return null;
    $k = 'ah_ps_' . md5($reg);
    $c = get_transient($k);
    if (is_array($c)) return $c['src'] ? $c : null;
    $r = wp_remote_get('https://api.planespotters.net/pub/photos/reg/' . rawurlencode($reg), ['timeout' => 6, 'user-agent' => 'AeroHangar/' . AEROHANGAR_VERSION . ' (' . home_url('/') . ')']);
    $out = ['src' => '', 'link' => '', 'by' => ''];
    if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) {
        $j = json_decode(wp_remote_retrieve_body($r), true);
        $p = $j['photos'][0] ?? null;
        if (is_array($p) && !empty($p['thumbnail_large']['src'])) {
            $out = ['src' => (string)$p['thumbnail_large']['src'], 'link' => (string)($p['link'] ?? ''), 'by' => (string)($p['photographer'] ?? '')];
        }
    }
    set_transient($k, $out, is_wp_error($r) ? HOUR_IN_SECONDS : WEEK_IN_SECONDS);
    return $out['src'] ? $out : null;
}

/**
 * Example photo of the aircraft TYPE from Wikipedia (when there is no photo of this registration).
 * Tries the full type name, then shorter ones ("BRM Aero Bristell B23" → "BRM Aero Bristell"); a result counts only
 * when its article title shares a real word with the type name and it has a picture. Cached for a month.
 */
function ah_type_photo(string $name): ?array
{
    $name = trim($name);
    if ($name === '') return null;
    $k = 'ah_tp_' . md5($name);
    $c = get_transient($k);
    if (is_array($c)) return $c['src'] ? $c : null;
    $words = preg_split('/\s+/u', $name);
    $key = array_filter(array_map('mb_strtolower', $words), fn($w) => mb_strlen($w) >= 4 && !preg_match('/^\d/', $w));
    $out = ['src' => '', 'link' => '', 'title' => ''];
    $failed = false;
    for ($n = count($words); $n >= 2 && !$out['src']; $n--) {
        $q = implode(' ', array_slice($words, 0, $n));
        $r = wp_remote_get('https://en.wikipedia.org/w/api.php?action=query&generator=search&gsrlimit=1&prop=pageimages|info&inprop=url&piprop=thumbnail&pithumbsize=900&format=json&gsrsearch=' . rawurlencode($q),
            ['timeout' => 6, 'user-agent' => 'AeroHangar/' . AEROHANGAR_VERSION . ' (' . home_url('/') . ')']);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) { $failed = true; break; }
        $p = array_values((array)(json_decode(wp_remote_retrieve_body($r), true)['query']['pages'] ?? []))[0] ?? null;
        if (!is_array($p) || empty($p['thumbnail']['source'])) continue;
        $t = mb_strtolower((string)($p['title'] ?? ''));
        if (str_starts_with($t, 'list of')) continue;
        $hit = false;
        foreach ($key as $w) if (mb_strpos($t, $w) !== false) $hit = true;
        if ($hit) $out = ['src' => (string)$p['thumbnail']['source'], 'link' => (string)($p['fullurl'] ?? ''), 'title' => (string)$p['title']];
    }
    set_transient($k, $out, $failed ? HOUR_IN_SECONDS : MONTH_IN_SECONDS);
    return $out['src'] ? $out : null;
}

/** Speed in both units: [kmh, kt]. */
function ah_speed_units(float $v, string $unit): array
{
    if ($unit === 'kt') return [$v * 1.852, $v];
    if ($unit === 'mph') return [$v * 1.609344, $v * 1.609344 / 1.852];
    return [$v, $v / 1.852];
}

function ah_ac_info_html(int $uid, array $a, ?array $type, ?array $eng, string $page, string $nextHtml = ''): string
{
    $reg = (string)($a['registration'] ?? '');
    $aid = (string)($a['id'] ?? '');
    // photo
    $photo = '';
    $pid = ah_ac_photo_id($uid, $aid);
    if ($pid && ($src = wp_get_attachment_image_url($pid, 'large'))) {
        $cr = ah_ac_photo_credit($uid, $aid);
        $photo = '<div class="ahi-photo"><img src="' . esc_url($src) . '" alt="' . esc_attr($reg) . '" loading="lazy">' . ($cr !== '' ? '<small>© ' . esc_html($cr) . '</small>' : '') . '</div>';
    } elseif ($ps = ah_planespotters($reg)) {
        $photo = '<div class="ahi-photo"><a href="' . esc_url($ps['link']) . '" target="_blank" rel="noopener"><img src="' . esc_url($ps['src']) . '" alt="' . esc_attr($reg) . '" loading="lazy"></a>'
            . '<small>© ' . esc_html($ps['by'] ?: 'Planespotters.net') . ' · <a href="' . esc_url($ps['link']) . '" target="_blank" rel="noopener">Planespotters.net</a></small></div>';
    } elseif ($wp = ah_type_photo((string)($type['name'] ?? ''))) {
        $photo = '<div class="ahi-photo"><a href="' . esc_url($wp['link']) . '" target="_blank" rel="noopener"><img src="' . esc_url($wp['src']) . '" alt="' . esc_attr($type['name'] ?? '') . '" loading="lazy"></a>'
            . '<small>Zdjęcie poglądowe typu ' . esc_html($wp['title']) . ' · <a href="' . esc_url($wp['link']) . '" target="_blank" rel="noopener">Wikipedia / Wikimedia Commons</a> · <a href="' . esc_url(add_query_arg(['ah' => 'add', 'edit' => $aid], $page)) . '">dodaj własne</a></small></div>';
    } else {
        $photo = '<a class="ahi-photo ahi-nophoto" href="' . esc_url(add_query_arg(['ah' => 'add', 'edit' => $aid], $page)) . '"><span>✈</span>Dodaj zdjęcie samolotu</a>';
    }
    // data
    $rows = [
        'Rejestracja' => $reg,
        'Typ' => (string)($type['name'] ?? ($a['typeId'] ?? '')),
        'Kategoria' => ($type['category'] ?? '') === 'EASA' ? 'EASA' : 'UL / LSA',
        'TCDS' => (string)($type['tcds'] ?? ''),
        'Numer seryjny' => (string)($a['serial'] ?? ''),
        'Rok produkcji' => !empty($a['yearBuilt']) ? (string)$a['yearBuilt'] : '',
        'Silnik' => (string)($eng['name'] ?? ''),
        'S/N silnika' => (string)($a['engineSerial'] ?? ''),
        'Nalot' => ah_fmt_h((float)($a['hours'] ?? 0)) . ' h',
    ];
    $tbl = '';
    foreach ($rows as $k => $v) if ($v !== '') $tbl .= '<tr><th>' . esc_html($k) . '</th><td>' . esc_html($v) . '</td></tr>';
    $data = '<div class="ahp-card ahi-data">' . $photo . '<h3>Dane samolotu</h3><table class="ahi-tbl">' . $tbl . '</table>'
        . '<p><a class="ahd-btn" href="' . esc_url(add_query_arg(['ah' => 'add', 'edit' => $aid], $page)) . '">✎ Edytuj dane i zdjęcie</a></p></div>';

    // speeds
    $ov = (array)($a['speedOverrides'] ?? []);
    $tiles = '';
    foreach ((array)($type['speeds'] ?? []) as $sp) {
        if (!is_array($sp) || !isset($sp['key'])) continue;
        $key = (string)$sp['key'];
        $val = isset($ov[$key]) && is_numeric($ov[$key]) ? (float)$ov[$key] : (isset($sp['value']) && is_numeric($sp['value']) ? (float)$sp['value'] : null);
        if ($val === null || $val <= 0) continue;
        [$kmh, $kt] = ah_speed_units($val, (string)($sp['unit'] ?? 'kmh'));
        $desc = trim(preg_replace('/^' . preg_quote($key, '/') . '\s*/u', '', ah_l10n($sp['label'] ?? '')));
        $zone = (string)($sp['zone'] ?? '');
        $cls = $zone === 'red' ? 'red' : ($zone === 'approach' ? 'app' : '');
        $tiles .= '<div class="ahi-sp ' . $cls . '"><b>' . esc_html($key) . (isset($ov[$key]) ? ' <span title="Twoja wartość z aplikacji">✎</span>' : '') . '</b>'
            . '<div class="v" data-kmh="' . round($kmh) . '" data-kt="' . round($kt) . '"><span>' . round($kmh) . '</span><small>km/h</small></div>'
            . '<div class="o">' . round($kt) . ' kt</div><div class="d">' . esc_html($desc) . '</div></div>';
    }
    $speeds = $tiles === '' ? '' : '<div class="ahp-card ahi-speeds"><div class="ahi-sph"><h3>Najważniejsze prędkości (IAS)</h3>'
        . '<div class="ahi-unit" role="group" aria-label="Jednostka"><button type="button" data-u="kt">kt</button><button type="button" data-u="kmh" class="on">km/h</button></div></div>'
        . '<div class="ahi-spg">' . $tiles . '</div><p class="muted">Wiążąca jest zawsze AFM Twojego samolotu.' . ($ov ? ' Wartości ✎ poprawiłeś w aplikacji.' : '') . '</p></div>';

    // Flightradar24
    $fr = 'https://www.flightradar24.com/data/aircraft/' . rawurlencode(strtolower(str_replace(' ', '', $reg)));
    $frh = '<a class="ahp-card ahi-fr" href="' . esc_url($fr) . '" target="_blank" rel="noopener"><span class="ic">🔍</span><span><b>Ostatnie loty (Flightradar24)</b>'
        . '<small>Loty widać tylko, gdy samolot nadaje ADS-B i jest śledzony przez FR24.</small></span><span class="go">↗</span></a>';

    $css = '<style>
.ahi-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.3fr);gap:18px;align-items:start;margin:0 0 20px}.ahi-grid>.ahp-card{margin:0!important}.ahd-hero{margin-bottom:18px!important}.ahd-grid{margin-top:20px!important}
.ahi-photo{margin:-4px -4px 12px;border-radius:6px;overflow:hidden;background:#0E1520;display:block;box-shadow:0 2px 8px rgba(0,0,0,.18)}.ahi-photo small{background:#fff}
.ahi-photo img{display:block;width:100%;height:auto;max-height:none;object-fit:contain;background:#0E1520}
.ahi-photo small{display:block;padding:4px 8px;color:#6B7686;font-size:.78em}
.ahi-nophoto{background:#EEF3FA!important;box-shadow:none!important;aspect-ratio:3/2;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;color:#1E56AE!important;text-decoration:none!important;font-weight:700;border:1px dashed #9DB7DE}
.ahi-nophoto span{font-size:2.2em}
.ahi-tbl{width:100%;border-collapse:collapse;font-size:.95em}.ahi-tbl th{text-align:left;color:#55606F;font-weight:400;padding:6px 8px 6px 0;width:42%;border-bottom:1px solid #EEF1F5}.ahi-tbl td{padding:6px 0;font-weight:700;color:#0B2A5B;border-bottom:1px solid #EEF1F5}
.ahi-sph{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}.ahi-sph h3{margin:0}
.ahi-unit{display:inline-flex;border:1px solid #B8C3D3;border-radius:999px;overflow:hidden}
.ahi-unit button{border:0!important;background:#fff!important;color:#0B2A5B!important;padding:7px 16px!important;font-weight:700;cursor:pointer;border-radius:0!important}
.ahi-unit button.on{background:#DCE7F7!important}
.ahi-spg{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin:12px 0 8px}
.ahi-sp{background:#E8F1FB;border-radius:14px;padding:12px 14px;color:#0B2A5B}
.ahi-sp b{font-size:1.05em}.ahi-sp .v{margin-top:4px}.ahi-sp .v span{font-size:2.1em;font-weight:800;line-height:1}.ahi-sp .v small{margin-left:4px}
.ahi-sp .o{font-size:.9em;margin-top:4px;opacity:.85}.ahi-sp .d{font-size:.85em;margin-top:4px;opacity:.9}
.ahi-sp.app{background:#1E56AE;color:#fff}.ahi-sp.red{background:#C62828;color:#fff}
.ahi-fr{display:flex!important;align-items:center;gap:12px;text-decoration:none!important;color:#0B2A5B!important;margin:0 0 18px;background:#fff!important;border:1px solid #DDE3EB!important;border-radius:18px!important;padding:16px 18px!important;box-shadow:0 3px 10px rgba(11,42,91,.08)}.ahi-fr:hover{border-color:#1E56AE!important}.ahi-row{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:18px;align-items:stretch;margin:0 0 20px}.ahi-row>*{margin:0!important;height:100%;box-sizing:border-box}@media(max-width:820px){.ahi-row{grid-template-columns:1fr}}
.ahi-fr .ic{font-size:1.6em}.ahi-fr b{display:block;font-size:1.1em}.ahi-fr small{color:#55606F}.ahi-fr .go{margin-left:auto;font-size:1.3em}
@media(max-width:820px){.ahi-grid{grid-template-columns:1fr}}
</style>';
    $js = '<script>(function(){document.querySelectorAll(".ahi-unit button").forEach(function(b){b.addEventListener("click",function(){var u=b.dataset.u,card=b.closest(".ahi-speeds");card.querySelectorAll(".ahi-unit button").forEach(function(x){x.classList.toggle("on",x===b)});card.querySelectorAll(".ahi-sp").forEach(function(t){var v=t.querySelector(".v");v.querySelector("span").textContent=v.dataset[u];v.querySelector("small").textContent=u==="kt"?"kt":"km/h";t.querySelector(".o").textContent=(u==="kt"?v.dataset.kmh+" km/h":v.dataset.kt+" kt")});try{localStorage.setItem("ahUnit",u)}catch(e){}})});try{var s=localStorage.getItem("ahUnit");if(s==="kt"){var b=document.querySelector(".ahi-unit button[data-u=kt]");b&&b.click()}}catch(e){}})();</script>';
    // next inspection and the latest flights side by side
    $row = $nextHtml !== '' ? '<div class="ahi-row">' . $nextHtml . $frh . '</div>' : $frh;
    return $css . $row . '<div class="ahi-grid">' . $data . $speeds . '</div>' . $js;
}
