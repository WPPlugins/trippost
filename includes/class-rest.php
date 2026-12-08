<?php
/**
 * Public REST API for the app: /wp-json/trippost/v1/...
 *
 * Read endpoints are public (they only expose published content). Creating
 * steps from the app uses the core /wp/v2/posts endpoint with an application
 * password, because the location meta is registered with show_in_rest.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Rest {

	const NS = 'trippost/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Read-only routes for the Trippost app and the map blocks. They are public on
	 * purpose (permission_callback __return_true): they only return posts that
	 * are published, have no password and are not for followers only, which is
	 * the same data the site's own pages show. Followers-only steps give a 403
	 * with a teaser (title, month, link, thumbnail) and nothing else.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/site',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'site' ),
			)
		);
		register_rest_route(
			self::NS,
			'/trips',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn() => rest_ensure_response( Steps::get_trips( (bool) Followers::current() ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/trips/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'trip' ),
			)
		);
		register_rest_route(
			self::NS,
			'/steps',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn() => rest_ensure_response( Steps::get_steps( null, (bool) Followers::current() ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/locked',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'locked' ),
			)
		);
		register_rest_route(
			self::NS,
			'/steps/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'step' ),
			)
		);
	}

	public static function site() {
		$icon = get_site_icon_url( 256 );
		return rest_ensure_response(
			array(
				'name'         => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
				'description'  => html_entity_decode( get_bloginfo( 'description' ), ENT_QUOTES, 'UTF-8' ),
				'url'          => home_url( '/' ),
				'icon'         => $icon ?: null,
				'current_trip' => Steps::current_trip_id(),
				'trippost'      => TRIPPOST_VERSION,
				'features'     => array( 'globe', 'followers', 'follow_app' ),
				'globe'        => add_query_arg( 'trippost_globe', '1', home_url( '/' ) ),
			)
		);
	}

	/**
	 * Followers-only steps as teasers for the app's "Follow to read": title,
	 * month, photo and trip, never the place or the text. Empty for followers,
	 * who get these steps in full from /steps.
	 */
	public static function locked() {
		if ( Followers::current() ) {
			return rest_ensure_response( array() );
		}
		$out = array();
		foreach ( Steps::get_steps( null, true ) as $step ) {
			if ( empty( $step['followers'] ) ) {
				continue;
			}
			$out[] = array(
				'id'    => $step['id'],
				'title' => $step['title'],
				'month' => substr( (string) $step['date'], 0, 7 ),
				'thumb' => $step['thumb'],
				'trips' => $step['trips'],
			);
		}
		return rest_ensure_response( $out );
	}

	public static function trip( \WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$trip = null;
		foreach ( Steps::get_trips( (bool) Followers::current() ) as $t ) {
			if ( $t['id'] === $id ) {
				$trip = $t;
			}
		}
		if ( ! $trip ) {
			return new \WP_Error( 'trippost_not_found', __( 'Trip not found.', 'trippost' ), array( 'status' => 404 ) );
		}
		$steps = Steps::get_steps( $id, (bool) Followers::current() );
		return rest_ensure_response(
			array(
				'trip'  => $trip,
				'steps' => $steps,
				'route' => Steps::to_geojson_line( $steps ),
			)
		);
	}

	public static function step( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		$follower = (bool) Followers::current();
		if ( Steps::is_published( $post ) && Visibility::is_followers_only( $post ) && ! $follower ) {
			// Teaser only: no text, no place, no exact date.
			return new \WP_Error(
				'trippost_followers_only',
				__( 'This step is for followers.', 'trippost' ),
				array(
					'status' => 403,
					'teaser' => array(
						'id'    => $post->ID,
						'title' => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
						'month' => get_post_time( 'Y-m', true, $post ),
						'url'   => get_permalink( $post ),
						'thumb' => get_the_post_thumbnail_url( $post, 'medium' ) ?: null,
					),
				)
			);
		}
		if ( ! Steps::is_published( $post ) || ( ! $follower && ! Steps::is_public( $post ) ) ) {
			return new \WP_Error( 'trippost_not_found', __( 'Step not found.', 'trippost' ), array( 'status' => 404 ) );
		}
		$step = Steps::format( $post );
		if ( ! $step ) {
			return new \WP_Error( 'trippost_not_found', __( 'This post has no location.', 'trippost' ), array( 'status' => 404 ) );
		}

		// Full content for the app, rendered like on the site.
		$step['content'] = apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, so the app gets the post as the site shows it.
		$step['images']  = array();
		foreach ( get_attached_media( 'image', $post->ID ) as $img ) {
			$src = wp_get_attachment_image_src( $img->ID, 'large' );
			if ( $src ) {
				$step['images'][] = array(
					'url'     => $src[0],
					'width'   => $src[1],
					'height'  => $src[2],
					'caption' => wp_get_attachment_caption( $img->ID ) ?: '',
				);
			}
		}
		return rest_ensure_response( $step );
	}
}
