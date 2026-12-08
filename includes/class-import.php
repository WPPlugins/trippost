<?php
/**
 * Bring existing TP-location values onto the map and turn year categories
 * into trips. Never overwrites a Trippost location.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Import {

	/**
	 * @param array $args field (meta key), trips (bool), dry_run (bool),
	 *                    geocode (max place names to look up this run).
	 * @return array Counts plus a few examples.
	 */
	public static function run( $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'field'   => Field::key(),
				'trips'   => true,
				'dry_run' => true,
				'geocode' => 20,
			)
		);

		$result = array(
			'dry_run'         => (bool) $args['dry_run'],
			'locations'       => 0,
			'skipped_has_loc' => 0,
			'unreadable'      => 0,
			'later'           => 0,
			'nolookup'        => 0,
			'trips_created'   => 0,
			'trips_assigned'  => 0,
			'examples'        => array(),
			'problems'        => array(),
		);

		// 1. Locations from the custom field.
		$ids = get_posts(
			array(
				'post_type'      => Data::post_types(),
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => $args['field'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin action.
				'no_found_rows'  => true,
			)
		);
		$budget = (int) $args['geocode'];
		foreach ( $ids as $id ) {
			if ( '' !== get_post_meta( $id, Data::META['lat'], true ) ) {
				++$result['skipped_has_loc'];
				continue;
			}
			$value  = get_post_meta( $id, $args['field'], true );
			$parsed = Field::parse( $value );
			if ( $args['dry_run'] ) {
				$status = $parsed ? 'applied' : 'unreadable';
			} else {
				$is_name = $parsed && isset( $parsed['query'] );
				$status  = Field::apply( $id, $value, $is_name && $budget > 0 );
				if ( $is_name && 'later' !== $status ) {
					--$budget;
				}
			}
			if ( 'applied' === $status || 'same' === $status ) {
				++$result['locations'];
				if ( count( $result['examples'] ) < 3 ) {
					$result['examples'][] = sprintf( '#%d %s → %s', $id, get_the_title( $id ), isset( $parsed['query'] ) ? $parsed['query'] : $parsed['lat'] . ', ' . $parsed['lng'] );
				}
			} elseif ( 'later' === $status ) {
				++$result['later'];
			} elseif ( 'nolookup' === $status ) {
				++$result['nolookup'];
			} else {
				++$result['unreadable'];
				if ( count( $result['problems'] ) < 10 ) {
					$result['problems'][] = $id;
				}
			}
		}

		// 2. Trips from categories whose name starts with a year.
		if ( $args['trips'] ) {
			if ( ! $args['dry_run'] ) {
				Trips::repair();
			}
			$t                        = Trips::backfill( $args['dry_run'] );
			$result['trips_created']  = $t['created'];
			$result['trips_assigned'] = $t['assigned'];
		}

		if ( ! $args['dry_run'] ) {
			update_option( Steps::CACHE_VERSION_OPTION, time(), false );
		}
		return $result;
	}

	/** Kept for older callers: see Field::parse(). Coordinates only. */
	public static function parse( $value ) {
		$p = Field::parse( $value );
		return ( $p && ! isset( $p['query'] ) ) ? $p : null;
	}

	public static function summary( $r ) {
		$s = sprintf(
			/* translators: 1: posts placed on the map, 2: new trips, 3: posts in a year category, 4: posts that already had a location, 5: values that could not be read or found */
			__( '%1$d posts placed on the map, %2$d trips to create, %3$d posts in year categories. Skipped: %4$d already had a location, %5$d not readable or not found.', 'trippost' ),
			$r['locations'],
			$r['trips_created'],
			$r['trips_assigned'],
			$r['skipped_has_loc'],
			$r['unreadable']
		);
		if ( ! empty( $r['later'] ) ) {
			/* translators: %d: number of place names still to look up */
			$s .= ' ' . sprintf( __( '%d place names still to look up: run it again.', 'trippost' ), $r['later'] );
		}
		if ( ! empty( $r['nolookup'] ) ) {
			/* translators: %d: number of place names */
			$s .= ' ' . sprintf( __( '%d place names not looked up: switch on Place lookup under Trippost → Settings, or use coordinates.', 'trippost' ), $r['nolookup'] );
		}
		return $s;
	}
}

/**
 * WP-CLI: wp trippost import [--field=<key>] [--no-trips] [--run]
 *         wp trippost tidy [--run]
 */
class Import_Command {

	/**
	 * Import locations from a custom field and trips from year categories.
	 *
	 * Without --run nothing is changed (preview).
	 *
	 * ## OPTIONS
	 *
	 * [--field=<key>]
	 * : Custom field with a place name or coordinates. Default: TP-location.
	 *
	 * [--no-trips]
	 * : Do not create trips from categories.
	 *
	 * [--run]
	 * : Actually write. Make a database backup first.
	 */
	public function import( $args, $assoc ) {
		$r = Import::run(
			array(
				'field'   => $assoc['field'] ?? Field::key(),
				'trips'   => \WP_CLI\Utils\get_flag_value( $assoc, 'trips', true ),
				'dry_run' => empty( $assoc['run'] ),
			)
		);
		\WP_CLI::log( ( $r['dry_run'] ? 'PREVIEW (nothing changed): ' : 'DONE: ' ) . Import::summary( $r ) );
		foreach ( $r['examples'] as $e ) {
			\WP_CLI::log( '  ' . $e );
		}
		if ( $r['problems'] ) {
			\WP_CLI::warning( 'Unreadable / problems: ' . implode( ', ', $r['problems'] ) );
		}
	}

	/**
	 * Remove TP-location and TP-odometer custom fields whose value is already
	 * stored in the Trippost fields. Old TP-odometer readings are copied first
	 * (the highest one when a post has more than one).
	 *
	 * Without --run nothing is changed (preview).
	 *
	 * ## OPTIONS
	 *
	 * [--run]
	 * : Actually remove. Make a database backup first.
	 */
	public function tidy( $args, $assoc ) {
		$dry = empty( $assoc['run'] );
		$r   = Field::tidy_existing( $dry );
		\WP_CLI::log( ( $dry ? 'PREVIEW (nothing changed): ' : 'DONE: ' ) . sprintf( 'TP-location removed on %d posts, TP-odometer on %d posts (%d readings copied to the Trippost field).', $r['location'], $r['odometer'], $r['copied'] ) );
		foreach ( $r['multi'] as $id => $values ) {
			\WP_CLI::log( sprintf( '  Post %d had %d readings (%s): keeps %d.', $id, count( $values ), implode( ', ', $values ), max( $values ) ) );
		}
		if ( $r['kept'] ) {
			\WP_CLI::warning( 'Kept (value not on the map yet or unreadable): posts ' . implode( ', ', array_unique( $r['kept'] ) ) );
		}
	}
}
