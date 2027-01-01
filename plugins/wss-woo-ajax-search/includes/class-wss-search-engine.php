<?php
/** Bounded query and predictable relevance scoring, independent of front-end templates. */
defined('ABSPATH') || exit;

final class WSS_Search_Engine {
    private static function lower(string $str): string {
        if (function_exists('mb_strtolower')) return mb_strtolower($str,'UTF-8');
        $upper = preg_split('//u','АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ',-1,PREG_SPLIT_NO_EMPTY);
        $lower = preg_split('//u','абвгдеёжзийклмнопрстуфхцчшщъыьэюя',-1,PREG_SPLIT_NO_EMPTY);
        return strtolower(strtr($str,array_combine($upper,$lower)));
    }
    private static function length(string $str): int {
        return function_exists('mb_strlen') ? mb_strlen($str, 'UTF-8') : preg_match_all('/./us', $str);
    }
    private static function sub(string $str,int $len): string {
        return function_exists('mb_substr') ? mb_substr($str,0,$len,'UTF-8') : implode('',array_slice(preg_split('//u',$str,-1,PREG_SPLIT_NO_EMPTY),0,$len));
    }
    public static function normalize(string $text): string {
        $text = self::lower(trim($text));
        return trim(preg_replace('/\s+/u',' ', $text) ?? $text);
    }
    private static function keyboard(string $text, bool $reverse): string {
        $english = "qwertyuiop[]asdfghjkl;'zxcvbnm,.";
        $russian = array('й','ц','у','к','е','н','г','ш','щ','з','х','ъ','ф','ы','в','а','п','р','о','л','д','ж','э','я','ч','с','м','и','т','ь','б','ю');
        $chars = str_split($english);
        $map = array_combine($chars,$russian);
        if ($reverse) $map = array_flip($map);
        return strtr($text,$map);
    }
    private static function transliterate(string $text): string {
        // Conservative fallback, not full linguistic transliteration; synonyms handle brand names.
        $map = array('shch'=>'щ','sch'=>'щ','yo'=>'ё','zh'=>'ж','kh'=>'х','ts'=>'ц','ch'=>'ч','sh'=>'ш','yu'=>'ю','ya'=>'я','ye'=>'е','a'=>'а','b'=>'б','v'=>'в','g'=>'г','d'=>'д','e'=>'е','z'=>'з','i'=>'и','y'=>'й','k'=>'к','l'=>'л','m'=>'м','n'=>'н','o'=>'о','p'=>'п','r'=>'р','s'=>'с','t'=>'т','u'=>'у','f'=>'ф','h'=>'х','c'=>'к','j'=>'дж','x'=>'кс','w'=>'в');
        return strtr($text,$map);
    }
    public static function variants(string $term,array $adv): array {
        $term = self::normalize($term);
        $variants = array($term);
        $add = static function(string $v) use (&$variants): void {
            $v = WSS_Search_Engine::normalize($v);
            if ($v !== '' && !in_array($v,$variants,true) && count($variants) < 7) $variants[] = $v;
        };
        if (!empty($adv['keyboard_layout'])) {
            if (preg_match('/[a-z]/u',$term)) $add(self::keyboard($term,false));
            if (preg_match('/[а-яё]/u',$term)) $add(self::keyboard($term,true));
        }
        if (!empty($adv['transliteration']) && preg_match('/[a-z]/u',$term)) $add(self::transliterate($term));
        $lines = array_slice(preg_split('/\R/u',(string)$adv['synonyms']),0,70);
        foreach ($lines as $line) {
            $words = array_values(array_filter(array_map('trim',preg_split('/[,;|]/u',$line))));
            $words = array_slice($words,0,8);
            $normalized = array_map(array(__CLASS__,'normalize'),$words);
            foreach ($normalized as $part) {
                if ($part !== '' && (str_contains($term,$part))) {
                    foreach ($normalized as $alt) {
                        if ($alt !== $part) $add(str_replace($part,$alt,$term));
                    }
                }
            }
        }
        if (!empty($adv['morphology']) && self::length($term) >= 6 && preg_match('/[а-яё]/u',$term)) {
            // Last word only: conservative Russian noun/adjective LIKE fallback.
            $stem = preg_replace('/(иями|ями|ами|ого|ему|ыми|ими|ыми|ей|ой|ам|ях|ах|ов|ев|ом|ем|ую|ая|ое|ые|ый|ий|ой|а|я|ы|и|е|у|ю)$/u','',$term);
            if (is_string($stem) && self::length($stem) >= 4 && $stem !== $term) $add($stem);
        }
        return $variants;
    }
    public static function score(string $needle,string $title,string $excerpt,string $content,string $sku,array $cats,array $adv,bool $in_stock): int {
        $needle = self::normalize($needle);
        $title = self::normalize($title);
        $s = 0;
        $normalized_sku = self::normalize($sku);
        $exact_sku = $sku !== '' && $normalized_sku === $needle;
        if ($exact_sku) $s += (int)$adv['rank_sku'];
        if ($title === $needle) $s += (int)$adv['rank_exact'];
        elseif (str_starts_with($title,$needle)) $s += (int)$adv['rank_prefix'];
        elseif (str_contains($title,$needle)) $s += (int)$adv['rank_title'];
        if ($sku !== '' && !$exact_sku && str_contains($normalized_sku,$needle)) $s += 35;
        foreach ($cats as $category) if (str_contains(self::normalize((string)$category),$needle)) { $s += (int)$adv['rank_category']; break; }
        if ($excerpt !== '' && str_contains(self::normalize($excerpt),$needle)) $s += (int)$adv['rank_excerpt'];
        if ($content !== '' && str_contains(self::normalize($content),$needle)) $s += (int)$adv['rank_content'];
        if ($in_stock) $s += (int)$adv['rank_stock'];
        // A product described as "X for/для Y" is usually an accessory to Y.
        // Keep it in the results, but prefer products whose own name is Y.
        // Do not penalize an exact title or SKU match or unrelated queries.
        $context_penalty = max(0, min(60, (int)($adv['rank_accessory_context_penalty'] ?? 25)));
        if (!$exact_sku && $context_penalty > 0 && $needle !== '' && $title !== $needle &&
            str_contains($title, $needle) &&
            preg_match('/(?:^|[^\p{L}\p{N}])(?:для|for)\s+'.preg_quote($needle, '/').'(?=$|[^\p{L}\p{N}])/u', $title)) {
            $s -= $context_penalty;
        }
        return $s;
    }
    /**
     * Preserve WooCommerce/third-party visibility and stock filters while avoiding
     * a duplicate stock check when is_visible() already evaluated the product.
     * The observation lives only during this visibility call: no persistent stock
     * cache, no filter bypass, and no changes to the original filter result.
     */
    private static function visible_stock(WC_Product $product): ?bool {
        $observed = false;
        $known_stock = false;
        $capture = static function($available, $checked_product) use ($product, &$observed, &$known_stock) {
            if ($checked_product === $product) {
                $observed = true;
                $known_stock = (bool)$available;
            }
            return $available;
        };
        add_filter('woocommerce_product_is_in_stock', $capture, PHP_INT_MAX, 2);
        try {
            $visible = $product->is_visible();
        } finally {
            remove_filter('woocommerce_product_is_in_stock', $capture, PHP_INT_MAX);
        }
        if (!$visible) return null;
        // WooCommerce may not check stock in is_visible() when hide-out-of-stock
        // is off. Call its original API once in that case, preserving all filters.
        return $observed ? $known_stock : (bool)$product->is_in_stock();
    }

    private static function args(string $type,array $opts,string $lang,int $cap,array $filters): array {
        $args = array('post_type'=>$type,'post_status'=>'publish','has_password'=>false,'posts_per_page'=>$cap,'fields'=>'ids',
            'no_found_rows'=>true,'suppress_filters'=>false,'ignore_sticky_posts'=>true,'orderby'=>'relevance',
            'update_post_meta_cache'=>false, 'update_post_term_cache'=>false);
        if ($lang !== '' && function_exists('pll_current_language')) $args['lang'] = $lang;
        if ($type === 'product') {
            $tax = array('relation'=>'AND');
            if (function_exists('wc_get_product_visibility_term_ids')) {
                $terms = wc_get_product_visibility_term_ids();
                $excluded = array((int)($terms['exclude-from-search'] ?? 0));
                if (!empty($opts['in_stock_only']) || !empty($filters['stock']) || get_option('woocommerce_hide_out_of_stock_items') === 'yes') {
                    $excluded[] = (int)($terms['outofstock'] ?? 0);
                }
                $excluded = array_filter($excluded);
                if ($excluded) {
                    $tax[] = array('taxonomy'=>'product_visibility','field'=>'term_taxonomy_id','terms'=>$excluded,'operator'=>'NOT IN');
                }
            }
            $cat_ids = array_values(array_filter(array_map('absint',(array)($opts['category_ids'] ?? array()))));
            if ($cat_ids) $tax[] = array('taxonomy'=>'product_cat','field'=>'term_id','terms'=>$cat_ids,'include_children'=>true);
            if (!empty($filters['category'])) $tax[] = array('taxonomy'=>'product_cat','field'=>'term_id','terms'=>array(absint($filters['category'])),'include_children'=>true);
            if (count($tax)>1) $args['tax_query'] = $tax;
        }
        return $args;
    }
    /** Public search must not become a lookup for protected metadata. */
    public static function allowed_meta_key(string $key): bool {
        if (!preg_match('/^[A-Za-z0-9_-]{1,70}$/D', $key)) return false;
        if (preg_match('/billing|shipping|email|address|phone|passw|token|secret|session|api[_-]?key|customer/i', $key)) return false;
        return !is_protected_meta($key, 'post') || (bool) apply_filters('wss_search_public_meta_key', false, $key);
    }

    private static function collect(string $term,array $opts,string $lang,int $cap,array $filters,array &$ids,array &$match): void {
        $types = array_intersect((array)($opts['post_types'] ?? array('product')),array_keys(WSS_Woo_Ajax_Search::searchable_types()));
        $fields = array_values(array_intersect((array)($opts['search_fields'] ?? array('post_title')),array('post_title','post_excerpt','post_content')));
        $meta_keys = array_values(array_filter(array_map('trim',preg_split('/[\s,;]+/',(string)($opts['custom_meta_keys'] ?? '')))));
        $meta_keys = array_filter($meta_keys, array(__CLASS__, 'allowed_meta_key'));
        if (!empty($opts['search_sku']) && in_array('product',$types,true)) array_unshift($meta_keys, '_sku');
        $meta_keys = array_slice(array_unique($meta_keys),0,6);
        foreach ($types as $type) {
            $base = self::args($type,$opts,$lang,$cap,$filters);
            $queries = array();
            // Reserve room for exact matches, even if newer text hits fill the search window.
            if ($type === 'product' && !empty($opts['search_sku'])) {
                $q = $base;
                $q['orderby'] = 'ID';
                $q['posts_per_page'] = 1;
                $q['meta_query'] = array(array('key'=>'_sku', 'value'=>$term, 'compare'=>'='));
                $queries[] = $q;
            }
            if (in_array('post_title', $fields, true)) {
                $q = $base;
                $q['orderby'] = 'ID';
                $q['title'] = $term;
                $queries[] = $q;
            }
            if ($fields) {
                $q = $base; $q['s'] = $term; $q['search_columns'] = $fields;
                $q['sentence'] = !empty($opts['sentence']);
                $queries[] = $q;
            }
            $keys = $type === 'product' ? $meta_keys : array_diff($meta_keys,array('_sku'));
            if ($keys) {
                $q=$base; $q['orderby']='date'; $q['meta_query']=array('relation'=>'OR');
                foreach ($keys as $key) $q['meta_query'][]=array('key'=>$key,'value'=>$term,'compare'=>'LIKE');
                $queries[]=$q;
            }
            if ($type === 'product' && !empty($opts['search_categories'])) {
                $terms=get_terms(array('taxonomy'=>'product_cat','search'=>$term,'hide_empty'=>true,'fields'=>'ids','number'=>8));
                if (!is_wp_error($terms) && $terms) {
                    $q=$base; $q['orderby']='date';
                    $q['tax_query'][]=array('taxonomy'=>'product_cat','field'=>'term_id','terms'=>array_map('intval',$terms),'include_children'=>true);
                    $queries[]=$q;
                }
            }
            foreach ($queries as $q) {
                $posts=get_posts($q); // get_posts forces no_found_rows, respects WP_Query search_columns.
                foreach ($posts as $id) {
                    $id=(int)$id;
                    if (!$id || isset($ids[$id])) continue;
                    $ids[$id]=$id;
                    $match[$id]=$term;
                    if (count($ids)>=$cap) return;
                }
            }
        }
    }
    /** UTF-8 edit distance; only called for short words when no results were found. */
    public static function edit_distance(string $a,string $b,int $max): int {
        $x=preg_split('//u',self::normalize($a),-1,PREG_SPLIT_NO_EMPTY);
        $y=preg_split('//u',self::normalize($b),-1,PREG_SPLIT_NO_EMPTY);
        if (!$x || !$y || count($x)>24 || count($y)>24 || abs(count($x)-count($y))>$max) return $max+1;
        $prev=range(0,count($y));
        foreach ($x as $i=>$ch) {
            $cur=array($i+1);
            foreach ($y as $j=>$other) $cur[]=min($prev[$j+1]+1,$cur[$j]+1,$prev[$j]+($ch===$other?0:1));
            $prev=$cur;
        }
        return $prev[count($y)];
    }
    private static function did_you_mean(string $term,array $opts): string {
        if (preg_match('/[0-9]/u',$term) || preg_match('/^[0-9._\-]+$/u',$term) || self::length($term)<4 || self::length($term)>20 || str_contains($term,' ')) return '';
        // Explicit hard cap; title-only scan on empty matches (not on normal live keystrokes).
        $types=array_intersect((array)$opts['post_types'],array_keys(WSS_Woo_Ajax_Search::searchable_types()));
        if (!$types) return '';
        $cache_key='titles_'.md5(implode(':',$types));
        $titles=wp_cache_get($cache_key,'wss_woo_search');
        if (!is_array($titles)) {
            $posts=get_posts(array('post_type'=>$types,'post_status'=>'publish','has_password'=>false,'posts_per_page'=>450,'fields'=>'ids',
                'orderby'=>'date','order'=>'DESC','no_found_rows'=>true,'suppress_filters'=>false));
            $titles=array_map(static fn($id)=>get_the_title((int)$id),$posts);
            wp_cache_set($cache_key,$titles,'wss_woo_search',15*MINUTE_IN_SECONDS);
        }
        $best=''; $best_distance=3; $normalized=self::normalize($term);
        $max=self::length($normalized)>=8 ? 2 : 1;
        foreach ($titles as $title) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u',self::lower($title),-1,PREG_SPLIT_NO_EMPTY) as $word) {
                if (self::length($word)<4 || abs(self::length($word)-self::length($normalized))>$max) continue;
                $distance=self::edit_distance($word,$normalized,$max);
                if ($distance>0 && $distance<$best_distance && $distance<=$max) {$best=$word;$best_distance=$distance;}
            }
            if ($best_distance===1) break;
        }
        return $best;
    }
    /**
     * Choose the smallest registered derivative suitable for a 46 CSS pixel
     * preview (2x displays => target ~92px). Do not assume the WooCommerce
     * thumbnail exists: absent metadata may make WP return the full original.
     *
     * The source image is retained only as a compatibility fallback on sites
     * where no registered derivative exists (including staging media proxies).
     * @return array{url:string,source:string}
     */
    private static function image_for_preview(int $attachment_id): array {
        if ($attachment_id <= 0) return array('url'=>'', 'source'=>'none');
        $metadata = wp_get_attachment_metadata($attachment_id);
        $sizes = is_array($metadata) && isset($metadata['sizes']) && is_array($metadata['sizes']) ? $metadata['sizes'] : array();
        $candidates = array();
        foreach ($sizes as $name => $data) {
            if (!is_array($data) || empty($data['file'])) continue;
            $w = (int)($data['width'] ?? 0);
            $h = (int)($data['height'] ?? 0);
            if ($w <= 0 || $h <= 0) continue;
            $fits = $w >= 92 && $h >= 92;
            // Prefer a real 2x thumbnail; if all are smaller, use the largest small size.
            $ranking = $fits ? ($w*$h) : (100000000 - $w*$h);
            $candidates[] = array('name'=>(string)$name, 'fit'=>$fits, 'rank'=>$ranking);
        }
        usort($candidates, static function($a,$b) {
            if ($a['fit'] !== $b['fit']) return $a['fit'] ? -1 : 1;
            return $a['rank'] <=> $b['rank'];
        });
        foreach ($candidates as $candidate) {
            $url = wp_get_attachment_image_url($attachment_id, $candidate['name']);
            if (is_string($url) && $url !== '') return array('url'=>$url, 'source'=>'thumbnail');
        }
        // No image subsize registered: this may be a large image. We explicitly
        // report the fallback so remote-media installations can diagnose it.
        $url = wp_get_attachment_image_url($attachment_id, 'full');
        return array('url'=>is_string($url)?$url:'', 'source'=>'original');
    }

    /**
     * Select an image for a full-size results card rather than reusing the
     * 46px autocomplete thumbnail. Prefer the smallest registered derivative
     * at least 300x225px; fall back to the original when only tiny thumbnails
     * are registered. The latter also covers incomplete staging media sets.
     *
     * @return array{url:string,source:string}
     */
    private static function image_for_card(int $attachment_id): array {
        if ($attachment_id <= 0) return array('url'=>'', 'source'=>'none');
        $metadata = wp_get_attachment_metadata($attachment_id);
        $sizes = is_array($metadata) && isset($metadata['sizes']) && is_array($metadata['sizes'])
            ? $metadata['sizes'] : array();
        $candidates = array();
        foreach ($sizes as $name => $data) {
            if (!is_array($data) || empty($data['file'])) continue;
            $width = (int)($data['width'] ?? 0);
            $height = (int)($data['height'] ?? 0);
            if ($width < 300 || $height < 225) continue;
            $candidates[] = array('name'=>(string)$name, 'area'=>$width*$height);
        }
        usort($candidates, static fn($a,$b) => $a['area'] <=> $b['area']);
        foreach ($candidates as $candidate) {
            $url = wp_get_attachment_image_url($attachment_id, $candidate['name']);
            if (is_string($url) && $url !== '') return array('url'=>$url, 'source'=>'card_thumbnail');
        }
        $url = wp_get_attachment_image_url($attachment_id, 'full');
        return array('url'=>is_string($url)?$url:'', 'source'=>'original');
    }

    private static function format_item(WP_Post $post, $product, array $opts, int $score, ?bool $known_in_stock = null, bool $full_page = false): array {
        $id=(int)$post->ID;
        $image = '';
        $image_source = 'none';
        if (!empty($opts['show_images'])) {
            $thumbnail_id = $product instanceof WC_Product ? $product->get_image_id() : get_post_thumbnail_id($id);
            if ($thumbnail_id) {
                $selected = $full_page
                    ? self::image_for_card((int)$thumbnail_id)
                    : self::image_for_preview((int)$thumbnail_id);
                $image = $selected['url'];
                $image_source = $selected['source'];
                if (class_exists('WSS_Search_Thumbnails') && WSS_Search_Thumbnails::enabled()) {
                    $size = $full_page ? 300 : 100;
                    $cached = WSS_Search_Thumbnails::url((int)$thumbnail_id, $size);
                    if ($cached) {
                        $image = $cached;
                        $image_source = $full_page ? 'cached_card' : 'cached_small';
                    }
                }
            }
        }
        $desc=$product instanceof WC_Product ? $product->get_short_description() : $post->post_excerpt;
        $type=get_post_type_object($post->post_type);
        $cat_labels=array();
        if ($post->post_type==='product') {
            $cats=get_the_terms($id,'product_cat');
            if (!is_wp_error($cats) && is_array($cats)) $cat_labels=array_map(static fn($t)=>$t->name,$cats);
        }
        return array('id'=>$id,'name'=>get_the_title($id),'url'=>get_permalink($id),'image'=>$image,'image_source'=>$image_source,
            'price'=>!empty($opts['show_prices']) && $product instanceof WC_Product ? html_entity_decode(wp_strip_all_tags(WSS_Search_Price::price_html($product->get_price_html(),$product)), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '',
            'price_value'=>$product instanceof WC_Product ? WSS_Search_Price::value($product) : null,
            'excerpt'=>!empty($opts['show_excerpt']) ? wp_trim_words(wp_strip_all_tags((string)$desc),18,'…') : '',
            'type'=>!empty($opts['show_post_type']) && $type ? $type->labels->singular_name : '',
            'post_type'=>$post->post_type,'in_stock'=>$product instanceof WC_Product ? ($known_in_stock ?? $product->is_in_stock()) : null,
            '_score'=>$score,'_date'=>(string)($post->post_date ?? ''),'categories'=>$cat_labels);
    }
    public static function run(string $term,string $profile='default',string $lang='',array $filters=array(),int $page=1,int $per_page=0,bool $full_page=false): array {
        return self::execute($term,$profile,$lang,$filters,$page,$per_page,$full_page,false);
    }
    /** Ordered public product IDs for native catalog pagination, without card formatting. */
    public static function ranked_product_ids(string $term,string $profile='default',string $lang='',array $filters=array()): array {
        return self::execute($term,$profile,$lang,$filters,1,30,false,true);
    }
    private static function execute(string $term,string $profile,string $lang,array $filters,int $page,int $per_page,bool $full_page,bool $ids_only): array {
        $profile = WSS_Search_Profiles::get($profile);
        $opts = $profile['settings'];
        $adv = WSS_Search_Profiles::advanced();
        $term = self::sub(trim(sanitize_text_field($term)),80);
        $empty=array('items'=>array(),'total'=>0,'has_more'=>false,'categories'=>array(),'facets'=>array(),'suggestion'=>'','truncated'=>false,'term'=>$term);
        if (self::length($term)<(int)$opts['min_length']) return $ids_only ? array() : $empty;
        $cap=max(50, min(350, (int)$adv['candidate_limit']));
        $ids=array();$match=array();
        // Discover candidates across the searched corpus before applying the category facet.
        // Otherwise categories disappear as soon as a category is selected.
        $candidate_filters=$filters; unset($candidate_filters['category']);
        foreach (self::variants($term,$adv) as $variant) {
            self::collect($variant,$opts,$lang,$cap,$candidate_filters,$ids,$match);
            if (count($ids)>=$cap || count($ids)>=max(8,(int)$opts['limit']*2)) break;
        }
        // When an unfiltered search fills its window, a selected category can lie
        // entirely outside it. Give that category its own bounded query, retaining
        // the general candidates for navigation. Never exceed two windows.
        $truncated = count($ids) >= $cap;
        if ($truncated && !empty($filters['category'])) {
            $selected = array();
            foreach (self::variants($term, $adv) as $variant) {
                self::collect($variant, $opts, $lang, $cap, $filters, $selected, $match);
                if (count($selected) >= max(8, (int)$opts['limit'] * 2)) break;
            }
            $ids = $selected + $ids;
        }
        $suggestion='';
        if (!$ids && !empty($adv['typos'])) {
            if (class_exists('WSS_Search_Typos') && WSS_Search_Typos::state()['status']==='ready') {
                // Dictionary covers the complete published corpus; no live table scan.
                $suggestion = WSS_Search_Typos::suggest($term,(array)$opts['post_types']);
            } else {
                // Backwards-compatible bounded fallback until the admin builds the index.
                foreach (self::variants($term,$adv) as $candidate_term) {
                    $suggestion=self::did_you_mean($candidate_term,$opts);
                    if ($suggestion !== '') break;
                }
            }
            if ($suggestion !== '') {
                self::collect($suggestion,$opts,$lang,$cap,$candidate_filters,$ids,$match);
                // Never advertise an unsupported automatic correction.
                if (!$ids) $suggestion='';
            }
        }
        // The collection queries deliberately request only IDs. Prime WordPress's
        // post, postmeta and term relationship caches *in batches* before WooCommerce
        // instantiates each product. The former per-ID reads generated hundreds of
        // round-trips on the first broad search request.
        if ($ids) {
            $candidate_ids = array_values($ids);
            _prime_post_caches($candidate_ids, false, true);
            $term_ids_by_type = array();
            foreach ($candidate_ids as $candidate_id) {
                $candidate_type = get_post_type($candidate_id);
                if ($candidate_type) {
                    $term_ids_by_type[$candidate_type][] = $candidate_id;
                }
            }
            foreach ($term_ids_by_type as $candidate_type => $typed_ids) {
                update_object_term_cache($typed_ids, $candidate_type);
            }
        }

        $allowed_types = array_intersect((array)$opts['post_types'], array_keys(WSS_Woo_Ajax_Search::searchable_types()));
        $ranked=array();
        $facet_counts=array();$facet_names=array();
        $price_bound_min=null;$price_bound_max=null;
        foreach ($ids as $id) {
            $post=get_post($id);
            if (!$post instanceof WP_Post || $post->post_status !== 'publish' || $post->post_password !== ''
                || !in_array($post->post_type, $allowed_types, true) || !is_post_publicly_viewable($post)) continue;
            $product=null;
            $price=null;
            $in_stock=null;
            if ($post->post_type==='product') {
                if (!function_exists('wc_get_product')) continue;
                $product=wc_get_product($id);
                if (!$product instanceof WC_Product) continue;
                $in_stock = self::visible_stock($product);
                if ($in_stock === null) continue;
                if (in_array($product->get_catalog_visibility(),array('hidden','catalog'),true)) continue;
                if ((!empty($opts['in_stock_only']) || !empty($filters['stock'])) && !$in_stock) continue;
                $price=WSS_Search_Price::value($product);
            }
            $cats=array();
            $product_term_ids=array();
            if ($post->post_type==='product') {
                $terms=get_the_terms($id,'product_cat');
                if (!is_wp_error($terms) && is_array($terms)) {
                    foreach ($terms as $cat) {
                        $cats[]=$cat->name;
                        $product_term_ids[(int)$cat->term_id]=$cat->name;
                        // Parent categories remain selectable for child category products.
                        if (function_exists('get_ancestors')) {
                            foreach((array)get_ancestors((int)$cat->term_id,'product_cat','taxonomy') as $parent_id) {
                                $parent_id=(int)$parent_id;
                                if ($parent_id>0 && !isset($product_term_ids[$parent_id])) {
                                    $parent_term=get_term($parent_id,'product_cat');
                                    if ($parent_term instanceof WP_Term) $product_term_ids[$parent_id]=$parent_term->name;
                                }
                            }
                        }
                    }
                }
                if ($price!==null && (empty($filters['category']) || isset($product_term_ids[absint($filters['category'])]))) {
                    $price_bound_min=$price_bound_min===null ? $price : min($price_bound_min,$price);
                    $price_bound_max=$price_bound_max===null ? $price : max($price_bound_max,$price);
                }
                if (isset($filters['min_price']) && $filters['min_price']!=='' && ($price===null || $price<(float)$filters['min_price'])) continue;
                if (isset($filters['max_price']) && $filters['max_price']!=='' && ($price===null || $price>(float)$filters['max_price'])) continue;
                foreach ($product_term_ids as $cat_id=>$cat_name) {
                    $facet_counts[$cat_id]=($facet_counts[$cat_id]??0)+1;
                    $facet_names[$cat_id]=$cat_name;
                }
                if (!empty($filters['category']) && !isset($product_term_ids[absint($filters['category'])])) continue;
            }
            $sku = $product instanceof WC_Product ? (string)$product->get_sku() : '';
            $stock_for_rank = $in_stock === true;
            $score=max(self::score($term,(string)$post->post_title,(string)$post->post_excerpt,(string)$post->post_content,
                $sku,$cats,$adv,$stock_for_rank),
                self::score((string)$match[$id],(string)$post->post_title,(string)$post->post_excerpt,(string)$post->post_content,
                $sku,$cats,$adv,$stock_for_rank));
            // Ranking/faceting requires neither card images nor WooCommerce price
            // HTML. Generate those expensive fields only for the requested page.
            $ranked[]=array('id'=>(int)$id,'name'=>get_the_title($id),'price_value'=>$price,
                '_score'=>$score,'_date'=>(string)($post->post_date ?? ''),'_stock'=>$in_stock);
        }
        $sort=sanitize_key((string)($filters['sort']??$opts['orderby']));
        usort($ranked,static function($a,$b)use($sort):int{
            if ($sort==='price_asc') return ($a['price_value']??INF)<=>($b['price_value']??INF);
            if ($sort==='price_desc') return ($b['price_value']??-INF)<=>($a['price_value']??-INF);
            if ($sort==='title') return strnatcasecmp((string)$a['name'],(string)$b['name']);
            if ($sort==='date') return strcmp((string)$b['_date'],(string)$a['_date']);
            $primary=($b['_score']??0)<=>($a['_score']??0);
            return $primary?:($a['id']<=>$b['id']);
        });
        if ($ids_only) {
            $product_ids=array();
            foreach ($ranked as $item) {
                $post=get_post($item['id']);
                if ($post instanceof WP_Post && $post->post_type==='product') $product_ids[]=(int)$item['id'];
            }
            return $product_ids;
        }
        $total=count($ranked);
        if ($suggestion !== '') {
            // A stale dictionary may still contain words from a now hidden title.
            $verified = false;
            foreach ($ranked as $row) {
                if (str_contains(self::normalize((string)$row['name']), self::normalize($suggestion))) {
                    $verified = true;
                    break;
                }
            }
            if (!$verified) $suggestion = '';
        }
        $page=max(1,min(100,$page));
        $per_page=$per_page>0?max(1,min(30,$per_page)):max(2,min(20,(int)$opts['limit']));
        $page_items=array();
        $format_opts=$opts;
        if ($full_page && class_exists('WSS_Search_Display')) {
            $display=WSS_Search_Display::settings();
            $presentation=WSS_Search_Presentation::get($profile['id']);
            if (WSS_Search_Presentation::is_catalog($presentation) && $presentation['card_mode'] === 'custom') {
                $display['excerpt']=$presentation['show_excerpt'];
            }
            $format_opts['show_images']=!empty($display['image']);
            $format_opts['show_excerpt']=!empty($display['excerpt']);
        }
        foreach (array_slice($ranked,($page-1)*$per_page,$per_page) as $item) {
            $post=get_post($item['id']);
            if (!$post instanceof WP_Post) continue;
            $product=$post->post_type==='product' && function_exists('wc_get_product') ? wc_get_product($item['id']) : null;
            $page_items[]=self::format_item($post,$product,$format_opts,(int)$item['_score'],$item['_stock'] ?? null,$full_page);
        }
        foreach ($page_items as &$item) {unset($item['_score']);unset($item['_date']);unset($item['price_value']);}unset($item);
        $categories=array();
        if (!empty($adv['categories_suggestions']) && in_array('product',(array)$opts['post_types'],true) && taxonomy_exists('product_cat')) {
            $terms=get_terms(array('taxonomy'=>'product_cat','hide_empty'=>true,'search'=>$term,'number'=>4));
            if (!is_wp_error($terms)) foreach ($terms as $cat) {
                if (empty($facet_counts[(int)$cat->term_id])) continue;
                $link=get_term_link($cat);
                if (!is_wp_error($link)) $categories[]=array('id'=>(int)$cat->term_id,'name'=>$cat->name,'url'=>$link);
            }
        }
        $facets=array();
        foreach ($facet_counts as $cat_id=>$count) {
            $facets[]=array('id'=>(int)$cat_id,'name'=>(string)$facet_names[$cat_id],'count'=>(int)$count);
        }
        usort($facets,static fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
        return array('items'=>$page_items,'total'=>$total,'has_more'=>$total>$page*$per_page,
            'categories'=>$categories,'facets'=>$facets,'suggestion'=>$suggestion,
            'price_bounds'=>array('min'=>$price_bound_min,'max'=>$price_bound_max),
            'truncated'=>$total > 0 && ($truncated || count($ids)>=$cap),'term'=>$term);
    }
}
