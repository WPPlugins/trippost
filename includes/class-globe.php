<?php
/**
 * Route globe: the journey drawn on a spinning globe, with countries,
 * flags and a distance counter.
 *
 * Data comes from the normal steps and trips. Distances use odometer readings
 * when the blogger keeps them in a custom field (default "TP-odometer"), on any
 * post, with or without a location. Countries are worked out in the browser
 * from the country borders shipped with the plugin.
 *
 * Also offers a bare page with only the globe (?trippost_globe=1), which the
 * app shows in a web view.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Globe {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_assets' ), 5 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'standalone' ) );
	}

	/** Meta key with the odometer reading ("245310", "245.310" or "245,310"). */
	public static function odometer_key() {
		return (string) apply_filters( 'trippost_odometer_meta_key', 'TP-odometer' );
	}

	public static function register_assets() {
		$v = TRIPPOST_URL . 'assets/vendor/d3/';
		wp_register_script( 'trippost-d3-array', $v . 'd3-array.min.js', array(), '3.2.4', true );
		wp_register_script( 'trippost-d3-geo', $v . 'd3-geo.min.js', array( 'trippost-d3-array' ), '3.1.1', true );
		wp_register_script( 'trippost-topojson', $v . 'topojson-client.min.js', array(), '3.1.0', true );
		wp_register_style( 'trippost-globe', TRIPPOST_URL . 'assets/css/globe.css', array(), TRIPPOST_VERSION );
		wp_register_script( 'trippost-globe', TRIPPOST_URL . 'assets/js/globe.js', array( 'trippost-d3-geo', 'trippost-topojson' ), TRIPPOST_VERSION, true );
		wp_add_inline_script(
			'trippost-globe',
			'window.tripPostGlobeConfig = ' . wp_json_encode( self::config() ) . ';',
			'before'
		);
	}

	/** Paths and texts for assets/js/globe.js. */
	public static function config() {
		return array(
			'dataUrl'  => esc_url_raw( rest_url( Rest::NS . '/globe' ) ),
			'topoUrl'  => TRIPPOST_URL . 'assets/data/countries.json',
			'flagsUrl' => TRIPPOST_URL . 'assets/vendor/flags/',
			'i18n'     => array(
				'wholeJourney' => __( 'Whole journey', 'trippost' ),
				'ourJourney'   => __( 'Our journey', 'trippost' ),
				'entering'     => __( 'Entering', 'trippost' ),
				'km'           => __( 'km driven', 'trippost' ),
				'countries'    => __( 'countries', 'trippost' ),
				'trip'         => __( 'Trip', 'trippost' ),
				'from'         => __( 'From', 'trippost' ),
				'to'           => __( 'To', 'trippost' ),
				'speed'        => __( 'Speed', 'trippost' ),
				'slow'         => __( 'Slow', 'trippost' ),
				'normal'       => __( 'Normal', 'trippost' ),
				'fast'         => __( 'Fast', 'trippost' ),
				'camera'       => __( 'Camera', 'trippost' ),
				'follow'       => __( 'Follow the route', 'trippost' ),
				'wide'         => __( 'Whole route', 'trippost' ),
				'format'       => __( 'Format', 'trippost' ),
				'play'         => __( 'Play', 'trippost' ),
				'restart'      => __( 'Restart', 'trippost' ),
				'replay'       => __( 'Replay', 'trippost' ),
				'pause'        => __( 'Pause', 'trippost' ),
				'resume'       => __( 'Resume', 'trippost' ),
				'empty'        => __( 'No route points in this period.', 'trippost' ),
				'loading'      => __( 'Loading the globe…', 'trippost' ),
			),
		);
	}

	public static function routes() {
		register_rest_route(
			Rest::NS,
			'/globe',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn() => rest_ensure_response( self::data() ),
			)
		);
	}

	/**
	 * Route points, trips and odometer readings, oldest first.
	 *
	 * Points: d (local date), la, ln, t (trip id), c (country code if stored), n (title).
	 * A step without a trip joins the trip whose dates it falls between; if
	 * there is none, it is left out (a test drive, a post from home).
	 */
	public static function data() {
		$key    = 'trippost_' . get_option( Steps::CACHE_VERSION_OPTION, 0 ) . '_globe';
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$trips = array();
		foreach ( Steps::get_trips() as $t ) {
			$trips[ $t['id'] ] = array(
				'id'    => $t['id'],
				'name'  => $t['name'],
				'color' => $t['color'],
				'from'  => self::local_date( $t['start'] ),
				'to'    => self::local_date( $t['end'] ),
			);
		}

		$points = array();
		foreach ( Steps::get_steps() as $s ) {
			$d   = self::local_date( $s['date'] );
			$tid = 0;
			foreach ( $s['trips'] as $id ) {
				if ( isset( $trips[ $id ] ) ) {
					$tid = $id;
					break;
				}
			}
			if ( ! $tid ) {
				foreach ( $trips as $t ) {
					if ( $d >= $t['from'] && $d <= $t['to'] ) {
						$tid = $t['id'];
						break;
					}
				}
			}
			if ( ! $tid ) {
				continue;
			}
			$c        = strtolower( (string) $s['country'] );
			$points[] = array(
				'd'  => $d,
				'la' => round( $s['lat'], 4 ),
				'ln' => round( $s['lng'], 4 ),
				't'  => $tid,
				'c'  => preg_match( '/^[a-z]{2}$/', $c ) ? $c : '',
				'n'  => $s['title'],
			);
		}

		$data = array(
			'site'     => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'points'   => $points,
			'trips'    => array_values( $trips ),
			'odometer' => self::odometer(),
		);
		set_transient( $key, $data, DAY_IN_SECONDS );
		return $data;
	}

	/** Odometer readings by date: [{d, km}], without duplicates. */
	private static function odometer() {
		$ids  = get_posts(
			array(
				'post_type'      => Data::post_types(),
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'date',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- result is cached with the globe data.
					'relation' => 'OR',
					array(
						'key'     => Data::META['odometer'],
						'compare' => 'EXISTS',
					),
					array(
						'key'     => self::odometer_key(),
						'compare' => 'EXISTS',
					),
				),
			)
		);
		$seen = array();
		$out  = array();
		foreach ( $ids as $id ) {
			if ( Visibility::is_followers_only( $id ) ) {
				continue; // Would give away where a hidden post was.
			}
			$d = get_post_time( 'Y-m-d', false, $id );
			// One reading per post: the Trippost field, or an old TP-odometer not tidied up yet.
			$km = Field::km( get_post_meta( $id, Data::META['odometer'], true ) );
			if ( $km <= 0 ) {
				$old = array_map( array( Field::class, 'km' ), get_post_meta( $id, self::odometer_key(), false ) );
				$km  = $old ? max( $old ) : 0;
			}
			if ( $km <= 0 || isset( $seen[ $d . '|' . $km ] ) ) {
				continue;
			}
			$seen[ $d . '|' . $km ] = true;
			$out[]                  = array(
				'd'  => $d,
				'km' => $km,
			);
		}
		return $out;
	}

	private static function local_date( $iso ) {
		return wp_date( 'Y-m-d', strtotime( $iso ) );
	}

	/**
	 * Options for one globe, from block attributes or the URL of the bare page.
	 *
	 * @param array $a trip (id, 0 = whole journey, -1 = current), from, to, camera, format, speed, controls, autoplay, brand.
	 */
	public static function options( $a ) {
		$trip = (int) ( $a['trip'] ?? 0 );
		if ( -1 === $trip ) {
			$trip = (int) Steps::current_trip_id();
		}
		$date = static fn( $v ) => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $v ) ? (string) $v : '';
		return array(
			'trip'     => max( 0, $trip ),
			'from'     => $date( $a['from'] ?? '' ),
			'to'       => $date( $a['to'] ?? '' ),
			'camera'   => 'wide' === ( $a['camera'] ?? '' ) ? 'wide' : 'follow',
			'format'   => in_array( $a['format'] ?? '', array( '16:9', '9:16', '4:5', 'fill' ), true ) ? $a['format'] : '16:9',
			'speed'    => in_array( (string) ( $a['speed'] ?? '1' ), array( '0.5', '1', '2' ), true ) ? (float) $a['speed'] : 1.0,
			'controls' => ! empty( $a['controls'] ),
			'autoplay' => ! isset( $a['autoplay'] ) || ! empty( $a['autoplay'] ),
			'brand'    => isset( $a['brand'] ) ? sanitize_text_field( (string) $a['brand'] ) : null,
		);
	}

	/** HTML of one globe. Scripts and styles are enqueued here. */
	public static function markup( $opts, $extra_class = '' ) {
		wp_enqueue_style( 'trippost-globe' );
		wp_enqueue_script( 'trippost-globe' );
		return '<div class="trippost-globe ' . esc_attr( $extra_class ) . '" data-trippost-globe="' . esc_attr( wp_json_encode( $opts ) ) . '"></div>';
	}

	/**
	 * Bare page with only the globe, for the app and for screen recording:
	 * /?trippost_globe=1&trip=12&format=9:16&camera=wide&controls=0
	 */
	public static function standalone() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only view.
		if ( empty( $_GET['trippost_globe'] ) ) {
			return;
		}
		$get  = static fn( $k, $def = '' ) => isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : $def;
		$opts = self::options(
			array(
				'trip'     => $get( 'trip', '0' ),
				'from'     => $get( 'from' ),
				'to'       => $get( 'to' ),
				'camera'   => $get( 'camera' ),
				'format'   => $get( 'format', 'fill' ),
				'speed'    => $get( 'speed', '1' ),
				'controls' => '1' === $get( 'controls', '0' ),
				'autoplay' => '0' !== $get( 'autoplay', '1' ),
			)
		);
		// phpcs:enable
		$html = self::markup( $opts, 'trippost-globe-standalone' );
		?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<title><?php echo esc_html( get_bloginfo( 'name' ) ); ?> · Trippost</title>
<?php wp_print_styles( array( 'trippost-globe' ) ); ?>
</head>
<body class="trippost-globe-page">
<?php echo wp_kses( $html, Kses::globe() ); ?>
<?php wp_print_scripts( array( 'trippost-globe' ) ); ?>
</body>
</html>
		<?php
		exit;
	}
}
