<?php
/**
 * AeroHangar for WordPress – the panel / app API (port of the standalone server's admin/api.php).
 * Reached at /wp-json/aerohangar/v1/api?a=<action>.
 *   panel actions: logged-in WordPress users with the aerohangar capabilities (cookie + X-WP-Nonce)
 *   app actions:   ping, submit, request, event (public, rate-limited)
 *   bot actions:   import, import_contacts (?key=<cron key>, shown in the plugin settings)
 */
defined('ABSPATH') || exit;

function ah_out(int $code, array $data): never
{
    status_header($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** WordPress user → panel role: admin (manage_options or aerohangar_admin), editor (aerohangar_edit), viewer (aerohangar_view). */
/** Panel login: staff always; clients only for the sections the administrator gave them (see backoffice.php). */
function ah_require_login($section = null): array
{
    return ah_panel_user($section);
}

/** REST cookie authentication already verifies the X-WP-Nonce header; without it the user is anonymous. */
function ah_require_csrf(): void
{
}

function ah_http_get(string $url): string
{
    $r = wp_remote_get($url, ['timeout' => 30, 'user-agent' => 'AeroHangar WordPress']);
    return (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) ? (string)wp_remote_retrieve_body($r) : '';
}

function ah_api_dispatch(): void
{
    $action = (string)($_GET['a'] ?? '');
    $body = json_decode(file_get_contents('php://input') ?: 'null', true);

    if ($action === 'me') {
        $wu = wp_get_current_user();
        $u = null;
        if ($wu && $wu->ID && ah_is_staff()) $u = ah_require_login();
        elseif ($wu && $wu->ID && ah_client_panel($wu->ID)) $u = ['login' => $wu->user_login, 'role' => 'client', 'id' => $wu->ID,
            'sections' => (object)ah_user_sections($wu->ID), 'fleet' => ah_can($wu->ID, 'fleet'), 'fleetEdit' => ah_can($wu->ID, 'fleet_edit'), 'name' => $wu->display_name];
        if ($u && ah_is_staff()) $u['fleet'] = true;
        ah_out(200, ['user' => $u, 'csrf' => $u ? wp_create_nonce('wp_rest') : null, 'files' => AH_FILES, 'publicBase' => ah_data_url(),
            'logout' => wp_logout_url(admin_url()), 'login' => wp_login_url(admin_url('admin.php?page=aerohangar')), 'wp' => true]);
    }

    if ($action === 'myfleet') ah_myfleet_api(is_array($body) ? $body : null);

    switch ($action) {
        case 'get':
            $f = (string)($_GET['f'] ?? '');
            if (!in_array($f, AH_FILES, true)) ah_out(400, ['error' => 'unknown file']);
            ah_require_login(ah_file_section($f, false));
            $raw = ah_read_editable($f);
            ah_out(200, ['data' => $raw === '' ? null : json_decode($raw, true), 'rev' => $raw === '' ? '' : sha1($raw)]);
    
        case 'save':
            $f = (string)($body['f'] ?? '');
            if (!in_array($f, AH_FILES, true)) ah_out(400, ['error' => 'unknown file']);
            $u = ah_require_login(ah_file_section($f, true));
            ah_require_csrf();
            if ($u['role'] === 'viewer') ah_out(403, ['error' => 'read-only account']);
            $err = ah_validate($f, $body['data'] ?? null);
            if ($err) ah_out(422, ['error' => $err]);
            $current = ah_read_editable($f);
            if (($body['rev'] ?? '') !== ($current === '' ? '' : sha1($current))) {
                ah_out(409, ['error' => 'the file was changed by someone else – reload']);
            }
            ah_backup($f, $current);
            $rev = ah_write_editable($f, $body['data']);
            ah_log($u['login'], 'save ' . $f . ': ' . mb_substr((string)($body['message'] ?? ''), 0, 200));
            ah_out(200, ['rev' => $rev]);
    
        case 'backups':
            ah_require_login('history');
            ah_out(200, ['backups' => ah_list_backups()]);
    
        case 'restore':
            $u = ah_require_login('history');
            ah_require_csrf();
            if ($u['role'] !== 'admin') ah_out(403, ['error' => 'admin only']);
            $name = basename((string)($body['name'] ?? ''));
            $ok = ah_restore($name, $u['login']);
            if (!$ok) ah_out(404, ['error' => 'backup not found']);
            ah_out(200, ['ok' => true]);
    
        case 'log':
            $u = ah_require_login('history');
            ah_out(200, ['log' => ah_read_log(200)]);
    
        case 'import':
            // Bulletins collected by the GitHub bot (EASA ADs, manufacturers' pages). Adds only unknown ids.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') ah_out(405, ['error' => 'POST only']);
            if (!hash_equals(ah_cron_key(), (string)($_GET['key'] ?? ''))) ah_out(403, ['error' => 'bad key']);
            $incoming = $body['bulletins'] ?? null;
            if (!is_array($incoming)) ah_out(400, ['error' => 'no bulletins']);
            $path = ah_data_path('bulletins');
            $raw = is_file($path) ? (string)file_get_contents($path) : '';
            $feed = $raw ? json_decode($raw, true) : ['version' => 0, 'updated' => '', 'bulletins' => []];
            $have = array_flip(array_column($feed['bulletins'], 'id'));
            $added = 0;
            foreach ($incoming as $b) {
                if (!is_array($b) || empty($b['id']) || isset($have[$b['id']])) continue;
                if (empty($b['title']) || empty($b['groups']) || empty($b['kind']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($b['date'] ?? ''))) continue;
                $feed['bulletins'][] = $b;
                $have[$b['id']] = 1;
                $added++;
            }
            if ($added) {
                usort($feed['bulletins'], fn($a, $b) => strcmp($b['date'], $a['date']));
                $feed['version'] = ($feed['version'] ?? 0) + 1;
                $feed['updated'] = date('Y-m-d');
                ah_backup('bulletins', $raw);
                ah_write_atomic($path, json_encode($feed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
                ah_log('bot', "import: $added new bulletins");
            }
            ah_out(200, ['added' => $added]);
    
        case 'import_contacts':
            // Official lists collected by the GitHub bot (ULC examiners, maintenance organisations).
            // Replaces all entries with the given id prefixes; contacts added in the panel stay untouched.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') ah_out(405, ['error' => 'POST only']);
            if (!hash_equals(ah_cron_key(), (string)($_GET['key'] ?? ''))) ah_out(403, ['error' => 'bad key']);
            $prefixes = array_values(array_filter((array)($body['prefixes'] ?? []), fn($p) => is_string($p) && preg_match('/^ulc-[a-z-]+$/', $p)));
            $incoming = array_values(array_filter((array)($body['contacts'] ?? []), fn($c) => is_array($c) && !empty($c['id']) && !empty($c['name']) && !empty($c['kind'])
                && array_filter($prefixes, fn($p) => str_starts_with($c['id'], $p))));
            if (!$prefixes || !$incoming) ah_out(400, ['error' => 'nothing to import']);
            $target = in_array($body['file'] ?? 'contacts', ['contacts', 'examiners'], true) ? ($body['file'] ?? 'contacts') : 'contacts';
            ah_out(200, ah_merge_official($target, $prefixes, $incoming, 'bot'));
    
        case 'pull_github':
            // Panel button: take the newest official ULC lists straight from the GitHub repository.
            $u = ah_require_login(['contacts', 'examiners']);
            ah_require_csrf();
            if ($u['role'] === 'viewer') ah_out(403, ['error' => 'read-only account']);
            $res = ah_pull_github($u['login']);
            ah_out(200, $res);
    
        // ------------------------------------------------------------ public endpoints used by the app
    
        case 'ping':
            // Anonymous install counter: random id generated on the phone, app version, language, Android version.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') ah_out(405, ['error' => 'POST only']);
            if (!ah_rate_ok('ping', 30, 3600)) ah_out(429, ['error' => 'slow down']);
            $id = (string)($body['id'] ?? '');
            if (!preg_match('/^[0-9a-f-]{36}$/', $id)) ah_out(400, ['error' => 'bad id']);
            $info = ['v' => ah_clean_str($body['v'] ?? '', 20), 'lang' => ah_clean_str($body['lang'] ?? '', 5), 'sdk' => (int)($body['sdk'] ?? 0), 'types' => array_slice(array_map(fn($t) => ah_clean_str($t, 40), (array)($body['types'] ?? [])), 0, 5), 'pro' => !empty($body['pro']), 'ac' => max(0, min(99, (int)($body['ac'] ?? 0)))];
            $granted = ah_store_update('installs', function (&$d) use ($id, $info) {
                if (!isset($d[$id]) && count($d) > 200000) return false;
                $today = date('Y-m-d');
                $d[$id] = ($d[$id] ?? ['first' => $today]) + [];
                $d[$id] = array_merge($d[$id], $info, ['last' => $today]);
                return !empty($d[$id]['proGranted']);
            });
            ah_out(200, ['ok' => true, 'pro' => (bool)$granted]);
    
        case 'checklist_suggest':
            // Correction of an inspection checklist proposed from the app – reviewed in wp-admin → Poprawki checklist.
            ah_chk_suggest_api((array)$body);

        case 'submit':
            // Contact proposed from the app – waits in the panel until the owner accepts it.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') ah_out(405, ['error' => 'POST only']);
            if (!ah_rate_ok('submit', 10, 86400)) ah_out(429, ['error' => 'too many submissions today']);
            $c = (array)($body['contact'] ?? []);
            $kinds = ['manufacturer', 'dealer', 'rotax_distributor', 'rotax_service', 'maintenance', 'mechanic', 'instructor', 'examiner', 'school'];
            $name = ah_clean_str($c['name'] ?? '', 120);
            if ($name === '' || !in_array($c['kind'] ?? '', $kinds, true)) ah_out(400, ['error' => 'name and kind required']);
            $clean = ['name' => $name, 'kind' => $c['kind']];
            foreach (['country' => 2, 'city' => 80, 'address' => 160, 'phone' => 40, 'email' => 120, 'web' => 200, 'note' => 1000] as $k => $max) {
                $v = ah_clean_str($c[$k] ?? '', $max);
                if ($v !== '') $clean[$k] = $v;
            }
            $clean['brands'] = array_slice(array_values(array_filter(array_map(fn($b) => ah_clean_str($b, 60), (array)($c['brands'] ?? [])))), 0, 10);
            foreach (['lat', 'lon'] as $k) if (is_numeric($c[$k] ?? null)) $clean[$k] = (float)$c[$k];
            $sub = ['id' => bin2hex(random_bytes(6)), 'date' => date('c'), 'contact' => $clean,
                'message' => ah_clean_str($body['message'] ?? '', 1000), 'from' => ah_clean_str($body['from'] ?? '', 160),
                'consent' => (bool)($body['consent'] ?? false)];
            $count = ah_store_update('submissions', function (&$d) use ($sub) {
                if (count($d) >= 2000) return -1;
                $d[] = $sub;
                return count($d);
            });
            if ($count < 0) ah_out(503, ['error' => 'queue full']);
            ah_out(200, ['ok' => true]);
    
        case 'event':
            // Anonymous counters for partners and sponsors (views and taps) – the numbers you show them.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') ah_out(405, ['error' => 'POST only']);
            if (!ah_rate_ok('event', 120, 3600)) ah_out(429, ['error' => 'slow down']);
            $allowed = ['view', 'call', 'email', 'web', 'map', 'request', 'sponsor_view', 'sponsor_click'];
            $evs = array_slice((array)($body['events'] ?? []), 0, 50);
            $month = date('Y-m');
            ah_store_update('events', function (&$d) use ($evs, $allowed, $month) {
                foreach ($evs as $e) {
                    $t = (string)($e['t'] ?? '');
                    $c = ah_clean_str($e['c'] ?? '', 80);
                    if (!in_array($t, $allowed, true) || $c === '') continue;
                    if (!isset($d[$month][$c]) && count($d[$month] ?? []) > 5000) continue;
                    $d[$month][$c][$t] = ($d[$month][$c][$t] ?? 0) + 1;
                }
                // keep two years
                foreach (array_keys($d) as $m) if ($m < date('Y-m', strtotime('-24 months'))) unset($d[$m]);
            });
            ah_out(200, ['ok' => true]);
    
        case 'request':
            // "Book an inspection" from the app – forwarded by e-mail to a partner service that accepts requests.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') ah_out(405, ['error' => 'POST only']);
            if (!ah_rate_ok('request', 6, 86400)) ah_out(429, ['error' => 'too many requests today']);
            if (empty($body['consent'])) ah_out(400, ['error' => 'consent required']);
            $c = ah_public_contact((string)($body['contactId'] ?? ''));
            if (!$c || empty($c['requests']) || empty($c['email']) || !ah_partner_active($c)) ah_out(404, ['error' => 'service does not take requests']);
            $a = (array)($body['aircraft'] ?? []);
            $r = ['id' => bin2hex(random_bytes(6)), 'date' => date('c'), 'status' => 'new', 'contactId' => $c['id'], 'contactName' => $c['name'],
                'aircraft' => [], 'work' => ah_clean_str($body['work'] ?? '', 300), 'preferredDate' => ah_clean_str($body['preferredDate'] ?? '', 10),
                'name' => ah_clean_str($body['name'] ?? '', 120), 'phone' => ah_clean_str($body['phone'] ?? '', 40),
                'email' => ah_clean_str($body['email'] ?? '', 120), 'message' => ah_clean_str($body['message'] ?? '', 2000)];
            foreach (['registration' => 20, 'type' => 80, 'hours' => 12, 'engineSerial' => 40, 'year' => 4] as $k => $max) {
                $v = ah_clean_str($a[$k] ?? '', $max);
                if ($v !== '') $r['aircraft'][$k] = $v;
            }
            if ($r['name'] === '' || ($r['phone'] === '' && !filter_var($r['email'], FILTER_VALIDATE_EMAIL))) ah_out(400, ['error' => 'name and phone or e-mail required']);
            $ac = $r['aircraft'];
            $txt = "Zapytanie o przegląd z aplikacji AeroHangar\n\n"
                . "Samolot: " . ($ac['registration'] ?? '') . "  " . ($ac['type'] ?? '') . "\n"
                . "Nalot: " . ($ac['hours'] ?? '') . " h" . (!empty($ac['year']) ? "   Rok produkcji: {$ac['year']}" : '') . (!empty($ac['engineSerial']) ? "\nS/N silnika: {$ac['engineSerial']}" : '') . "\n"
                . "Zakres prac: {$r['work']}\n"
                . ($r['preferredDate'] ? "Preferowany termin: {$r['preferredDate']}\n" : '')
                . "\nWłaściciel: {$r['name']}\nTelefon: {$r['phone']}\nE-mail: {$r['email']}\n"
                . ($r['message'] ? "\nWiadomość:\n{$r['message']}\n" : '')
                . "\n--\nWłaściciel wyraził zgodę na przekazanie tych danych Państwa firmie. Odpowiedz bezpośrednio na ten e-mail lub zadzwoń.\n";
            $subject = 'Zapytanie o przegląd: ' . ($ac['registration'] ?? '') . ' – ' . ($r['work'] ?: 'serwis');
            $r['mailed'] = ah_mail($c['email'], $subject, $txt, $r['email']);
            $notify = ah_settings()['notifyEmail'];
            if ($notify) ah_mail($notify, '[AeroHangar] ' . $subject . ' → ' . $c['name'], $txt);
            $n = ah_store_update('requests', function (&$d) use ($r) {
                $d = array_values(array_filter($d, fn($x) => strtotime($x['date']) > time() - 400 * 86400));
                if (count($d) >= 5000) return -1;
                $d[] = $r;
                return count($d);
            });
            if ($n < 0) ah_out(503, ['error' => 'queue full']);
            ah_store_update('events', function (&$d) use ($c) { $m = date('Y-m'); $d[$m][$c['id']]['request'] = ($d[$m][$c['id']]['request'] ?? 0) + 1; });
            ah_out(200, ['ok' => true, 'mailed' => $r['mailed']]);
    
        // ------------------------------------------------------------ panel: partners, requests, settings
    
        case 'requests':
            $u = ah_require_login('requests');
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                ah_require_csrf();
                if ($u['role'] === 'viewer') ah_out(403, ['error' => 'read-only account']);
                $rid = (string)($body['id'] ?? '');
                $act = (string)($body['action'] ?? '');
                ah_store_update('requests', function (&$d) use ($rid, $act) {
                    foreach ($d as $i => $x) if ($x['id'] === $rid) {
                        if ($act === 'delete') array_splice($d, $i, 1); else $d[$i]['status'] = $act === 'done' ? 'done' : 'new';
                        return;
                    }
                });
                ah_log($u['login'], "request $rid: $act");
            }
            ah_out(200, ['requests' => array_reverse(ah_store_read('requests'))]);
    
        case 'events':
            ah_require_login(['stats', 'partners', 'sponsor']);
            ah_out(200, ['events' => ah_store_read('events')]);
    
        case 'installs':
            // Panel: list of installations, manual Pro, counter reset.
            $u = ah_require_login('installs');
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                ah_require_csrf();
                if ($u['role'] !== 'admin') ah_out(403, ['error' => 'admin only']);
                $act = (string)($body['action'] ?? '');
                if ($act === 'reset') {
                    // Copy kept in private/state; installs with Pro granted by hand stay (their grant must not vanish).
                    $cur = ah_store_read('installs');
                    ah_priv_put('bak:installs-before-reset-' . gmdate('Ymd-His') . '.json', wp_json_encode($cur));
                    $kept = ah_store_update('installs', function (&$d) {
                        $d = array_filter($d, fn($i) => !empty($i['proGranted']));
                        return count($d);
                    });
                    ah_log($u['login'], 'installs counter reset (' . count($cur) . ' removed, ' . $kept . ' with manual Pro kept)');
                } elseif ($act === 'grant' || $act === 'note') {
                    $id = (string)($body['id'] ?? '');
                    $ok = ah_store_update('installs', function (&$d) use ($id, $act, $body) {
                        if (!isset($d[$id])) return false;
                        if ($act === 'grant') $d[$id]['proGranted'] = !empty($body['on']); else $d[$id]['note'] = ah_clean_str($body['note'] ?? '', 200);
                        return true;
                    });
                    if (!$ok) ah_out(404, ['error' => 'install not found']);
                    ah_log($u['login'], "install " . substr($id, 0, 8) . ": " . ($act === 'grant' ? ('manual Pro ' . (!empty($body['on']) ? 'ON' : 'OFF')) : 'note'));
                }
            }
            $list = [];
            foreach (ah_store_read('installs') as $id => $i) $list[] = ['id' => $id, 'code' => strtoupper(substr(str_replace('-', '', $id), 0, 8))] + $i;
            usort($list, fn($a, $b) => strcmp($b['last'] ?? '', $a['last'] ?? ''));
            ah_out(200, ['installs' => $list]);
    
        case 'settings':
            $u = ah_require_login();
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                ah_require_csrf();
                if ($u['role'] !== 'admin') ah_out(403, ['error' => 'admin only']);
                $new = [];
                foreach (['notifyEmail', 'mailFrom'] as $k) {
                    $v = ah_clean_str($body[$k] ?? '', 120);
                    if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) ah_out(400, ['error' => "$k: niepoprawny adres e-mail"]);
                    $new[$k] = $v;
                }
                // Pilot Logbook: Google Play link or package id -> package id
                if (array_key_exists('logbookPackage', $body ?? [])) {
                    $lp = trim((string)$body['logbookPackage']);
                    if (preg_match('/[?&]id=([A-Za-z][\w.]+)/', $lp, $m)) $lp = $m[1];
                    if ($lp !== '' && !preg_match('/^[A-Za-z][\w]*(\.[A-Za-z][\w]*)+$/', $lp)) ah_out(400, ['error' => 'Pilot Logbook: podaj link z Google Play albo identyfikator, np. com.firma.aplikacja']);
                    $new['logbookPackage'] = $lp;
                }
                // Gemini key for the registration lookup: kept only when a new one is typed; '-' removes it
                if (array_key_exists('geminiKey', $body ?? [])) {
                    $gk = trim(preg_replace('/\s+/', '', (string)$body['geminiKey']), "\"' ");   // pasted with spaces, line breaks or quotes
                    if (preg_match('/^(?:GEMINI_API_KEY|GOOGLE_API_KEY|key)\s*[:=]\s*(.+)$/i', $gk, $m)) $gk = trim($m[1], "\"' ");
                    if ($gk === '-') $new['geminiKey'] = '';
                    elseif ($gk !== '') {
                        if (!preg_match('/^[\x21-\x7E]{20,300}$/', $gk)) ah_out(400, ['error' => 'Klucz Gemini wygląda na niepoprawny – skopiuj go jeszcze raz z aistudio.google.com (bez spacji).']);
                        $new['geminiKey'] = $gk;
                    }
                }
                // Claude (Anthropic) API key – same rules
                if (array_key_exists('claudeKey', $body ?? [])) {
                    $ck = trim(preg_replace('/\s+/', '', (string)$body['claudeKey']), "\"' ");
                    if (preg_match('/^(?:ANTHROPIC_API_KEY|key)\s*[:=]\s*(.+)$/i', $ck, $m)) $ck = trim($m[1], "\"' ");
                    if ($ck === '-') $new['claudeKey'] = '';
                    elseif ($ck !== '') {
                        if (!preg_match('/^[\x21-\x7E]{20,300}$/', $ck)) ah_out(400, ['error' => 'Klucz Claude wygląda na niepoprawny – skopiuj go jeszcze raz z platform.claude.com.']);
                        $new['claudeKey'] = $ck;
                    }
                }
                ah_store_update('settings', function (&$d) use ($new) { $d = array_merge($d, $new); });
                // Public part read by the apps (no e-mail addresses there)
                ah_write_app_config();
                ah_log($u['login'], 'settings changed');
            }
            if (($_GET['test'] ?? '') === '1' && $u['role'] === 'admin') {
                $to = ah_settings()['notifyEmail'];
                ah_out(200, ['settings' => ah_settings_view(), 'test' => $to ? ah_mail($to, 'AeroHangar – test poczty', "Poczta z serwera działa.\n") : false]);
            }
            ah_out(200, ['settings' => ah_settings_view()]);
    
        // ------------------------------------------------------------ panel: statistics and submissions
    
        case 'stats':
            ah_require_login('stats');
            $d = ah_store_read('installs');
            $now = time();
            $active = fn($days) => count(array_filter($d, fn($i) => strtotime($i['last'] ?? '1970-01-01') >= $now - $days * 86400));
            $by = function ($key) use ($d) { $r = []; foreach ($d as $i) { $k = (string)($i[$key] ?? '?'); $r[$k] = ($r[$k] ?? 0) + 1; } arsort($r); return array_slice($r, 0, 15, true); };
            $types = [];
            foreach ($d as $i) foreach (($i['types'] ?? []) as $t) $types[$t] = ($types[$t] ?? 0) + 1;
            arsort($types);
            $months = [];
            foreach ($d as $i) { $m = substr($i['first'] ?? '', 0, 7); if ($m) $months[$m] = ($months[$m] ?? 0) + 1; }
            ksort($months);
            $pro = count(array_filter($d, fn($i) => !empty($i['pro']) || !empty($i['proGranted'])));
            $multi = count(array_filter($d, fn($i) => empty($i['pro']) && ($i['ac'] ?? 0) >= 1 && strtotime($i['last'] ?? '1970-01-01') >= $now - 30 * 86400));
            ah_out(200, ['total' => count($d), 'active7' => $active(7), 'active30' => $active(30), 'pro' => $pro, 'freeActiveWithAircraft' => $multi,
                'versions' => $by('v'), 'langs' => $by('lang'), 'types' => array_slice($types, 0, 15, true), 'newPerMonth' => $months]);
    
        case 'submissions':
            $u = ah_require_login('subs');
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                ah_require_csrf();
                if ($u['role'] === 'viewer') ah_out(403, ['error' => 'read-only account']);
                $sid = (string)($body['id'] ?? '');
                $act = (string)($body['action'] ?? '');
                $sub = ah_store_update('submissions', function (&$d) use ($sid) {
                    foreach ($d as $i => $s) if ($s['id'] === $sid) { array_splice($d, $i, 1); return $s; }
                    return null;
                });
                if (!$sub) ah_out(404, ['error' => 'not found']);
                if ($act === 'accept') {
                    $c = $sub['contact'];
                    $target = $c['kind'] === 'examiner' ? 'examiners' : 'contacts';
                    $c['id'] = 'sub-' . $sub['id'];
                    $c['publish'] = false;   // published only after the owner has the person's consent
                    $c['note'] = trim(($c['note'] ?? '') . ' [zgłoszenie z aplikacji ' . substr($sub['date'], 0, 10) . ']');
                    $raw = ah_read_editable($target);
                    $feed = $raw ? json_decode($raw, true) : ['version' => 0, 'updated' => '', 'contacts' => []];
                    $feed['contacts'][] = $c;
                    $feed['version'] = ($feed['version'] ?? 0) + 1;
                    $feed['updated'] = date('Y-m-d');
                    ah_backup($target, $raw);
                    ah_write_editable($target, $feed);
                    ah_log($u['login'], "accept submission {$sub['id']} → $target (unpublished): " . $c['name']);
                } else {
                    ah_log($u['login'], "reject submission {$sub['id']}: " . ($sub['contact']['name'] ?? ''));
                }
            }
            ah_out(200, ['submissions' => ah_store_read('submissions')]);
    
        // ------------------------------------------------------------ panel: pilot accounts (one key for AeroHangar and Pilot Logbook)
    
        // all aircraft of all accounts – administrator only (edit through 'accounts' → aircraft_save)
        case 'fleet_all':
            $u = ah_require_login();
            if ($u['role'] !== 'admin') ah_out(403, ['error' => 'admin only']);
            $rows = []; $types = []; $owners = [];
            foreach (get_users(['fields' => ['ID', 'display_name', 'user_login', 'user_email'], 'number' => 3000, 'orderby' => 'display_name']) as $w) {
                $owners[] = [(int)$w->ID, $w->display_name ?: $w->user_login, $w->user_login];
                $s = ah_state_get((int)$w->ID);
                if (!is_array($s) || empty($s['aircraft'])) continue;
                $cat = ah_mx_catalog($s)['types'];
                $plan = (string)(ah_permissions((int)$w->ID)['plan'] ?? '');
                foreach ($cat as $id => $t) $types[$id] = (string)($t['name'] ?? $id);
                foreach ((array)$s['aircraft'] as $a) if (is_array($a) && isset($a['id'])) $rows[] = ['id' => $a['id'], 'reg' => (string)($a['registration'] ?? ''),
                    'type' => (string)($a['typeId'] ?? ''), 'typeName' => (string)($cat[$a['typeId'] ?? '']['name'] ?? ($a['typeId'] ?? '')), 'serial' => (string)($a['serial'] ?? ''),
                    'engineSerial' => (string)($a['engineSerial'] ?? ''), 'year' => $a['yearBuilt'] ?? '', 'hours' => $a['hours'] ?? 0,
                    'uid' => (int)$w->ID, 'owner' => $w->display_name ?: $w->user_login, 'login' => $w->user_login,
                    'category' => (string)($cat[$a['typeId'] ?? '']['category'] ?? ''), 'maker' => (string)($cat[$a['typeId'] ?? '']['manufacturer'] ?? ''),
                    'plan' => $plan];
            }
            if (!$types) foreach (ah_mx_catalog([])['types'] as $id => $t) $types[$id] = (string)($t['name'] ?? $id);
            asort($types, SORT_NATURAL | SORT_FLAG_CASE);
            usort($rows, fn($x, $y) => strcasecmp($x['reg'], $y['reg']));
            ah_out(200, ['aircraft' => $rows, 'types' => array_map(null, array_keys($types), array_values($types)), 'owners' => $owners]);

        case 'accounts':
            $u = ah_require_login();
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($body['action'] ?? '') === 'create') {
                if ($u['role'] !== 'admin') ah_out(403, ['error' => 'admin only']);
                $r = ah_account_create((array)($body['data'] ?? []), $u['login']);
                if (is_wp_error($r)) ah_out(400, ['error' => $r->get_error_message()]);
                ah_out(200, ['created' => $r, 'accounts' => ah_accounts_list('')]);
            }
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if ($u['role'] !== 'admin') ah_out(403, ['error' => 'admin only']);
                $uid = (int)($body['user'] ?? 0);
                if (!get_userdata($uid)) ah_out(404, ['error' => 'no such user']);
                $act = (string)($body['action'] ?? '');
                // aircraft of the account – the administrator sees and edits them like the owner in the browser
                if ($act === 'aircraft_list' || $act === 'aircraft_save') {
                    if ($act === 'aircraft_save') {
                        $aid = sanitize_text_field((string)($body['aid'] ?? ''));
                        $in = (array)($body['data'] ?? []);
                        $r = $aid !== '' ? ah_edit_aircraft($uid, $aid, $in) : ah_add_aircraft($uid, $in, true);
                        if (is_wp_error($r)) ah_out(400, ['error' => $r->get_error_message()]);
                        ah_log($u['login'], "account #$uid: aircraft " . ($aid !== '' ? 'edited' : 'added') . ' ' . ($in['reg'] ?? ''));
                    }
                    $s = ah_state_get($uid) ?? [];
                    $cat = ah_mx_catalog($s)['types'];
                    $list = [];
                    foreach ((array)($s['aircraft'] ?? []) as $a) if (is_array($a) && isset($a['id'])) $list[] = ['id' => $a['id'], 'reg' => (string)($a['registration'] ?? ''),
                        'type' => (string)($a['typeId'] ?? ''), 'typeName' => (string)($cat[$a['typeId'] ?? '']['name'] ?? ($a['typeId'] ?? '')), 'serial' => (string)($a['serial'] ?? ''),
                        'engineSerial' => (string)($a['engineSerial'] ?? ''), 'year' => $a['yearBuilt'] ?? '', 'hours' => $a['hours'] ?? 0];
                    $types = [];
                    foreach ($cat as $id => $t) $types[] = [$id, (string)($t['name'] ?? $id)];
                    usort($types, fn($x, $y) => strcasecmp($x[1], $y[1]));
                    ah_out(200, ['aircraft' => $list, 'types' => $types, 'limit' => ah_aircraft_limit($uid), 'pending' => count((array)(get_user_meta($uid, 'aerohangar_web_pending', true) ?: []))]);
                }
                if ($act === 'profile') {
                    $r = ah_account_profile($uid, (array)($body['data'] ?? []), $u['login']);
                    if (is_wp_error($r)) ah_out(400, ['error' => $r->get_error_message()]);
                } elseif ($act === 'delete') {
                    $r = ah_account_delete($uid, $u['login']);
                    if (is_wp_error($r)) ah_out(400, ['error' => $r->get_error_message()]);
                } elseif ($act === 'resetpw') {
                    $r = retrieve_password(get_userdata($uid)->user_login);
                    if (is_wp_error($r)) ah_out(400, ['error' => $r->get_error_message()]);
                    ah_log($u['login'], "account #$uid: password link sent");
                }
                if (($body['action'] ?? '') === 'save') {
                    ah_account_save($uid, (array)($body['data'] ?? []), $u['login']);
                } elseif (($body['action'] ?? '') === 'pro') {
                    update_user_meta($uid, 'aerohangar_pro', !empty($body['on']) ? 1 : 0);
                    ah_log($u['login'], "account #$uid: Pro " . (!empty($body['on']) ? 'ON' : 'OFF'));
                } elseif (($body['action'] ?? '') === 'newkey') {
                    cannonade_new_key($uid);
                    ah_log($u['login'], "account #$uid: new key");
                } elseif (($body['action'] ?? '') === 'unlink') {
                    cannonade_revoke_key($uid);
                    ah_log($u['login'], "account #$uid: key revoked");
                }
            }
            ah_out(200, ['accounts' => ah_accounts_list(sanitize_text_field((string)($_GET['q'] ?? ''))), 'capsAll' => ah_caps_all(),
                'planCaps' => array_combine(array_keys(ah_plans()), array_map('ah_plan_caps', array_keys(ah_plans()))), 'contacts' => ah_contacts_brief(),
                'loginPage' => ah_login_page_url(), 'panelSections' => ah_panel_sections(), 'wpRoles' => ah_wp_roles(), 'me' => get_current_user_id()]);
    
        default:
            ah_out(404, ['error' => 'unknown action']);
    }
    
}
