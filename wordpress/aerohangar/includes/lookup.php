<?php
/**
 * Registration lookup for the „Dodaj / Edytuj samolot” form: after typing the registration, the page searches the
 * internet and PROPOSES the aircraft data (type, serial number, year, engine) with the sources – the person checks it
 * and clicks „Zastosuj”; nothing is saved without that.
 * Sources: adsbdb.com (free aircraft database, mostly aircraft seen on ADS-B) and – when the administrator entered a
 * Gemini API key in the AeroHangar settings – Google search through Gemini, pointed first at the Flightradar24 and
 * JetPhotos pages of the registration (as Google sees them – no scraping of those sites), then registers, clubs, sales.
 * Only facts (type, serial, year, engine) are taken – never photos or owner data.
 * Results are cached per registration (30 days); each account may run 30 lookups a day.
 */
defined('ABSPATH') || exit;

/** „SPRITE” → „SP-RITE”: the dash after the country prefix, when it was left out. */
function ah_reg_normalize(string $reg): string
{
    $r = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $reg));
    if ($r === '' || str_contains($r, '-') || strlen($r) < 4) return $r;
    $two = ['SP', 'OK', 'OM', 'OE', 'HA', 'YR', 'LZ', 'LY', 'YL', 'ES', 'OH', 'OY', 'LN', 'SE', 'TF', 'EI', 'PH', 'OO', 'LX', 'HB', 'EC', 'CS', 'SX', 'TC', 'UR', 'EW', 'RA', '9A', 'S5', 'E7', 'YU', '4O', 'Z3', 'ZA', 'ER', 'VH', 'ZK', 'ZS', 'VT', 'JA'];
    $one = ['D', 'F', 'G', 'I', 'C', 'B', 'M'];
    if (in_array(substr($r, 0, 2), $two, true)) return substr($r, 0, 2) . '-' . substr($r, 2);
    if (in_array($r[0], $one, true) && !preg_match('/^N/', $r)) return $r[0] . '-' . substr($r, 1);
    return $r;
}

function ah_lookup_claude_key(): string
{
    return trim((string)(ah_settings()['claudeKey'] ?? ''));
}

/** Search through Claude (Anthropic API, web search tool). Returns [json-array|null, sources, error]. */
function ah_lookup_claude(string $key, string $prompt): array
{
    $r = wp_remote_post('https://api.anthropic.com/v1/messages', [
        'timeout' => 60,
        'headers' => ['content-type' => 'application/json', 'x-api-key' => $key, 'anthropic-version' => '2023-06-01'],
        'body' => wp_json_encode([
            'model' => (string)(ah_settings()['claudeModel'] ?? '') ?: 'claude-haiku-5-5',
            'max_tokens' => 1024,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 4]],
        ]),
    ]);
    if (is_wp_error($r)) return [null, [], 'Brak połączenia z Claude: ' . $r->get_error_message()];
    $code = (int)wp_remote_retrieve_response_code($r);
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if ($code !== 200) return [null, [], 'Claude ' . $code . ': ' . mb_substr((string)($j['error']['message'] ?? 'błąd'), 0, 200)];
    $text = '';
    $src = [];
    foreach ((array)($j['content'] ?? []) as $b) {
        if (($b['type'] ?? '') === 'text') {
            $text .= (string)($b['text'] ?? '');
            foreach ((array)($b['citations'] ?? []) as $c) if (!empty($c['url'])) $src[$c['url']] = (string)($c['title'] ?? $c['url']);
        }
        if (($b['type'] ?? '') === 'web_search_tool_result' && is_array($b['content'] ?? null) && !isset($b['content']['type'])) {
            foreach ($b['content'] as $res) if (!empty($res['url']) && count($src) < 8) $src[$res['url']] = $src[$res['url']] ?? (string)($res['title'] ?? $res['url']);
        }
    }
    $g = null;
    if (preg_match('/\{[^{}]*"found"[^{}]*\}/s', $text, $m)) $g = json_decode($m[0], true);
    $sources = [];
    foreach ($src as $u => $t) $sources[] = ['title' => $t, 'url' => $u];
    return [is_array($g) ? $g : null, array_slice($sources, 0, 6), is_array($g) ? '' : 'Claude odpowiedział bez danych w formacie JSON.'];
}

function ah_lookup_gemini_key(): string
{
    $k = (string)(ah_settings()['geminiKey'] ?? '');
    if ($k === '' && function_exists('plb_settings')) $k = (string)(plb_settings()['gemini_key'] ?? '');   // Pilot Logbook's key
    return trim($k);
}

/** Catalogue type id that best matches a manufacturer + model text ('' when nothing is close). */
function ah_lookup_match_type(string $text, array $types): array
{
    $norm = fn($s) => array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower(remove_accents($s))), fn($w) => $w !== '' && !in_array($w, ['aero', 'aircraft', 'the', 'sro', 'ltd', 'gmbh', 'inc'], true)));
    $want = $norm($text);
    if (!$want) return ['', ''];
    $best = ['', '', 0.0];
    foreach ($types as $id => $t) {
        $have = $norm((string)($t['name'] ?? ''));
        if (!$have) continue;
        $hit = count(array_intersect($have, $want));
        $score = $hit / max(count($have), 1) + ($hit ? 0.01 * $hit : 0);
        if ($score > $best[2]) $best = [(string)$id, (string)($t['name'] ?? ''), $score];
    }
    return $best[2] >= 0.5 ? [$best[0], $best[1]] : ['', ''];
}

function ah_lookup_reg(string $reg): array
{
    $reg = ah_reg_normalize($reg);
    $out = ['reg' => $reg, 'found' => false, 'manufacturer' => '', 'model' => '', 'serial' => '', 'year' => null, 'engine' => '', 'sources' => [], 'ai' => ah_lookup_gemini_key() !== '' || ah_lookup_claude_key() !== ''];
    if (strlen($reg) < 3) return $out;
    $ck = 'ah_lk2_' . md5($reg . '|' . ($out['ai'] ? 1 : 0));
    $c = get_transient($ck);
    if (is_array($c)) return $c;
    $ua = ['timeout' => 8, 'user-agent' => 'AeroHangar/' . AEROHANGAR_VERSION . ' (' . home_url('/') . ')'];

    // 1) adsbdb.com
    $r = wp_remote_get('https://api.adsbdb.com/v0/aircraft/' . rawurlencode($reg), $ua);
    if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) {
        $a = json_decode(wp_remote_retrieve_body($r), true)['response']['aircraft'] ?? null;
        if (is_array($a)) {
            $out['manufacturer'] = (string)($a['manufacturer'] ?? '');
            $out['model'] = (string)($a['type'] ?? '');
            $out['found'] = $out['model'] !== '';
            $out['sources'][] = ['title' => 'adsbdb.com', 'url' => 'https://www.adsbdb.com/aircraft/' . rawurlencode($reg)];
        }
    }

    // 2) Claude (Anthropic) web search – when a Claude key is set; otherwise Google search through Gemini
    $ckey = ah_lookup_claude_key();
    $key = $ckey !== '' ? '' : ah_lookup_gemini_key();
    if ($ckey !== '') {
        $prompt = "Wyszukaj w internecie publiczne informacje o statku powietrznym o znakach rejestracyjnych $reg. "
            . "Sprawdź strony Flightradar24 (flightradar24.com/data/aircraft/" . strtolower($reg) . ") i JetPhotos (jetphotos.com/registration/$reg – opisy zdjęć podają typ i numer seryjny), "
            . "potem rejestry lotnicze, strony aeroklubów, szkół, producentów i ogłoszenia sprzedaży. Podaj tylko fakty potwierdzone w źródłach; czego nie jesteś pewien – zostaw puste. Nie podawaj danych właściciela. "
            . 'Na końcu odpowiedzi podaj jeden obiekt JSON: {"found":true/false,"manufacturer":"","model":"","serial":"","year":null,"engine":""}';
        [$g, $srcs, $err] = ah_lookup_claude($ckey, $prompt);
        if ($err !== '') $out['aiError'] = $err;
        if (is_array($g) && filter_var($g['found'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            foreach (['manufacturer', 'model', 'serial', 'engine'] as $f) {
                $v = trim(sanitize_text_field((string)($g[$f] ?? '')));
                if ($v !== '' && ($out[$f] === '' || $f !== 'model' || !$out['found'])) $out[$f] = mb_substr($v, 0, 80);
            }
            $y = (int)($g['year'] ?? 0);
            if ($y >= 1900 && $y <= (int)gmdate('Y')) $out['year'] = $y;
            $out['found'] = $out['found'] || $out['model'] !== '' || $out['serial'] !== '';
        }
        foreach ($srcs as $s1) if (count($out['sources']) < 6) $out['sources'][] = $s1;
    }
    if ($key !== '') {
        $prompt = "Wyszukaj w internecie publiczne informacje o statku powietrznym o znakach rejestracyjnych $reg. "
            . "Sprawdź w pierwszej kolejności strony Flightradar24 (flightradar24.com/data/aircraft/" . strtolower($reg) . ") i JetPhotos "
            . "(jetphotos.com/registration/$reg – opisy zdjęć podają typ i numer seryjny), potem rejestry lotnicze, strony aeroklubów, szkół, producentów i ogłoszenia sprzedaży. "
            . "Podaj tylko fakty potwierdzone w źródłach; czego nie jesteś pewien – zostaw puste. Nie podawaj danych właściciela. "
            . 'Odpowiedz WYŁĄCZNIE jednym obiektem JSON: {"found":true/false,"manufacturer":"","model":"","serial":"","year":null,"engine":""}';
        // newest model first; if Google retired one, the next is tried
        $models = array_values(array_unique(array_filter([(string)(ah_settings()['geminiModel'] ?? ''), 'gemini-flash-latest', 'gemini-2.5-flash', 'gemini-2.0-flash'])));
        $body = wp_json_encode(['contents' => [['parts' => [['text' => $prompt]]]], 'tools' => [['google_search' => new stdClass()]], 'generationConfig' => ['temperature' => 0.1]]);
        $j = null;
        foreach ($models as $model) {
            $r = wp_remote_post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', [
                'timeout' => 45, 'headers' => ['Content-Type' => 'application/json', 'x-goog-api-key' => $key], 'body' => $body]);
            if (is_wp_error($r)) { $out['aiError'] = 'Brak połączenia z Gemini: ' . $r->get_error_message(); break; }
            $code = (int)wp_remote_retrieve_response_code($r);
            $resp = json_decode(wp_remote_retrieve_body($r), true);
            if ($code === 200) { $j = $resp; $out['aiModel'] = $model; unset($out['aiError']); break; }
            $out['aiError'] = 'Gemini ' . $code . ': ' . mb_substr((string)($resp['error']['message'] ?? 'błąd'), 0, 200);
            if ($code !== 404) break;   // wrong key, no quota… – another model will not help
        }
        if (is_array($j)) {
            $cand = $j['candidates'][0] ?? [];
            $text = implode('', array_map(fn($p) => (string)($p['text'] ?? ''), (array)($cand['content']['parts'] ?? [])));
            $g = null;
            if (preg_match('/\{.*\}/s', $text, $m)) $g = json_decode($m[0], true);
            if (!is_array($g) && $text !== '') $out['aiError'] = 'Gemini odpowiedział bez danych w formacie JSON.';
            if (is_array($g) && filter_var($g['found'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                foreach (['manufacturer', 'model', 'serial', 'engine'] as $f) {
                    $v = trim(sanitize_text_field((string)($g[$f] ?? '')));
                    if ($v !== '' && ($out[$f] === '' || $f !== 'model' || !$out['found'])) $out[$f] = mb_substr($v, 0, 80);
                }
                $y = (int)($g['year'] ?? 0);
                if ($y >= 1900 && $y <= (int)gmdate('Y')) $out['year'] = $y;
                $out['found'] = $out['found'] || $out['model'] !== '' || $out['serial'] !== '';
            }
            foreach ((array)($cand['groundingMetadata']['groundingChunks'] ?? []) as $ch) {
                $u = (string)($ch['web']['uri'] ?? '');
                if ($u !== '' && count($out['sources']) < 6) $out['sources'][] = ['title' => (string)($ch['web']['title'] ?? $u), 'url' => $u];
            }
        }
    }
    [$out['typeId'], $out['typeName']] = ah_lookup_match_type(trim($out['manufacturer'] . ' ' . $out['model']), ah_mx_catalog([])['types']);
    if (empty($out['aiError'])) set_transient($ck, $out, $out['found'] ? 30 * DAY_IN_SECONDS : 6 * HOUR_IN_SECONDS);   // errors are not remembered
    if (!empty($out['aiError']) && !current_user_can('manage_options')) $out['aiError'] = 'Wyszukiwarka chwilowo nie działa.';
    return $out;
}

add_action('wp_ajax_ah_lookup_reg', function () {
    check_ajax_referer('ah_lookup', 'n');
    $uid = get_current_user_id();
    $k = 'ah_lk_n_' . $uid . '_' . gmdate('Ymd');
    if ((int)get_transient($k) >= 30) wp_send_json_error(['msg' => 'Dzienny limit wyszukiwań wyczerpany – spróbuj jutro.']);
    set_transient($k, (int)get_transient($k) + 1, DAY_IN_SECONDS);
    wp_send_json_success(ah_lookup_reg(sanitize_text_field(wp_unslash((string)($_POST['reg'] ?? '')))));
});

/** The box under the registration field + the script (form „Dodaj / Edytuj samolot”). */
function ah_lookup_form_js(): string
{
    $cfg = wp_json_encode(['ajax' => admin_url('admin-ajax.php'), 'n' => wp_create_nonce('ah_lookup')]);
    return '<div id="ahx-look" class="ahx-wide" hidden></div><style>#ahx-look{border:1px solid #9DB7DE;background:#F4F8FE;border-radius:12px;padding:12px 14px}#ahx-look h4{margin:0 0 6px;color:#0B2A5B}#ahx-look table{border-collapse:collapse;margin:6px 0}#ahx-look td{padding:3px 12px 3px 0}#ahx-look td:first-child{color:#55606F}#ahx-look .src{font-size:.85em;color:#55606F}#ahx-look .src a{color:#1E56AE}#ahx-look .btns{display:flex;gap:8px;margin-top:8px;flex-wrap:wrap}</style>'
        . '<script>(function(){var C=' . $cfg . ',f=document.querySelector(".ahx-form"),reg=f&&f.querySelector("input[name=reg]"),box=document.getElementById("ahx-look");if(!reg||!box)return;var last="",busy=false;'
        . 'function esc(s){return String(s==null?"":s).replace(/[&<>"]/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;","\\"":"&quot;"}[c]})}'
        . 'var P2=["SP","OK","OM","OE","HA","YR","LZ","LY","YL","ES","OH","OY","LN","SE","TF","EI","PH","OO","LX","HB","EC","CS","SX","TC","UR","EW","RA","9A","S5","E7","YU","4O","Z3","ZA","ER","VH","ZK","ZS","VT","JA"],P1=["D","F","G","I","C","B","M"];'
        . 'function norm(x){x=x.toUpperCase().replace(/[^A-Z0-9-]/g,"");if(x.indexOf("-")<0&&x.length>=4){if(P2.indexOf(x.slice(0,2))>=0)return x.slice(0,2)+"-"+x.slice(2);if(P1.indexOf(x[0])>=0)return x[0]+"-"+x.slice(1)}return x}'
        . 'reg.addEventListener("blur",function(){var n=norm(reg.value);if(n!==reg.value)reg.value=n});'
        . 'function run(force){reg.value=norm(reg.value);var v=reg.value.trim();if(v.length<4||busy||(!force&&v===last))return;last=v;busy=true;box.hidden=false;box.innerHTML="<p>🔍 Szukam danych samolotu "+esc(v)+" w internecie…</p>";'
        . 'var b=new FormData();b.append("action","ah_lookup_reg");b.append("n",C.n);b.append("reg",v);fetch(C.ajax,{method:"POST",body:b,credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){busy=false;if(!j.success){box.innerHTML="<p>"+esc(j.data&&j.data.msg||"Nie udało się wyszukać.")+"</p>";return}var d=j.data;'
        . 'if(!d.found){box.innerHTML="<p>Nie znalazłem w internecie danych samolotu <b>"+esc(v)+"</b>. Wpisz je ręcznie."+(d.aiError?" <small style=\\"color:#B3261E\\">("+esc(d.aiError)+")</small>":"")+(d.ai?"":" <small>(wyszukiwanie w internecie wymaga klucza Claude albo Gemini w ustawieniach AeroHangar)</small>")+"</p><p class=src>Sprawdź sam: <a href=\"https://www.flightradar24.com/data/aircraft/"+encodeURIComponent(v.toLowerCase())+"\" target=_blank rel=noopener>Flightradar24 ↗</a> · <a href=\"https://www.jetphotos.com/registration/"+encodeURIComponent(v)+"\" target=_blank rel=noopener>JetPhotos ↗</a></p>";return}'
        . 'var rows=[["Typ",(d.manufacturer+" "+d.model).trim()],["Typ w AeroHangar",d.typeName||"– nie dopasowano, wybierz z listy –"],["Numer seryjny",d.serial],["Rok produkcji",d.year],["Silnik",d.engine]].filter(function(r){return r[1]});'
        . 'box.innerHTML="<h4>Propozycja danych dla "+esc(v)+"</h4><table>"+rows.map(function(r){return"<tr><td>"+esc(r[0])+"</td><td><b>"+esc(r[1])+"</b></td></tr>"}).join("")+"</table>"+(d.sources.length?"<div class=src>Źródła: "+d.sources.map(function(s){return"<a href=\\""+esc(s.url)+"\\" target=_blank rel=noopener>"+esc(s.title)+"</a>"}).join(" · ")+"</div>":"")+"<p class=src>Sprawdź dane – wyszukiwarka może się pomylić. Zobacz sam: <a href=\"https://www.flightradar24.com/data/aircraft/"+encodeURIComponent(v.toLowerCase())+"\" target=_blank rel=noopener>Flightradar24 ↗</a> · <a href=\"https://www.jetphotos.com/registration/"+encodeURIComponent(v)+"\" target=_blank rel=noopener>JetPhotos ↗</a></p><div class=btns><button type=button class=cna-btn data-a=ok style=\\"border:0;cursor:pointer\\">Zastosuj</button><button type=button data-a=no style=\\"background:#fff;border:1px solid #B8C3D3;border-radius:999px;padding:8px 14px;cursor:pointer\\">Odrzuć</button></div>";'
        . 'box.querySelector("[data-a=ok]").onclick=function(){function set(n,val){var e=f.querySelector("[name="+n+"]");if(e&&val!==null&&val!==""&&val!==undefined)e.value=val}if(d.typeId)set("type",d.typeId);set("serial",d.serial);set("year",d.year);box.innerHTML="<p>✓ Dane wstawione do formularza – sprawdź i zapisz.</p>"};box.querySelector("[data-a=no]").onclick=function(){box.hidden=true}})'
        . '.catch(function(){busy=false;box.innerHTML="<p>Nie udało się wyszukać – spróbuj ponownie.</p>"})}'
        . 'reg.addEventListener("change",function(){run(false)});var bt=document.createElement("button");bt.type="button";bt.textContent="🔍 Szukaj danych w internecie";bt.style.cssText="margin-top:6px;background:#fff;border:1px solid #1E56AE;color:#1E56AE;border-radius:999px;padding:6px 12px;cursor:pointer;font-weight:700;align-self:flex-start";reg.parentNode.appendChild(bt);bt.onclick=function(){run(true)};'
        . 'reg.closest(".ahx-f").after(box)})();</script>';
}
