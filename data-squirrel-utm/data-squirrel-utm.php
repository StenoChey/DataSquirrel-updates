<?php
/**
 * Plugin Name: DataSquirrel – UTM Tracking for Gravity Forms
 * Description: First-touch campaign attribution for all Gravity Forms, with automatic and manual hidden field mapping.
 * Version: 1.6.1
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
    const VERSION = '1.6.1';
    public static function init() {
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue'], 1);
        add_filter('gform_pre_validation', [__CLASS__, 'pre_validation']);
        add_action('gform_pre_submission', [__CLASS__, 'pre_submission']);
        add_action('admin_menu', [__CLASS__, 'admin_menu']);
        add_action('admin_post_data_squirrel_utm_save', [__CLASS__, 'save']);
        add_action('admin_post_dsq_add_fields', [__CLASS__, 'add_fields']);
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
        if (!self::gf_ready() || empty(self::settings()['enabled'])) return;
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
        if (empty(self::settings()['enabled'])) return;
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
        add_action('admin_print_styles-' . $hook, static function() { wp_enqueue_style('data-squirrel-admin', plugins_url('assets/admin.css', __FILE__), [], self::VERSION); wp_enqueue_script('data-squirrel-report', plugins_url('assets/report.js', __FILE__), [], self::VERSION, true); });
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

        if (!self::gf_ready()) { echo '<p>Gravity Forms is not active.</p></div>'; return; }
        $tab = isset($_GET['tab']) && in_array($_GET['tab'],['mapping','reports'],true) ? $_GET['tab'] : 'overview';
        echo '<nav class="nav-tab-wrapper">';
        foreach (['overview'=>'Squirrel Insights','mapping'=>'Squirrel Capture','reports'=>'Squirrel Reports'] as $key=>$label) echo '<a class="nav-tab '.($tab===$key?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=data-squirrel-utm&tab='.$key)).'">'.esc_html($label).'</a>';
        echo '</nav>';
        if ($tab!=='mapping') { self::report(); echo '</div>'; return; }
        $s = self::settings();
        foreach (GFAPI::get_forms() as $f) {
            $fid=absint($f['id']);
            echo '<form id="dsq-add-'.$fid.'" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="dsq_add_fields"><input type="hidden" name="form_id" value="'.$fid.'">';
            wp_nonce_field('dsq_add_fields_'.$fid); echo '</form>';
        }
        if (isset($_GET['dsq_added'])) echo '<div class="notice notice-success is-dismissible"><p>Tracking selection saved. '.absint($_GET['dsq_added']).' new hidden fields created. Historical fields retained.</p></div>';
        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post"><input type="hidden" name="action" value="data_squirrel_utm_save">';
        wp_nonce_field('data_squirrel_utm_save');
        echo '<section class="dsq-panel"><h2>Capture settings</h2><p><label><input type="checkbox" name="enabled" value="1" ' . checked($s['enabled'], 1, false) . '> Enable capture</label></p>';
        echo '<p>Additional custom UTM keys (save before mapping): <input type="text" name="custom_keys" size="65" value="' . esc_attr($s['custom_keys']) . '" placeholder="utm_platform, utm_id"></p>';
        if (isset($_GET['updated'])) echo '<div class="notice notice-success is-dismissible"><p>DataSquirrel settings saved.</p></div>';
        echo '<p class="description">No external requests or tracking cookies. Session storage may require consent; configure your consent manager as needed.</p></section><h2>Form mappings</h2><p>Use matching hidden field labels for automatic mapping, or choose fields manually. Expand each form to configure it.</p>';
        if (self::gf_ready()) foreach (GFAPI::get_forms() as $form) {
            $id = absint($form['id']); $hidden = [];
            foreach (($form['fields'] ?? []) as $field) if (self::is_mappable_hidden($field)) $hidden[$field->id] = $field->label . ' (#' . $field->id . ')';
            $chosen=self::selected_keys($form); $active=self::maps_for_form($form); $historical=self::maps_for_form($form,true);
            echo '<details class="dsq-panel"><summary><strong>'.esc_html($form['title']).'</strong> <span>Form #'.$id.' · '.count($chosen).' selected · '.count($active).' active</span></summary>';
            echo '<p>Select only the data you want to track. Unchecking a field stops DataSquirrel populating it; existing hidden fields and historical entries are retained.</p><div class="dsq-field-options">';
            foreach(self::all_keys() as $key) {
                echo '<label><input form="dsq-add-'.$id.'" type="checkbox" name="selected[]" value="'.esc_attr($key).'" '.checked(in_array($key,$chosen,true),true,false).'> '.esc_html(strtoupper(str_replace('_',' ',$key))).(isset($historical[$key])?' <small>(existing)</small>':'').'</label>';
            }
            echo '</div><p><button type="submit" form="dsq-add-'.$id.'" class="button button-primary">Apply tracking selection</button> <span class="description">Save pending manual mappings first.</span></p>';
            if(count($active)<count($chosen)) echo '<p class="description">Some selected fields are not mapped. Apply your selection to create them.</p>';
            if (!$hidden) {echo '<p>No existing hidden fields. Select your preferred tracking fields above to create them.</p></details>'; continue;}
            echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>Attribution key</th><th>Hidden field</th></tr></thead><tbody>';
            foreach (self::all_keys() as $key) {
                $name = 'maps[' . $id . '][' . $key . ']'; $saved = $s['forms'][$id][$key] ?? '';
                echo '<tr><td><code>' . esc_html($key) . '</code></td><td><select name="' . esc_attr($name) . '"><option value="">Automatic / not mapped</option>';
                foreach ($hidden as $field_id=>$label) echo '<option value="' . absint($field_id) . '" ' . selected((string)$saved,(string)$field_id,false) . '>' . esc_html($label) . '</option>';
                echo '</select></td></tr>';
            }
            echo '</tbody></table></details>';
        }
        submit_button('Save Settings');
        echo '</form><footer class="dsq-footer">DataSquirrel · Built by Stehan van Zyl | Functions Incorporated</footer></div>';
    }
    public static function add_fields() {
        if (!current_user_can('manage_options') || !current_user_can('gravityforms_edit_forms')) wp_die('Not permitted');
        $id=absint($_POST['form_id'] ?? 0);
        check_admin_referer('dsq_add_fields_'.$id);
        if (!self::gf_ready() || !class_exists('GF_Fields')) wp_die('Gravity Forms is unavailable.');
        $form=GFAPI::get_form($id);
        if (!$form || is_wp_error($form)) wp_die('Form not found.');
        $requested=isset($_POST['selected']) && is_array($_POST['selected']) ? wp_unslash($_POST['selected']) : [];
        $chosen=array_values(array_intersect(self::all_keys(),array_filter($requested,'is_string')));
        $missing=array_diff($chosen,array_keys(self::maps_for_form($form,true)));
        $max=0;
        foreach ($form['fields'] as $field) $max=max($max,absint($field->id));
        // Gravity Forms may retain a high-water mark for previously removed fields.
        $max=max($max,absint($form['nextFieldId'] ?? 0));
        // Also reserve historical entry field IDs where supported by Gravity Forms metadata.
        // Do not reuse the current form's existing IDs.
        $added=0;
        foreach ($missing as $key) {
            $label=strtoupper(str_replace('_',' ', $key));
            $field=GF_Fields::create(['type'=>'hidden','id'=>++$max,'formId'=>$id,'label'=>$label,'adminLabel'=>$key,'inputName'=>$key,'allowsPrepopulate'=>false,'isRequired'=>false]);
            if (!$field || is_wp_error($field)) wp_die('Unable to construct tracking field. No changes saved.');
            $form['fields'][]=$field; $added++;
        }
        if ($added) {
            $form['nextFieldId']=$max+1;
            $result=GFAPI::update_form($form);
            if (is_wp_error($result) || !$result) wp_die('Unable to save form. Check Gravity Forms and try again.');
        }
        $s=self::settings(); $s['selected'][$id]=$chosen;
        update_option(self::OPTION,$s,false);
        wp_safe_redirect(admin_url('admin.php?page=data-squirrel-utm&tab=mapping&dsq_added='.$added)); exit;
    }
    public static function save() {
        if (!current_user_can('manage_options')) wp_die('Not permitted');
        check_admin_referer('data_squirrel_utm_save');
        $input = isset($_POST['maps']) && is_array($_POST['maps']) ? wp_unslash($_POST['maps']) : [];
        $custom_keys = isset($_POST['custom_keys']) && is_string($_POST['custom_keys']) ? (string)wp_unslash($_POST['custom_keys']) : '';
        $custom_keys = implode(',', array_slice(array_unique(array_filter(preg_split('/[\s,]+/', strtolower($custom_keys)), static function($k){ return preg_match('/^utm_[a-z0-9_]{1,50}$/D', $k); })), 0, 50));
        $allowed_keys = array_values(array_unique(array_merge(self::KEYS, array_filter(explode(',', $custom_keys)))));
        if (!self::gf_ready()) wp_die('Gravity Forms is unavailable.');
        $forms = [];
        if (self::gf_ready()) foreach (GFAPI::get_forms() as $form) {
            $id = absint($form['id']); $hidden = [];
            foreach (($form['fields'] ?? []) as $field) if (self::is_mappable_hidden($field)) $hidden[absint($field->id)] = true;
            $used = [];
            foreach ($allowed_keys as $key) {
                $field_id = absint($input[$id][$key] ?? 0);
                if ($field_id && isset($hidden[$field_id]) && !isset($used[$field_id])) {
                    $forms[$id][$key] = $field_id; $used[$field_id] = true;
                }
            }
        }
        update_option(self::OPTION, ['enabled'=>empty($_POST['enabled'])?0:1,'forms'=>$forms,'custom_keys'=>$custom_keys,'selected'=>self::settings()['selected']],false);
        wp_safe_redirect(admin_url('admin.php?page=data-squirrel-utm&tab=mapping&updated=1')); exit;
    }
}
DataSquirrel_UTM::init();

require_once __DIR__ . '/includes/github-updater.php';
