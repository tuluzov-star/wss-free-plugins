<?php
/** Advanced search administration, isolated from 0.2 basic settings page. */
defined('ABSPATH') || exit;
final class WSS_Search_Advanced_Admin {
    public static function init(): void {
        add_action('admin_menu',array(__CLASS__,'menu'),100);
        add_action('admin_init',array(__CLASS__,'register'));
        add_action('admin_post_wss_save_profiles',array(__CLASS__,'save_profiles'));
        add_action('admin_post_wss_clear_stats',array(__CLASS__,'clear_stats'));
        add_action('admin_post_wss_export_settings',array(__CLASS__,'export_settings'));
        add_action('admin_post_wss_import_settings',array(__CLASS__,'import_settings'));
    }
    public static function menu(): void {
        add_submenu_page('wss-woo-ajax-search',__('Smart search', 'wss-woo-ajax-search'),__('Smart search', 'wss-woo-ajax-search'),'manage_options','wss-search-advanced',array(__CLASS__,'settings'));
        add_submenu_page('wss-woo-ajax-search',__('Search profiles', 'wss-woo-ajax-search'),__('Profiles', 'wss-woo-ajax-search'),'manage_options','wss-search-profiles',array(__CLASS__,'profiles'));
        add_submenu_page('wss-woo-ajax-search',__('Search analytics', 'wss-woo-ajax-search'),__('Analytics', 'wss-woo-ajax-search'),'manage_options','wss-search-analytics',array(__CLASS__,'analytics'));
    }
    public static function register(): void {
        register_setting('wss_search_advanced_group',WSS_Search_Profiles::ADVANCED,array(
            'type'=>'array','sanitize_callback'=>array('WSS_Search_Profiles','sanitize_advanced'),
            'default'=>WSS_Search_Profiles::advanced_defaults(),
        ));
    }
    private static function header(string $title): void {
        echo '<div class="wrap"><h1>'.esc_html($title).' <small>WSS Woo AJAX Search '.esc_html(WSS_Woo_Ajax_Search::VERSION).'</small></h1>';
        echo '<p>'.esc_html__('Configure the default search in', 'wss-woo-ajax-search').' <a href="'.esc_url(admin_url('admin.php?page=wss-woo-ajax-search')).'">'.esc_html__('the main settings', 'wss-woo-ajax-search').'</a>'.esc_html__('. The theme remains unchanged.', 'wss-woo-ajax-search').'</p>';
    }
    public static function settings(): void {
        if (!current_user_can('manage_options')) return;
        $a=WSS_Search_Profiles::advanced();$name=WSS_Search_Profiles::ADVANCED;
        self::header(__('Smart search settings and performance', 'wss-woo-ajax-search'));
        echo '<form method="post" action="'.esc_url(admin_url('options.php')).'">';settings_fields('wss_search_advanced_group');
        echo '<table class="form-table" role="presentation">';
        $checks=array('transliteration'=>__('Transliteration from Latin characters (limited)', 'wss-woo-ajax-search'),'keyboard_layout'=>__('Correct Russian / English keyboard layout', 'wss-woo-ajax-search'),
            'morphology'=>__('Match common Russian word endings', 'wss-woo-ajax-search'),'typos'=>__('Suggest a correction when no items match', 'wss-woo-ajax-search'),
            'categories_suggestions'=>__('Suggest matching categories', 'wss-woo-ajax-search'),'mobile_fullscreen'=>__('Full-screen results on mobile devices', 'wss-woo-ajax-search'),
            'analytics'=>__('Store search terms and daily counts', 'wss-woo-ajax-search'));
        foreach($checks as $key=>$label){ echo '<tr><th scope="row">'.esc_html($label).'</th><td><label><input type="checkbox" name="'.esc_attr($name).'['.esc_attr($key).']" value="1" '.checked(!empty($a[$key]),true,false).'> '.esc_html__('Enable', 'wss-woo-ajax-search').'</label></td></tr>'; }
        echo '<tr><th scope="row"><label for="wss-synonyms">'.esc_html__('Synonyms', 'wss-woo-ajax-search').'</label></th><td><textarea class="large-text code" id="wss-synonyms" rows="9" name="'.esc_attr($name).'[synonyms]">'.esc_textarea($a['synonyms']).'</textarea><p class="description">'.esc_html__('One group per line, separated by commas. For example, “bicycle, bike”. Each query has up to seven variants.', 'wss-woo-ajax-search').'</p></td></tr>';
        $numbers=array('candidate_limit'=>array(__('Candidates per query', 'wss-woo-ajax-search'),50,350,__('Large catalogs may have additional matches outside the candidate limit', 'wss-woo-ajax-search')),
            'per_page'=>array(__('Results per page', 'wss-woo-ajax-search'),6,30,''), 'analytics_retention'=>array(__('Analytics retention in days', 'wss-woo-ajax-search'),7,365,__('Cleanup runs through WP-Cron', 'wss-woo-ajax-search')),
            'rank_sku'=>array(__('Exact SKU weight', 'wss-woo-ajax-search'),0,150,''),'rank_exact'=>array(__('Exact title weight', 'wss-woo-ajax-search'),0,150,''),
            'rank_prefix'=>array(__('Title prefix weight', 'wss-woo-ajax-search'),0,150,''),'rank_title'=>array(__('Title match weight', 'wss-woo-ajax-search'),0,150,''),
            'rank_category'=>array(__('Category match weight', 'wss-woo-ajax-search'),0,150,''), 'rank_excerpt'=>array(__('Short description weight', 'wss-woo-ajax-search'),0,150,''),
            'rank_content'=>array(__('Full description weight', 'wss-woo-ajax-search'),0,150,''),'rank_stock'=>array(__('In-stock bonus', 'wss-woo-ajax-search'),0,30,__('Keep lower than the exact model weights', 'wss-woo-ajax-search')),
            'rank_accessory_context_penalty'=>array(__('Penalty for “for” or “для” context', 'wss-woo-ajax-search'),0,60,__('A model ranks ahead of accessories for that model. Products are retained. Enter 0 to disable this rule.', 'wss-woo-ajax-search')));
        foreach ($numbers as $key=>$def) {
            echo '<tr><th scope="row"><label for="wss-'.esc_attr($key).'">'.esc_html($def[0]).'</label></th><td><input type="number" id="wss-'.esc_attr($key).'" name="'.esc_attr($name).'['.esc_attr($key).']" min="'.(int)$def[1].'" max="'.(int)$def[2].'" value="'.esc_attr((string)$a[$key]).'">';
            if ($def[3]) echo '<p class="description">'.esc_html($def[3]).'</p>'; echo '</td></tr>';
        }
        echo '</table>';submit_button(__('Save search options', 'wss-woo-ajax-search'));echo '</form>';
        $dictionary=WSS_Search_Typos::state();
        echo '<hr><h2>'.esc_html__('Local spelling dictionary', 'wss-woo-ajax-search').'</h2>';
        $labels=array('not_built'=>__('Not built yet', 'wss-woo-ajax-search'),'building'=>__('Indexing in the background', 'wss-woo-ajax-search'),'ready'=>__('Ready', 'wss-woo-ajax-search'),'error'=>__('Indexing error', 'wss-woo-ajax-search'));
        echo '<p><strong>'.esc_html__('Status', 'wss-woo-ajax-search').'</strong> '.esc_html($labels[$dictionary['status']] ?? $dictionary['status']).esc_html__('. Posts processed: ', 'wss-woo-ajax-search').(int)$dictionary['processed'].'.</p>';
        if ($dictionary['status']==='building') {
            echo '<p>'.esc_html__('WP-Cron builds the dictionary in small batches. Return to this page later to check progress.', 'wss-woo-ajax-search').'</p>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            echo '<input type="hidden" name="action" value="wss_dictionary_resume">';
            wp_nonce_field('wss_dictionary_resume');
            submit_button(__('Check and resume queue', 'wss-woo-ajax-search'),'secondary');
            echo '</form>';
        } else {
            if ($dictionary['status']==='error') echo '<p class="notice notice-error">'.esc_html((string)$dictionary['error']).'</p>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            echo '<input type="hidden" name="action" value="wss_dictionary_rebuild">';
            wp_nonce_field('wss_dictionary_rebuild');
            submit_button($dictionary['status']==='ready'?__('Rebuild dictionary', 'wss-woo-ajax-search'):__('Build dictionary', 'wss-woo-ajax-search'),'secondary');
            echo '</form>';
        }
        echo '<p class="description">'.esc_html__('The dictionary indexes published titles from searchable post types, including products. It updates when you save a post. Turn off spelling suggestions to stop using it. Building the dictionary leaves products unchanged.', 'wss-woo-ajax-search').'</p>';
        echo '<hr><h2>'.esc_html__('Export and import settings', 'wss-woo-ajax-search').'</h2><p>'.esc_html__('The JSON file includes settings and search profiles. Statistics are excluded.', 'wss-woo-ajax-search').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="wss_export_settings">';wp_nonce_field('wss_export_settings');submit_button(__('Download JSON', 'wss-woo-ajax-search'),'secondary');echo '</form>';
        echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="wss_import_settings">';wp_nonce_field('wss_import_settings');echo '<input type="file" accept=".json,application/json" name="wss_file" required>';submit_button(__('Import settings', 'wss-woo-ajax-search'),'secondary');echo '<p class="description">'.esc_html__('Import overwrites your current search settings. Export a backup first.', 'wss-woo-ajax-search').'</p></form></div>';
    }
    public static function profiles(): void {
        if (!current_user_can('manage_options')) return;
        $profiles=WSS_Search_Profiles::all();$types=WSS_Woo_Ajax_Search::searchable_types();
        self::header(__('Search profiles', 'wss-woo-ajax-search'));
        echo '<p>'.esc_html__('The default profile uses the main WSS AJAX Search settings. Additional profiles can have different sources and interface text.', 'wss-woo-ajax-search').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="wss_save_profiles">';wp_nonce_field('wss_save_profiles');
        foreach($profiles as $id=>$data){
            echo '<div class="postbox" style="padding:14px;max-width:900px;margin-bottom:14px"><h2>'.esc_html($data['name']).' <code>'.esc_html($id).'</code></h2>';
            echo '<p>'.esc_html__('Shortcode', 'wss-woo-ajax-search').' <code>[wss_woo_ajax_search id="'.esc_html($id).'"]</code></p>';
            if ($id==='default'){echo '<p>'.esc_html__('Edit in', 'wss-woo-ajax-search').' <a href="'.esc_url(admin_url('admin.php?page=wss-woo-ajax-search')).'">'.esc_html__('the main settings', 'wss-woo-ajax-search').'</a>.</p></div>';continue;}
            $s=(array)$data['settings']; $name='profiles['.$id.']';
            echo '<label>'.esc_html__('Profile name', 'wss-woo-ajax-search').' <input class="regular-text" name="'.esc_attr($name).'[name]" value="'.esc_attr($data['name']).'"></label><p>'.esc_html__('Sources', 'wss-woo-ajax-search').'</p>';
            foreach($types as $type=>$obj) echo '<label style="margin-right:20px"><input type="checkbox" name="'.esc_attr($name).'[settings][post_types][]" value="'.esc_attr($type).'" '.checked(in_array($type,(array)($s['post_types']??array()),true),true,false).'> '.esc_html($obj->labels->name).'</label>';
            echo '<p>'.esc_html__('Search fields', 'wss-woo-ajax-search').'</p>';
            foreach(array('post_title'=>__('Title', 'wss-woo-ajax-search'),'post_excerpt'=>__('Short description', 'wss-woo-ajax-search'),'post_content'=>__('Description', 'wss-woo-ajax-search')) as $field=>$label) echo '<label style="margin-right:20px"><input type="checkbox" name="'.esc_attr($name).'[settings][search_fields][]" value="'.esc_attr($field).'" '.checked(in_array($field,(array)($s['search_fields']??array()),true),true,false).'> '.esc_html($label).'</label>';
            foreach(array('search_sku'=>__('Search by SKU', 'wss-woo-ajax-search'),'search_categories'=>__('Search by category', 'wss-woo-ajax-search')) as $key=>$label) echo '<p><label><input type="checkbox" name="'.esc_attr($name).'[settings]['.esc_attr($key).']" value="1" '.checked(!empty($s[$key]),true,false).'> '.esc_html($label).'</label></p>';
            echo '<p><label>'.esc_html__('Preview results', 'wss-woo-ajax-search').' <input type="number" min="2" max="20" name="'.esc_attr($name).'[settings][limit]" value="'.esc_attr((string)($s['limit']??8)).'"></label></p>';
            echo '<p><label>'.esc_html__('Field placeholder', 'wss-woo-ajax-search').' <input class="regular-text" name="'.esc_attr($name).'[settings][placeholder]" value="'.esc_attr((string)($s['placeholder']??__('Search…', 'wss-woo-ajax-search'))).'"></label></p>';
            echo '<p><label><input type="checkbox" name="delete[]" value="'.esc_attr($id).'"> '.esc_html__('Delete this profile', 'wss-woo-ajax-search').'</label></p></div>';
        }
        echo '<div class="postbox" style="padding:14px;max-width:900px"><h2>'.esc_html__('Create profile', 'wss-woo-ajax-search').'</h2><p><label>'.esc_html__('ID in Latin characters', 'wss-woo-ajax-search').' <input pattern="[a-z][a-z0-9_-]{0,32}" name="new_id" placeholder="catalog"></label></p><p><label>'.esc_html__('Profile name', 'wss-woo-ajax-search').' <input name="new_name" placeholder="'.esc_attr__('Catalog search', 'wss-woo-ajax-search').'"></label></p></div>';
        submit_button(__('Save profiles', 'wss-woo-ajax-search'));echo '</form></div>';
    }
    public static function save_profiles(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden','',array('response'=>403));
        check_admin_referer('wss_save_profiles');
        $raw=isset($_POST['profiles']) && is_array($_POST['profiles']) ? wp_unslash($_POST['profiles']) : array();
        $delete=isset($_POST['delete']) && is_array($_POST['delete']) ? array_map('sanitize_key',wp_unslash($_POST['delete'])) : array();
        foreach ($delete as $id) unset($raw[$id]);
        $new_id=isset($_POST['new_id']) && is_scalar($_POST['new_id']) ? sanitize_key(wp_unslash($_POST['new_id'])) : '';
        if ($new_id!=='' && $new_id!=='default' && !isset($raw[$new_id])) {
            $name=isset($_POST['new_name']) && is_scalar($_POST['new_name']) ? sanitize_text_field(wp_unslash($_POST['new_name'])) : $new_id;
            $raw[$new_id]=array('name'=>$name,'settings'=>array('post_types'=>array('product'),'search_fields'=>array('post_title'),'limit'=>8));
        }
        update_option(WSS_Search_Profiles::OPTION,WSS_Search_Profiles::sanitize_profiles($raw),false);
        wp_safe_redirect(admin_url('admin.php?page=wss-search-profiles&updated=1'));exit;
    }
    public static function analytics(): void {
        if (!current_user_can('manage_options')) return;
        self::header(__('Search analytics', 'wss-woo-ajax-search'));
        if (empty(WSS_Search_Profiles::advanced()['analytics'])) echo '<p><strong>'.esc_html__('Analytics are off.', 'wss-woo-ajax-search').'</strong> '.esc_html__('Enable analytics under Smart search.', 'wss-woo-ajax-search').'</p>';
        global $wpdb;$table=WSS_Search_Analytics::table();
        $rows=$wpdb->get_results("SELECT query_text,profile_id,SUM(searches) AS searches,SUM(clicks) AS clicks,SUM(zero_results) AS zero_results FROM $table GROUP BY profile_id,query_text ORDER BY searches DESC LIMIT 60");
        echo '<table class="widefat striped" style="max-width:1000px"><thead><tr><th>'.esc_html__('Query', 'wss-woo-ajax-search').'</th><th>'.esc_html__('Profile', 'wss-woo-ajax-search').'</th><th>'.esc_html__('Searches', 'wss-woo-ajax-search').'</th><th>'.esc_html__('Clicks', 'wss-woo-ajax-search').'</th><th>'.esc_html__('No results', 'wss-woo-ajax-search').'</th></tr></thead><tbody>';
        foreach((array)$rows as $r)echo '<tr><td>'.esc_html($r->query_text).'</td><td>'.esc_html($r->profile_id).'</td><td>'.(int)$r->searches.'</td><td>'.(int)$r->clicks.'</td><td>'.(int)$r->zero_results.'</td></tr>';
        echo '</tbody></table><p>'.esc_html__('Search terms are stored by day. Filters may miss personal information.', 'wss-woo-ajax-search').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="wss_clear_stats">';wp_nonce_field('wss_clear_stats');submit_button(__('Clear all statistics', 'wss-woo-ajax-search'),'delete');echo '</form></div>';
    }
    public static function clear_stats(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden','',array('response'=>403));
        check_admin_referer('wss_clear_stats');
        global $wpdb;$wpdb->query('DELETE FROM '.WSS_Search_Analytics::table());
        wp_safe_redirect(admin_url('admin.php?page=wss-search-analytics&cleared=1'));exit;
    }
    public static function export_settings(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden','',array('response'=>403));
        check_admin_referer('wss_export_settings');
        $data=array('schema'=>1,'base'=>WSS_Woo_Ajax_Search::settings(),
            'advanced'=>WSS_Search_Profiles::advanced(),'profiles'=>get_option(WSS_Search_Profiles::OPTION,array()),
            'display'=>WSS_Search_Display::settings(),
            'presentation'=>get_option(WSS_Search_Presentation::OPTION,array()));
        nocache_headers();header('Content-Type: application/json; charset=UTF-8');header('Content-Disposition: attachment; filename="wss-search-settings.json"');
        echo wp_json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);exit;
    }
    public static function import_settings(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden','',array('response'=>403));
        check_admin_referer('wss_import_settings');
        if (!isset($_FILES['wss_file']) || !is_array($_FILES['wss_file']) || (int)$_FILES['wss_file']['error']!==UPLOAD_ERR_OK || (int)$_FILES['wss_file']['size']>100000) wp_die(__('Invalid file.', 'wss-woo-ajax-search'),400);
        $file=$_FILES['wss_file']['tmp_name'];
        if (!is_uploaded_file($file)) wp_die(__('Invalid upload.', 'wss-woo-ajax-search'),400);
        $data=json_decode((string)file_get_contents($file),true);
        if (!is_array($data) || ($data['schema']??null)!==1 || !isset($data['base'],$data['advanced'],$data['profiles'])) wp_die(__('Invalid JSON format.', 'wss-woo-ajax-search'),400);
        // Basic settings sanitizer is the same Settings API sanitizer already used by 0.2.0.
        $base=WSS_Woo_Ajax_Search_Admin::sanitize($data['base']);
        $adv=WSS_Search_Profiles::sanitize_advanced($data['advanced']);
        $profiles=WSS_Search_Profiles::sanitize_profiles($data['profiles']);
        update_option(WSS_Woo_Ajax_Search::OPTION,$base,false);
        update_option(WSS_Search_Profiles::ADVANCED,$adv,false);
        update_option(WSS_Search_Profiles::OPTION,$profiles,false);
        if (isset($data['display']) && is_array($data['display'])) {
            update_option(WSS_Search_Display::OPTION,WSS_Search_Display::sanitize($data['display']),false);
        }
        if (isset($data['presentation']) && is_array($data['presentation'])) {
            $allowed_ids = array_merge(array('default'),array_keys($profiles));
            update_option(WSS_Search_Presentation::OPTION,
                WSS_Search_Presentation::sanitize_collection($data['presentation'],$allowed_ids),false);
        }
        wp_safe_redirect(admin_url('admin.php?page=wss-search-advanced&imported=1'));exit;
    }
}
