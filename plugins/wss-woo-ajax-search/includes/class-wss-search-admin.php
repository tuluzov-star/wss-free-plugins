<?php
/** WordPress-native settings page for WSS Woo AJAX Search. */
defined('ABSPATH') || exit;

final class WSS_Woo_Ajax_Search_Admin {
    private static string $hook_suffix = '';

    public static function init(): void {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_init', array(__CLASS__, 'register_settings'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
    }

    public static function menu(): void {
        self::$hook_suffix = (string) add_menu_page(
            'WSS AJAX Search', 'WSS AJAX Search', 'manage_options',
            'wss-woo-ajax-search', array(__CLASS__, 'render'), 'dashicons-search', 59
        );
    }

    public static function register_settings(): void {
        register_setting('wss_woo_search_group', WSS_Woo_Ajax_Search::OPTION, array(
            'type' => 'array',
            'sanitize_callback' => array(__CLASS__, 'sanitize'),
            'default' => WSS_Woo_Ajax_Search::defaults(),
        ));
    }

    public static function sanitize($raw): array {
        $in = is_array($raw) ? $raw : array();
        $defaults = WSS_Woo_Ajax_Search::defaults();
        $types = array_keys(WSS_Woo_Ajax_Search::searchable_types());
        $selected_types = isset($in['post_types']) && is_array($in['post_types'])
            ? array_intersect(array_map('sanitize_key', array_filter($in['post_types'], 'is_string')), $types) : array();
        if (!$selected_types) {
            add_settings_error(WSS_Woo_Ajax_Search::OPTION, 'wss_types', __('Select at least one post type. Product search has been kept.', 'wss-woo-ajax-search'), 'warning');
            $selected_types = array('product');
        }
        $allowed_fields = array('post_title', 'post_excerpt', 'post_content');
        $selected_fields = isset($in['search_fields']) && is_array($in['search_fields'])
            ? array_intersect(array_map('sanitize_key', array_filter($in['search_fields'], 'is_string')), $allowed_fields) : array();

        $meta_string = isset($in['custom_meta_keys']) && is_string($in['custom_meta_keys'])
            ? sanitize_text_field($in['custom_meta_keys']) : '';
        $meta_keys = preg_split('/[\s,;]+/', $meta_string, -1, PREG_SPLIT_NO_EMPTY);
        $meta_keys = array_values(array_unique(array_filter((array) $meta_keys, static function ($key) {
            return WSS_Search_Engine::allowed_meta_key($key);
        })));
        $meta_keys = array_slice($meta_keys, 0, 5);

        if (!$selected_fields && empty($in['search_sku']) && !$meta_keys && empty($in['search_categories'])) {
            add_settings_error(WSS_Woo_Ajax_Search::OPTION, 'wss_fields', __('Select at least one search field. Title search has been enabled.', 'wss-woo-ajax-search'), 'warning');
            $selected_fields = array('post_title');
        }
        $ids = isset($in['category_ids']) && is_array($in['category_ids'])
            ? array_slice(array_values(array_unique(array_filter(array_map('absint', array_filter($in['category_ids'], 'is_scalar'))))), 0, 100) : array();
        $opts = array(
            'post_types'        => array_values($selected_types),
            'search_fields'     => array_values($selected_fields),
            'category_ids'      => $ids,
            'custom_meta_keys'  => implode(', ', $meta_keys),
        );
        foreach (array('search_sku','search_categories','in_stock_only','sentence','show_images','show_prices','show_excerpt','show_post_type') as $bool) {
            $opts[$bool] = empty($in[$bool]) ? 0 : 1;
        }
        $opts['orderby'] = isset($in['orderby']) && in_array($in['orderby'], array('relevance', 'title', 'date'), true) ? $in['orderby'] : 'relevance';
        foreach (array('limit' => array(2, 20), 'min_length' => array(1, 6), 'delay' => array(100, 1000)) as $key => $bounds) {
            $value = isset($in[$key]) ? (int) $in[$key] : (int) $defaults[$key];
            $opts[$key] = max($bounds[0], min($bounds[1], $value));
        }
        foreach (array('placeholder' => 100, 'empty_text' => 120, 'loading_text' => 120) as $key => $len) {
            $value = isset($in[$key]) && is_string($in[$key]) ? sanitize_text_field($in[$key]) : $defaults[$key];
            $opts[$key] = function_exists('mb_substr') ? mb_substr($value, 0, $len) : substr($value, 0, $len);
        }
        foreach (WSS_Woo_Ajax_Search::color_fields() as $key => $token) {
            $hex = isset($in[$key]) && is_string($in[$key]) ? sanitize_hex_color($in[$key]) : null;
            $opts[$key] = $hex ?: $defaults[$key];
        }
        return $opts;
    }

    public static function assets($hook): void {
        if ($hook !== self::$hook_suffix) {
            return;
        }
        $plugin = dirname(__DIR__) . '/wss-woo-ajax-search.php';
        wp_enqueue_style('wss-woo-search-admin', plugins_url('assets/admin.css', $plugin), array(), WSS_Woo_Ajax_Search::VERSION);
        wp_enqueue_script('wss-woo-search-admin', plugins_url('assets/admin.js', $plugin), array(), WSS_Woo_Ajax_Search::VERSION, true);
    }

    private static function checkbox(string $key, string $label, array $opts, string $hint = ''): void {
        printf(
            '<label class="wss-check"><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s><span><strong>%4$s</strong>%5$s</span></label>',
            esc_attr(WSS_Woo_Ajax_Search::OPTION), esc_attr($key), checked(!empty($opts[$key]), true, false),
            esc_html($label), $hint !== '' ? '<small>' . esc_html($hint) . '</small>' : ''
        );
    }

    private static function numeric(string $key, string $label, array $opts, int $min, int $max, int $step = 1, string $unit = ''): void {
        printf(
            '<label class="wss-number"><span>%1$s</span><input type="number" name="%2$s[%3$s]" value="%4$d" min="%5$d" max="%6$d" step="%7$d">%8$s</label>',
            esc_html($label), esc_attr(WSS_Woo_Ajax_Search::OPTION), esc_attr($key), (int) $opts[$key], $min, $max, $step,
            $unit ? '<small>' . esc_html($unit) . '</small>' : ''
        );
    }

    public static function render(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $opts = WSS_Woo_Ajax_Search::settings();
        $types = WSS_Woo_Ajax_Search::searchable_types();
        $categories = taxonomy_exists('product_cat') ? get_terms(array('taxonomy'=>'product_cat','hide_empty'=>false,'orderby'=>'name','number'=>300)) : array();
        $category_label = is_wp_error($categories) ? array() : $categories;
        $option = WSS_Woo_Ajax_Search::OPTION;
        ?>
        <div class="wrap wss-settings">
            <div class="wss-settings__hero">
                <div>
                    <h1>WSS Woo AJAX Search <span class="wss-version">v<?php echo esc_html(WSS_Woo_Ajax_Search::VERSION); ?></span></h1>
                    <p><?php echo esc_html__('Live search for WooCommerce products and WordPress content.', 'wss-woo-ajax-search'); ?></p>
                </div>
                <span class="wss-settings__state">REST API · WP_Query</span>
            </div>
            <?php settings_errors($option); ?>
            <nav class="wss-tabs" role="tablist" aria-label="<?php echo esc_attr__('Settings sections', 'wss-woo-ajax-search'); ?>">
                <button type="button" class="wss-tabs__tab" role="tab" aria-selected="true" aria-controls="wss-tab-sources" id="wss-trigger-sources" data-tab="sources"><?php echo esc_html__('Sources', 'wss-woo-ajax-search'); ?></button>
                <button type="button" class="wss-tabs__tab" role="tab" aria-selected="false" aria-controls="wss-tab-behavior" id="wss-trigger-behavior" data-tab="behavior"><?php echo esc_html__('Search behavior', 'wss-woo-ajax-search'); ?></button>
                <button type="button" class="wss-tabs__tab" role="tab" aria-selected="false" aria-controls="wss-tab-layout" id="wss-trigger-layout" data-tab="layout"><?php echo esc_html__('Results', 'wss-woo-ajax-search'); ?></button>
                <button type="button" class="wss-tabs__tab" role="tab" aria-selected="false" aria-controls="wss-tab-embed" id="wss-trigger-embed" data-tab="embed"><?php echo esc_html__('Installation', 'wss-woo-ajax-search'); ?></button>
                <button type="button" class="wss-tabs__tab" role="tab" aria-selected="false" aria-controls="wss-tab-colors" id="wss-trigger-colors" data-tab="colors"><?php echo esc_html__('Colors', 'wss-woo-ajax-search'); ?></button>
            </nav>
            <form action="options.php" method="post" id="wss-settings-form">
                <?php settings_fields('wss_woo_search_group'); ?>
                <section class="wss-panel" id="wss-tab-sources" role="tabpanel" aria-labelledby="wss-trigger-sources">
                    <h2><?php echo esc_html__('Search scope', 'wss-woo-ajax-search'); ?></h2><p class="description"><?php echo esc_html__('Choose post types. By default only WooCommerce products are searched.', 'wss-woo-ajax-search'); ?></p>
                    <div class="wss-grid">
                        <div class="wss-setting-block"><h3><?php echo esc_html__('Post types', 'wss-woo-ajax-search'); ?></h3><div class="wss-check-stack">
                            <?php foreach ($types as $name => $obj) : ?>
                            <label class="wss-check"><input type="checkbox" name="<?php echo esc_attr($option); ?>[post_types][]" value="<?php echo esc_attr($name); ?>" <?php checked(in_array($name, (array) $opts['post_types'], true)); ?>><span><strong><?php echo esc_html($obj->labels->name); ?></strong><small><?php echo esc_html($name); ?></small></span></label>
                            <?php endforeach; ?>
                        </div></div>
                        <div class="wss-setting-block"><h3><?php echo esc_html__('Search fields', 'wss-woo-ajax-search'); ?></h3><div class="wss-check-stack">
                            <?php foreach (array('post_title'=>__('Name / title', 'wss-woo-ajax-search'),'post_excerpt'=>__('Short description', 'wss-woo-ajax-search'),'post_content'=>__('Full description', 'wss-woo-ajax-search')) as $field => $label) : ?>
                            <label class="wss-check"><input type="checkbox" name="<?php echo esc_attr($option); ?>[search_fields][]" value="<?php echo esc_attr($field); ?>" <?php checked(in_array($field, (array) $opts['search_fields'], true)); ?>><span><strong><?php echo esc_html($label); ?></strong></span></label>
                            <?php endforeach; ?>
                            <?php self::checkbox('search_sku',__('Product SKU', 'wss-woo-ajax-search'), $opts, __('Match part of a WooCommerce SKU', 'wss-woo-ajax-search')); ?>
                            <?php self::checkbox('search_categories',__('Product category names', 'wss-woo-ajax-search'), $opts, __('Include products from categories matching the query', 'wss-woo-ajax-search')); ?>
                        </div>
                        <label class="wss-field"><strong><?php echo esc_html__('Custom fields (meta keys)', 'wss-woo-ajax-search'); ?></strong><input type="text" class="regular-text" name="<?php echo esc_attr($option); ?>[custom_meta_keys]" value="<?php echo esc_attr($opts['custom_meta_keys']); ?>" placeholder="vendor_code, manufacturer"><small><?php echo esc_html__('Enter up to five public keys separated by commas. Exclude fields containing personal data.', 'wss-woo-ajax-search'); ?></small></label>
                        </div>
                    </div>
                    <div class="wss-setting-block"><h3><?php echo esc_html__('Limit WooCommerce categories', 'wss-woo-ajax-search'); ?></h3>
                        <p class="description"><?php echo esc_html__('Leave the selection empty to search the entire catalog. Selected categories include their descendants.', 'wss-woo-ajax-search'); ?></p>
                        <?php if ($category_label) : ?>
                            <select multiple size="7" name="<?php echo esc_attr($option); ?>[category_ids][]" class="wss-category-select" aria-label="<?php echo esc_attr__('Restrict search to these categories', 'wss-woo-ajax-search'); ?>">
                                <?php foreach ($category_label as $category) : ?>
                                    <option value="<?php echo esc_attr((string) $category->term_id); ?>" <?php selected(in_array((int) $category->term_id, (array) $opts['category_ids'], true)); ?>><?php echo esc_html($category->name); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description"><?php echo esc_html__('Use Ctrl / Cmd to select multiple categories. Clear the selection to remove all restrictions.', 'wss-woo-ajax-search'); ?></p>
                        <?php else : ?><p><?php echo esc_html__('No product categories found.', 'wss-woo-ajax-search'); ?></p><?php endif; ?>
                    </div>
                </section>
                <section class="wss-panel" id="wss-tab-behavior" role="tabpanel" aria-labelledby="wss-trigger-behavior" hidden>
                    <h2><?php echo esc_html__('Search behavior settings', 'wss-woo-ajax-search'); ?></h2>
                    <div class="wss-grid">
                        <div class="wss-setting-block"><h3><?php echo esc_html__('Search rules', 'wss-woo-ajax-search'); ?></h3><div class="wss-check-stack">
                            <?php self::checkbox('sentence', __('Match the entire phrase', 'wss-woo-ajax-search'), $opts, __('When disabled, WordPress searches for individual words', 'wss-woo-ajax-search')); ?>
                            <?php self::checkbox('in_stock_only', __('In-stock products only', 'wss-woo-ajax-search'), $opts, __('Hidden and unpublished products are always excluded', 'wss-woo-ajax-search')); ?>
                        </div>
                        <label class="wss-field"><strong><?php echo esc_html__('Sort results', 'wss-woo-ajax-search'); ?></strong>
                            <select name="<?php echo esc_attr($option); ?>[orderby]">
                                <option value="relevance" <?php selected($opts['orderby'], 'relevance'); ?>><?php echo esc_html__('Relevance', 'wss-woo-ajax-search'); ?></option>
                                <option value="title" <?php selected($opts['orderby'], 'title'); ?>><?php echo esc_html__('Name', 'wss-woo-ajax-search'); ?></option>
                                <option value="date" <?php selected($opts['orderby'], 'date'); ?>><?php echo esc_html__('Newest first', 'wss-woo-ajax-search'); ?></option>
                            </select>
                        </label></div>
                        <div class="wss-setting-block"><h3><?php echo esc_html__('Performance and limits', 'wss-woo-ajax-search'); ?></h3><div class="wss-number-grid">
                            <?php self::numeric('min_length',__('Minimum characters', 'wss-woo-ajax-search'),$opts,1,6); ?>
                            <?php self::numeric('limit',__('Number of results', 'wss-woo-ajax-search'),$opts,2,20); ?>
                            <?php self::numeric('delay',__('AJAX delay', 'wss-woo-ajax-search'),$opts,100,1000,50,__('ms', 'wss-woo-ajax-search')); ?>
                        </div><p class="description"><?php echo esc_html__('New input cancels pending requests. On large catalogs only search the custom fields you need.', 'wss-woo-ajax-search'); ?></p></div>
                    </div>
                </section>
                <section class="wss-panel" id="wss-tab-layout" role="tabpanel" aria-labelledby="wss-trigger-layout" hidden>
                    <h2><?php echo esc_html__('Display settings', 'wss-woo-ajax-search'); ?></h2>
                    <div class="wss-grid">
                        <div class="wss-setting-block"><h3><?php echo esc_html__('Result cards', 'wss-woo-ajax-search'); ?></h3><div class="wss-check-stack">
                            <?php self::checkbox('show_images',__('Show thumbnails', 'wss-woo-ajax-search'),$opts); ?>
                            <?php self::checkbox('show_prices',__('Show product prices', 'wss-woo-ajax-search'),$opts); ?>
                            <?php self::checkbox('show_excerpt',__('Show short descriptions', 'wss-woo-ajax-search'),$opts); ?>
                            <?php self::checkbox('show_post_type',__('Show result type', 'wss-woo-ajax-search'),$opts,__('For example, “Product” or “Page”', 'wss-woo-ajax-search')); ?>
                        </div></div>
                        <div class="wss-setting-block"><h3><?php echo esc_html__('Interface text', 'wss-woo-ajax-search'); ?></h3>
                            <?php foreach (array('placeholder'=>__('Search placeholder', 'wss-woo-ajax-search'),'empty_text'=>__('No matches', 'wss-woo-ajax-search'),'loading_text'=>__('Search in progress', 'wss-woo-ajax-search')) as $key => $label) : ?>
                                <label class="wss-field"><strong><?php echo esc_html($label); ?></strong><input type="text" class="regular-text" name="<?php echo esc_attr($option); ?>[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($opts[$key]); ?>"></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <p class="description"><?php echo esc_html__('Press Enter or use the search button to open the results page.', 'wss-woo-ajax-search'); ?></p>
                </section>
                <section class="wss-panel" id="wss-tab-embed" role="tabpanel" aria-labelledby="wss-trigger-embed" hidden>
                    <h2><?php echo esc_html__('Add search to your site', 'wss-woo-ajax-search'); ?></h2>
                    <p><?php echo esc_html__('Insert the shortcode into a Shortcode block, template or widget.', 'wss-woo-ajax-search'); ?></p>
                    <p><code>[wss_woo_ajax_search]</code></p>
                    <p><?php echo esc_html__('You can customize individual widgets.', 'wss-woo-ajax-search'); ?></p>
                    <p><code>[wss_woo_ajax_search placeholder="<?php echo esc_attr__('Search the catalog', 'wss-woo-ajax-search'); ?>" min_length="2"]</code></p>
                    <p><?php echo esc_html__('REST API example', 'wss-woo-ajax-search'); ?> <a href="<?php echo esc_url(rest_url(WSS_Woo_Ajax_Search::REST_NAMESPACE . WSS_Woo_Ajax_Search::REST_PATH) . '?term=' . rawurlencode(__('sample', 'wss-woo-ajax-search'))); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__('search for “sample”', 'wss-woo-ajax-search'); ?></a>.</p>
                    <div class="notice notice-info inline"><p><strong><?php echo esc_html__('Important', 'wss-woo-ajax-search'); ?></strong> <?php echo esc_html__('While Ajax Search Pro is active, it handles its own shortcode', 'wss-woo-ajax-search'); ?> <code>[wpdreams_ajaxsearchpro]</code> <?php echo esc_html__('. Test the WSS shortcode on a separate page before changing the header and deactivating the previous plugin.', 'wss-woo-ajax-search'); ?></p></div>
                </section>
                <section class="wss-panel" id="wss-tab-colors" role="tabpanel" aria-labelledby="wss-trigger-colors" hidden>
                    <h2><?php echo esc_html__('Search widget colors', 'wss-woo-ajax-search'); ?></h2>
                    <p class="description"><?php echo esc_html__('These colors only affect the WSS widget. Other settings and theme colors stay intact.', 'wss-woo-ajax-search'); ?></p>
                    <?php
                    $groups = array(
                        __('Input field', 'wss-woo-ajax-search') => array('color_field_bg'=>__('Field background', 'wss-woo-ajax-search'),'color_field_text'=>__('Field text', 'wss-woo-ajax-search'),'color_placeholder'=>__('Placeholder', 'wss-woo-ajax-search'),'color_field_border'=>__('Field border', 'wss-woo-ajax-search'),'color_focus'=>__('Focus border', 'wss-woo-ajax-search')),
                        __('Buttons', 'wss-woo-ajax-search') => array('color_clear_bg'=>__('Clear button background', 'wss-woo-ajax-search'),'color_clear_icon'=>__('Clear icon', 'wss-woo-ajax-search'),'color_submit_bg'=>__('Search button background', 'wss-woo-ajax-search'),'color_submit_icon'=>__('Search icon', 'wss-woo-ajax-search')),
                        __('Dropdown', 'wss-woo-ajax-search') => array('color_dropdown_bg'=>__('Dropdown background', 'wss-woo-ajax-search'),'color_dropdown_border'=>__('Dropdown border', 'wss-woo-ajax-search'),'color_result_text'=>__('Product name', 'wss-woo-ajax-search'),'color_result_hover'=>__('Hover background', 'wss-woo-ajax-search'),'color_price'=>__('Price', 'wss-woo-ajax-search'),'color_muted'=>__('Secondary text', 'wss-woo-ajax-search'),'color_link'=>__('Categories and “All results” link', 'wss-woo-ajax-search')),
                    );
                    ?>
                    <div class="wss-grid wss-color-groups">
                        <?php foreach ($groups as $group => $colors): ?>
                            <div class="wss-setting-block">
                                <h3><?php echo esc_html($group); ?></h3>
                                <?php foreach ($colors as $key => $label): ?>
                                    <label class="wss-color-setting">
                                        <span><?php echo esc_html($label); ?></span>
                                        <input type="color" name="<?php echo esc_attr($option); ?>[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($opts[$key]); ?>">
                                        <code><?php echo esc_html($opts[$key]); ?></code>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="description"><?php echo esc_html__('The default colors match earlier versions. Select a color in the palette and save your settings to restore it.', 'wss-woo-ajax-search'); ?></p>
                </section>
                <div class="wss-settings__footer"><?php submit_button(__('Save settings', 'wss-woo-ajax-search'), 'primary', 'submit', false); ?><span><?php echo esc_html__('New AJAX requests use your saved settings. Refresh the browser after saving.', 'wss-woo-ajax-search'); ?></span></div>
            </form>
        </div>
        <?php
    }
}
