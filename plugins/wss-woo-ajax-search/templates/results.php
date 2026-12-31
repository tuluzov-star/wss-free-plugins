<?php
/** Search page: shared server-rendered fragments support progressive AJAX enhancement. */
defined('ABSPATH') || exit;
$c=WSS_Search_Results::context();
$presentation=WSS_Search_Presentation::get($c['profile']['id']);
$catalog=WSS_Search_Presentation::is_catalog($presentation);
$c['presentation']=$presentation;
get_header();
?>
<main class="wss-search-page<?php echo $catalog ? ' wss-search-page--catalog' : ''; ?><?php echo $catalog && $presentation['skin'] === 'bordeaux' ? ' wss-search-page--bordeaux' : ''; ?>" id="wss-search-main" data-wss-results-title="<?php echo esc_attr__('Search results for “%s”', 'wss-woo-ajax-search'); ?>" data-wss-empty-title="<?php echo esc_attr__('Product search', 'wss-woo-ajax-search'); ?>" style="<?php echo esc_attr(WSS_Woo_Ajax_Search::widget_palette($c['profile']['settings']).'--wss-container-width:'.(int)($catalog ? $presentation['container_width'] : WSS_Search_Display::settings()['container_width']).'px;'); ?>">
  <header class="wss-search-page__heading">
    <h1><?php echo esc_html($c['term'] !== '' ? sprintf(__('Search results for “%s”', 'wss-woo-ajax-search'),$c['term']) : __('Product search', 'wss-woo-ajax-search')); ?></h1>
    <?php echo do_shortcode('[wss_woo_ajax_search id="'.esc_attr($c['profile']['id']).'" mobile_fullscreen="0"]'); ?>
    <?php if (!empty($c['data']['suggestion'])): ?>
      <p><?php echo esc_html__('Did you mean', 'wss-woo-ajax-search'); ?> <a href="<?php echo esc_url(WSS_Search_Results::url($c['data']['suggestion'],$c['profile']['id'])); ?>"><?php echo esc_html($c['data']['suggestion']); ?></a></p>
    <?php endif; ?>
  </header>
  <div class="wss-search-page__dynamic" data-wss-results-region
       data-endpoint="<?php echo esc_url(rest_url(WSS_Woo_Ajax_Search::REST_NAMESPACE.'/results')); ?>">
    <?php WSS_Search_Display::render($c); ?>
  </div>
</main>
<?php WSS_Search_Theme_Adapter::render_footer();
get_footer(); ?>
