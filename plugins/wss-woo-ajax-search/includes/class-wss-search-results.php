<?php
/** Dedicated search results, server rendered both on initial page and read-only AJAX. */
defined('ABSPATH') || exit;
final class WSS_Search_Results {
    /** Scope results-page compatibility CSS without affecting other WordPress screens. */
    public static function body_class(array $classes): array {
        if (self::is_page()) $classes[] = 'wss-search-results-page';
        return $classes;
    }
    public static function is_page(): bool {
        return isset($_GET['wss_results']) && !is_array($_GET['wss_results']) && (string)wp_unslash($_GET['wss_results'])==='1';
    }
    public static function url(string $term,string $profile='default',array $filters=array(),int $page=1): string {
        $args=array('wss_results'=>1,'wss_q'=>$term,'wss_profile'=>sanitize_key($profile));
        if ($page>1) $args['wss_page']=$page;
        foreach (array('category'=>'wss_cat','stock'=>'wss_stock','sort'=>'wss_sort','min_price'=>'wss_min_price','max_price'=>'wss_max_price') as $key=>$param) {
            if (isset($filters[$key]) && $filters[$key]!=='') $args[$param]=$filters[$key];
        }
        return add_query_arg($args,home_url('/'));
    }
    private static function scalar(array $input,string $key): string {
        $value = isset($input[$key]) && is_scalar($input[$key]) ? sanitize_text_field(wp_unslash((string)$input[$key])) : '';
        return $key === 'wss_q' ? WSS_Woo_Ajax_Search::limit_query_text($value) : $value;
    }
    public static function context(?array $input=null): array {
        $input = $input ?? $_GET;
        $profile=WSS_Search_Profiles::get(self::scalar($input,'wss_profile'));
        $presentation=WSS_Search_Presentation::get($profile['id']);
        $term=self::scalar($input,'wss_q');
        $f=array();
        $f['category']=absint(self::scalar($input,'wss_cat'));
        $f['stock']=self::scalar($input,'wss_stock')==='1'?1:0;
        $rawsort=self::scalar($input,'wss_sort');
        $f['sort']=in_array($rawsort,array('relevance','title','price_asc','price_desc'),true)?$rawsort:'relevance';
        foreach (array('min_price','max_price') as $key) {
            $v=self::scalar($input,'wss_'.$key);
            $f[$key] = ($v!=='' && is_numeric($v) && (float)$v>=0) ? min(100000000,(float)$v) : '';
        }
        $page=max(1,min(100,absint(self::scalar($input,'wss_page'))));
        $adv=WSS_Search_Profiles::advanced();
        $data=WSS_Search_Engine::run($term,$profile['id'],'',$f,$page,(int)$adv['per_page'],true);
        return compact('term','profile','presentation','f','page','adv','data');
    }
    public static function template(string $template): string {
        if (!self::is_page()) return $template;
        status_header(200);
        return dirname(__DIR__).'/templates/results.php';
    }
    public static function canonical($redirect) {return self::is_page() ? false : $redirect;}
    public static function robots(array $robots): array {
        if (self::is_page()) {$robots['noindex']=true;$robots['follow']=true;}
        return $robots;
    }
    public static function title($title) {
        return self::is_page() ? sprintf(__('Search results — %s', 'wss-woo-ajax-search'),self::scalar($_GET,'wss_q')) : $title;
    }
    public static function assets(): void {
        if (!self::is_page()) return;
        $url=plugins_url('assets/',dirname(__DIR__).'/wss-woo-ajax-search.php');
        wp_enqueue_style('wss-woo-search-results',$url.'results.css',array('wss-woo-ajax-search'),WSS_Woo_Ajax_Search::VERSION);
        wp_enqueue_script('wss-woo-search-results',$url.'results.js',array(),WSS_Woo_Ajax_Search::VERSION,true);
        $raw_profile = isset($_GET['wss_profile']) && is_string($_GET['wss_profile']) ? sanitize_key(wp_unslash($_GET['wss_profile'])) : 'default';
        $presentation = WSS_Search_Presentation::get(WSS_Search_Profiles::get($raw_profile)['id']);
        if (WSS_Search_Presentation::is_catalog($presentation) && $presentation['skin'] === 'bordeaux') {
            wp_enqueue_style('wss-woo-search-bordeaux', $url.'catalog-bordeaux.css',
                array('wss-woo-search-results'), WSS_Woo_Ajax_Search::VERSION);
        }
        do_action('wss_search_results_assets', $presentation);
        if (function_exists('WC')) wp_enqueue_script('wc-add-to-cart');
    }
    public static function register_route(): void {
        register_rest_route(WSS_Woo_Ajax_Search::REST_NAMESPACE,'/results',array(
            'methods'=>WP_REST_Server::READABLE,
            'permission_callback'=>'__return_true', // Read-only published search results.
            'callback'=>array(__CLASS__,'ajax'),
            // Reject nested query values before context() sanitizes the scalar inputs.
            // This endpoint is also used by browsers that send strings via URLSearchParams.
            'args'=>array_fill_keys(
                array('wss_q','wss_profile','wss_cat','wss_stock','wss_sort','wss_min_price','wss_max_price','wss_page'),
                array('type'=>'string','validate_callback'=>'rest_validate_request_arg')
            ),
        ));
    }
    public static function ajax(WP_REST_Request $request) {
        // No client-supplied HTML; all markup rendered server side with escaping.
        $in=array();
        foreach(array('wss_q','wss_profile','wss_cat','wss_stock','wss_sort','wss_min_price','wss_max_price','wss_page') as $key) {
            $value=$request->get_param($key);
            if (is_scalar($value)) $in[$key]=(string)$value;
        }
        $c=self::context($in);
        ob_start();
        WSS_Search_Display::render($c);
        $html=(string)ob_get_clean();
        return rest_ensure_response(array('html'=>$html,'total'=>(int)$c['data']['total'],
            'url'=>self::url($c['term'],$c['profile']['id'],$c['f'],$c['page'])));
    }
}
