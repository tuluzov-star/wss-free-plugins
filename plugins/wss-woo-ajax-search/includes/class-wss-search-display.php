<?php
/** Presentation policy and HTML fragments for searchable, filterable results. */
defined('ABSPATH') || exit;

final class WSS_Search_Display {
    public const OPTION = 'wss_search_result_display';

    public static function defaults(): array {
        return array(
            'mode' => 'theme', // WooCommerce content-product.php, including active theme overrides.
            'columns' => 3,
            'container_width' => 1200,
            'image' => 1, 'title' => 1, 'price' => 1, 'rating' => 1,
            'review_count' => 1, 'stock' => 1, 'sale_badge' => 1,
            'category' => 0, 'sku' => 0, 'excerpt' => 0, 'cart' => 1,
        );
    }
    public static function settings(): array {
        $stored = get_option(self::OPTION, array());
        return array_merge(self::defaults(), is_array($stored) ? $stored : array());
    }
    public static function sanitize($raw): array {
        $raw = is_array($raw) ? $raw : array();
        $out = array();
        $out['mode'] = in_array(($raw['mode'] ?? ''),array('theme','custom'),true) ? $raw['mode'] : 'theme';
        $out['columns'] = max(2,min(5,absint($raw['columns'] ?? 3)));
        $out['container_width'] = max(760,min(1600,absint($raw['container_width'] ?? 1200)));
        foreach (array('image','title','price','rating','review_count','stock','sale_badge','category','sku','excerpt','cart') as $key) {
            $out[$key] = empty($raw[$key]) ? 0 : 1;
        }
        return $out;
    }
    public static function init_admin(): void {
        add_action('admin_post_wss_search_clear_thumbnail_cache', array('WSS_Search_Thumbnails','clear_cache_action'));
        add_action('admin_menu',array(__CLASS__,'menu'),110);
        add_action('admin_init',static function(): void {
            register_setting('wss_result_display_group',self::OPTION,array('type'=>'array',
                'sanitize_callback'=>array(__CLASS__,'sanitize'),'default'=>self::defaults()));
            register_setting('wss_result_display_group',WSS_Search_Thumbnails::OPTION,array('type'=>'array',
                'sanitize_callback'=>array('WSS_Search_Thumbnails','sanitize'), 'default'=>array('enabled'=>0,'source'=>'')));
        });
    }
    public static function menu(): void {
        add_submenu_page('wss-woo-ajax-search',__('Result appearance', 'wss-woo-ajax-search'),__('Cards and results', 'wss-woo-ajax-search'),
            'manage_options','wss-search-display',array(__CLASS__,'admin_page'));
    }
    public static function admin_page(): void {
        if (!current_user_can('manage_options')) return;
        $s=self::settings();
        $labels=array(
            'image'=>__('Product image', 'wss-woo-ajax-search'), 'title'=>__('Title', 'wss-woo-ajax-search'), 'price'=>__('Price including discounts', 'wss-woo-ajax-search'),
            'rating'=>__('Star rating', 'wss-woo-ajax-search'), 'review_count'=>__('Review count', 'wss-woo-ajax-search'),
            'stock'=>__('Availability', 'wss-woo-ajax-search'), 'sale_badge'=>__('Sale badge', 'wss-woo-ajax-search'), 'category'=>__('Categories', 'wss-woo-ajax-search'),
            'sku'=>__('SKU', 'wss-woo-ajax-search'), 'excerpt'=>__('Short description', 'wss-woo-ajax-search'), 'cart'=>__('Add to cart / choose variation', 'wss-woo-ajax-search'),
        );
        echo '<div class="wrap"><h1>'.esc_html__('WSS product cards and results page', 'wss-woo-ajax-search').'</h1>';
        if (isset($_GET['wss_thumb_removed'])) {
            echo '<div class="notice notice-success is-dismissible"><p>'.esc_html__('Thumbnail cache cleared. Files removed', 'wss-woo-ajax-search').' '.esc_html((string)absint($_GET['wss_thumb_removed'])).'.</p></div>';
        }
        echo '<p>'.esc_html__('WooCommerce theme cards use the', 'wss-woo-ajax-search').' <code>content-product.php</code> '.esc_html__('template from your active theme, including its hooks, prices and ratings. The fields below apply only to WSS cards.', 'wss-woo-ajax-search').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('options.php')).'">';
        settings_fields('wss_result_display_group');
        echo '<table class="form-table" role="presentation"><tr><th>'.esc_html__('Card mode', 'wss-woo-ajax-search').'</th><td>';
        foreach (array('theme'=>__('WooCommerce / active theme', 'wss-woo-ajax-search'),'custom'=>__('Custom WSS cards', 'wss-woo-ajax-search')) as $id=>$label) {
            echo '<label style="display:block;margin:0 0 8px"><input type="radio" name="'.esc_attr(self::OPTION).'[mode]" value="'.esc_attr($id).'" '.checked($s['mode'],$id,false).'> '.esc_html($label).'</label>';
        }
        echo '</td></tr><tr><th><label for="wss-display-columns">'.esc_html__('Desktop columns', 'wss-woo-ajax-search').'</label></th><td><input type="number" id="wss-display-columns" min="2" max="5" name="'.esc_attr(self::OPTION).'[columns]" value="'.esc_attr((string)$s['columns']).'"><p class="description">'.esc_html__('The classic layout shows up to three columns alongside the filters. Mobile screens use a responsive grid.', 'wss-woo-ajax-search').'</p></td></tr>';
        echo '<tr><th><label for="wss-container-width">'.esc_html__('Maximum results width in px', 'wss-woo-ajax-search').'</label></th><td><input type="number" id="wss-container-width" min="760" max="1600" step="10" name="'.esc_attr(self::OPTION).'[container_width]" value="'.esc_attr((string)$s['container_width']).'"><p class="description">'.esc_html__('Match the width to your theme container. The results fit the screen.', 'wss-woo-ajax-search').'</p></td></tr>';
        echo '<tr><th>'.esc_html__('WSS card elements', 'wss-woo-ajax-search').'</th><td>';
        foreach($labels as $key=>$label) {
            echo '<label style="display:block;margin:0 0 9px"><input type="checkbox" name="'.esc_attr(self::OPTION).'['.esc_attr($key).']" value="1" '.checked(!empty($s[$key]),true,false).'> '.esc_html($label).'</label>';
        }
        echo '</td></tr>';
        $thumbnails=WSS_Search_Thumbnails::settings();
        echo '<tr><th>'.esc_html__('Thumbnails for a staging site', 'wss-woo-ajax-search').'</th><td>';
        echo '<input type="hidden" name="'.esc_attr(WSS_Search_Thumbnails::OPTION).'[enabled]" value="0">';
        echo '<label><input type="checkbox" name="'.esc_attr(WSS_Search_Thumbnails::OPTION).'[enabled]" value="1" '.checked(!empty($thumbnails['enabled']),true,false).'> '.esc_html__('Generate and cache smaller images for search results', 'wss-woo-ajax-search').'</label>';
        echo '<p><label for="wss-media-source">'.esc_html__('HTTPS image source for a staging site with an incomplete media library', 'wss-woo-ajax-search').'</label></p>';
        echo '<input class="regular-text" type="url" id="wss-media-source" placeholder="https://media.example.org" name="'.esc_attr(WSS_Search_Thumbnails::OPTION).'[source]" value="'.esc_attr($thumbnails['source']).'">';
        echo '<p><label for="wss-thumb-refresh">'.esc_html__('Check cache freshness on access', 'wss-woo-ajax-search').'</label> ';
        echo '<select id="wss-thumb-refresh" name="'.esc_attr(WSS_Search_Thumbnails::OPTION).'[refresh_hours]">';
        foreach ([24=>__('Every 24 hours', 'wss-woo-ajax-search'),168=>__('Every 7 days', 'wss-woo-ajax-search'),720=>__('Every 30 days', 'wss-woo-ajax-search')] as $hours=>$label) {
            echo '<option value="'.esc_attr((string)$hours).'" '.selected((int)$thumbnails['refresh_hours'],$hours,false).'>'.esc_html($label).'</option>';
        }
        echo '</select></p>';
        echo '<p class="description">'.esc_html__('If a thumbnail is missing or stale, the next request fetches its source and resizes it to 100 or 300 px. A failed refresh retains the cached copy. Leave this off on production sites.', 'wss-woo-ajax-search').'</p>';
        echo '</td></tr></table>';
        submit_button(__('Save appearance', 'wss-woo-ajax-search'));
        echo '</form>';
        echo '<h2>'.esc_html__('Thumbnail cache', 'wss-woo-ajax-search').'</h2><p>'.esc_html__('Delete WSS-generated files in', 'wss-woo-ajax-search').' <code>uploads/wss-search-thumbs/</code>'.esc_html__('. The next search recreates them. Other media remain untouched.', 'wss-woo-ajax-search').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        echo '<input type="hidden" name="action" value="wss_search_clear_thumbnail_cache">';
        wp_nonce_field('wss_search_clear_thumbnails');
        echo '<button type="submit" class="button button-secondary">'.esc_html__('Clear thumbnail cache', 'wss-woo-ajax-search').'</button></form>';
        echo '<p><strong>'.esc_html__('Result filters', 'wss-woo-ajax-search').'</strong> '.esc_html__('use AJAX and list categories from matching products only. Without JavaScript, the form submits via GET.', 'wss-woo-ajax-search').'</p></div>';
    }

    /** Always expose first and last page, with a short window around the active page. */
    public static function pagination_numbers(int $current,int $pages): array {
        if ($pages<=1) return array();
        $current=max(1,min($pages,$current));
        if ($pages<=9) return range(1,$pages);
        $keep=array(1,2,$pages-1,$pages);
        for($i=max(1,$current-2);$i<=min($pages,$current+2);$i++) $keep[]=$i;
        $keep=array_values(array_unique($keep));sort($keep,SORT_NUMERIC);
        $out=array();$previous=0;
        foreach($keep as $i) {
            if ($previous>0 && $i-$previous===2) $out[]=$previous+1;
            elseif($previous>0 && $i-$previous>2) $out[]='…';
            $out[]=$i;
            $previous=$i;
        }
        return $out;
    }

    /** Render the component shared by the full page and the read-only REST endpoint. */
    public static function render(array $c): void {
        if (trim((string)($c['term'] ?? '')) === '') {
            echo '<p class="wss-search-page__empty wss-search-page__empty--cleared" role="status">'.esc_html__('Enter a search term to see results.', 'wss-woo-ajax-search').'</p>';
            return;
        }
        $f = $c['f']; $p = $c['profile']; $data = $c['data']; $display = self::settings();
        $presentation = $c['presentation'] ?? WSS_Search_Presentation::get($p['id']);
        $catalog = WSS_Search_Presentation::is_catalog($presentation);
        if ($catalog) {
            if ($presentation['card_mode'] !== 'inherit') $display['mode'] = $presentation['card_mode'];
            $display['columns'] = $presentation['columns'];
            if ($display['mode'] === 'custom') {
                $display['excerpt'] = $presentation['show_excerpt'];
                $display['rating'] = $presentation['show_rating'];
                $display['stock'] = $presentation['show_stock'];
            }
        }
        $supports_product = in_array('product',(array)$p['settings']['post_types'],true) && taxonomy_exists('product_cat');
        ?>
        <?php // Reuse the same server-rendered intro in both layouts: only its location changes. ?>
        <?php ob_start(); ?>
        <?php if ($catalog && !empty($presentation['hero_enabled'])): ?>
          <section class="wss-catalog-hero" aria-label="<?php echo esc_attr__('Promotional banner', 'wss-woo-ajax-search'); ?>">
            <?php if ($presentation['hero_image']): ?><img class="wss-catalog-hero__image" src="<?php echo esc_url($presentation['hero_image']); ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
            <div class="wss-catalog-hero__copy">
              <?php if ($presentation['hero_kicker']): ?><span class="wss-catalog-hero__eyebrow"><?php echo esc_html($presentation['hero_kicker']); ?></span><?php endif; ?>
              <?php if ($presentation['hero_title']): ?><h2><?php echo esc_html($presentation['hero_title']); ?></h2><?php endif; ?>
              <?php if ($presentation['hero_text']): ?><p><?php echo esc_html($presentation['hero_text']); ?></p><?php endif; ?>
            </div>
          </section>
        <?php endif; ?>
        <div class="wss-search-page__summary<?php echo $catalog ? ' wss-search-page__summary--catalog' : ''; ?>" role="status" aria-live="polite">
          <span><?php echo $catalog ? esc_html__('Products found', 'wss-woo-ajax-search') : esc_html__('Results found', 'wss-woo-ajax-search'); ?> <strong><?php echo esc_html((string)$data['total']); ?></strong></span>
          <?php if (!empty($data['truncated'])): ?><small><?php echo esc_html__('Only the first matches are shown. Refine your search.', 'wss-woo-ajax-search'); ?></small><?php endif; ?>
          <?php if ($catalog): ?>
            <form class="wss-search-page__toolbar-sort" method="get" action="<?php echo esc_url(home_url('/')); ?>" aria-label="<?php echo esc_attr__('Sort results', 'wss-woo-ajax-search'); ?>">
              <input type="hidden" name="wss_results" value="1">
              <input type="hidden" name="wss_q" value="<?php echo esc_attr($c['term']); ?>">
              <input type="hidden" name="wss_profile" value="<?php echo esc_attr($p['id']); ?>">
              <?php if ($f['category']): ?><input type="hidden" name="wss_cat" value="<?php echo esc_attr((string)$f['category']); ?>"><?php endif; ?>
              <?php if ($f['stock']): ?><input type="hidden" name="wss_stock" value="1"><?php endif; ?>
              <?php foreach(array('min_price','max_price') as $price_key): if ($f[$price_key] !== ''): ?>
                <input type="hidden" name="wss_<?php echo esc_attr($price_key); ?>" value="<?php echo esc_attr((string)$f[$price_key]); ?>">
              <?php endif; endforeach; ?>
              <label for="wss-toolbar-sort"><?php echo esc_html__('Sort order', 'wss-woo-ajax-search'); ?></label>
              <select id="wss-toolbar-sort" name="wss_sort">
                <?php foreach (array('relevance'=>__('Relevance', 'wss-woo-ajax-search'),'title'=>__('Name', 'wss-woo-ajax-search'),'price_asc'=>__('Lowest price first', 'wss-woo-ajax-search'),'price_desc'=>__('Highest price first', 'wss-woo-ajax-search')) as $key=>$label): ?>
                  <option value="<?php echo esc_attr($key); ?>" <?php selected($f['sort'],$key); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
              </select>
              <button class="wss-catalog-apply" type="submit"><?php echo esc_html__('Apply', 'wss-woo-ajax-search'); ?></button>
            </form>
          <?php endif; ?>
        </div>
        <?php
          // Classic markup stays in its original location for existing sites.
          // Catalog mode aligns its hero and toolbar with the product grid,
          // opposite the sidebar as in a full WooCommerce catalog.
          $results_intro = (string)ob_get_clean();
          if (!$catalog) echo $results_intro; // Internal, already escaped HTML.
        ?>
        <div class="wss-search-page__layout">
          <aside class="wss-search-page__filters" aria-label="<?php echo esc_attr__('Filter results', 'wss-woo-ajax-search'); ?>">
            <?php if ($catalog): ?><h2 class="wss-search-page__filters-title"><?php echo esc_html__('Filters', 'wss-woo-ajax-search'); ?></h2><?php endif; ?>
            <?php
              $active_filter_count = (int)($f['category'] > 0)
                + (int)($f['stock'] === 1)
                + (int)($f['min_price'] !== '' || $f['max_price'] !== '')
                + (int)($f['sort'] !== 'relevance');
            ?>
            <button class="wss-search-page__mobile-toggle" type="button" aria-expanded="false" aria-controls="wss-search-page-filter-form" hidden>
              <span class="wss-search-page__mobile-toggle-label"><?php echo esc_html__('Filters', 'wss-woo-ajax-search'); ?></span>
              <?php if ($active_filter_count): ?><span class="wss-search-page__mobile-filter-count" aria-label="<?php echo esc_attr(sprintf(__('Active filters: %d', 'wss-woo-ajax-search'),$active_filter_count)); ?>"><?php echo esc_html((string)$active_filter_count); ?></span><?php endif; ?>
              <svg class="wss-search-page__mobile-chevron" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
            <form class="wss-search-page__filter-form" id="wss-search-page-filter-form" method="get" action="<?php echo esc_url(home_url('/')); ?>">
              <input type="hidden" name="wss_results" value="1">
              <input type="hidden" name="wss_q" value="<?php echo esc_attr($c['term']); ?>">
              <input type="hidden" name="wss_profile" value="<?php echo esc_attr($p['id']); ?>">
              <?php if ($supports_product): ?>
                <label for="wss-r-category"><?php echo esc_html__('Category', 'wss-woo-ajax-search'); ?></label>
                <span class="wss-search-page__category-control">
                  <select name="wss_cat" id="wss-r-category">
                    <option value=""><?php echo esc_html__('All matching categories', 'wss-woo-ajax-search'); ?></option>
                    <?php foreach ((array)($data['facets'] ?? array()) as $cat): ?>
                      <option value="<?php echo esc_attr((string)$cat['id']); ?>" <?php selected((int)$f['category'],(int)$cat['id']); ?>><?php echo esc_html($cat['name'].' ('.$cat['count'].')'); ?></option>
                    <?php endforeach; ?>
                  </select>
                  <span class="wss-search-page__category-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" focusable="false"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                </span>
                <label class="wss-search-page__check"><input type="checkbox" name="wss_stock" value="1" <?php checked($f['stock'],1); ?>><?php echo esc_html__(' In stock only', 'wss-woo-ajax-search'); ?></label>
                <?php
                $bounds=(array)($data['price_bounds'] ?? array());
                $price_min=isset($bounds['min']) && is_numeric($bounds['min']) ? (int)floor((float)$bounds['min']) : null;
                $price_max=isset($bounds['max']) && is_numeric($bounds['max']) ? (int)ceil((float)$bounds['max']) : null;
                $currency=function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '₽';
                ?>
                <fieldset class="wss-search-page__price-filter">
                  <legend><?php echo esc_html__('Price', 'wss-woo-ajax-search'); ?></legend>
                  <div class="wss-search-page__price-inputs">
                    <label for="wss-r-min"><?php echo esc_html__('From ', 'wss-woo-ajax-search'); ?><input type="number" id="wss-r-min" step="1" min="0" name="wss_min_price" inputmode="numeric" placeholder="<?php echo esc_attr((string)($price_min ?? '')); ?>" value="<?php echo esc_attr((string)$f['min_price']); ?>"></label>
                    <label for="wss-r-max"><?php echo esc_html__('To ', 'wss-woo-ajax-search'); ?><input type="number" id="wss-r-max" step="1" min="0" name="wss_max_price" inputmode="numeric" placeholder="<?php echo esc_attr((string)($price_max ?? '')); ?>" value="<?php echo esc_attr((string)$f['max_price']); ?>"></label>
                    <span class="wss-search-page__currency"><?php echo esc_html($currency); ?></span>
                  </div>
                  <?php if ($price_min!==null && $price_max!==null && $price_max>$price_min):
                    $selected_min=$f['min_price']!=='' ? max($price_min,min($price_max,(float)$f['min_price'])) : $price_min;
                    $selected_max=$f['max_price']!=='' ? max($price_min,min($price_max,(float)$f['max_price'])) : $price_max;
                    $selected_min=min($selected_min,$selected_max);
                  ?>
                    <div class="wss-search-page__price-slider" data-wss-price-slider data-bound-min="<?php echo esc_attr((string)$price_min); ?>" data-bound-max="<?php echo esc_attr((string)$price_max); ?>">
                      <div class="wss-search-page__price-track" aria-hidden="true"><div class="wss-search-page__price-track-fill"></div></div>
                      <input type="range" data-wss-price-low min="<?php echo esc_attr((string)$price_min); ?>" max="<?php echo esc_attr((string)$price_max); ?>" value="<?php echo esc_attr((string)$selected_min); ?>" step="1" aria-label="<?php echo esc_attr__('Minimum price', 'wss-woo-ajax-search'); ?>">
                      <input type="range" data-wss-price-high min="<?php echo esc_attr((string)$price_min); ?>" max="<?php echo esc_attr((string)$price_max); ?>" value="<?php echo esc_attr((string)$selected_max); ?>" step="1" aria-label="<?php echo esc_attr__('Maximum price', 'wss-woo-ajax-search'); ?>">
                    </div>
                  <?php endif; ?>
                </fieldset>
              <?php endif; ?>
              <?php if (!$catalog): ?>
              <label for="wss-r-sort"><?php echo esc_html__('Sort order', 'wss-woo-ajax-search'); ?></label>
              <select name="wss_sort" id="wss-r-sort">
                <?php foreach (array('relevance'=>__('Relevance', 'wss-woo-ajax-search'),'title'=>__('Name', 'wss-woo-ajax-search'),'price_asc'=>__('Lowest price first', 'wss-woo-ajax-search'),'price_desc'=>__('Highest price first', 'wss-woo-ajax-search')) as $key=>$label): ?>
                  <option value="<?php echo esc_attr($key); ?>" <?php selected($f['sort'],$key); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
              </select>
              <?php else: ?><input type="hidden" name="wss_sort" value="<?php echo esc_attr($f['sort']); ?>"><?php endif; ?>
              <button type="submit"><?php echo esc_html__('Apply filters', 'wss-woo-ajax-search'); ?></button>
              <a class="wss-search-page__reset" href="<?php echo esc_url(WSS_Search_Results::url($c['term'],$p['id'])); ?>"><?php echo esc_html__('Reset filters', 'wss-woo-ajax-search'); ?></a>
            </form>
          </aside>
          <section class="wss-search-page__list" aria-label="<?php echo esc_attr__('Matching content', 'wss-woo-ajax-search'); ?>">
            <?php if ($catalog) echo $results_intro; // Same escaped intro; in the right column. ?>
            <?php if (empty($data['items'])): ?><p class="wss-search-page__empty"><?php echo esc_html__('No matches. Try a different query or adjust your filters.', 'wss-woo-ajax-search'); ?></p><?php endif; ?>
            <?php $col=$catalog ? max(2,min(5,(int)$display['columns'])) : min(3,max(2,(int)$display['columns'])); // Classic layout unchanged. ?>
            <?php if ($display['mode']==='theme' && function_exists('wc_get_template_part')): ?>
              <?php if (function_exists('wc_setup_loop')) wc_setup_loop(array('name'=>'wss_search_results','columns'=>$col)); ?>
              <div class="woocommerce wss-search-page__woocommerce"><ul class="products columns-<?php echo esc_attr((string)$col); ?> wss-search-page__native-grid" style="--wss-cols:<?php echo esc_attr((string)$col); ?>">
              <?php foreach ($data['items'] as $item): ?>
                <?php if (($item['post_type']??'')==='product') self::native_product((int)$item['id']); else self::custom_card($item,$display,true); ?>
              <?php endforeach; ?></ul></div>
              <?php if (function_exists('woocommerce_reset_loop')) woocommerce_reset_loop(); ?>
            <?php else: ?>
              <div class="wss-search-page__grid" style="--wss-cols:<?php echo esc_attr((string)$col); ?>">
                <?php foreach ($data['items'] as $item) self::custom_card($item,$display); ?>
              </div>
            <?php endif; ?>
            <?php $pages=(int)ceil((int)$data['total']/max(1,(int)$c['adv']['per_page'])); ?>
            <?php if ($pages>1): ?><nav class="wss-search-page__pagination" aria-label="<?php echo esc_attr__('Result pages', 'wss-woo-ajax-search'); ?>">
              <?php if ($c['page']>1): ?>
                <a class="wss-search-page__page-prev" href="<?php echo esc_url(WSS_Search_Results::url($c['term'],$p['id'],$f,$c['page']-1)); ?>" aria-label="<?php echo esc_attr__('Previous page', 'wss-woo-ajax-search'); ?>">‹</a>
              <?php endif; ?>
              <?php foreach(self::pagination_numbers((int)$c['page'],$pages) as $i): ?>
                <?php if (!is_int($i)): ?><span class="wss-search-page__page-ellipsis" aria-hidden="true">…</span>
                <?php else: ?>
                  <a href="<?php echo esc_url(WSS_Search_Results::url($c['term'],$p['id'],$f,$i)); ?>" <?php if ($i===$c['page']) echo 'aria-current="page" aria-label="'.esc_attr(sprintf(__('Current page %d', 'wss-woo-ajax-search'),$i)).'"'; else echo 'aria-label="'.esc_attr(sprintf(__('Page %d', 'wss-woo-ajax-search'),$i)).'"'; ?>><?php echo esc_html((string)$i); ?></a>
                <?php endif; ?>
              <?php endforeach; ?>
              <?php if ($c['page']<$pages): ?>
                <a class="wss-search-page__page-next" href="<?php echo esc_url(WSS_Search_Results::url($c['term'],$p['id'],$f,$c['page']+1)); ?>" aria-label="<?php echo esc_attr__('Next page', 'wss-woo-ajax-search'); ?>">›</a>
              <?php endif; ?>
            </nav><?php endif; ?>
          </section>
        </div>
        <?php
    }

    /** Core WooCommerce loop card. The active theme may override this template. */
    private static function native_product(int $id): void {
        $product = function_exists('wc_get_product') ? wc_get_product($id) : false;
        $post = get_post($id);
        if (!$product instanceof WC_Product || !$post instanceof WP_Post) return;
        $previous_post = $GLOBALS['post'] ?? null;
        $previous_product = $GLOBALS['product'] ?? null;
        $GLOBALS['post'] = $post;
        $GLOBALS['product'] = $product;
        setup_postdata($post);
        add_filter('woocommerce_get_price_html',array('WSS_Search_Price','price_html'),99,2);
        if (WSS_Search_Thumbnails::enabled()) {
            add_filter('image_downsize',array('WSS_Search_Thumbnails','image_downsize'),50,3);
            add_filter('wp_calculate_image_srcset',array('WSS_Search_Thumbnails','empty_srcset'),50);
        }
        try { wc_get_template_part('content','product'); }
        finally {
            if (WSS_Search_Thumbnails::enabled()) {
                remove_filter('image_downsize',array('WSS_Search_Thumbnails','image_downsize'),50);
                remove_filter('wp_calculate_image_srcset',array('WSS_Search_Thumbnails','empty_srcset'),50);
            }
            remove_filter('woocommerce_get_price_html',array('WSS_Search_Price','price_html'),99);
            if ($previous_post instanceof WP_Post) {
                $GLOBALS['post'] = $previous_post;
                setup_postdata($previous_post);
            } else { unset($GLOBALS['post']); }
            if ($previous_product !== null) $GLOBALS['product'] = $previous_product;
            else unset($GLOBALS['product']);
        }
    }

    private static function custom_card(array $item,array $opts,bool $list_item=false): void {
        $id=(int)($item['id'] ?? 0);
        $is_product=($item['post_type'] ?? '')==='product' && function_exists('wc_get_product');
        $product=$is_product?wc_get_product($id):false;
        echo $list_item ? '<li class="product wss-search-page__card">' : '<article class="wss-search-page__card">';
        if (!empty($opts['sale_badge']) && $product instanceof WC_Product && $product->is_on_sale()) echo '<span class="wss-search-page__sale">'.esc_html__('Sale', 'wss-woo-ajax-search').'</span>';
        if (!empty($opts['image']) && !empty($item['image'])) {
            $card_image = $item['image'];
            if ($product instanceof WC_Product && WSS_Search_Thumbnails::enabled()) {
                $card_image = WSS_Search_Thumbnails::url((int)$product->get_image_id(),300) ?: $card_image;
            }
            echo '<a class="wss-search-page__image" href="'.esc_url($item['url']).'"><img src="'.esc_url($card_image).'" alt="'.esc_attr((string)$item['name']).'" loading="lazy" decoding="async" width="360" height="270"></a>';
        }
        if (!empty($opts['title'])) echo '<a class="wss-search-page__title" href="'.esc_url($item['url']).'">'.esc_html((string)$item['name']).'</a>';
        if ($product instanceof WC_Product) {
            if (!empty($opts['category'])) {
                $names=wp_get_post_terms($id,'product_cat',array('fields'=>'names'));
                if (is_array($names) && $names) echo '<div class="wss-search-page__meta">'.esc_html(implode(', ',array_slice($names,0,3))).'</div>';
            }
            if (!empty($opts['sku']) && $product->get_sku()) echo '<div class="wss-search-page__meta">'.esc_html__('SKU:', 'wss-woo-ajax-search').' '.esc_html($product->get_sku()).'</div>';
            if (!empty($opts['rating'])) {
                $rating=(float)$product->get_average_rating();
                if ($rating>0) {
                    echo '<div class="wss-search-page__rating">'.wp_kses_post(wc_get_rating_html($rating,(int)$product->get_rating_count()));
                    if (!empty($opts['review_count'])) echo ' <span>('.esc_html((string)$product->get_review_count()).')</span>';
                    echo '</div>';
                }
            }
            if (!empty($opts['stock'])) echo '<span class="wss-search-page__stock">'.esc_html($product->is_in_stock()?__('In stock', 'wss-woo-ajax-search'):__('Out of stock', 'wss-woo-ajax-search')).'</span>';
            if (!empty($opts['price'])) {
                $price_html=WSS_Search_Price::price_html($product->get_price_html(),$product);
                if ($price_html !== '') echo '<div class="wss-search-page__price">'.wp_kses_post($price_html).'</div>';
            }
        }
        if (!empty($opts['excerpt']) && !empty($item['excerpt'])) echo '<p class="wss-search-page__excerpt">'.esc_html((string)$item['excerpt']).'</p>';
        if (!empty($opts['cart']) && $product instanceof WC_Product && function_exists('woocommerce_template_loop_add_to_cart')) {
            $previous = $GLOBALS['product'] ?? null;
            $GLOBALS['product'] = $product;
            echo '<div class="wss-search-page__actions">';
            woocommerce_template_loop_add_to_cart();
            echo '</div>';
            if ($previous !== null) $GLOBALS['product'] = $previous; else unset($GLOBALS['product']);
        }
        echo $list_item ? '</li>' : '</article>';
    }
}
