<?php
/**
 * Squirrel Sync: writes Gravity Forms entries to Google Sheets.
 * Each site uses its own Google Cloud OAuth client (Client ID + secret saved here), signs in once,
 * and every connected form appends new entries as rows (one-way, add-only) on a WP-Cron schedule or on demand.
 */
if (!defined('ABSPATH')) exit;

final class DataSquirrel_Sheets {
    const OPTION = 'data_squirrel_sheets';
    const HOOK = 'dsq_sheets_sync';
    const SCOPE = 'https://www.googleapis.com/auth/spreadsheets openid email';
    const API = 'https://sheets.googleapis.com/v4/spreadsheets';
    const FREQ = ['manual'=>'Manual only', 'dsq_15min'=>'Every 15 minutes', 'hourly'=>'Every hour', 'twicedaily'=>'Twice a day', 'daily'=>'Once a day'];
    const META = ['id'=>'Entry ID', 'date_created'=>'Date submitted', 'source_url'=>'Page URL'];
    const BATCH = 500;      // entries per Sheets append
    const RUN_LIMIT = 5000; // entries per form per run; the next run continues

    public static function init() {
        add_filter('cron_schedules', [__CLASS__, 'schedules']);
        add_action(self::HOOK, [__CLASS__, 'cron']);
        $actions = ['dsq_sheets_creds'=>'save_creds', 'dsq_google_connect'=>'connect', 'dsq_google_callback'=>'callback', 'dsq_google_disconnect'=>'disconnect', 'dsq_sheets_schedule'=>'save_schedule', 'dsq_sheets_form'=>'save_form', 'dsq_sheets_sync_now'=>'sync_now'];
        foreach ($actions as $action => $method) add_action('admin_post_' . $action, [__CLASS__, $method]);
    }
    public static function schedules($s) {
        $s['dsq_15min'] = ['interval'=>900, 'display'=>'Every 15 minutes (DataSquirrel)'];
        return $s;
    }
    public static function deactivate() { wp_clear_scheduled_hook(self::HOOK); }
    private static function enabled() { return DataSquirrel_UTM::feature_on('sync'); }
    /** Called when the Google Sheets sync feature is switched: off removes the schedule, on restores the saved one. */
    public static function apply_feature($on) {
        if (!$on) { wp_clear_scheduled_hook(self::HOOK); return; }
        $freq = self::opt()['frequency'];
        if ($freq !== 'manual' && isset(self::FREQ[$freq]) && !wp_next_scheduled(self::HOOK)) wp_schedule_event(time() + 60, $freq, self::HOOK);
    }

    // ---------- storage ----------
    private static function opt() {
        $o = get_option(self::OPTION, []);
        return wp_parse_args(is_array($o) ? $o : [], ['client_id'=>'', 'client_secret'=>'', 'refresh_token'=>'', 'access_token'=>'', 'expires'=>0, 'email'=>'', 'error'=>'', 'frequency'=>'manual', 'last_run'=>0, 'forms'=>[]]);
    }
    private static function put($o) { update_option(self::OPTION, $o, false); }
    private static function form_conf($o, $id) {
        return wp_parse_args($o['forms'][$id] ?? [], ['enabled'=>0, 'sheet_id'=>'', 'sheet_title'=>'', 'tab'=>'', 'columns'=>[], 'started'=>0, 'last_entry_id'=>0, 'rows'=>0, 'last_sync'=>0, 'error'=>'']);
    }
    /** Write sync progress for one form without overwriting settings saved meanwhile. */
    private static function save_state($id, array $state) {
        $o = self::opt();
        $o['forms'][$id] = array_merge(self::form_conf($o, $id), $state);
        self::put($o);
    }
    public static function connected() { return self::opt()['refresh_token'] !== ''; }
    public static function redirect_uri() { return admin_url('admin-post.php?action=dsq_google_callback'); }

    // ---------- request helpers ----------
    private static function guard($nonce) {
        if (!current_user_can('manage_options')) wp_die('Not permitted', 403);
        check_admin_referer($nonce);
        if (!self::enabled()) wp_die('Google Sheets sync is switched off on this site (DataSquirrel > Features).', 403);
    }
    private static function notice($type, $msg) { set_transient('dsq_sync_notice_' . get_current_user_id(), [$type, $msg], 120); }
    private static function back($open = 0) {
        $url = admin_url('admin.php?page=data-squirrel-utm&tab=sync');
        if ($open) $url .= '&open=' . absint($open);
        wp_safe_redirect($url); exit;
    }

    // ---------- Google sign-in ----------
    public static function save_creds() {
        self::guard('dsq_sheets_creds');
        $o = self::opt();
        $id = sanitize_text_field(wp_unslash($_POST['client_id'] ?? ''));
        $secret = sanitize_text_field(wp_unslash($_POST['client_secret'] ?? ''));
        if ($id !== $o['client_id']) { $o['refresh_token'] = $o['access_token'] = $o['email'] = ''; $o['expires'] = 0; }
        $o['client_id'] = $id;
        if ($secret !== '') $o['client_secret'] = $secret;
        $o['error'] = '';
        self::put($o);
        self::notice('success', $id && $o['client_secret'] ? 'Google client saved. Now click Sign in with Google.' : 'Client ID and Client secret are both needed.');
        self::back();
    }
    public static function connect() {
        self::guard('dsq_google_connect');
        $o = self::opt();
        if (!$o['client_id'] || !$o['client_secret']) { self::notice('error', 'Save the Client ID and Client secret first.'); self::back(); }
        $state = wp_generate_password(32, false);
        set_transient('dsq_oauth_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS);
        $url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id'=>$o['client_id'], 'redirect_uri'=>self::redirect_uri(), 'response_type'=>'code', 'scope'=>self::SCOPE,
            'access_type'=>'offline', 'prompt'=>'consent', 'include_granted_scopes'=>'true', 'state'=>$state,
        ], '', '&', PHP_QUERY_RFC3986);
        wp_redirect($url); exit; // external: Google's consent screen
    }
    public static function callback() {
        if (!current_user_can('manage_options')) wp_die('Not permitted', 403);
        if (!self::enabled()) wp_die('Google Sheets sync is switched off on this site (DataSquirrel > Features).', 403);
        $key = 'dsq_oauth_state_' . get_current_user_id();
        $expected = get_transient($key); delete_transient($key);
        $state = isset($_GET['state']) && is_string($_GET['state']) ? wp_unslash($_GET['state']) : '';
        if (!$expected || !hash_equals((string)$expected, $state)) { self::notice('error', 'Google sign-in expired or did not start here. Click Sign in with Google again.'); self::back(); }
        if (!empty($_GET['error'])) { self::notice('error', 'Google sign-in was cancelled (' . sanitize_text_field(wp_unslash($_GET['error'])) . ').'); self::back(); }
        $o = self::opt();
        $res = self::token_request(['code'=>sanitize_text_field(wp_unslash($_GET['code'] ?? '')), 'client_id'=>$o['client_id'], 'client_secret'=>$o['client_secret'], 'redirect_uri'=>self::redirect_uri(), 'grant_type'=>'authorization_code']);
        if (is_wp_error($res)) { self::notice('error', 'Google sign-in failed: ' . $res->get_error_message()); self::back(); }
        if (empty($res['refresh_token'])) { self::notice('error', 'Google did not return offline access. Remove DataSquirrel from your Google account permissions and sign in again.'); self::back(); }
        $o['refresh_token'] = $res['refresh_token'];
        $o['access_token'] = $res['access_token'] ?? '';
        $o['expires'] = time() + absint($res['expires_in'] ?? 0);
        $o['email'] = self::email_from_id_token($res['id_token'] ?? '');
        $o['error'] = '';
        self::put($o);
        self::notice('success', 'Connected to Google' . ($o['email'] ? ' as ' . $o['email'] : '') . '.');
        self::back();
    }
    public static function disconnect() {
        self::guard('dsq_google_disconnect');
        $o = self::opt();
        if ($o['refresh_token']) wp_remote_post('https://oauth2.googleapis.com/revoke', ['timeout'=>10, 'body'=>['token'=>$o['refresh_token']]]);
        $o['refresh_token'] = $o['access_token'] = $o['email'] = $o['error'] = ''; $o['expires'] = 0;
        self::put($o);
        self::notice('success', 'Disconnected from Google. Syncing is paused until you sign in again.');
        self::back();
    }
    private static function token_request(array $body) {
        $res = wp_remote_post('https://oauth2.googleapis.com/token', ['timeout'=>20, 'body'=>$body]);
        if (is_wp_error($res)) return $res;
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if (wp_remote_retrieve_response_code($res) !== 200 || !is_array($data)) {
            $err = is_array($data) ? (string)($data['error'] ?? 'error') : 'error';
            return new WP_Error($err, is_array($data) && !empty($data['error_description']) ? (string)$data['error_description'] : $err);
        }
        return $data;
    }
    /** The id_token comes straight from Google's token endpoint over TLS; only the email claim is read. */
    private static function email_from_id_token($jwt) {
        $parts = explode('.', (string)$jwt);
        if (count($parts) !== 3) return '';
        $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        return is_array($claims) && !empty($claims['email']) ? sanitize_email($claims['email']) : '';
    }
    private static function access_token() {
        $o = self::opt();
        if (!$o['refresh_token']) return new WP_Error('dsq_not_connected', 'Google is not connected.');
        if ($o['access_token'] && $o['expires'] > time() + 60) return $o['access_token'];
        $res = self::token_request(['client_id'=>$o['client_id'], 'client_secret'=>$o['client_secret'], 'refresh_token'=>$o['refresh_token'], 'grant_type'=>'refresh_token']);
        $o = self::opt();
        if (is_wp_error($res)) {
            if ($res->get_error_code() === 'invalid_grant') {
                $o['refresh_token'] = $o['access_token'] = ''; $o['error'] = 'Google access expired or was removed. Sign in with Google again.';
                self::put($o);
            }
            return $res;
        }
        $o['access_token'] = (string)($res['access_token'] ?? ''); $o['expires'] = time() + absint($res['expires_in'] ?? 3600); $o['error'] = '';
        self::put($o);
        return $o['access_token'];
    }

    // ---------- Sheets API ----------
    private static function api($method, $url, $body = null) {
        $token = self::access_token();
        if (is_wp_error($token)) return $token;
        $args = ['method'=>$method, 'timeout'=>30, 'headers'=>['Authorization'=>'Bearer ' . $token, 'Content-Type'=>'application/json']];
        if ($body !== null) $args['body'] = wp_json_encode($body);
        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) return $res;
        $code = wp_remote_retrieve_response_code($res);
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if ($code >= 300) {
            $msg = is_array($data) && !empty($data['error']['message']) ? $data['error']['message'] : 'HTTP ' . $code;
            if ($code === 404) $msg = 'Spreadsheet not found. Check the link.';
            if ($code === 403) $msg = 'No access to this spreadsheet. Sign in with a Google account that can edit it. (' . $msg . ')';
            return new WP_Error('dsq_sheets_' . $code, $msg);
        }
        return is_array($data) ? $data : [];
    }
    public static function spreadsheet_id($input) {
        $input = trim((string)$input);
        if (preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]{20,})#', $input, $m)) return $m[1];
        return preg_match('/^[a-zA-Z0-9_-]{20,}$/D', $input) ? $input : '';
    }
    public static function clean_tab($name) {
        $name = trim(preg_replace('/\s+/', ' ', preg_replace('/[\[\]\*\?:\/\\\\]+/', ' ', (string)$name)));
        return function_exists('mb_substr') ? mb_substr($name, 0, 90) : substr($name, 0, 90);
    }
    private static function range($tab, $cells) { return rawurlencode("'" . str_replace("'", "''", $tab) . "'!" . $cells); }
    /** Make sure the tab exists; returns the spreadsheet's title. */
    private static function ensure_tab($sid, $tab) {
        $info = self::api('GET', self::API . '/' . rawurlencode($sid) . '?fields=properties.title,sheets.properties.title');
        if (is_wp_error($info)) return $info;
        $titles = array_map(static function($s) { return $s['properties']['title'] ?? ''; }, $info['sheets'] ?? []);
        if (!in_array($tab, $titles, true)) {
            $r = self::api('POST', self::API . '/' . rawurlencode($sid) . ':batchUpdate', ['requests'=>[['addSheet'=>['properties'=>['title'=>$tab]]]]]);
            if (is_wp_error($r)) return $r;
        }
        return (string)($info['properties']['title'] ?? '');
    }
    private static function create_spreadsheet($title, $tab) {
        $r = self::api('POST', self::API, ['properties'=>['title'=>$title], 'sheets'=>[['properties'=>['title'=>$tab]]]]);
        if (is_wp_error($r)) return $r;
        return empty($r['spreadsheetId']) ? new WP_Error('dsq_create', 'Google did not create the spreadsheet.') : $r['spreadsheetId'];
    }

    // ---------- form columns and values ----------
    public static function columns($form) {
        $cols = [];
        foreach (self::META as $k => $label) $cols['meta:' . $k] = $label;
        foreach (($form['fields'] ?? []) as $f) {
            if (!empty($f->displayOnly) || in_array($f->type ?? '', ['html', 'section', 'page', 'captcha'], true)) continue;
            $label = trim((string)($f->label ?? ''));
            if ($label === '') $label = trim((string)($f->adminLabel ?? ''));
            $cols['field:' . $f->id] = $label !== '' ? $label : 'Field ' . $f->id;
        }
        return $cols;
    }
    private static function value($form, $entry, $col) {
        [$kind, $key] = explode(':', $col, 2);
        if ($kind === 'meta') {
            if ($key === 'date_created') return get_date_from_gmt((string)($entry['date_created'] ?? ''), 'Y-m-d H:i:s');
            return (string)($entry[$key] ?? '');
        }
        $field = GFAPI::get_field($form, absint($key));
        if (!$field) return '';
        $v = method_exists($field, 'get_value_export') ? $field->get_value_export($entry, (string)$field->id, true) : ($entry[(string)$field->id] ?? '');
        if (is_array($v)) $v = implode(', ', array_filter(array_map('strval', $v), 'strlen'));
        $v = html_entity_decode(wp_strip_all_tags((string)$v), ENT_QUOTES);
        return substr($v, 0, 45000); // Google Sheets cell limit is 50,000 characters
    }
    private static function latest_entry_id($form_id) {
        $e = GFAPI::get_entries($form_id, ['status'=>'active'], ['key'=>'id', 'direction'=>'DESC', 'is_numeric'=>true], ['offset'=>0, 'page_size'=>1]);
        return is_array($e) && $e ? absint($e[0]['id']) : 0;
    }
    private static function entry_count($form_id) {
        return class_exists('GFAPI') && method_exists('GFAPI', 'count_entries') ? (int)GFAPI::count_entries($form_id, ['status'=>'active']) : 0;
    }

    // ---------- sync ----------
    /** Append entries newer than the last synced one. Returns rows added or WP_Error. */
    public static function sync_form($id) {
        $id = absint($id);
        $c = self::form_conf(self::opt(), $id);
        if (empty($c['enabled']) || !$c['sheet_id'] || !$c['tab']) return 0;
        $lock = 'dsq_sheets_lock_' . $id;
        if (get_transient($lock)) return new WP_Error('dsq_busy', 'A sync for this form is already running.');
        set_transient($lock, 1, 10 * MINUTE_IN_SECONDS);
        $form = GFAPI::get_form($id);
        $all = $form ? self::columns($form) : [];
        $cols = array_values(array_intersect(array_keys($all), (array)$c['columns']));
        $added = 0; $error = '';
        if (!$form) $error = 'Form not found.';
        elseif (!$cols) $error = 'Choose at least one field to sync.';
        else {
            $header = self::api('PUT', self::API . '/' . rawurlencode($c['sheet_id']) . '/values/' . self::range($c['tab'], 'A1') . '?valueInputOption=RAW', ['values'=>[array_map(static function($k) use ($all) { return $all[$k]; }, $cols)]]);
            if (is_wp_error($header)) $error = $header->get_error_message();
            $last = absint($c['last_entry_id']);
            while (!$error && $added < self::RUN_LIMIT) {
                $entries = GFAPI::get_entries($id, ['status'=>'active', 'field_filters'=>[['key'=>'id', 'operator'=>'>', 'value'=>$last]]], ['key'=>'id', 'direction'=>'ASC', 'is_numeric'=>true], ['offset'=>0, 'page_size'=>self::BATCH]);
                if (is_wp_error($entries)) { $error = $entries->get_error_message(); break; }
                $rows = []; $max = $last;
                foreach ((array)$entries as $entry) {
                    if (absint($entry['id']) <= $last) continue; // guard if the id filter is ignored
                    $rows[] = array_map(static function($col) use ($form, $entry) { return self::value($form, $entry, $col); }, $cols);
                    $max = max($max, absint($entry['id']));
                }
                if (!$rows) break;
                // RAW: values are stored as typed text, so a submitted "=FORMULA" is never run in the sheet.
                $r = self::api('POST', self::API . '/' . rawurlencode($c['sheet_id']) . '/values/' . self::range($c['tab'], 'A1') . ':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS', ['values'=>$rows]);
                if (is_wp_error($r)) { $error = $r->get_error_message(); break; }
                $last = $max; $added += count($rows);
                $c = self::form_conf(self::opt(), $id);
                self::save_state($id, ['last_entry_id'=>$last, 'rows'=>absint($c['rows']) + count($rows)]);
                if (count((array)$entries) < self::BATCH) break;
            }
        }
        self::save_state($id, ['last_sync'=>time(), 'error'=>$error]);
        delete_transient($lock);
        return $error ? new WP_Error('dsq_sync', $error) : $added;
    }
    public static function cron() {
        if (!self::enabled()) { wp_clear_scheduled_hook(self::HOOK); return; }
        if (!class_exists('GFAPI') || !self::connected()) return;
        $o = self::opt(); $o['last_run'] = time(); self::put($o);
        foreach (array_keys($o['forms']) as $id) self::sync_form($id);
    }
    public static function sync_now() {
        self::guard('dsq_sheets_sync_now');
        if (function_exists('set_time_limit')) @set_time_limit(300);
        $o = self::opt(); $total = 0; $errors = [];
        foreach ($o['forms'] as $id => $c) {
            if (empty($c['enabled'])) continue;
            $r = self::sync_form($id);
            if (is_wp_error($r)) $errors[] = self::form_title($id) . ': ' . $r->get_error_message(); else $total += $r;
        }
        $done = sprintf(_n('%d new row written to Google Sheets.', '%d new rows written to Google Sheets.', $total), $total);
        self::notice($errors ? 'error' : 'success', $errors ? 'Sync failed for ' . implode(' · ', $errors) . ($total ? ' Other forms: ' . $done : '') : $done);
        self::back();
    }
    private static function form_title($id) {
        $f = GFAPI::get_form(absint($id));
        return $f ? (string)$f['title'] : 'Form #' . absint($id);
    }

    // ---------- settings ----------
    public static function save_schedule() {
        self::guard('dsq_sheets_schedule');
        $freq = sanitize_key(wp_unslash($_POST['frequency'] ?? 'manual'));
        if (!isset(self::FREQ[$freq])) $freq = 'manual';
        $o = self::opt(); $o['frequency'] = $freq; self::put($o);
        self::reschedule($freq);
        self::notice('success', $freq === 'manual' ? 'Automatic sync is off. Use Sync now when you need it.' : 'Sync schedule saved: ' . strtolower(self::FREQ[$freq]) . '.');
        self::back();
    }
    private static function reschedule($freq) {
        wp_clear_scheduled_hook(self::HOOK);
        if ($freq !== 'manual') wp_schedule_event(time() + 60, $freq, self::HOOK);
    }
    public static function save_form() {
        $id = absint($_POST['form_id'] ?? 0);
        self::guard('dsq_sheets_form_' . $id);
        $form = class_exists('GFAPI') ? GFAPI::get_form($id) : null;
        if (!$form) wp_die('Form not found.');
        $o = self::opt(); $c = self::form_conf($o, $id);
        $enabled = !empty($_POST['enabled']);
        $tab = self::clean_tab(wp_unslash($_POST['tab'] ?? ''));
        if ($tab === '') $tab = self::clean_tab($form['title']) ?: 'Form ' . $id;
        $link = trim((string)wp_unslash($_POST['sheet'] ?? ''));
        $sid = $link === '' ? '' : self::spreadsheet_id($link);
        $valid = array_keys(self::columns($form));
        $cols = array_values(array_intersect($valid, array_map('strval', (array)wp_unslash($_POST['columns'] ?? []))));
        if ($link !== '' && !$sid) { self::notice('error', 'That does not look like a Google Sheets link. Copy it from the browser address bar of the spreadsheet.'); self::back($id); }
        $title = $c['sheet_title'];
        if ($enabled) {
            if (!self::connected()) { self::notice('error', 'Sign in with Google before turning on sync.'); self::back($id); }
            if (!$cols) { self::notice('error', 'Choose at least one field to sync.'); self::back($id); }
            if (!$sid) {
                $title = $form['title'] . ' – DataSquirrel';
                $sid = self::create_spreadsheet($title, $tab);
                if (is_wp_error($sid)) { self::notice('error', 'Could not create a spreadsheet: ' . $sid->get_error_message()); self::back($id); }
            } else {
                $title = self::ensure_tab($sid, $tab);
                if (is_wp_error($title)) { self::notice('error', $title->get_error_message()); self::back($id); }
            }
        }
        $target_changed = $sid !== $c['sheet_id'] || $tab !== $c['tab'];
        $state = ['enabled'=>$enabled ? 1 : 0, 'sheet_id'=>$sid, 'sheet_title'=>$title, 'tab'=>$tab, 'columns'=>$cols];
        if ($enabled && (!$c['started'] || $target_changed)) {
            $start = ($_POST['start'] ?? 'all') === 'new' ? 'new' : 'all';
            $state += ['started'=>1, 'last_entry_id'=>$start === 'new' ? self::latest_entry_id($id) : 0, 'rows'=>0, 'error'=>''];
        }
        self::save_state($id, $state);
        if ($enabled && ($_POST['do'] ?? '') === 'sync') {
            if (function_exists('set_time_limit')) @set_time_limit(300);
            $r = self::sync_form($id);
            self::notice(is_wp_error($r) ? 'error' : 'success', is_wp_error($r) ? 'Saved, but the sync failed: ' . $r->get_error_message() : 'Saved and synced: ' . sprintf(_n('%d new row.', '%d new rows.', $r), $r));
        } else {
            self::notice('success', $enabled ? 'Sync settings saved for ' . $form['title'] . '.' : 'Sync is off for ' . $form['title'] . '.');
        }
        self::back($id);
    }

    // ---------- screen ----------
    private static function pill($tone, $text) { return '<span class="dsq-pill dsq-pill-' . $tone . '">' . esc_html($text) . '</span>'; }
    private static function ago($t) { return $t ? sprintf('%s ago', human_time_diff($t, time())) : 'never'; }
    public static function nav_dot() { return self::connected() ? ' <span class="dsq-dot is-ok" title="Google Sheets connected"></span>' : ''; }
    public static function render() {
        $o = self::opt();
        $n = get_transient('dsq_sync_notice_' . get_current_user_id());
        if (is_array($n)) { delete_transient('dsq_sync_notice_' . get_current_user_id()); echo '<div class="notice notice-' . ($n[0] === 'error' ? 'error' : 'success') . ' is-dismissible"><p>' . esc_html($n[1]) . '</p></div>'; }
        $post = esc_url(admin_url('admin-post.php'));
        $has_client = $o['client_id'] && $o['client_secret'];
        $connected = $o['refresh_token'] !== '';

        // Google account
        echo '<section class="dsq-panel dsq-sync-account"><div class="dsq-settings-row"><div><h2>Google account</h2><p>DataSquirrel writes form entries into Google Sheets using your own Google sign-in.</p></div>';
        echo $connected ? self::pill('ok', 'Connected' . ($o['email'] ? ' · ' . $o['email'] : '')) : ($has_client ? self::pill('warn', 'Not signed in') : self::pill('off', 'Setup needed'));
        echo '</div>';
        if ($o['error']) echo '<p class="dsq-error">' . esc_html($o['error']) . '</p>';
        if ($connected) {
            echo '<form method="post" action="' . $post . '" class="dsq-inline"><input type="hidden" name="action" value="dsq_google_disconnect">';
            wp_nonce_field('dsq_google_disconnect');
            echo '<button class="button" onclick="return confirm(\'Disconnect Google? Syncing pauses until you sign in again.\')">Disconnect</button></form>';
        } elseif ($has_client) {
            echo '<form method="post" action="' . $post . '" class="dsq-inline"><input type="hidden" name="action" value="dsq_google_connect">';
            wp_nonce_field('dsq_google_connect');
            echo '<button class="button button-primary dsq-google">Sign in with Google</button></form>';
        }
        echo '<details class="dsq-setup"' . ($has_client ? '' : ' open') . '><summary>' . ($has_client ? 'Google Cloud client details' : 'One-time setup (about 10 minutes)') . '</summary>';
        echo '<ol class="dsq-steps-list">';
        echo '<li>Open <a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener">Google Cloud</a> and create a project (any name, e.g. "DataSquirrel ' . esc_html(wp_parse_url(home_url(), PHP_URL_HOST)) . '").</li>';
        echo '<li>Turn on the <a href="https://console.cloud.google.com/apis/library/sheets.googleapis.com" target="_blank" rel="noopener">Google Sheets API</a> for that project.</li>';
        echo '<li>Open <a href="https://console.cloud.google.com/auth/branding" target="_blank" rel="noopener">Google Auth Platform</a>: fill in the app name and your email. Audience: <strong>Internal</strong> if you use Google Workspace, otherwise <strong>External</strong>, then click <strong>Publish app</strong> (in Testing mode Google signs you out after 7 days).</li>';
        echo '<li>Under <a href="https://console.cloud.google.com/auth/clients" target="_blank" rel="noopener">Clients</a>, create a client of type <strong>Web application</strong> and add this <strong>Authorized redirect URI</strong>:<div class="dsq-copy"><code id="dsq-redirect">' . esc_html(self::redirect_uri()) . '</code><button type="button" class="button button-small" data-dsq-copy="dsq-redirect">Copy</button></div></li>';
        echo '<li>Paste the Client ID and Client secret below, save, then click <strong>Sign in with Google</strong>. With an External app Google may say it is unverified: click <em>Advanced</em> and continue, because it is your own app.</li></ol>';
        echo '<form method="post" action="' . $post . '" class="dsq-creds"><input type="hidden" name="action" value="dsq_sheets_creds">';
        wp_nonce_field('dsq_sheets_creds');
        echo '<label>Client ID<input type="text" name="client_id" value="' . esc_attr($o['client_id']) . '" autocomplete="off" spellcheck="false"></label>';
        echo '<label>Client secret<input type="password" name="client_secret" value="" autocomplete="new-password" placeholder="' . esc_attr($o['client_secret'] ? 'Saved. Leave empty to keep it' : '') . '"></label>';
        echo '<button class="button">Save client</button></form></details></section>';

        // Schedule
        $next = wp_next_scheduled(self::HOOK);
        echo '<section class="dsq-panel"><div class="dsq-settings-row"><div><h2>Sync schedule</h2><p>' . ($o['frequency'] === 'manual' || !$next ? 'Automatic sync is off.' : 'Next automatic sync: ' . esc_html(get_date_from_gmt(gmdate('Y-m-d H:i:s', $next), 'j M Y, H:i')) . '.') . ($o['last_run'] ? ' Last automatic run ' . esc_html(self::ago($o['last_run'])) . '.' : '') . '</p></div>';
        echo '<form method="post" action="' . $post . '" class="dsq-inline"><input type="hidden" name="action" value="dsq_sheets_sync_now">';
        wp_nonce_field('dsq_sheets_sync_now');
        echo '<button class="button button-primary"' . ($connected ? '' : ' disabled') . '>Sync all now</button></form></div>';
        echo '<form method="post" action="' . $post . '" class="dsq-settings-row dsq-settings-keys"><input type="hidden" name="action" value="dsq_sheets_schedule">';
        wp_nonce_field('dsq_sheets_schedule');
        echo '<label for="dsq-freq">Sync new entries <small>WordPress runs this when the site gets visits</small></label><select id="dsq-freq" name="frequency">';
        foreach (self::FREQ as $k => $label) echo '<option value="' . esc_attr($k) . '" ' . selected($o['frequency'], $k, false) . '>' . esc_html($label) . '</option>';
        echo '</select><button class="button">Save schedule</button></form></section>';

        // Forms
        $forms = GFAPI::get_forms();
        echo '<div class="dsq-section-head"><h2>Forms</h2><p>Turn on sync for a form, paste the spreadsheet link (or leave it empty to create a new spreadsheet), and choose the fields. Each new entry becomes one row; row 1 holds the column names.</p></div>';
        if (!$forms) { echo '<div class="dsq-panel"><p>No Gravity Forms forms yet.</p></div>'; return; }
        $open = absint($_GET['open'] ?? 0);
        foreach ($forms as $form) self::form_card($form, $o, $connected, count($forms) === 1 || $open === absint($form['id']));
    }
    private static function form_card($form, $o, $connected, $open) {
        $id = absint($form['id']); $c = self::form_conf($o, $id); $cols = self::columns($form);
        $chosen = $c['columns'] ?: array_keys($cols);
        if (!$c['enabled']) $pill = self::pill('off', 'Not syncing');
        elseif ($c['error']) $pill = self::pill('error', 'Sync problem');
        elseif (!$connected) $pill = self::pill('warn', 'Paused: sign in');
        else $pill = self::pill('ok', sprintf(_n('Syncing · %d row', 'Syncing · %d rows', $c['rows']), $c['rows']));
        $sheet_url = $c['sheet_id'] ? 'https://docs.google.com/spreadsheets/d/' . rawurlencode($c['sheet_id']) . '/edit' : '';
        echo '<details class="dsq-form"' . ($open ? ' open' : '') . '><summary><span class="dsq-form-title"><strong>' . esc_html($form['title']) . '</strong><small>Form #' . $id . ($c['enabled'] && $c['sheet_title'] ? ' → ' . esc_html($c['sheet_title'] . ' / ' . $c['tab']) : '') . '</small></span>' . $pill . '</summary>';
        echo '<form class="dsq-form-body" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="dsq_sheets_form"><input type="hidden" name="form_id" value="' . $id . '">';
        wp_nonce_field('dsq_sheets_form_' . $id);
        echo '<div class="dsq-sync-top"><label class="dsq-switch"><input type="checkbox" name="enabled" value="1" ' . checked($c['enabled'], 1, false) . '><span aria-hidden="true"></span>Sync this form to Google Sheets</label>';
        if ($c['enabled'] || $c['last_sync']) {
            echo '<p class="dsq-sync-meta">Last sync ' . esc_html(self::ago($c['last_sync'])) . ' · ' . esc_html(sprintf(_n('%d row written', '%d rows written', $c['rows']), $c['rows'])) . ($sheet_url ? ' · <a href="' . esc_url($sheet_url) . '" target="_blank" rel="noopener">Open sheet ↗</a>' : '') . '</p>';
        }
        echo '</div>';
        if ($c['error']) echo '<p class="dsq-error">' . esc_html($c['error']) . '</p>';
        echo '<div class="dsq-sync-grid"><label>Spreadsheet link<input type="url" name="sheet" value="' . esc_attr($sheet_url) . '" placeholder="https://docs.google.com/spreadsheets/d/… (empty = create a new spreadsheet)"></label>';
        echo '<label>Tab name<input type="text" name="tab" value="' . esc_attr($c['tab'] ?: self::clean_tab($form['title'])) . '" maxlength="90"><small>Created if it does not exist.</small></label></div>';
        $count = self::entry_count($id);
        echo '<fieldset class="dsq-start"' . ($c['started'] ? ' hidden data-started' : '') . '><legend>On the first sync, write</legend>';
        echo '<label><input type="radio" name="start" value="all" checked> All existing entries' . ($count ? ' (' . esc_html(number_format_i18n($count)) . ')' : '') . '</label>';
        echo '<label><input type="radio" name="start" value="new"> Only entries submitted from now on</label>';
        if ($c['started']) echo '<p class="description">Changing the spreadsheet or tab starts that sheet fresh with this choice.</p>';
        echo '</fieldset>';
        echo '<div class="dsq-toolbar"><span>Fields</span><button type="button" class="button button-small" data-dsq-checks="all">All</button><button type="button" class="button button-small" data-dsq-checks="none">None</button></div><div class="dsq-checks">';
        foreach ($cols as $key => $label) {
            echo '<label' . (strpos($key, 'meta:') === 0 ? ' class="is-meta"' : '') . '><input type="checkbox" name="columns[]" value="' . esc_attr($key) . '" ' . checked(in_array($key, $chosen, true), true, false) . '> ' . esc_html($label) . (strpos($key, 'field:') === 0 ? ' <small>#' . esc_html(substr($key, 6)) . '</small>' : '') . '</label>';
        }
        echo '</div><div class="dsq-form-foot"><p class="description">New rows only: edits or deletions in Gravity Forms do not change rows already in the sheet. Values are written as plain text. Changing fields changes the columns for new rows, so use a new tab for a clean layout.</p>';
        echo '<span class="dsq-buttons"><button class="button" name="do" value="save">Save</button><button class="button button-primary" name="do" value="sync"' . ($connected ? '' : ' disabled') . '>Save &amp; sync now</button></span></div></form></details>';
    }
}
DataSquirrel_Sheets::init();
