<?php
/**
 * Front-end output of the Route map block. The map data is embedded so the
 * page needs no extra request; assets/js/map.js draws it.
 *
 * @var array    $attributes
 * @var WP_Block $block
 */

defined( 'ABSPATH' ) || exit;

$trippost_post_id = $block->context['postId'] ?? get_the_ID();
$trippost_data    = Trippost\Blocks::map_data( $attributes, (int) $trippost_post_id );

if ( ! $trippost_data['steps'] ) {
	return; // Nothing to show: no empty box on the page.
}

$trippost_height = max( 150, min( 1200, (int) ( $attributes['height'] ?? 450 ) ) );
?>
<div <?php echo wp_kses_data( get_block_wrapper_attributes( array( 'class' => 'trippost-map-wrap' ) ) ); ?>>
	<div class="trippost-map" style="height:<?php echo (int) $trippost_height; ?>px" data-trippost="<?php echo esc_attr( wp_json_encode( $trippost_data ) ); ?>"></div>
</div>
