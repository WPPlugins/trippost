<?php
/**
 * Trips from year categories.
 *
 * A category whose name starts with a year ("2024 Africa") becomes a trip of
 * the same name, and posts follow their categories. Renaming, merging or
 * deleting categories carries over to the trips. Trips made by hand under
 * Posts → Trips are never touched.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Trips {

	/** Term meta on a trip: id of the category it mirrors. */
	const CAT_META = 'trippost_category';

	public static function init() {
		add_action( 'set_object_terms', array( __CLASS__, 'on_terms' ), 10, 4 );
		add_action( 'edited_category', array( __CLASS__, 'on_category_edited' ) );
		add_action( 'delete_category', array( __CLASS__, 'on_category_deleted' ) );
	}

	/** The trip that mirrors a category, without creating one. */
	public static function mirror_of( $cat_id ) {
		$found = get_terms(
			array(
				'taxonomy'   => Data::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'ids',
				'meta_key'   => self::CAT_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- few trips.
				'meta_value' => (string) $cat_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- few trips.
			)
		);
		return ( ! is_wp_error( $found ) && $found ) ? (int) $found[0] : 0;
	}

	/** Category renamed: rename its trip, or drop it when the year is gone. */
	public static function on_category_edited( $cat_id ) {
		if ( ! self::enabled() ) {
			return;
		}
		$trip = self::mirror_of( $cat_id );
		if ( $trip ) {
			self::follow( $trip, get_term( $cat_id, 'category' ) );
		}
	}

	/** Category deleted (or merged into another): its trip goes too. */
	public static function on_category_deleted( $cat_id ) {
		if ( ! self::enabled() ) {
			return;
		}
		$trip = self::mirror_of( $cat_id );
		if ( $trip ) {
			wp_delete_term( $trip, Data::TAXONOMY );
		}
	}

	/**
	 * Make a mirrored trip match its category.
	 *
	 * @return string same | renamed | deleted
	 */
	private static function follow( $trip_id, $cat ) {
		if ( ! $cat || is_wp_error( $cat ) || ! self::is_year( $cat->name ) ) {
			wp_delete_term( $trip_id, Data::TAXONOMY );
			return 'deleted';
		}
		$trip = get_term( $trip_id, Data::TAXONOMY );
		if ( $trip && ! is_wp_error( $trip ) && ( $trip->name !== $cat->name || $trip->slug !== $cat->slug ) ) {
			$r = wp_update_term(
				$trip_id,
				Data::TAXONOMY,
				array(
					'name' => $cat->name,
					'slug' => $cat->slug,
				)
			);
			if ( is_wp_error( $r ) ) {
				wp_update_term( $trip_id, Data::TAXONOMY, array( 'name' => $cat->name ) );
			}
			return 'renamed';
		}
		return 'same';
	}

	/**
	 * Bring all mirrored trips in line with the categories, e.g. after
	 * categories were renamed or merged before this version.
	 *
	 * @return array renamed, deleted
	 */
	public static function repair() {
		$out   = array(
			'renamed' => 0,
			'deleted' => 0,
		);
		$trips = get_terms(
			array(
				'taxonomy'   => Data::TAXONOMY,
				'hide_empty' => false,
				'meta_key'   => self::CAT_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- few trips.
			)
		);
		foreach ( is_wp_error( $trips ) ? array() : $trips as $t ) {
			$r = self::follow( $t->term_id, get_term( (int) get_term_meta( $t->term_id, self::CAT_META, true ), 'category' ) );
			if ( 'same' !== $r ) {
				++$out[ $r ];
			}
		}
		return $out;
	}

	public static function enabled() {
		return (bool) Settings::get( 'year_trips' );
	}

	public static function is_year( $name ) {
		return (bool) preg_match( '/^\d{4}\b/', (string) $name );
	}

	/** @return \WP_Term[] */
	public static function year_categories() {
		$cats = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
			)
		);
		return array_values( array_filter( is_wp_error( $cats ) ? array() : $cats, static fn( $c ) => self::is_year( $c->name ) ) );
	}

	public static function on_terms( $object_id, $terms, $tt_ids, $taxonomy ) {
		if ( 'category' === $taxonomy && self::enabled() && in_array( get_post_type( $object_id ), Data::post_types(), true ) ) {
			self::sync_post( $object_id );
		}
	}

	/**
	 * The trip for a year category; created when missing (unless $create is false).
	 *
	 * @return int Term id, or 0.
	 */
	public static function trip_for( $cat, $create = true ) {
		$found = get_terms(
			array(
				'taxonomy'   => Data::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'ids',
				'meta_key'   => self::CAT_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- few trips.
				'meta_value' => (string) $cat->term_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- few trips.
			)
		);
		if ( ! is_wp_error( $found ) && $found ) {
			return (int) $found[0];
		}
		$trip = get_term_by( 'slug', $cat->slug, Data::TAXONOMY );
		if ( ! $trip ) {
			$trip = get_term_by( 'name', $cat->name, Data::TAXONOMY );
		}
		$id = $trip ? (int) $trip->term_id : 0;
		if ( ! $create ) {
			return $id; // Look only, write nothing.
		}
		if ( ! $id ) {
			$new = wp_insert_term( $cat->name, Data::TAXONOMY, array( 'slug' => $cat->slug ) );
			if ( is_wp_error( $new ) ) {
				return 0;
			}
			$id = (int) $new['term_id'];
		}
		update_term_meta( $id, self::CAT_META, (string) $cat->term_id );
		return $id;
	}

	/**
	 * Give a post the trips of its year categories.
	 *
	 * @return bool Whether the post's trips changed.
	 */
	public static function sync_post( $post_id ) {
		// Read fresh: the categories may have changed a moment ago.
		wp_cache_delete( $post_id, 'category_relationships' );
		wp_cache_delete( $post_id, Data::TAXONOMY . '_relationships' );
		$wanted = array();
		foreach ( wp_get_post_categories( $post_id, array( 'fields' => 'all' ) ) as $cat ) {
			if ( self::is_year( $cat->name ) ) {
				$id = self::trip_for( $cat );
				if ( $id ) {
					$wanted[] = $id;
				}
			}
		}
		$current = wp_get_object_terms( $post_id, Data::TAXONOMY, array( 'fields' => 'ids' ) );
		$current = is_wp_error( $current ) ? array() : array_map( 'intval', $current );
		$keep    = array_filter( $current, static fn( $id ) => '' === get_term_meta( $id, self::CAT_META, true ) );
		$new     = array_values( array_unique( array_merge( $keep, $wanted ) ) );
		sort( $new );
		$old = $current;
		sort( $old );
		if ( $new === $old ) {
			return false;
		}
		wp_set_object_terms( $post_id, $new, Data::TAXONOMY );
		return true;
	}

	/**
	 * Apply to all posts in year categories.
	 *
	 * @param bool $dry_run Only count.
	 * @return array created, assigned
	 */
	public static function backfill( $dry_run = false ) {
		$out = array(
			'created'  => 0,
			'assigned' => 0,
		);
		$ids = array();
		foreach ( self::year_categories() as $cat ) {
			if ( ! self::trip_for( $cat, false ) ) {
				++$out['created'];
			}
			$ids = array_merge(
				$ids,
				get_posts(
					array(
						'post_type'      => Data::post_types(),
						'post_status'    => 'any',
						'posts_per_page' => -1,
						'fields'         => 'ids',
						'cat'            => $cat->term_id,
						'no_found_rows'  => true,
					)
				)
			);
		}
		foreach ( array_unique( $ids ) as $pid ) {
			if ( $dry_run ) {
				continue;
			}
			if ( self::sync_post( $pid ) ) {
				++$out['assigned'];
			}
		}
		if ( $dry_run ) {
			$out['assigned'] = count( array_unique( $ids ) );
		}
		return $out;
	}
}
