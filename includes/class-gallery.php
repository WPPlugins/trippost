<?php
/**
 * Galleries in Trippost posts: a photo that does not fit its cell stays whole.
 * The space around it is filled with a blurred copy of the same photo, instead
 * of cropping the photo (which can cut off a head).
 *
 * Only for cropped galleries in posts made by Trippost (Polarsteps import or
 * the app). The stored post content is not changed.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Gallery {

	public static function init() {
		add_filter( 'render_block_core/gallery', array( __CLASS__, 'render' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_style' ) );
	}

	public static function register_style() {
		wp_register_style( 'trippost-gallery', TRIPPOST_URL . 'assets/css/gallery.css', array(), TRIPPOST_VERSION );
	}

	/** Is this a post that Trippost made? */
	private static function is_trippost_post( $post_id ) {
		if ( ! $post_id ) {
			return false;
		}
		$ok = '' !== (string) get_post_meta( $post_id, Polarsteps\Job::META_JOB, true )
			|| '' !== (string) get_post_meta( $post_id, Admin_Posts::META_CLIENT, true );
		/**
		 * Whether galleries in this post get the blurred fill instead of cropping.
		 *
		 * @param bool $ok      True for posts made by Trippost.
		 * @param int  $post_id The post.
		 */
		return (bool) apply_filters( 'trippost_gallery_fill', $ok, $post_id );
	}

	public static function render( $html, $block ) {
		if ( is_admin() || false === strpos( $html, 'is-cropped' ) ) {
			return $html;
		}
		$post_id = (int) get_the_ID();
		if ( ! self::is_trippost_post( $post_id ) ) {
			return $html;
		}

		// First pass: a small copy of each photo, in order.
		$small = array();
		$tags  = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'img' ) ) {
			$url   = '';
			$class = (string) $tags->get_attribute( 'class' );
			if ( preg_match( '/\bwp-image-(\d+)\b/', $class, $m ) ) {
				$url = (string) wp_get_attachment_image_url( (int) $m[1], 'medium' );
			}
			if ( '' === $url ) {
				$url = (string) $tags->get_attribute( 'src' );
			}
			$small[] = $url;
		}
		if ( ! $small ) {
			return $html;
		}

		// Second pass: mark the gallery and give each image figure its fill.
		$tags = new \WP_HTML_Tag_Processor( $html );
		if ( ! $tags->next_tag(
			array(
				'tag_name'   => 'figure',
				'class_name' => 'wp-block-gallery',
			)
		) ) {
			return $html;
		}
		$tags->add_class( 'trippost-fill' );
		$i = 0;
		while ( $tags->next_tag(
			array(
				'tag_name'   => 'figure',
				'class_name' => 'wp-block-image',
			)
		) ) {
			if ( ! isset( $small[ $i ] ) ) {
				break;
			}
			if ( '' !== $small[ $i ] ) {
				$style = trim( (string) $tags->get_attribute( 'style' ) );
				$fill  = '--trippost-fill:url("' . esc_url( $small[ $i ] ) . '")';
				$tags->set_attribute( 'style', ( '' !== $style ? rtrim( $style, ';' ) . ';' : '' ) . $fill );
			}
			++$i;
		}

		if ( ! wp_style_is( 'trippost-gallery', 'registered' ) ) {
			self::register_style();
		}
		wp_enqueue_style( 'trippost-gallery' );
		return $tags->get_updated_html();
	}
}
