<?php
namespace WSS\CatalogAudit;
defined( 'ABSPATH' ) || exit;

/**
 * Public example. Only the fixed examples below may appear in this view.
 * Do not read store data, use shortcode attributes or load admin components.
 */
function demo_report(): string {
    ob_start();
    ?>
    <section class="wss-ca-demo" lang="en" aria-label="Sample catalog audit"
             style="padding:clamp(16px,4vw,36px);border:1px solid #c8dcd7;border-radius:16px;background:#fff;color:#183d39;line-height:1.55">
        <p style="font-size:.8em;font-weight:600;letter-spacing:.06em;margin:0;color:#156a60">WSS CATALOG AUDIT &middot; SAMPLE REPORT</p>
        <h2 style="margin:.45em 0;color:inherit">39 of 100 products need attention</h2>
        <p>This example uses fictional products. No store data is read or changed.</p>
        <div style="display:flex;flex-wrap:wrap;border-block:1px solid #dce9e6;gap:16px;padding:18px 0;margin:20px 0">
            <?php foreach ( [ 'Have a main image'=>77, 'Have a description'=>88, 'Have a SKU'=>96 ] as $label => $value ) : ?>
                <div style="flex:1 1 155px">
                    <strong style="font-size:1.5em;color:#156a60"><?php echo (int) $value; ?>%</strong>
                    <div><?php echo esc_html( $label ); ?></div>
                    <meter style="width:100%" min="0" max="100" value="<?php echo (int) $value; ?>" aria-label="<?php echo esc_attr( $label ); ?>"></meter>
                </div>
            <?php endforeach; ?>
        </div>
        <h3 style="color:inherit">What to fix first</h3>
        <p>Open each group to see an example and a suggested next step.</p>
        <?php foreach ( [
            [ '4 products without a SKU', 'Linen throw', 'Confirm the item code in your inventory system and check that another product is not already using it.' ],
            [ '23 products without a main image', 'Stoneware mug', 'Choose a clear product photo from the media library and set it as the main image.' ],
            [ '12 products without a description', 'Oak serving board', 'Add the dimensions, finish and care instructions to help shoppers choose the right size.' ],
        ] as $i => [ $title, $product, $hint ] ) : ?>
            <details style="padding:14px 0;border-bottom:1px solid #dce9e6" <?php if ( 0 === $i ) : ?>open<?php endif; ?>>
                <summary style="cursor:pointer;font-weight:600;color:#156a60"><?php echo esc_html( $title ); ?></summary>
                <p style="margin:.6em 0 0"><strong><?php echo esc_html( $product ); ?>.</strong> <?php echo esc_html( $hint ); ?></p>
            </details>
        <?php endforeach; ?>
        <p style="margin:18px 0 0">After updating the products, run another audit and compare the results in the report history.</p>
    </section>
    <?php
    return (string) ob_get_clean();
}
