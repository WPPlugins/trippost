<?php
/**
 * The "Route map" block. One block, four modes:
 *  - trip:    one trip, its route and steps
 *  - current: the trip of the latest step (for a homepage)
 *  - all:     every trip in its own colour, with a legend
 *  - post:    the step of the current post, on the faint route of its trip
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Blocks {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function register() {
		register_block_type( TRIPPOST_DIR . 'blocks/map' );
		register_block_type( TRIPPOST_DIR . 'blocks/globe' );
	}

	/** Same data as the front end embeds, for the live preview in the editor. */
	public static function routes() {
		register_rest_route(
			Rest::NS,
			'/map-data',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => array(
					'mode' => array(
						'type'    => 'string',
						'enum'    => array( 'trip', 'current', 'all', 'post' ),
						'default' => 'current',
					),
					'trip' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'post' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
				'callback'            => static function ( \WP_REST_Request $r ) {
					return rest_ensure_response(
						self::map_data(
							array(
								'mode'   => $r['mode'],
								'tripId' => $r['trip'],
							),
							$r['post']
						)
					);
				},
			)
		);
	}

	/**
	 * May the current visitor see where this post is? Public posts without a
	 * password (followers-only ones for followers); drafts, private and
	 * password-protected posts only for those who may edit them (the preview
	 * in the editor).
	 *
	 * @param int $post_id Post.
	 */
	private static function readable( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'post' !== $post->post_type ) {
			return false;
		}
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			return true;
		}
		return is_post_publicly_viewable( $post ) && ! post_password_required( $post ) && Visibility::can_view( $post );
	}

	/**
	 * Everything a map needs, in one object.
	 *
	 * @param array $attrs   Block attributes.
	 * @param int   $post_id Post the block sits in (for mode "post").
	 */
	public static function map_data( $attrs, $post_id = 0 ) {
		$mode      = $attrs['mode'] ?? 'current';
		$all_trips = Steps::get_trips();
		$all       = Visibility::viewer_sees_all();
		$data      = array(
			'mode'      => $mode,
			'steps'     => array(),
			'trips'     => array(),
			'highlight' => null,
		);

		$trip_by_id = array();
		foreach ( $all_trips as $t ) {
			$trip_by_id[ $t['id'] ] = $t;
		}

		if ( 'all' === $mode ) {
			$data['steps'] = Steps::get_steps( null, $all );
			$data['trips'] = $all_trips;
		} elseif ( 'post' === $mode ) {
			$step = $post_id && self::readable( $post_id ) ? Steps::format( $post_id ) : null;
			if ( $step ) {
				$trip_id           = $step['trips'][0] ?? 0;
				$data['highlight'] = $step;
				$data['steps']     = $trip_id ? Steps::get_steps( $trip_id, $all ) : array( $step );
				$data['trips']     = isset( $trip_by_id[ $trip_id ] ) ? array( $trip_by_id[ $trip_id ] ) : array();
			}
		} else {
			$trip_id = 'trip' === $mode ? (int) ( $attrs['tripId'] ?? 0 ) : Steps::current_trip_id();
			if ( $trip_id && isset( $trip_by_id[ $trip_id ] ) ) {
				$data['steps'] = Steps::get_steps( $trip_id, $all );
				$data['trips'] = array( $trip_by_id[ $trip_id ] );
			}
		}

		// Keep the page light: drop fields the map does not use.
		$data['steps'] = array_map(
			static fn( $s ) => array_intersect_key( $s, array_flip( array( 'id', 'title', 'date', 'lat', 'lng', 'place', 'url', 'thumb', 'trips' ) ) ),
			$data['steps']
		);
		return $data;
	}
}
