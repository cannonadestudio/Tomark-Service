<?php
/**
 * Licence keys (klucze licencyjne): the administrator makes keys (plan + duration), gives one to a person,
 * and that person pastes it on the account page („Moje AeroHangar” → Status) – access turns on at once.
 * A redeemed key works like a paid order: it is an entry 'lic:<KEY>' in the account's access (see woocommerce.php),
 * so its days are added on top of an active access, and the administrator can take it back.
 * Keys are kept in the option 'aerohangar_licences' (admin only): KEY => [plan, days, maxAircraft, note, created, uid, used]
 */
defined('ABSPATH') || exit;

function ah_lic_all(): array
{
    $l = get_option('aerohangar_licences', []);
    return is_array($l) ? $l : [];
}

function ah_lic_save(array $l): void
{
    update_option('aerohangar_licences', $l, false);
}

/** AH-XXXX-XXXX-XXXX, without letters that look alike (0/O, 1/I). */
function ah_lic_new_code(): string
{
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $g = [];
    for ($i = 0; $i < 3; $i++) {
        $s = '';
        for ($j = 0; $j < 4; $j++) $s .= $abc[random_int(0, strlen($abc) - 1)];
        $g[] = $s;
    }
    return 'AH-' . implode('-', $g);
}

/** Pasted text → canonical key (spaces, lower case, missing dashes are all fine). */
function ah_lic_normalize(string $raw): string
{
    $s = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw));
    if (str_starts_with($s, 'AH')) $s = substr($s, 2);
    if (strlen($s) !== 12) return '';
    return 'AH-' . substr($s, 0, 4) . '-' . substr($s, 4, 4) . '-' . substr($s, 8, 4);
}

/** Redeem a key for an account. Returns true or WP_Error with a message for the person. */
function ah_lic_redeem(int $uid, string $raw)
{
    if (!$uid) return new WP_Error('login', 'Zaloguj się, żeby użyć klucza.');
    $tk = 'ah_lic_fail_' . $uid;
    if ((int)get_transient($tk) >= 10) return new WP_Error('many', 'Za dużo błędnych prób. Spróbuj za 15 minut.');
    $code = ah_lic_normalize($raw);
    $all = ah_lic_all();
    if ($code === '' || !isset($all[$code])) {
        set_transient($tk, (int)get_transient($tk) + 1, 15 * MINUTE_IN_SECONDS);
        return new WP_Error('bad', 'Nieprawidłowy klucz licencyjny. Sprawdź, czy wkleiłeś go w całości.');
    }
    $l = $all[$code];
    if (!empty($l['uid'])) {
        return (int)$l['uid'] === $uid
            ? new WP_Error('mine', 'Ten klucz jest już aktywny na Twoim koncie.')
            : new WP_Error('used', 'Ten klucz został już użyty na innym koncie.');
    }
    if (get_user_meta($uid, 'aerohangar_blocked', true)) return new WP_Error('blocked', 'Konto jest zablokowane przez administratora.');

    $a = ah_access($uid);
    $a['orders']['lic:' . $code] = ['start' => time(), 'days' => max(0, (int)$l['days']), 'plan' => (string)($l['plan'] ?: 'pilot'),
        'maxAircraft' => $l['maxAircraft'] ?? null, 'maxTypes' => null];
    ah_access_recompute($uid, $a);
    $all[$code]['uid'] = $uid;
    $all[$code]['used'] = time();
    ah_lic_save($all);
    ah_log('licence', "key $code redeemed by user #$uid ({$l['plan']}, {$l['days']} d)");
    return true;
}

/** Administrator takes a key back: the access it gave disappears; the key can be used again. */
function ah_lic_revoke(string $code): void
{
    $all = ah_lic_all();
    if (!isset($all[$code])) return;
    $uid = (int)($all[$code]['uid'] ?? 0);
    if ($uid) {
        $a = ah_access($uid);
        unset($a['orders']['lic:' . $code]);
        if (!$a['orders']) delete_user_meta($uid, 'aerohangar_access'); else ah_access_recompute($uid, $a);
    }
    $all[$code]['uid'] = 0;
    $all[$code]['used'] = 0;
    ah_lic_save($all);
}

/* ---------------------------------------------------------------- the form on the account page */

function ah_lic_form_html(): string
{
    $msg = '';
    if (isset($_GET['ahlic'])) {
        $ok = $_GET['ahlic'] === 'ok';
        $txt = $ok ? 'Klucz przyjęty – dostęp jest aktywny.' : sanitize_text_field(wp_unslash((string)($_GET['ahmsg'] ?? 'Nie udało się użyć klucza.')));
        $msg = '<p class="' . ($ok ? 'ok' : 'bad') . '" style="margin:8px 0 0"><b>' . esc_html($txt) . '</b></p>';
    }
    return '<form method="post" class="ahp-lic" style="margin:14px 0 6px;padding:14px 16px;border:1px solid #DDE3EB;border-radius:12px;background:#F7F9FC">'
        . '<label for="ah-lic" style="display:block;font-weight:700;color:#0B2A5B;margin-bottom:6px">Masz klucz licencyjny? Wklej go tutaj</label>'
        . '<div style="display:flex;flex-wrap:wrap;gap:8px">'
        . '<input id="ah-lic" name="ah_licence" type="text" required autocomplete="off" spellcheck="false" placeholder="AH-XXXX-XXXX-XXXX" '
        . 'style="flex:1 1 260px;min-width:0;padding:10px 12px;font:600 1.05em/1.2 ui-monospace,Menlo,Consolas,monospace;letter-spacing:.06em;text-transform:uppercase;border:1px solid #B8C3D3;border-radius:10px">'
        . '<button type="submit" class="cna-btn" style="border:0;cursor:pointer">Aktywuj</button></div>'
        . wp_nonce_field('ah_licence', 'ah_lic_nonce', true, false) . $msg . '</form>';
}

add_action('template_redirect', function () {
    if (!isset($_POST['ah_licence'], $_POST['ah_lic_nonce']) || !is_user_logged_in()) return;
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ah_lic_nonce'])), 'ah_licence')) return;
    $r = ah_lic_redeem(get_current_user_id(), wp_unslash((string)$_POST['ah_licence']));
    $back = remove_query_arg(['ahlic', 'ahmsg'], wp_get_referer() ?: home_url(add_query_arg([])));
    $back = is_wp_error($r) ? add_query_arg(['ahlic' => 'err', 'ahmsg' => rawurlencode($r->get_error_message())], $back) : add_query_arg('ahlic', 'ok', $back);
    wp_safe_redirect($back);
    exit;
}, 5);

/* ---------------------------------------------------------------- administrator: make and manage keys */

add_action('admin_menu', function () {
    add_submenu_page('aerohangar-panel', 'Klucze licencyjne', 'Klucze licencyjne', 'manage_options', 'aerohangar-licences', 'ah_lic_admin_page', 7);
}, 30);

function ah_lic_admin_page(): void
{
    if (!current_user_can('manage_options')) return;
    $made = [];
    if (!empty($_POST['ah_lic_make']) && check_admin_referer('ah_lic_admin')) {
        $plan = sanitize_key($_POST['plan'] ?? 'pilot');
        if (!isset(ah_plans()[$plan])) $plan = 'pilot';
        $days = max(0, min(3650, (int)($_POST['days'] ?? 30)));
        $max = trim((string)($_POST['max'] ?? ''));
        $note = sanitize_text_field(wp_unslash((string)($_POST['note'] ?? '')));
        $n = max(1, min(100, (int)($_POST['count'] ?? 1)));
        $all = ah_lic_all();
        for ($i = 0; $i < $n; $i++) {
            do { $c = ah_lic_new_code(); } while (isset($all[$c]));
            $all[$c] = ['plan' => $plan, 'days' => $days, 'maxAircraft' => $max === '' ? null : max(0, (int)$max), 'note' => $note, 'created' => time(), 'uid' => 0, 'used' => 0];
            $made[] = $c;
        }
        ah_lic_save($all);
    }
    if (!empty($_POST['ah_lic_revoke']) && check_admin_referer('ah_lic_admin')) ah_lic_revoke(sanitize_text_field(wp_unslash($_POST['ah_lic_revoke'])));
    if (!empty($_POST['ah_lic_delete']) && check_admin_referer('ah_lic_admin')) {
        $c = sanitize_text_field(wp_unslash($_POST['ah_lic_delete']));
        $all = ah_lic_all();
        if (isset($all[$c]) && empty($all[$c]['uid'])) { unset($all[$c]); ah_lic_save($all); }
    }
    $all = ah_lic_all();
    uasort($all, fn($a, $b) => ($b['created'] ?? 0) <=> ($a['created'] ?? 0));
    ?>
    <div class="wrap">
        <h1>Klucze licencyjne AeroHangar</h1>
        <p>Utwórz klucz i przekaż go osobie (e-mailem, SMS-em). Po zalogowaniu wkleja go na stronie konta AeroHangar („Moje AeroHangar” → Status) – dostęp włącza się od razu. Klucz działa jeden raz; dni dodają się do aktywnego dostępu.</p>
        <?php if ($made): ?>
            <div class="notice notice-success"><p><b>Nowe klucze:</b></p><p><textarea readonly rows="<?php echo min(10, count($made)); ?>" style="width:100%;max-width:420px;font-family:monospace;font-size:14px" onclick="this.select()"><?php echo esc_textarea(implode("\n", $made)); ?></textarea></p></div>
        <?php endif; ?>
        <form method="post" style="background:#fff;border:1px solid #dcdcde;padding:12px 16px;max-width:760px">
            <?php wp_nonce_field('ah_lic_admin'); ?>
            <h2 style="margin-top:4px">Nowe klucze</h2>
            <table class="form-table" role="presentation">
                <tr><th>Plan</th><td><select name="plan"><?php foreach (ah_plans() as $k => $v) echo '<option value="' . esc_attr($k) . '">' . esc_html($v) . '</option>'; ?></select></td></tr>
                <tr><th>Czas dostępu</th><td><input type="number" name="days" value="30" min="0" max="3650" style="width:90px"> dni <span class="description">(0 = bez limitu czasu)</span></td></tr>
                <tr><th>Limit samolotów</th><td><input type="number" name="max" min="0" placeholder="z planu" style="width:90px"> <span class="description">(puste = jak w planie, 999 = bez limitu)</span></td></tr>
                <tr><th>Notatka</th><td><input type="text" name="note" class="regular-text" placeholder="np. dla kogo, za co"></td></tr>
                <tr><th>Ile kluczy</th><td><input type="number" name="count" value="1" min="1" max="100" style="width:90px"></td></tr>
            </table>
            <p><button class="button button-primary" name="ah_lic_make" value="1">Utwórz klucze</button></p>
        </form>
        <h2>Wszystkie klucze (<?php echo count($all); ?>)</h2>
        <form method="post"><?php wp_nonce_field('ah_lic_admin'); ?>
        <table class="widefat striped" style="max-width:1100px">
            <thead><tr><th>Klucz</th><th>Plan</th><th>Czas</th><th>Notatka</th><th>Utworzony</th><th>Użyty przez</th><th></th></tr></thead>
            <tbody>
            <?php if (!$all) echo '<tr><td colspan="7">Brak kluczy.</td></tr>'; ?>
            <?php foreach ($all as $c => $l): $u = !empty($l['uid']) ? get_userdata((int)$l['uid']) : null; ?>
                <tr>
                    <td><code style="font-size:13px"><?php echo esc_html($c); ?></code></td>
                    <td><?php echo esc_html(ah_plans()[$l['plan']] ?? $l['plan']); ?><?php if (isset($l['maxAircraft']) && $l['maxAircraft'] !== null) echo ' · ' . ((int)$l['maxAircraft'] >= 999 ? 'bez limitu' : 'do ' . (int)$l['maxAircraft']) . ' sam.'; ?></td>
                    <td><?php echo (int)$l['days'] ? (int)$l['days'] . ' dni' : 'bez limitu'; ?></td>
                    <td><?php echo esc_html($l['note'] ?? ''); ?></td>
                    <td><?php echo esc_html(wp_date('Y-m-d', (int)$l['created'])); ?></td>
                    <td><?php echo $u ? esc_html($u->display_name . ' (' . $u->user_email . ')') . '<br><small>' . esc_html(wp_date('Y-m-d H:i', (int)$l['used'])) . '</small>' : '<span style="color:#1B5E20">wolny</span>'; ?></td>
                    <td><?php if ($u): ?><button class="button" name="ah_lic_revoke" value="<?php echo esc_attr($c); ?>" onclick="return confirm('Odebrać dostęp z tego klucza? Klucz znów będzie wolny.')">Odbierz</button>
                        <?php else: ?><button class="button-link-delete" name="ah_lic_delete" value="<?php echo esc_attr($c); ?>" onclick="return confirm('Usunąć klucz?')">Usuń</button><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></form>
    </div>
    <?php
}
