<?php
/**
 * Polarsteps import: reading a trip, from a public trip link (the Polarsteps
 * API) or from a data export. Both give the same list of steps.
 */

namespace Trippost\Polarsteps;

defined( 'ABSPATH' ) || exit;

class Source {

	const API = 'https://api.polarsteps.com/trips/%d?polarsteps_api_version=62';

	/** Hosts we download photos from. */
	const MEDIA_HOSTS = array( 'polarsteps.com', 'polarsteps.s3.amazonaws.com' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- the user's own photos are downloaded once into their media library; the site loads nothing from here.

	/** Trip id from a link like polarsteps.com/<user>/16574163-some-trip, or a plain number. */
	public static function trip_id( $input ) {
		$input = trim( (string) $input );
		if ( ctype_digit( $input ) ) {
			return (int) $input;
		}
		// Any form of the link: http or https, with or without www, extra text around it.
		if ( preg_match( '~polarsteps\.com/(?:trips/)?[^/?#\s]+/(\d+)~i', $input, $m ) || preg_match( '~polarsteps\.com/(?:[^/?#\s]+/)?trips/(\d+)~i', $input, $m ) ) {
			return (int) $m[1];
		}
		// No link, but one trip number in a short text, such as "#24697615".
		if ( false === stripos( $input, 'polarsteps' ) && strlen( $input ) <= 40 && 1 === preg_match_all( '~(?<!\d)(\d{5,12})(?!\d)~', $input, $m ) ) {
			return (int) $m[1][0];
		}
		return 0;
	}

	/** A link to a Polarsteps profile instead of a trip. */
	public static function is_profile_link( $input ) {
		return (bool) preg_match( '~polarsteps\.com/[^/?#\s]+/?(?:[?#\s]|$)~i', trim( (string) $input ) );
	}

	/**
	 * Fetch a public trip.
	 *
	 * @return array|\WP_Error Normalised trip (see normalise()).
	 */
	public static function from_api( $input ) {
		$id = self::trip_id( $input );
		if ( ! $id && self::is_profile_link( $input ) ) {
			return new \WP_Error( 'trippost_ps_link', __( 'This is a link to a Polarsteps profile, not to a trip. Open the trip itself and copy that address. It looks like polarsteps.com/yourname/12345678-your-trip.', 'trippost' ) );
		}
		if ( ! $id ) {
			return new \WP_Error( 'trippost_ps_link', __( 'This does not look like a Polarsteps trip link. Open your trip on polarsteps.com and copy the address.', 'trippost' ) );
		}
		$res = wp_safe_remote_get(
			sprintf( self::API, $id ),
			array(
				'timeout' => 60,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'trippost_ps_http', __( 'Could not reach Polarsteps. Try again in a moment, or use your data export.', 'trippost' ) . ' (' . $res->get_error_message() . ')' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code || 403 === $code ) {
			return new \WP_Error( 'trippost_ps_private', __( 'This trip is not public. In the Polarsteps app, set the trip to Public for a moment (trip settings → Privacy → Public) and try again. You can set it back after the import.', 'trippost' ) );
		}
		if ( 404 === $code ) {
			return new \WP_Error( 'trippost_ps_404', __( 'Polarsteps could not find this trip. Check the link. If the trip is private, set it to Public for a moment and try again.', 'trippost' ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $data ) || ! isset( $data['steps'] ) ) {
			/* translators: %d: HTTP status code */
			return new \WP_Error( 'trippost_ps_bad', sprintf( __( 'Polarsteps sent an answer we could not read (status %d). Try again later, or use your data export.', 'trippost' ), $code ) );
		}
		$trip         = self::normalise( $data );
		$trip['link'] = 'https://www.polarsteps.com/' . rawurlencode( $data['user']['username'] ?? 'trip' ) . '/' . $id;
		return $trip;
	}

	/**
	 * Trips in an unpacked data export.
	 *
	 * @param string $dir Folder (absolute).
	 * @return array[] path, name, steps
	 */
	public static function export_trips( $dir ) {
		$out = array();
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		$it->setMaxDepth( 4 );
		foreach ( $it as $file ) {
			if ( 'trip.json' !== $file->getFilename() ) {
				continue;
			}
			$data = self::read_json( $file->getPathname() );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$steps = $data['all_steps'] ?? $data['steps'] ?? array();
			$out[] = array(
				'path'  => $file->getPathname(),
				'id'    => (int) ( $data['id'] ?? 0 ),
				'name'  => trim( (string) ( $data['name'] ?? basename( dirname( $file->getPathname() ) ) ) ),
				'steps' => is_array( $steps ) ? count( $steps ) : 0,
				'start' => self::time( $data['start_date'] ?? 0 ),
			);
		}
		usort( $out, static fn( $a, $b ) => $a['start'] <=> $b['start'] );
		return $out;
	}

	/** One trip from an export (trip.json path), with photos from its step folders. */
	public static function from_export( $trip_json ) {
		$data = self::read_json( $trip_json );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'trippost_ps_json', __( 'Could not read trip.json in this export.', 'trippost' ) );
		}
		$trip         = self::normalise( $data, dirname( $trip_json ) );
		$trip['link'] = '';
		return $trip;
	}

	/** A trip saved as JSON in the API format (used for tests and the WP-CLI command). */
	public static function from_json_file( $file ) {
		$data = self::read_json( $file );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'trippost_ps_json', __( 'Could not read this JSON file.', 'trippost' ) );
		}
		$trip         = self::normalise( $data, dirname( $file ) );
		$trip['link'] = '';
		return $trip;
	}

	private static function read_json( $file ) {
		if ( ! is_readable( $file ) ) {
			return null;
		}
		return json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
	}

	/** Unix time from an ISO date or a number. */
	public static function time( $v ) {
		if ( is_numeric( $v ) ) {
			return (int) $v;
		}
		$t = $v ? strtotime( (string) $v ) : false;
		return false === $t ? 0 : $t;
	}

	/**
	 * Polarsteps data → the shape the importer uses.
	 *
	 * @param array       $data Trip from the API or an export.
	 * @param string|null $dir  Folder of an export trip (photos are read there).
	 * @return array trip, steps, skipped
	 */
	public static function normalise( $data, $dir = null ) {
		$tz    = (string) ( $data['timezone_id'] ?? 'UTC' );
		$raw   = $data['all_steps'] ?? $data['steps'] ?? array();
		$steps = array();
		$skip  = array(
			'deleted'  => 0,
			'location' => 0,
		);
		$folders = $dir ? self::step_folders( $dir ) : array();

		foreach ( is_array( $raw ) ? $raw : array() as $s ) {
			if ( ! empty( $s['is_deleted'] ) ) {
				++$skip['deleted'];
				continue;
			}
			$loc = $s['location'] ?? null;
			$lat = isset( $loc['lat'] ) ? (float) $loc['lat'] : 0.0;
			$lng = isset( $loc['lon'] ) ? (float) $loc['lon'] : 0.0;
			if ( ! $loc || ( 0.0 === $lat && 0.0 === $lng ) || abs( $lat ) > 90 || abs( $lng ) > 180 ) {
				++$skip['location'];
				continue;
			}
			$id    = (int) ( $s['id'] ?? 0 );
			$title = trim( (string) ( $s['display_name'] ?? $s['name'] ?? '' ) );
			$place = trim( (string) ( $loc['name'] ?? $loc['locality'] ?? '' ) );
			if ( '' === $place ) {
				$place = $title;
			}
			$media = isset( $folders[ $id ] ) ? self::folder_media( $folders[ $id ], $id ) : self::api_media( $s['media'] ?? array(), $id );

			$steps[] = array(
				'id'           => $id,
				'title'        => '' !== $title ? $title : $place,
				'text'         => trim( str_replace( "\r\n", "\n", (string) ( $s['description'] ?? '' ) ) ),
				'time'         => self::time( $s['start_time'] ?? 0 ),
				'tz'           => (string) ( $s['timezone_id'] ?? $tz ),
				'lat'          => round( $lat, 6 ),
				'lng'          => round( $lng, 6 ),
				'place'        => $place,
				'country'      => strtolower( substr( (string) ( $loc['country_code'] ?? '' ), 0, 2 ) ),
				'country_name' => (string) ( $loc['country'] ?? '' ),
				'media'        => $media,
			);
		}
		usort( $steps, static fn( $a, $b ) => $a['time'] <=> $b['time'] );

		return array(
			'trip'    => array(
				'id'    => (int) ( $data['id'] ?? 0 ),
				'name'  => trim( (string) ( $data['display_name'] ?? $data['name'] ?? '' ) ),
				'start' => self::time( $data['start_date'] ?? 0 ),
				'end'   => self::time( $data['end_date'] ?? 0 ),
				'tz'    => $tz,
				'km'    => isset( $data['total_km'] ) ? (int) round( (float) $data['total_km'] ) : 0,
			),
			'steps'   => $steps,
			'skipped' => $skip,
		);
	}

	/** Photos and videos as listed by the API. */
	private static function api_media( $list, $step_id ) {
		$out = array();
		if ( ! is_array( $list ) ) {
			return $out;
		}
		usort( $list, static fn( $a, $b ) => ( $a['order'] ?? 0 ) <=> ( $b['order'] ?? 0 ) );
		foreach ( $list as $i => $m ) {
			$video = 1 === (int) ( $m['type'] ?? 0 );
			$url   = (string) ( $m['path'] ?? $m['cdn_path'] ?? '' );
			if ( ! $video && ! empty( $m['full_res_unavailable'] ) && ! empty( $m['large_thumbnail_path'] ) ) {
				$url = (string) $m['large_thumbnail_path'];
			}
			if ( ! self::allowed_url( $url ) ) {
				continue;
			}
			$alt   = (string) ( $m['large_thumbnail_path'] ?? '' );
			$out[] = array(
				'k'     => $step_id . '-' . ( isset( $m['id'] ) ? (int) $m['id'] : $i ),
				'type'  => $video ? 'video' : 'photo',
				'url'   => $url,
				// Polarsteps often keeps the original private: then this 1280 px version.
				'alt'   => ! $video && $alt !== $url && self::allowed_url( $alt ) ? $alt : '',
				'thumb' => self::allowed_url( (string) ( $m['small_thumbnail_path'] ?? '' ) ) ? (string) $m['small_thumbnail_path'] : '',
			);
		}
		return $out;
	}

	/** Export: step folders are named "<slug>_<step id>". */
	private static function step_folders( $dir ) {
		$out = array();
		foreach ( (array) glob( trailingslashit( $dir ) . '*', GLOB_ONLYDIR ) as $f ) {
			if ( preg_match( '/_(\d+)$/', basename( $f ), $m ) ) {
				$out[ (int) $m[1] ] = $f;
			}
		}
		return $out;
	}

	private static function folder_media( $folder, $step_id ) {
		$out   = array();
		$files = array();
		foreach ( array( 'photos', 'videos' ) as $sub ) {
			foreach ( (array) glob( trailingslashit( $folder ) . $sub . '/*' ) as $f ) {
				$ext = strtolower( pathinfo( $f, PATHINFO_EXTENSION ) );
				if ( in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ) {
					$files[] = array( $f, 'photo' );
				} elseif ( in_array( $ext, array( 'mp4', 'mov', 'm4v' ), true ) ) {
					$files[] = array( $f, 'video' );
				}
			}
		}
		// Photos first in the order they were taken (EXIF), then by name.
		foreach ( $files as &$f ) {
			$f[2] = 'photo' === $f[1] ? self::taken( $f[0] ) : PHP_INT_MAX;
		}
		unset( $f );
		usort( $files, static fn( $a, $b ) => array( $a[2], basename( $a[0] ) ) <=> array( $b[2], basename( $b[0] ) ) );
		foreach ( $files as $i => $f ) {
			$out[] = array(
				'k'     => $step_id . '-' . $i,
				'type'  => $f[1],
				'file'  => $f[0],
				'thumb' => '',
			);
		}
		return $out;
	}

	private static function taken( $file ) {
		if ( function_exists( 'exif_read_data' ) ) {
			$exif = @exif_read_data( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- broken EXIF is common.
			if ( ! empty( $exif['DateTimeOriginal'] ) ) {
				$t = strtotime( str_replace( ':', '-', substr( $exif['DateTimeOriginal'], 0, 10 ) ) . substr( $exif['DateTimeOriginal'], 10 ) );
				if ( $t ) {
					return $t;
				}
			}
		}
		return PHP_INT_MAX - 1;
	}

	/** Only https from Polarsteps hosts. */
	public static function allowed_url( $url ) {
		if ( ! $url || 0 !== strpos( $url, 'https://' ) ) {
			return false;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		// Videos live in Polarsteps' own bucket at Wasabi.
		if ( 's3.wasabisys.com' === $host && 0 === strpos( (string) wp_parse_url( $url, PHP_URL_PATH ), '/polarsteps-video/' ) ) {
			return true;
		}
		foreach ( self::MEDIA_HOSTS as $h ) {
			if ( $host === $h || substr( $host, -strlen( '.' . $h ) ) === '.' . $h ) {
				return true;
			}
		}
		return false;
	}
}
