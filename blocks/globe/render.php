<?php
/**
 * Front-end output of the Route globe block. assets/js/globe.js draws it.
 *
 * @var array $attributes
 */

defined( 'ABSPATH' ) || exit;

$trippost_opts = Trippost\Globe::options( $attributes );
?>
<div <?php echo wp_kses_data( get_block_wrapper_attributes() ); ?>>
	<?php echo wp_kses( Trippost\Globe::markup( $trippost_opts ), Trippost\Kses::globe() ); ?>
</div>
