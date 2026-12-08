<?php
/**
 * Polarsteps import: an imported post keeps the date of its step when it is
 * published. WordPress sets the date to "now" when drafts are published with
 * bulk edit in the posts list; the post would then jump to today in the
 * timeline, on the map and in the app.
 */

namespace Trippost\Polarsteps;

defined( 'ABSPATH' ) || exit;

class Dates {

	public static function init() {
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'keep' ), 10, 4 );
	}

	/**
	 * Draft → publish of an imported post: keep its date when WordPress
	 * replaced it with the current time. A date the author picked stays.
	 */
	public static function keep( $data, $postarr, $unsanitized = array(), $update = false ) {
		if ( ! $update || empty( $postarr['ID'] ) || 'publish' !== ( $data['post_status'] ?? '' ) ) {
			return $data;
		}
		$old = get_post( (int) $postarr['ID'] );
		if ( ! $old || ! in_array( $old->post_status, array( 'draft', 'pending' ), true ) ) {
			return $data;
		}
		if ( '' === (string) get_post_meta( $old->ID, '_trippost_ps_step', true ) ) {
			return $data;
		}
		if ( '0000-00-00 00:00:00' === $old->post_date_gmt || $old->post_date_gmt === ( $data['post_date_gmt'] ?? '' ) ) {
			return $data;
		}
		$new = strtotime( ( $data['post_date_gmt'] ?? '' ) . ' UTC' );
		if ( ! $new || abs( time() - $new ) > 5 * MINUTE_IN_SECONDS ) {
			return $data;
		}
		$data['post_date']     = $old->post_date;
		$data['post_date_gmt'] = $old->post_date_gmt;
		return $data;
	}
}
