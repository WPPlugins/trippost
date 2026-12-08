<?php
/**
 * Reading steps (posts with a location) and trips, with a small cache.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Steps {

	const CACHE_VERSION_OPTION = 'trippost_cache_version';

	/** Invalidate all cached steps, trips and globe data. */
	public static function bump() {
		update_option( self::CACHE_VERSION_OPTION, microtime( true ), false );
	}

	public static function init_cache_busting() {
		$bump = array( __CLASS__, 'bump' );
		add_action( 'save_post', $bump );
		add_action( 'deleted_post', $bump );
		add_action( 'set_object_terms', $bump );
		add_action( 'edited_' . Data::TAXONOMY, $bump );
		add_action( 'set_object_terms', array( Visibility::class, 'flush' ) );
		add_action( 'delete_' . Data::TAXONOMY, $bump );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action(
				$hook,
				static function ( $mid, $post_id, $key ) use ( $bump ) {
					if ( in_array( $key, Data::META, true ) || Globe::odometer_key() === $key || Visibility::META === $key ) {
						Visibility::flush();
						call_user_func( $bump );
					}
				},
				10,
				3
			);
		}
	}

	private static function cache_key( $suffix ) {
		return 'trippost_' . get_option( self::CACHE_VERSION_OPTION, 0 ) . '_' . $suffix;
	}

	/**
	 * All published steps, oldest first. Optionally limited to one trip.
	 * Followers-only posts are left out, unless $with_followers is true.
	 *
	 * @param int|null $trip_id        Term id of a trip, or null for all steps.
	 * @param bool     $with_followers Also include followers-only posts.
	 * @return array[]
	 */
	public static function get_steps( $trip_id = null, $with_followers = false ) {
		$key    = self::cache_key( 'steps_' . ( $trip_id ? (int) $trip_id : 'all' ) . ( $with_followers ? '_f' : '' ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$args = array(
			// An array of post types also keeps "front page" query filters from
			// other plugins away from this query.
			'post_type'              => Data::post_types(),
			'post_status'            => 'publish',
			'has_password'           => false, // Password-protected posts stay off maps and out of the app.
			'posts_per_page'         => -1,
			'orderby'                => 'date',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'update_post_term_cache' => true,
			'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- result is cached (see Steps::cache).
				array(
					'key'     => Data::META['lat'],
					'compare' => 'EXISTS',
				),
			),
		);
		if ( $trip_id ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- result is cached.
				array(
					'taxonomy' => Data::TAXONOMY,
					'terms'    => (int) $trip_id,
				),
			);
		}

		$steps = array();
		foreach ( get_posts( $args ) as $post ) {
			$followers = Visibility::is_followers_only( $post );
			if ( $followers && ! $with_followers ) {
				continue;
			}
			$step = self::format( $post );
			if ( $step && $followers ) {
				$step['followers'] = true;
			}
			if ( $step ) {
				$steps[] = $step;
			}
		}

		set_transient( $key, $steps, DAY_IN_SECONDS );
		return $steps;
	}

	/** Published, not password-protected, a post type that can carry a location, and not for followers only. */
	public static function is_public( $post ) {
		return self::is_published( $post ) && ! Visibility::is_followers_only( $post );
	}

	/** Published, not password-protected, and a post type that can carry a location. */
	public static function is_published( $post ) {
		$post = get_post( $post );
		return $post && 'publish' === $post->post_status && '' === $post->post_password && in_array( $post->post_type, Data::post_types(), true );
	}

	/** One post as a step, or null when it has no valid location. */
	public static function format( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return null;
		}
		$lat = get_post_meta( $post->ID, Data::META['lat'], true );
		$lng = get_post_meta( $post->ID, Data::META['lng'], true );
		if ( '' === $lat || '' === $lng || ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return null;
		}

		$trips = wp_get_post_terms( $post->ID, Data::TAXONOMY, array( 'fields' => 'ids' ) );

		return array(
			'id'      => $post->ID,
			'title'   => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'date'    => get_post_time( 'c', true, $post ),
			'lat'     => round( (float) $lat, 6 ),
			'lng'     => round( (float) $lng, 6 ),
			'place'   => (string) get_post_meta( $post->ID, Data::META['place'], true ),
			'country' => (string) get_post_meta( $post->ID, Data::META['country'], true ),
			'url'     => get_permalink( $post ),
			'thumb'   => get_the_post_thumbnail_url( $post, 'medium' ) ?: null,
			'trips'   => is_wp_error( $trips ) ? array() : array_map( 'intval', $trips ),
		);
	}

	/** All trips that have at least one step, newest first. */
	/**
	 * @param bool $with_followers Count followers-only steps too (for followers).
	 */
	public static function get_trips( $with_followers = false ) {
		$key    = self::cache_key( 'trips' . ( $with_followers ? '_f' : '' ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$by_trip = array();
		foreach ( self::get_steps( null, $with_followers ) as $step ) {
			foreach ( $step['trips'] as $tid ) {
				$by_trip[ $tid ][] = $step;
			}
		}

		// A trip with only followers-only posts still shows for everyone else,
		// with no steps, so the app can offer "Follow to read" there.
		$locked = array();
		if ( ! $with_followers ) {
			foreach ( self::get_steps( null, true ) as $step ) {
				if ( ! empty( $step['followers'] ) ) {
					foreach ( $step['trips'] as $tid ) {
						$locked[ $tid ][] = $step;
					}
				}
			}
		}

		$trips = array();
		$terms = get_terms(
			array(
				'taxonomy'   => Data::TAXONOMY,
				'hide_empty' => false,
			)
		);
		foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
			$steps  = $by_trip[ $term->term_id ] ?? array();
			$hidden = $locked[ $term->term_id ] ?? array();
			if ( ! $steps && ! $hidden ) {
				continue;
			}
			// Dates of followers-only steps only to the month, as in /locked.
			$span    = $steps ? $steps : array_map( static fn( $s ) => array( 'date' => substr( $s['date'], 0, 7 ) . '-01T00:00:00+00:00' ), $hidden );
			$trips[] = array(
				'id'    => $term->term_id,
				'name'  => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				'slug'  => $term->slug,
				'color' => Data::trip_color( $term->term_id ),
				'url'   => get_term_link( $term ),
				'steps'  => count( $steps ),
				'locked' => count( $hidden ),
				'start'  => $span[0]['date'],
				'end'    => end( $span )['date'],
			);
		}
		usort( $trips, static fn( $a, $b ) => strcmp( $b['start'], $a['start'] ) );

		set_transient( $key, $trips, DAY_IN_SECONDS );
		return $trips;
	}

	/** The trip of the most recent step (the "current" trip), or null. */
	public static function current_trip_id() {
		$steps = self::get_steps();
		for ( $i = count( $steps ) - 1; $i >= 0; $i-- ) {
			if ( $steps[ $i ]['trips'] ) {
				return $steps[ $i ]['trips'][0];
			}
		}
		return null;
	}

	/** Steps as a GeoJSON LineString (for apps and other map tools). */
	public static function to_geojson_line( $steps ) {
		return array(
			'type'        => 'LineString',
			'coordinates' => array_map( static fn( $s ) => array( $s['lng'], $s['lat'] ), $steps ),
		);
	}
}

Steps::init_cache_busting();
