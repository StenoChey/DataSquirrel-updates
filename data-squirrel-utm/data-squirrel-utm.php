<?php
/**
 * Plugin Name: DataSquirrel – UTM Tracking for Gravity Forms
 * Description: First-touch campaign attribution for all Gravity Forms, with automatic and manual hidden field mapping, and entry sync to Google Sheets.
 * Version: 1.8.0
 * Update URI: https://github.com/StenoChey/DataSquirrel-updates
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Stehan van Zyl | Functions Incorporated
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: data-squirrel-utm
 */
if (!defined('ABSPATH')) exit;
final class DataSquirrel_UTM {
    const OPTION = 'data_squirrel_utm_settings';
    const KEYS = ['utm_source','utm_medium','utm_campaign','utm_term','utm_keyword','utm_content','utm_id','utm_source_platform','utm_creative_format','utm_marketing_tactic','gclid','gbraid','wbraid','fbclid','msclkid','ttclid','li_fat_id','landing_page','referrer','captured_at'];
    const VERSION = '1.8.0';
    public static function init() {
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue'], 1);
        add_filter('gform_pre_validation', [__CLASS__, 'pre_validation']);
        add_action('gform_pre_submission', [__CLASS__, 'pre_submission']);
        add_action('admin_menu', [__CLASS__, 'admin_menu']);
        add_action('admin_post_data_squirrel_utm_save', [__CLASS__, 'save']);
        add_action('admin_post_dsq_save_form', [__CLASS__, 'save_form']);
        add_action('admin_post_dsq_features', [__CLASS__, 'save_features']);
    }
    // ---------- feature switches ----------
    const FEATURES_OPTION = 'data_squirrel_features';
    const FEATURES = [
        'utm'     => ['UTM tracking', 'Captures UTMs and ad click IDs from the page URL and fills the mapped hidden fields when a form is submitted. Adds the Squirrel Capture tab.'],
        'reports' => ['Reporting', 'Monthly lead-source insights and printable reports from your Gravity Forms entries. Adds the Squirrel Insights and Squirrel Reports tabs.'],
        'sync'    => ['Google Sheets sync', 'Writes Gravity Forms entries to Google Sheets on a schedule or on demand. Adds the Squirrel Sync tab.'],
    ];
    /** Features locked in wp-config.php: define('DATASQUIRREL_FEATURES', 'utm,reports'); lists the ones that are on. */
    public static function features_locked() { return defined('DATASQUIRREL_FEATURES') && is_string(DATASQUIRREL_FEATURES); }
    public static function features() {
        if (self::features_locked()) {
            $on = preg_split('/[\s,]+/', strtolower(DATASQUIRREL_FEATURES), -1, PREG_SPLIT_NO_EMPTY);
            $out = [];
            foreach (array_keys(self::FEATURES) as $k) $out[$k] = in_array($k, $on, true);
            return $out;
        }
        $saved = get_option(self::FEATURES_OPTION, null);
        if (!is_array($saved)) {
            // Before 1.8.0 everything was on: keep tracking and reports, keep sync only where it was already set up.
            $sheets = get_option('data_squirrel_sheets', []);
            $saved = ['utm' => true, 'reports' => true, 'sync' => is_array($sheets) && (!empty($sheets['refresh_token']) || !empty($sheets['client_id']))];
        }
        $out = [];
        foreach (array_keys(self::FEATURES) as $k) $out[$k] = !empty($saved[$k]);
        return $out;
    }
    public static function feature_on($key) { return !empty(self::features()[$key]); }
    public static function save_features() {
        if (!current_user_can('manage_options')) wp_die('Not permitted', 403);
        check_admin_referer('dsq_features');
        if (!self::features_locked()) {
            $on = isset($_POST['features']) && is_array($_POST['features']) ? array_map('strval', wp_unslash($_POST['features'])) : [];
            $new = [];
            foreach (array_keys(self::FEATURES) as $k) $new[$k] = in_array($k, $on, true);
            update_option(self::FEATURES_OPTION, $new, false);
            DataSquirrel_Sheets::apply_feature($new['sync']);
        }
        wp_safe_redirect(admin_url('admin.php?page=data-squirrel-utm&tab=features&saved=1')); exit;
    }
    private static function tabs() {
        $tabs = [];
        if (self::feature_on('reports')) $tabs['overview'] = 'Squirrel Insights';
        if (self::feature_on('utm')) $tabs['mapping'] = 'Squirrel Capture';
        if (self::feature_on('reports')) $tabs['reports'] = 'Squirrel Reports';
        if (self::feature_on('sync')) $tabs['sync'] = 'Squirrel Sync';
        $tabs['features'] = 'Features';
        return $tabs;
    }
    private static function features_tab() {
        if (isset($_GET['saved'])) echo '<div class="notice notice-success is-dismissible"><p><strong>Features saved.</strong> Turned-off features stop running; their settings and data are kept for when you turn them back on.</p></div>';
        $locked = self::features_locked(); $on = self::features();
        echo '<form class="dsq-panel dsq-features" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="dsq_features">';
        wp_nonce_field('dsq_features');
        echo '<h2>Features</h2><p>Choose which parts of DataSquirrel run on this site. A feature that is off does nothing and its tab is hidden; its settings, fields and entries stay.</p>';
        if ($locked) echo '<p class="dsq-locked">These switches are set in <code>wp-config.php</code> (<code>DATASQUIRREL_FEATURES</code>) for this environment and cannot be changed here.</p>';
        echo '<ul class="dsq-feature-list">';
        foreach (self::FEATURES as $key => $info) {
            echo '<li><label class="dsq-switch"><input type="checkbox" name="features[]" value="'.esc_attr($key).'" aria-label="'.esc_attr($info[0]).'" '.checked($on[$key], true, false).($locked ? ' disabled' : '').'><span aria-hidden="true"></span></label><div><strong>'.esc_html($info[0]).'</strong><p>'.esc_html($info[1]).'</p></div>'.($on[$key] ? '<span class="dsq-pill dsq-pill-ok">On</span>' : '<span class="dsq-pill dsq-pill-off">Off</span>').'</li>';
        }
        echo '</ul>';
        echo '<div class="dsq-form-foot"><p class="description">Per environment: add <code>define( \'DATASQUIRREL_FEATURES\', \'utm,reports\' );</code> to wp-config.php to fix which features are on (leave one out to switch it off).</p>'.($locked ? '' : '<button class="button button-primary">Save features</button>').'</div></form>';
    }
    private static function settings() {
        $s = get_option(self::OPTION, []);
        return wp_parse_args(is_array($s) ? $s : [], ['forms' => [], 'enabled' => 1, 'custom_keys' => '', 'selected' => []]);
    }
    private static function all_keys() {
        $s = self::settings();
        $custom = preg_split('/[\s,]+/', (string)$s['custom_keys'], -1, PREG_SPLIT_NO_EMPTY);
        $custom = array_filter($custom, static function($k) {return preg_match('/^utm_[a-z0-9_]{1,50}$/D', $k);});
        return array_values(array_unique(array_merge(self::KEYS, $custom)));
    }
    private static function gf_ready() { return class_exists('GFAPI'); }
    // Administrators get Gravity Forms access through gform_full_access, not the individual caps,
    // so ask Gravity Forms itself (it checks both) instead of current_user_can('gravityforms_edit_forms').
    private static function can_edit_forms() {
        if (class_exists('GFCommon') && method_exists('GFCommon', 'current_user_can_any')) return (bool)GFCommon::current_user_can_any('gravityforms_edit_forms');
        return current_user_can('gform_full_access') || current_user_can('gravityforms_edit_forms');
    }
    // Gravity Forms supports both a dedicated Hidden field and a regular single-input
    // field whose Advanced > Visibility setting is Hidden. Handle both forms safely.
    private static function is_mappable_hidden($field) {
        if (!is_object($field) || !isset($field->id)) return false;
        $type = isset($field->type) ? (string)$field->type : '';
        $visibility = isset($field->visibility) ? (string)$field->visibility : '';
        $input_type = isset($field->inputType) ? (string)$field->inputType : '';
        // Only basic single-input types can be safely populated with input_{id}.
        if ($type === 'hidden' || $input_type === 'hidden') return true;
        return $visibility === 'hidden' && in_array($type, ['text', 'textarea'], true);
    }
    public static function enqueue() {
        if (!self::feature_on('utm') || !self::gf_ready() || empty(self::settings()['enabled'])) return;
        wp_enqueue_script('data-squirrel-utm', plugins_url('assets/capture.js', __FILE__), [], self::VERSION, false);
        $maps = [];
        foreach (GFAPI::get_forms() as $form) $maps[(string)$form['id']] = self::maps_for_form($form);
        wp_add_inline_script('data-squirrel-utm', 'window.DataSquirrelUTM=' . wp_json_encode(['keys'=>self::all_keys(), 'maps'=>$maps]) . ';', 'before');
    }
    private static function normalize($name) {
        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower((string)$name)), '_');
    }
    private static function maps_for_form($form, $historical = false) {
        $saved = self::settings()['forms'][(string)absint($form['id'])] ?? [];
        $keys = self::all_keys(); $maps = []; $used = []; $eligible = [];
        foreach ($form['fields'] ?? [] as $field) if (self::is_mappable_hidden($field)) $eligible[(int)$field->id] = $field;
        foreach ($saved as $key => $id) {
            $id = absint($id);
            if (in_array($key, $keys, true) && isset($eligible[$id]) && !isset($used[$id])) { $maps[$key] = $id; $used[$id] = true; }
        }
        foreach ($eligible as $id => $field) {
            if (isset($used[$id])) continue;
            foreach ([$field->inputName ?? '', $field->adminLabel ?? '', $field->label ?? ''] as $name) {
                $key = self::normalize($name);
                if (in_array($key, $keys, true) && !isset($maps[$key])) { $maps[$key] = $id; $used[$id] = true; break; }
            }
        }
        if (!$historical) $maps = array_intersect_key($maps, array_flip(self::selected_keys($form, $maps)));
        return $maps;
    }
    private static function selected_keys($form, $existing = null) {
        $settings = self::settings(); $id = absint($form['id']);
        if (isset($settings['selected'][$id]) && is_array($settings['selected'][$id]))
            return array_values(array_intersect(self::all_keys(), $settings['selected'][$id]));
        return array_keys($existing ?? self::maps_for_form($form, true));
    }
    public static function pre_validation($form) {
        self::pre_submission($form);
        return $form;
    }
    public static function pre_submission($form) {
        if (!self::feature_on('utm') || empty(self::settings()['enabled'])) return;
        $raw = $_POST['_data_squirrel_utm_payload'] ?? '';
        if (!is_string($raw) || strlen($raw) > 32000) return;
        $decoded = json_decode(wp_unslash($raw), true);
        if (!is_array($decoded) || !isset($decoded['values']) || !is_array($decoded['values'])) return;
        $values = $decoded['values'];
        foreach (self::maps_for_form($form) as $key => $id) {
            if ($key === 'captured_at') $value = $decoded['captured_at'] ?? '';
            else $value = $values[$key] ?? '';
            if (!is_string($value) || $value === '') continue;
            if (in_array($key, ['landing_page','referrer'], true)) {
                $parts = wp_parse_url($value);
                if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http','https'], true)) continue;
                $value = esc_url_raw($parts['scheme'].'://'.$parts['host'].($parts['path'] ?? '/'));
            } else { $value = sanitize_text_field(substr($value, 0, 250)); }
            if ($value !== '') $_POST['input_' . $id] = wp_slash($value);
        }
    }
    public static function admin_menu() {
         $hook = add_menu_page('DataSquirrel UTM Tracking', 'DataSquirrel', 'manage_options', 'data-squirrel-utm', [__CLASS__, 'mapping'], plugins_url('assets/menu-icon.png', __FILE__), 57);
        add_action('admin_print_styles-' . $hook, static function() { wp_enqueue_style('data-squirrel-admin', plugins_url('assets/admin.css', __FILE__), [], self::VERSION); wp_enqueue_script('data-squirrel-admin', plugins_url('assets/admin.js', __FILE__), [], self::VERSION, true); });
    }
    private static function report_source($entry, $map) {
        $get = static function($key) use ($entry,$map) { return isset($map[$key]) ? strtolower(trim((string)($entry[(string)$map[$key]] ?? ''))) : ''; };
        $source = $get('utm_source');
        $aliases = ['Google'=>['google','google_ads','googleads','google.com','adwords','google_cpc'], 'Facebook'=>['facebook','fb','facebook.com','fb_ads','facebook_ads'], 'Instagram'=>['instagram','ig','instagram.com'], 'LinkedIn'=>['linkedin','linkedin.com','li','linkedin_ads'], 'Microsoft / Bing'=>['bing','microsoft','microsoft_ads','bing.com'], 'TikTok'=>['tiktok','tik_tok','tiktok.com'], 'Meta (unspecified)'=>['meta','meta_ads'], 'Email'=>['email','newsletter','mailchimp']];
        if ($source !== '') {
            $source = self::normalize($source);
            foreach ($aliases as $label=>$names) foreach ($names as $name) if ($source === self::normalize($name)) return $label;
            return 'Other tagged sources';
        }
        foreach (['gclid'=>'Google','gbraid'=>'Google','wbraid'=>'Google','fbclid'=>'Meta (unspecified)','msclkid'=>'Microsoft / Bing','ttclid'=>'TikTok','li_fat_id'=>'LinkedIn'] as $key=>$label) if ($get($key) !== '') return $label;
        return 'Unattributed';
    }
    private static function month_range($month) {
        $start = new DateTimeImmutable($month.'-01 00:00:00', wp_timezone());
        $end = $start->modify('+1 month');
        $utc = new DateTimeZone('UTC');
        return ['status'=>'active','start_date'=>$start->setTimezone($utc)->format('Y-m-d H:i:s'),'end_date'=>$end->modify('-1 second')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }
    private static function monthly_data($forms, $month) {
        $criteria=self::month_range($month); $rows=[]; $counts=[]; $campaigns=[]; $scanned=0;
        foreach ($forms as $f) {
            $map=self::maps_for_form($f, true); $local=[]; $offset=0;
            do {
                $batch=GFAPI::get_entries(absint($f['id']),$criteria,['key'=>'id','direction'=>'ASC'],['offset'=>$offset,'page_size'=>250]);
                if (is_wp_error($batch)||!is_array($batch)) return null;
                foreach ($batch as $entry) {
                    if (++$scanned>50000) return null;
                    $source=self::report_source($entry,$map); $local[$source]=($local[$source]??0)+1; $counts[$source]=($counts[$source]??0)+1;
                    $campaign=isset($map['utm_campaign'])?trim((string)($entry[(string)$map['utm_campaign']]??'')):'';
                    if ($campaign!=='') { $key=$source.' / '.$campaign; $campaigns[$key]=($campaigns[$key]??0)+1; }
                }
                $offset+=count($batch);
            } while(count($batch)===250);
            $rows[absint($f['id'])]=['title'=>$f['title'],'counts'=>$local];
        }
        arsort($counts); arsort($campaigns);
        return ['rows'=>$rows,'counts'=>$counts,'campaigns'=>$campaigns,'total'=>$scanned];
    }
    private static function report_month() {
        $month=isset($_GET['month'])&&is_string($_GET['month'])?sanitize_text_field(wp_unslash($_GET['month'])):'';
        return preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month)&&$month<=wp_date('Y-m')?$month:wp_date('Y-m');
    }
    private static function pct($n,$total) { return $total?number_format(100*$n/$total,1).'%':'—'; }
    private static function change($n,$previous) { return $previous? sprintf('%+.1f%%',100*($n-$previous)/$previous):($n?'New activity':'—'); }
    private static function report() {
        $forms=GFAPI::get_forms(null,false); $chosen=isset($_GET['form_id'])?absint($_GET['form_id']):0;
        $month=self::report_month(); $previous=(new DateTimeImmutable($month.'-01',wp_timezone()))->modify('-1 month')->format('Y-m');
        $tab=isset($_GET['tab'])&&$_GET['tab']==='reports'?'reports':'overview';
        $print=$tab==='reports';
        echo '<section class="dsq-panel dsq-report"><h2>'.($print?'Squirrel Reports':'Squirrel Insights').'</h2><p class="dsq-no-print">Calendar-month lead performance. Select a form or view all forms together.</p><form method="get" class="dsq-filters dsq-no-print"><input type="hidden" name="page" value="data-squirrel-utm"><input type="hidden" name="tab" value="'.esc_attr($tab).'"><label>Form <select name="form_id"><option value="0">All forms</option>';
        foreach($forms as $f) echo '<option value="'.absint($f['id']).'" '.selected($chosen,$f['id'],false).'>'.esc_html($f['title']).'</option>';
        echo '</select></label> <label>Month <input type="month" name="month" value="'.esc_attr($month).'" max="'.esc_attr(wp_date('Y-m')).'"></label> <button class="button button-primary">Apply filters</button></form>';
        if($chosen) $forms=array_values(array_filter($forms,static function($f)use($chosen){return absint($f['id'])===$chosen;}));
        if(!$forms){echo '<p>No matching forms.</p></section>';return;}
        $a=self::monthly_data($forms,$month); $b=self::monthly_data($forms,$previous);
        if($a===null||$b===null){echo '<p>Report unavailable: entry query failed or 50,000-entry limit per month reached. Select one form.</p></section>';return;}
        $total=$a['total']; $old=$b['total']; $known=$total-($a['counts']['Unattributed']??0);
        $scope=$chosen?$forms[0]['title']:'All forms';
        echo '<div class="dsq-report-heading"><h2>'.esc_html(get_bloginfo('name')).' — Lead performance</h2><p>'.esc_html($scope.' | '.$month.' vs '.$previous).'</p></div>';
        if($month===wp_date('Y-m')) echo '<p><strong>Current month is incomplete.</strong> Comparison is against the full previous month.</p>';
        if($print) echo '<p class="dsq-no-print">Print or save as PDF using your browser, then send the report manually. No emails are sent automatically. <button type="button" id="dsq-print" class="button button-primary">Print / Save PDF</button></p>';
        echo '<div class="dsq-metrics"><div><small>Submissions</small><strong>'.esc_html(number_format_i18n($total)).'</strong></div><div><small>Previous month</small><strong>'.esc_html(number_format_i18n($old)).'</strong></div><div><small>Monthly change</small><strong>'.esc_html(self::change($total,$old)).'</strong></div><div><small>Attributed</small><strong>'.esc_html(self::pct($known,$total)).'</strong></div></div><h3>Lead sources</h3>';
        $sources=array_unique(array_merge(array_keys($a['counts']),array_keys($b['counts'])));
        echo '<table class="widefat striped"><thead><tr><th>Source</th><th>Leads</th><th>Share of all leads</th><th>Previous</th><th>Change</th></tr></thead><tbody>';
        foreach($sources as $source){$n=$a['counts'][$source]??0;$p=$b['counts'][$source]??0;echo '<tr><td>'.esc_html($source).'</td><td>'.$n.'</td><td>'.esc_html(self::pct($n,$total)).'<progress max="'.max(1,$total).'" value="'.$n.'"></progress></td><td>'.$p.'</td><td>'.esc_html(self::change($n,$p)).'</td></tr>';}
        echo '</tbody></table><h3>Performance by form</h3><table class="widefat striped"><thead><tr><th>Form</th><th>Leads</th><th>Previous</th><th>Change</th><th>Attributed</th></tr></thead><tbody>';
        foreach($a['rows'] as $id=>$r){$n=array_sum($r['counts']);$p=array_sum($b['rows'][$id]['counts']??[]);echo '<tr><td>'.esc_html($r['title']).'</td><td>'.$n.'</td><td>'.$p.'</td><td>'.esc_html(self::change($n,$p)).'</td><td>'.esc_html(self::pct($n-($r['counts']['Unattributed']??0),$n)).'</td></tr>';}
        echo '</tbody></table><h3>Sources by form</h3>';
        foreach($a['rows'] as $id=>$r){$n=array_sum($r['counts']);echo '<div class="dsq-form-report"><h4>'.esc_html($r['title']).'</h4>';foreach($r['counts'] as $source=>$c)echo '<p>'.esc_html($source.' — '.$c.' ('.self::pct($c,$n).')').'</p>';if(!$n)echo '<p>No submissions.</p>';echo '</div>';}
        echo '<h3>Top campaigns</h3><table class="widefat striped"><thead><tr><th>Source / campaign</th><th>Leads</th></tr></thead><tbody>';
        foreach(array_slice($a['campaigns'],0,10,true) as $campaign=>$n)echo '<tr><td>'.esc_html($campaign).'</td><td>'.$n.'</td></tr>';
        if(!$a['campaigns'])echo '<tr><td colspan="2">No mapped campaign data.</td></tr>';
        echo '</tbody></table><p class="description">Active entries only; spam and trash excluded. Percentages include unattributed entries. Uses current field mappings; historical missing data cannot be reconstructed. Calendar months use the WordPress site timezone. Meta click IDs alone cannot distinguish Facebook and Instagram. Counts are submissions, not unique people or conversion rates.</p><p>DataSquirrel · Stehan van Zyl | Functions Incorporated</p></section>';
    }
    public static function mapping() {
        if (!current_user_can('manage_options')) wp_die('Not permitted');
        echo '<div class="wrap dsq"><header class="dsq-hero"><img src="' . esc_url(plugins_url('assets/data-squirrel-icon-256.png', __FILE__)) . '" alt=""><div><span class="dsq-kicker">LEAD ATTRIBUTION · V' . esc_html(self::VERSION) . '</span><h1>DataSquirrel</h1><h2>Capture. Stash. Connect.</h2><p>Never lose a lead’s trail. Capture campaign data and connect it to your Gravity Forms entries.</p><small>Developed by Stehan van Zyl | Functions Incorporated</small></div></header><div class="dsq-steps"><div><b>01 · Capture</b><p>Collect UTMs and advertising click IDs from the URL.</p></div><div><b>02 · Stash</b><p>Retain first-touch data in the current tab for up to 24 hours.</p></div><div><b>03 · Connect</b><p>Map attribution to native Gravity Forms hidden fields.</p></div></div>';

        $tabs = self::tabs();
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : array_key_first($tabs);
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $key=>$label) echo '<a class="nav-tab '.($tab===$key?'nav-tab-active':'').($key==='features'?' dsq-tab-features':'').'" href="'.esc_url(admin_url('admin.php?page=data-squirrel-utm&tab='.$key)).'">'.esc_html($label).($key==='sync'?DataSquirrel_Sheets::nav_dot():'').'</a>';
        echo '</nav>';
        if ($tab==='features') { self::features_tab(); echo '<footer class="dsq-footer">DataSquirrel · Built by Stehan van Zyl | Functions Incorporated</footer></div>'; return; }
        if (!self::gf_ready()) { echo '<p>Gravity Forms is not active.</p></div>'; return; }
        if ($tab==='sync') { DataSquirrel_Sheets::render(); echo '<footer class="dsq-footer">DataSquirrel · Built by Stehan van Zyl | Functions Incorporated</footer></div>'; return; }
        if ($tab!=='mapping') { self::report(); echo '</div>'; return; }
        self::capture_tab();
        echo '<footer class="dsq-footer">DataSquirrel · Built by Stehan van Zyl | Functions Incorporated</footer></div>';
    }
    const LABELS = [
        'utm_source'=>['Source','Where the visit came from, e.g. google, facebook, newsletter'],
        'utm_medium'=>['Medium','Type of traffic, e.g. cpc, email, social'],
        'utm_campaign'=>['Campaign','Campaign name, e.g. spring_sale'],
        'utm_term'=>['Term','Paid search keyword'],
        'utm_keyword'=>['Keyword','Keyword (alternative to term)'],
        'utm_content'=>['Content','Ad or link variant'],
        'utm_id'=>['Campaign ID','Campaign ID from the ad platform'],
        'utm_source_platform'=>['Source platform','Platform that manages the campaign'],
        'utm_creative_format'=>['Creative format','e.g. video, banner'],
        'utm_marketing_tactic'=>['Marketing tactic','e.g. remarketing, prospecting'],
        'gclid'=>['Google Ads click','Google Ads click ID'],
        'gbraid'=>['Google Ads click (iOS app)','Google Ads iOS app click ID'],
        'wbraid'=>['Google Ads click (iOS web)','Google Ads iOS web click ID'],
        'fbclid'=>['Meta click','Facebook or Instagram click ID'],
        'msclkid'=>['Microsoft Ads click','Microsoft / Bing Ads click ID'],
        'ttclid'=>['TikTok click','TikTok Ads click ID'],
        'li_fat_id'=>['LinkedIn click','LinkedIn Ads click ID'],
        'landing_page'=>['Landing page','First page the visitor arrived on'],
        'referrer'=>['Referring site','Site the visitor came from'],
        'captured_at'=>['First visit time','When the campaign data was captured'],
    ];
    const GROUPS = ['utm'=>'Campaign (UTM)', 'clicks'=>'Ad click IDs', 'visit'=>'Visit details'];
    const COMMON = ['utm_source','utm_medium','utm_campaign','utm_term','utm_content'];
    private static function key_group($key) {
        if (in_array($key, ['gclid','gbraid','wbraid','fbclid','msclkid','ttclid','li_fat_id'], true)) return 'clicks';
        if (in_array($key, ['landing_page','referrer','captured_at'], true)) return 'visit';
        return 'utm';
    }
    private static function key_label($key) {
        return self::LABELS[$key] ?? [ucfirst(str_replace('_', ' ', preg_replace('/^utm_/', '', $key))), 'Custom UTM key'];
    }
    private static function capture_tab() {
        $s = self::settings();
        if (isset($_GET['dsq_saved'])) {
            $added = absint($_GET['dsq_added'] ?? 0);
            echo '<div class="notice notice-success is-dismissible"><p><strong>Tracking saved.</strong> '.($added ? esc_html(sprintf(_n('%d hidden field was added to the form.', '%d hidden fields were added to the form.', $added), $added)) : 'No new fields were needed.').'</p></div>';
        }
        if (isset($_GET['updated'])) echo '<div class="notice notice-success is-dismissible"><p><strong>Capture settings saved.</strong></p></div>';
        echo '<form class="dsq-panel dsq-settings" action="'.esc_url(admin_url('admin-post.php')).'" method="post"><input type="hidden" name="action" value="data_squirrel_utm_save">';
        wp_nonce_field('data_squirrel_utm_save');
        echo '<div class="dsq-settings-row"><div><h2>Capture</h2><p>Reads campaign data from the page URL and keeps it for this browser tab (up to 24 hours). No cookies and no external requests.</p></div>';
        echo '<label class="dsq-switch"><input type="checkbox" name="enabled" value="1" '.checked($s['enabled'], 1, false).'><span aria-hidden="true"></span>Capture on</label></div>';
        echo '<div class="dsq-settings-row dsq-settings-keys"><label for="dsq-custom">Extra UTM keys <small>optional, comma separated</small></label><input id="dsq-custom" type="text" name="custom_keys" value="'.esc_attr($s['custom_keys']).'" placeholder="utm_platform, utm_audience"><button class="button">Save settings</button></div>';
        echo '<p class="description">Session storage may need visitor consent in some regions; set this up in your consent manager.</p></form>';
        $forms = GFAPI::get_forms();
        echo '<div class="dsq-section-head"><h2>Forms</h2><p>For each form, tick the data to store with every entry and click <strong>Save</strong>. DataSquirrel adds the hidden fields it needs and fills them when the form is submitted. Already have hidden fields? Pick them under <em>Stored in</em>.</p></div>';
        if (!$forms) { echo '<div class="dsq-panel"><p>No Gravity Forms forms yet.</p></div>'; return; }
        foreach ($forms as $form) self::form_card($form, count($forms) === 1 || absint($_GET['dsq_saved'] ?? 0) === absint($form['id']));
    }
    private static function form_card($form, $open) {
        $id = absint($form['id']); $hidden = [];
        foreach (($form['fields'] ?? []) as $field) if (self::is_mappable_hidden($field)) $hidden[(int)$field->id] = ($field->label !== '' ? $field->label : 'Hidden field') . ' (#' . $field->id . ')';
        $chosen = self::selected_keys($form); $active = self::maps_for_form($form); $current = self::maps_for_form($form, true);
        $missing = count(array_diff($chosen, array_keys($active)));
        if (!$chosen) { $tone = 'off'; $pill = 'Not tracking'; }
        elseif ($missing) { $tone = 'warn'; $pill = sprintf(_n('%d needs a field', '%d need a field', $missing), $missing); }
        else { $tone = 'ok'; $pill = sprintf(_n('Tracking %d item', 'Tracking %d items', count($chosen)), count($chosen)); }
        echo '<details class="dsq-form"'.($open ? ' open' : '').'><summary><span class="dsq-form-title"><strong>'.esc_html($form['title']).'</strong><small>Form #'.$id.' · '.esc_html(sprintf(_n('%d hidden field', '%d hidden fields', count($hidden)), count($hidden))).'</small></span><span class="dsq-pill dsq-pill-'.$tone.'">'.esc_html($pill).'</span></summary>';
        echo '<form class="dsq-form-body" method="post" action="'.esc_url(admin_url('admin-post.php')).'" data-dsq-form><input type="hidden" name="action" value="dsq_save_form"><input type="hidden" name="form_id" value="'.$id.'">';
        wp_nonce_field('dsq_save_form_'.$id);
        echo '<div class="dsq-toolbar"><span>Select</span><button type="button" class="button button-small" data-dsq-select="'.esc_attr(implode(',', self::COMMON)).'">Common UTMs</button><button type="button" class="button button-small" data-dsq-select="all">All</button><button type="button" class="button button-small" data-dsq-select="">None</button></div>';
        $grouped = [];
        foreach (self::all_keys() as $key) $grouped[self::key_group($key)][] = $key;
        foreach (self::GROUPS as $g => $title) {
            if (empty($grouped[$g])) continue;
            echo '<table class="dsq-table"><caption>'.esc_html($title).'</caption><thead><tr><th class="dsq-col-track"><span class="screen-reader-text">Track</span></th><th>Data</th><th class="dsq-col-field">Stored in</th><th class="dsq-col-status">Status</th></tr></thead><tbody>';
            foreach ($grouped[$g] as $key) {
                [$name, $desc] = self::key_label($key); $on = in_array($key, $chosen, true); $fid = $current[$key] ?? 0; $uid = 'dsq-'.$id.'-'.$key;
                echo '<tr class="dsq-row'.($on ? ' is-on' : '').'"><td class="dsq-col-track"><input type="checkbox" id="'.esc_attr($uid).'" name="selected[]" value="'.esc_attr($key).'" '.checked($on, true, false).'></td>';
                echo '<td><label for="'.esc_attr($uid).'"><strong>'.esc_html($name).'</strong> <code>'.esc_html($key).'</code><small>'.esc_html($desc).'</small></label></td>';
                echo '<td class="dsq-col-field"><select name="maps['.esc_attr($key).']" aria-label="'.esc_attr('Field for '.$name).'"><option value="">New hidden field</option>';
                foreach ($hidden as $hid => $label) echo '<option value="'.$hid.'" '.selected($fid, $hid, false).'>'.esc_html($label).'</option>';
                echo '</select></td><td class="dsq-col-status"><span class="dsq-status" data-status></span></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<div class="dsq-form-foot"><p class="description">New fields are added to the end of the form as Hidden fields. Unticking stops filling a field; the field and past entries stay.</p><button class="button button-primary">Save tracking</button></div></form></details>';
    }
    public static function save_form() {
        if (!current_user_can('manage_options')) wp_die('Not permitted', 403);
        $id = absint($_POST['form_id'] ?? 0);
        check_admin_referer('dsq_save_form_'.$id);
        if (!self::gf_ready() || !class_exists('GF_Fields')) wp_die('Gravity Forms is unavailable.');
        $form = GFAPI::get_form($id);
        if (!$form || is_wp_error($form)) wp_die('Form not found.');
        $keys = self::all_keys();
        $requested = isset($_POST['selected']) && is_array($_POST['selected']) ? wp_unslash($_POST['selected']) : [];
        $chosen = array_values(array_intersect($keys, array_filter($requested, 'is_string')));
        $input = isset($_POST['maps']) && is_array($_POST['maps']) ? wp_unslash($_POST['maps']) : [];
        $eligible = [];
        foreach ($form['fields'] as $field) if (self::is_mappable_hidden($field)) $eligible[(int)$field->id] = true;
        $manual = []; $used = [];
        foreach ($keys as $key) {
            $fid = absint($input[$key] ?? 0);
            if ($fid && isset($eligible[$fid]) && !isset($used[$fid])) { $manual[$key] = $fid; $used[$fid] = true; }
        }
        $before = self::settings(); $s = $before; $s['forms'][$id] = $manual; $s['selected'][$id] = $chosen;
        update_option(self::OPTION, $s, false);
        $missing = array_diff($chosen, array_keys(self::maps_for_form($form, true)));
        $added = 0;
        if ($missing) {
            if (!self::can_edit_forms()) { update_option(self::OPTION, $before, false); wp_die('You need permission to edit Gravity Forms forms to add tracking fields. Nothing was changed.', 403); }
            $max = 0;
            foreach ($form['fields'] as $field) $max = max($max, absint($field->id));
            $max = max($max, absint($form['nextFieldId'] ?? 0) - 1);
            foreach ($missing as $key) {
                $field = GF_Fields::create(['type'=>'hidden','id'=>++$max,'formId'=>$id,'label'=>strtoupper(str_replace('_', ' ', $key)),'adminLabel'=>$key,'inputName'=>$key,'allowsPrepopulate'=>false,'isRequired'=>false]);
                if (!$field || is_wp_error($field)) wp_die('Unable to construct tracking field. No changes saved.');
                $form['fields'][] = $field; $s['forms'][$id][$key] = $max; $added++;
            }
            $form['nextFieldId'] = $max + 1;
            $result = GFAPI::update_form($form);
            if (is_wp_error($result) || !$result) wp_die('Unable to save form. Check Gravity Forms and try again.');
            update_option(self::OPTION, $s, false);
        }
        wp_safe_redirect(admin_url('admin.php?page=data-squirrel-utm&tab=mapping&dsq_saved='.$id.'&dsq_added='.$added)); exit;
    }
    public static function save() {
        if (!current_user_can('manage_options')) wp_die('Not permitted', 403);
        check_admin_referer('data_squirrel_utm_save');
        $custom_keys = isset($_POST['custom_keys']) && is_string($_POST['custom_keys']) ? (string)wp_unslash($_POST['custom_keys']) : '';
        $custom_keys = implode(',', array_slice(array_unique(array_filter(preg_split('/[\s,]+/', strtolower($custom_keys)), static function($k){ return preg_match('/^utm_[a-z0-9_]{1,50}$/D', $k); })), 0, 50));
        $s = self::settings(); $s['enabled'] = empty($_POST['enabled']) ? 0 : 1; $s['custom_keys'] = $custom_keys;
        update_option(self::OPTION, $s, false);
        wp_safe_redirect(admin_url('admin.php?page=data-squirrel-utm&tab=mapping&updated=1')); exit;
    }
}
DataSquirrel_UTM::init();

require_once __DIR__ . '/includes/github-updater.php';
require_once __DIR__ . '/includes/sheets.php';
register_deactivation_hook(__FILE__, ['DataSquirrel_Sheets', 'deactivate']);
