<?php
/**
 * The TP-location custom field: a simple way to give a post a location.
 *
 * Accepts a place name ("Arusha, Tanzania", looked up on OpenStreetMap) or
 * coordinates in most common notations. Applied as soon as the field is saved;
 * the last change wins, whether made here or in the Trippost panel.
 *
 * TP-location and TP-odometer are only a way to type a value. Once a value is
 * stored in the Trippost fields, the custom field is removed (setting "Tidy
 * up TP- fields", on by default), so a location is kept in one place only.
 * A value that cannot be read stays, so you can see something is wrong.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Field {

	/** Hidden: hash of the TP-location value that was last applied. */
	const SRC = '_trippost_src';

	public static function init() {
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 10, 4 );
	}

	public static function key() {
		return (string) apply_filters( 'trippost_location_meta_key', 'TP-location' );
	}

	public static function on_meta( $mid, $post_id, $key, $value ) {
		if ( ! in_array( get_post_type( $post_id ), Data::post_types(), true ) ) {
			return;
		}
		if ( self::key() === $key ) {
			$r = self::apply( $post_id, $value );
			if ( in_array( $r, array( 'applied', 'same' ), true ) && self::tidy() ) {
				delete_post_meta( $post_id, $key );
			}
		} elseif ( Globe::odometer_key() === $key ) {
			if ( self::apply_odometer( $post_id, $value ) && self::tidy() ) {
				delete_post_meta( $post_id, $key );
			}
		}
	}

	/** Remove TP- fields once their value is stored? */
	public static function tidy() {
		return (bool) apply_filters( 'trippost_tidy_fields', Settings::get( 'tidy_fields' ) );
	}

	/** Odometer reading from text ("245.310 km" → 245310), or 0. */
	public static function km( $value ) {
		return (int) preg_replace( '/\D/', '', (string) $value );
	}

	/** Store a TP-odometer value as the post's reading. One per post: the last one typed wins. */
	public static function apply_odometer( $post_id, $value ) {
		$km = self::km( $value );
		if ( $km <= 0 ) {
			return false;
		}
		update_post_meta( $post_id, Data::META['odometer'], (string) $km );
		return true;
	}

	/**
	 * Tidy up existing TP- fields (WP-CLI "wp trippost tidy").
	 * TP-location only where exactly that value is on the map; TP-odometer is
	 * copied first (the highest reading when a post has more than one).
	 *
	 * @param bool $dry_run Only count.
	 * @return array location, odometer (removed or to remove), kept (post ids), copied.
	 */
	public static function tidy_existing( $dry_run = true ) {
		$out  = array(
			'location' => 0,
			'odometer' => 0,
			'copied'   => 0,
			'kept'     => array(),
			'multi'    => array(),
		);
		$args = array(
			'post_type'      => Data::post_types(),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		);
		foreach ( get_posts( $args + array( 'meta_key' => self::key() ) ) as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WP-CLI, once.
			$value = trim( (string) get_post_meta( $id, self::key(), true ) );
			$lat   = get_post_meta( $id, Data::META['lat'], true );
			if ( '' !== $value && '' !== $lat && get_post_meta( $id, self::SRC, true ) === md5( $value ) ) {
				++$out['location'];
				if ( ! $dry_run ) {
					delete_post_meta( $id, self::key() );
				}
			} else {
				$out['kept'][] = $id;
			}
		}
		foreach ( get_posts( $args + array( 'meta_key' => Globe::odometer_key() ) ) as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WP-CLI, once.
			$values = array_filter( array_map( array( __CLASS__, 'km' ), get_post_meta( $id, Globe::odometer_key(), false ) ) );
			if ( ! $values ) {
				$out['kept'][] = $id;
				continue;
			}
			if ( count( $values ) > 1 ) {
				$out['multi'][ $id ] = $values;
			}
			$km = max( $values );
			if ( (string) $km !== get_post_meta( $id, Data::META['odometer'], true ) ) {
				++$out['copied'];
				if ( ! $dry_run ) {
					update_post_meta( $id, Data::META['odometer'], (string) $km );
				}
			}
			++$out['odometer'];
			if ( ! $dry_run ) {
				delete_post_meta( $id, Globe::odometer_key() );
			}
		}
		return $out;
	}

	/** After an update: copy old TP-odometer readings without removing anything. */
	public static function copy_odometers() {
		$ids = get_posts(
			array(
				'post_type'      => Data::post_types(),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => Globe::odometer_key(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- runs once after an update.
			)
		);
		foreach ( $ids as $id ) {
			if ( '' !== get_post_meta( $id, Data::META['odometer'], true ) ) {
				continue;
			}
			$values = array_filter( array_map( array( __CLASS__, 'km' ), get_post_meta( $id, Globe::odometer_key(), false ) ) );
			if ( $values ) {
				update_post_meta( $id, Data::META['odometer'], (string) max( $values ) );
			}
		}
	}

	/**
	 * Turn a TP-location value into the post's Trippost location.
	 *
	 * @param int    $post_id Post.
	 * @param string $value   Field value.
	 * @param bool   $geocode Look up place names (one request per second at most).
	 * @return string applied | same | unreadable | notfound | later | nolookup (Place lookup is off)
	 */
	public static function apply( $post_id, $value, $geocode = true ) {
		$value = trim( (string) $value );
		$hash  = md5( $value );
		if ( '' === $value ) {
			return 'unreadable';
		}
		if ( get_post_meta( $post_id, self::SRC, true ) === $hash ) {
			return 'same';
		}
		$p = self::parse( $value );
		if ( ! $p ) {
			return 'unreadable';
		}
		$country = '';
		$lookup  = (bool) Settings::get( 'geocode' ); // Opt-in: no request to Nominatim unless the owner switched it on.
		if ( isset( $p['query'] ) ) {
			if ( ! $lookup ) {
				return 'nolookup';
			}
			if ( ! $geocode ) {
				return 'later';
			}
			$hit = Geocode::find( $p['query'] );
			if ( ! $hit ) {
				return 'notfound';
			}
			$p['lat'] = $hit['lat'];
			$p['lng'] = $hit['lng'];
			$country  = $hit['country'];
		} elseif ( $lookup && $geocode && apply_filters( 'trippost_reverse_geocode', true, $post_id, $p ) ) {
			// Only coordinates: look up the place name and country. A name
			// typed after "|" wins. No answer: the post still gets its spot.
			// Importers that know the country can switch this off with the
			// filter, to save one request per second per post.
			$hit = Geocode::reverse( $p['lat'], $p['lng'] );
			if ( $hit ) {
				$country = $hit['country'];
				if ( '' === $p['place'] ) {
					$p['place'] = $hit['place'];
				}
			}
		}
		update_post_meta( $post_id, Data::META['lat'], (string) $p['lat'] );
		update_post_meta( $post_id, Data::META['lng'], (string) $p['lng'] );
		update_post_meta( $post_id, Data::META['place'], $p['place'] );
		update_post_meta( $post_id, Data::META['country'], $country );
		update_post_meta( $post_id, self::SRC, $hash );
		return 'applied';
	}

	/**
	 * First non-empty line, as coordinates ("lat", "lng", "place") or a place
	 * name to look up ("query", "place"). An optional "| label" sets the name
	 * shown on the map.
	 *
	 * @return array|null
	 */
	public static function parse( $value ) {
		foreach ( preg_split( '/\R/', (string) $value ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$label = '';
			if ( false !== strpos( $line, '|' ) && ! preg_match( '~^https?://~i', $line ) ) {
				list( $line, $label ) = array_map( 'trim', explode( '|', $line, 2 ) );
			}
			$c = self::coords( $line );
			if ( $c ) {
				return $c + array( 'place' => sanitize_text_field( $label ) );
			}
			// "Arusha | -3.3865, 36.6822" works too.
			$c = '' !== $label ? self::coords( $label ) : null;
			if ( $c ) {
				return $c + array( 'place' => sanitize_text_field( $line ) );
			}
			if ( preg_match( '~^https?://~i', $line ) || ! preg_match( '/\p{L}/u', $line ) ) {
				return null; // A link without coordinates, or numbers we can't read.
			}
			$query = sanitize_text_field( $line );
			return array(
				'query' => $query,
				'place' => '' !== $label ? sanitize_text_field( $label ) : $query,
			);
		}
		return null;
	}

	/**
	 * Coordinates from text or a map link.
	 *
	 * "-3.3865, 36.6822", "-3.3865 36.6822", "3.3865 S, 36.6822 E",
	 * "3°23'11.4"S 36°40'55.9"E", "N 27° 42.6' E 85° 20.9'",
	 * Google Maps / OpenStreetMap / Apple Maps links.
	 *
	 * @return array|null lat, lng
	 */
	public static function coords( $s ) {
		$s = trim( (string) $s );
		if ( preg_match( '~^https?://~i', $s ) ) {
			$s   = rawurldecode( $s );
			$num = '(-?\d{1,3}(?:\.\d+)?)';
			foreach ( array(
				'~@' . $num . ',' . $num . '~',
				'~[?&](?:q|ll|sll|query|destination|daddr|center)=' . $num . ',\s*' . $num . '~',
				'~[?&]mlat=' . $num . '&mlon=' . $num . '~',
				'~#map=\d+(?:\.\d+)?/' . $num . '/' . $num . '~',
				'~!3d' . $num . '!4d' . $num . '~',
			) as $re ) {
				if ( preg_match( $re, $s, $m ) ) {
					return self::valid( (float) $m[1], (float) $m[2] );
				}
			}
			return null;
		}

		$s = str_replace(
			array( '′', '’', '‘', '´', '`', '″', '“', '”', 'º', '˚', "''" ),
			array( "'", "'", "'", "'", "'", '"', '"', '"', '°', '°', '"' ),
			$s
		);
		$s = preg_replace( '/\b(?:lat(?:itude)?|lng|lon(?:g(?:itude)?)?)\b\s*[:=]?/i', ' ', $s );
		if ( ! preg_match( '/^[\s\d.,;:°\'"+\-NSEWnsew]+$/u', $s ) ) {
			return null;
		}
		// N/S/E/W either in front of each number or behind it, never mixed.
		$num  = '(\d{1,3}(?:\.\d+)?)\s*°?\s*(?:(\d{1,2}(?:\.\d+)?)\s*\'\s*)?(?:(\d{1,2}(?:\.\d+)?)\s*"\s*)?';
		$lead = preg_match( '/^\s*[-+]?\s*[NSEW]/i', $s );
		preg_match_all(
			$lead ? '/([-+])?\s*([NSEW])\s*' . $num . '()/iu' : '/([-+])?()\s*' . $num . '([NSEW])?/iu',
			$s,
			$all,
			PREG_SET_ORDER
		);
		if ( 2 !== count( $all ) ) {
			return null;
		}
		$vals = array();
		foreach ( $all as $m ) {
			$hem = strtoupper( ( $m[2] ?? '' ) !== '' ? $m[2] : ( $m[6] ?? '' ) );
			$v   = (float) $m[3] + (float) ( $m[4] ?? 0 ) / 60 + (float) ( $m[5] ?? 0 ) / 3600;
			if ( '-' === $m[1] || 'S' === $hem || 'W' === $hem ) {
				$v = -$v;
			}
			$vals[] = array( $v, $hem );
		}
		// Longitude written first ("36.68 E, 3.38 S"): swap.
		if ( in_array( $vals[0][1], array( 'E', 'W' ), true ) || in_array( $vals[1][1], array( 'N', 'S' ), true ) ) {
			$vals = array( $vals[1], $vals[0] );
		}
		return self::valid( $vals[0][0], $vals[1][0] );
	}

	private static function valid( $lat, $lng ) {
		if ( abs( $lat ) > 90 || abs( $lng ) > 180 || ( 0.0 === (float) $lat && 0.0 === (float) $lng ) ) {
			return null;
		}
		return array(
			'lat' => round( $lat, 6 ),
			'lng' => round( $lng, 6 ),
		);
	}

	/** Posts with a TP-location that are not on the map yet. */
	public static function pending_ids() {
		return get_posts(
			array(
				'post_type'      => Data::post_types(),
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin only, small result.
					array(
						'key'     => self::key(),
						'compare' => 'EXISTS',
					),
					array(
						'key'     => Data::META['lat'],
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
	}

	/**
	 * Remember the field value on posts that already have a location, so
	 * saving such a post later does not move it.
	 */
	public static function mark_existing() {
		$ids = get_posts(
			array(
				'post_type'      => Data::post_types(),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- runs once after an update.
					array(
						'key'     => self::key(),
						'compare' => 'EXISTS',
					),
					array(
						'key'     => Data::META['lat'],
						'compare' => 'EXISTS',
					),
					array(
						'key'     => self::SRC,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			update_post_meta( $id, self::SRC, md5( trim( (string) get_post_meta( $id, self::key(), true ) ) ) );
		}
		return count( $ids );
	}
}

/**
 * Place name to coordinates through OpenStreetMap Nominatim.
 * Cached, and at most one request per second (Nominatim usage policy).
 */
class Geocode {

	/** @return array|null lat, lng, country (two-letter code) */
	public static function find( $query ) {
		$query = trim( (string) $query );
		if ( '' === $query || strlen( $query ) > 200 ) {
			return null;
		}
		$key = 'trippost_geo_' . md5( strtolower( $query ) );
		$hit = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit ? $hit : null;
		}

		$data = self::request(
			'search',
			array(
				'limit' => 1,
				'q'     => rawurlencode( $query ),
			)
		);
		if ( null === $data ) {
			return null; // Not cached: try again next time.
		}
		$r   = is_array( $data ) ? ( $data[0] ?? null ) : null;
		$out = array();
		if ( $r && isset( $r['lat'], $r['lon'] ) ) {
			$out = array(
				'lat'     => round( (float) $r['lat'], 6 ),
				'lng'     => round( (float) $r['lon'], 6 ),
				'country' => self::country( $r ),
			);
		}
		set_transient( $key, $out, $out ? MONTH_IN_SECONDS : DAY_IN_SECONDS );
		return $out ? $out : null;
	}

	/**
	 * Coordinates to a place name and country.
	 *
	 * @return array|null place, country (two-letter code)
	 */
	public static function reverse( $lat, $lng ) {
		$lat = round( (float) $lat, 4 );
		$lng = round( (float) $lng, 4 );
		$key = 'trippost_rgeo_' . md5( $lat . ',' . $lng );
		$hit = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit ? $hit : null;
		}

		$r = self::request(
			'reverse',
			array(
				'lat'  => $lat,
				'lon'  => $lng,
				'zoom' => 10, // Town level.
			)
		);
		if ( null === $r ) {
			return null; // Not cached: try again next time.
		}
		$out = array();
		if ( is_array( $r ) && ! isset( $r['error'] ) ) {
			$a     = (array) ( $r['address'] ?? array() );
			$place = '';
			foreach ( array( 'city', 'town', 'village', 'hamlet', 'municipality', 'county', 'state_district', 'state' ) as $f ) {
				if ( ! empty( $a[ $f ] ) ) {
					$place = (string) $a[ $f ];
					break;
				}
			}
			if ( '' === $place ) {
				$place = (string) ( $r['name'] ?? '' );
			}
			$out = array(
				'place'   => sanitize_text_field( $place ),
				'country' => self::country( $r ),
			);
			if ( '' === $out['place'] && '' === $out['country'] ) {
				$out = array(); // Open sea.
			}
		}
		set_transient( $key, $out, $out ? MONTH_IN_SECONDS : DAY_IN_SECONDS );
		return $out ? $out : null;
	}

	private static function country( $r ) {
		return strtolower( substr( (string) ( $r['address']['country_code'] ?? '' ), 0, 2 ) );
	}

	/**
	 * One Nominatim request, at most one per second.
	 *
	 * @return mixed Decoded JSON, or null when the service did not answer.
	 */
	private static function request( $endpoint, $args ) {
		$wait = (float) get_transient( 'trippost_geo_last' ) + 1.1 - microtime( true );
		if ( $wait > 0 && $wait < 2 ) {
			usleep( (int) ( $wait * 1000000 ) );
		}
		set_transient( 'trippost_geo_last', (string) microtime( true ), MINUTE_IN_SECONDS );

		$url = add_query_arg(
			array_merge(
				array(
					'format'         => 'jsonv2',
					'addressdetails' => 1,
				),
				$args
			),
			'https://nominatim.openstreetmap.org/' . $endpoint
		);
		$res = wp_remote_get(
			$url,
			array(
				'timeout'    => 8,
				'user-agent' => 'Trippost/' . TRIPPOST_VERSION . ' (WordPress plugin; ' . home_url( '/' ) . ')',
				'headers'    => array( 'Accept-Language' => 'en' ),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return null === $data ? null : $data;
	}
}
