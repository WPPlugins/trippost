<?php
/**
 * Settings page (Settings > Trippost): how to use, map style, trips,
 * follower notifications, and adding existing TP-location values.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION = 'trippost_settings';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_trippost_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_trippost_place_lookup', array( __CLASS__, 'place_lookup_on' ) );
		add_action( 'admin_post_trippost_map_tiles', array( __CLASS__, 'map_tiles_on' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TRIPPOST_FILE ), array( __CLASS__, 'action_link' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_css' ) );
		add_filter( 'parent_file', array( __CLASS__, 'parent_file' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
		// Old addresses (bookmarks, emails) from before the Trippost menu.
		add_action( 'admin_page_access_denied', array( __CLASS__, 'old_urls' ) );
		add_action( 'admin_init', array( __CLASS__, 'old_urls' ) );
	}

	/**
	 * One-click link that switches on Place lookup. With a post, that post's
	 * waiting TP-location is looked up at once and the editor opens again.
	 *
	 * @param int $post_id Post to look up right away (0 = none).
	 */
	public static function lookup_url( $post_id = 0 ) {
		$args = array( 'action' => 'trippost_place_lookup' );
		if ( $post_id ) {
			$args['post'] = (int) $post_id;
		}
		$args['_wpnonce'] = wp_create_nonce( 'trippost_place_lookup' );
		return add_query_arg( $args, admin_url( 'admin-post.php' ) ); // Raw URL (no &amp;): also used in the editor script; escape when printing.
	}

	/** Switch on Place lookup (from the How to use box or the editor panel). */
	public static function place_lookup_on() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'trippost' ) );
		}
		check_admin_referer( 'trippost_place_lookup' );
		$opts            = (array) get_option( self::OPTION, array() );
		$opts['geocode'] = true;
		update_option( self::OPTION, $opts );
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( $post_id && current_user_can( 'edit_post', $post_id ) ) {
			$value = get_post_meta( $post_id, Field::key(), true );
			if ( '' !== (string) $value ) {
				$r = Field::apply( $post_id, $value );
				if ( in_array( $r, array( 'applied', 'same' ), true ) && Field::tidy() ) {
					delete_post_meta( $post_id, Field::key() );
				}
			}
			wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( 'trippost_lookup', 'on', self::url( 'place-lookup' ) ) );
		exit;
	}

	/** One-click link that switches on Online map tiles. */
	public static function tiles_url() {
		return add_query_arg(
			array(
				'action'   => 'trippost_map_tiles',
				'_wpnonce' => wp_create_nonce( 'trippost_map_tiles' ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/** Switch on Online map tiles (from the How to use box); the maps then start on the Map style. */
	public static function map_tiles_on() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'trippost' ) );
		}
		check_admin_referer( 'trippost_map_tiles' );
		$opts          = (array) get_option( self::OPTION, array() );
		$opts['tiles'] = true;
		if ( 'simple' === ( $opts['layer'] ?? 'simple' ) ) {
			$opts['layer'] = 'map';
		}
		update_option( self::OPTION, $opts );
		wp_safe_redirect( add_query_arg( 'trippost_tiles', 'on', self::url( 'map-tiles' ) ) );
		exit;
	}

	/** Admin address of the Trippost page, with an optional #anchor. */
	public static function url( $anchor = '' ) {
		return admin_url( 'admin.php?page=trippost' . ( $anchor ? '#' . $anchor : '' ) );
	}

	/** What switching on follow-request notifications sends, for the setting and the Followers screen. */
	public static function owner_notify_text() {
		return sprintf(
			/* translators: %s: link to the privacy policy */
			esc_html__( 'Off by default. When on, and someone asks to follow, your site sends the name they gave and an anonymous number for your linked phones to the Trippost relay, run by Pamoja.Earth. The relay passes the name to Apple Push Notification service to show the notification and does not store it; it keeps only the time of each request, for one hour. Link your iPhone under Trippost → Followers. See the %s.', 'trippost' ),
			'<a href="' . esc_url( TRIPPOST_PRIVACY_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Trippost privacy policy', 'trippost' ) . '</a>'
		);
	}

	public static function defaults() {
		return array(
			'layer'      => 'simple',
			'tiles'      => false,
			'year_trips'  => true,
			'tidy_fields' => true,
			'notify'     => false,
			'notify_owner' => false,
			'geocode'    => false,
			'relay_url'  => TRIPPOST_RELAY_URL,
		);
	}

	public static function get( $key ) {
		$opts = wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
		return $opts[ $key ] ?? null;
	}

	/**
	 * Map styles offered on every map. "Simple" is drawn from the world map in
	 * the plugin (Natural Earth) and loads nothing from elsewhere. The others
	 * load tiles from an outside tile server in the visitor's browser, so they
	 * are only offered when Online map tiles is switched on. No API keys needed.
	 *
	 * @param bool $all Also the online styles when Online map tiles is off.
	 */
	public static function layers( $all = false ) {
		$simple = array(
			'simple' => array(
				'name'        => __( 'Simple', 'trippost' ),
				'local'       => true,
				'url'         => TRIPPOST_URL . 'assets/data/countries.json',
				'attribution' => '<a href="https://www.naturalearthdata.com/">Natural Earth</a>',
				'maxZoom'     => 12,
			),
		);
		if ( ! $all && ! self::get( 'tiles' ) ) {
			return $simple;
		}
		return $simple + array(
			'map'       => array(
				'name'        => __( 'Map', 'trippost' ),
				'url'         => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
				'attribution' => '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
				'maxZoom'     => 19,
			),
			'satellite' => array(
				'name'        => __( 'Satellite', 'trippost' ),
				'url'         => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
				'labels'      => 'https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}',
				'attribution' => 'Imagery &copy; Esri',
				'maxZoom'     => 18,
			),
			'terrain'   => array(
				'name'        => __( 'Terrain', 'trippost' ),
				'url'         => 'https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png',
				'attribution' => '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>, <a href="https://opentopomap.org">OpenTopoMap</a>',
				'maxZoom'     => 17,
			),
		);
	}

	/** The default style, if it is offered; otherwise Simple. */
	public static function default_layer() {
		$layer = (string) self::get( 'layer' );
		return isset( self::layers()[ $layer ] ) ? $layer : 'simple';
	}

	/** Passed to assets/js/map.js as window.tripPostConfig. */
	public static function map_config() {
		return array(
			'layers'       => self::layers(),
			'defaultLayer' => self::default_layer(),
			'restUrl'      => esc_url_raw( rest_url( Rest::NS ) ),
			'i18n'         => array(
				'wholeJourney' => __( 'Whole journey', 'trippost' ),
				'thisTrip'     => __( 'This trip', 'trippost' ),
				'noSteps'      => __( 'No steps with a location yet.', 'trippost' ),
			),
		);
	}

	/** Everything in one place: a Trippost menu in the admin sidebar. */
	public static function menu() {
		add_menu_page( 'Trippost', 'Trippost', 'manage_options', 'trippost', array( __CLASS__, 'page' ), 'dashicons-location-alt', 26 );
		add_submenu_page( 'trippost', __( 'How to use', 'trippost' ), __( 'How to use', 'trippost' ), 'manage_options', 'trippost', array( __CLASS__, 'page' ), 0 );
		add_submenu_page( 'trippost', __( 'Trips', 'trippost' ), __( 'Trips', 'trippost' ), 'manage_categories', 'edit-tags.php?taxonomy=' . Data::TAXONOMY, '', 1 );
		add_submenu_page( 'trippost', __( 'Import from Polarsteps', 'trippost' ), __( 'Import from Polarsteps', 'trippost' ), 'import', 'admin.php?import=' . Polarsteps\Admin::SLUG, '', 2 );
		// Followers (position 3) is added by Followers_Admin.
		add_submenu_page( 'trippost', __( 'Settings', 'trippost' ), __( 'Settings', 'trippost' ), 'manage_options', 'admin.php?page=trippost#settings', '', 4 );
	}

	/** Open the Trippost menu on the Trips and Polarsteps screens too. */
	public static function parent_file( $parent_file ) {
		$screen = get_current_screen();
		if ( $screen && ( Data::TAXONOMY === $screen->taxonomy || self::is_import_screen() ) ) {
			return 'trippost';
		}
		return $parent_file;
	}

	public static function submenu_file( $submenu_file ) {
		$screen = get_current_screen();
		if ( $screen && Data::TAXONOMY === $screen->taxonomy ) {
			return 'edit-tags.php?taxonomy=' . Data::TAXONOMY;
		}
		if ( self::is_import_screen() ) {
			return 'admin.php?import=' . Polarsteps\Admin::SLUG;
		}
		return $submenu_file;
	}

	private static function is_import_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which screen this is.
		return isset( $_GET['import'] ) && Polarsteps\Admin::SLUG === sanitize_key( wp_unslash( $_GET['import'] ) );
	}

	/** Settings → Trippost and Users → Followers moved to the Trippost menu. */
	public static function old_urls() {
		global $pagenow;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only picks where to send the browser.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'options-general.php' === $pagenow && 'trippost' === $page ) {
			wp_safe_redirect( self::url() );
			exit;
		}
		if ( 'users.php' === $pagenow && Followers_Admin::SLUG === $page ) {
			$keep = array_intersect_key( wp_unslash( $_GET ), array_flip( array( 'tab', 'done' ) ) );
			wp_safe_redirect( add_query_arg( array_map( 'sanitize_key', $keep ), Followers_Admin::url() ) );
			exit;
		}
		// phpcs:enable
	}

	public static function action_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'trippost' ) . '</a>' );
		return $links;
	}

	public static function row_meta( $links, $file ) {
		if ( plugin_basename( TRIPPOST_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'How to use', 'trippost' ) . '</a>';
		}
		return $links;
	}

	public static function admin_css( $hook ) {
		if ( 'toplevel_page_trippost' === $hook ) {
			wp_enqueue_style( 'trippost-admin', TRIPPOST_URL . 'assets/css/admin.css', array(), TRIPPOST_VERSION );
		}
	}

	public static function register() {
		register_setting(
			'trippost',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	public static function sanitize( $input ) {
		$old = wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
		$out = $old;
		if ( isset( $input['layer'] ) && isset( self::layers( true )[ $input['layer'] ] ) ) {
			$out['layer'] = $input['layer'];
		}
		if ( isset( $input['relay_url'] ) ) {
			$out['relay_url'] = esc_url_raw( trim( $input['relay_url'] ) );
		}
		// Checkbox: absent from the form when unticked. The form always sends "layer".
		if ( isset( $input['layer'] ) ) {
			$out['notify']     = ! empty( $input['notify'] );
			$out['notify_owner'] = ! empty( $input['notify_owner'] );
			$out['geocode']    = ! empty( $input['geocode'] );
			$out['tiles']      = ! empty( $input['tiles'] );
			$out['year_trips'] = ! empty( $input['year_trips'] );
			$out['tidy_fields'] = ! empty( $input['tidy_fields'] );
		} else {
			// The one-click buttons (Place lookup, Follow requests on my iPhone) save only their own switch.
			foreach ( array( 'geocode', 'notify_owner' ) as $key ) {
				if ( isset( $input[ $key ] ) ) {
					$out[ $key ] = (bool) $input[ $key ];
				}
			}
		}
		return $out;
	}

	/** Box in How to use: is Place lookup on, and a button to switch it on. */
	private static function lookup_box() {
		if ( self::get( 'geocode' ) ) {
			echo '<p class="tp-lookup is-on">✓ ' . esc_html__( 'Place lookup is on: you can search a place in the Trippost panel in the editor, and type a place name in TP-location, like Arusha, Tanzania. Trippost finds it with OpenStreetMap Nominatim.', 'trippost' ) . ' <a href="' . esc_url( self::url( 'place-lookup' ) ) . '">' . esc_html__( 'Change', 'trippost' ) . '</a></p>';
			return;
		}
		echo '<div class="tp-lookup is-off"><p><strong>' . esc_html__( 'Want to find places by name?', 'trippost' ) . '</strong> ';
		echo esc_html__( 'Switch on Place lookup. You can then search a place in the Trippost panel in the editor, a click on its map fills in the place name, and a place name in TP-location is found when you save the post. Trippost uses OpenStreetMap Nominatim for this. It is off until you switch it on, because your browser and your site then contact that service. Without it, you place a post by clicking on the map or with coordinates.', 'trippost' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( self::lookup_url() ) . '">' . esc_html__( 'Switch on Place lookup', 'trippost' ) . '</a> ';
		echo '<a href="' . esc_url( self::url( 'place-lookup' ) ) . '">' . esc_html__( 'More about this setting', 'trippost' ) . '</a></p></div>';
	}

	/** Box in How to use: online map styles, and a button to switch them on. */
	private static function tiles_box() {
		if ( self::get( 'tiles' ) ) {
			echo '<p class="tp-lookup is-on">✓ ' . esc_html__( 'Online map tiles are on: your maps can show the Map, Satellite and Terrain styles, loaded from outside tile servers.', 'trippost' ) . ' <a href="' . esc_url( self::url( 'map-tiles' ) ) . '">' . esc_html__( 'Change', 'trippost' ) . '</a></p>';
			return;
		}
		echo '<div class="tp-lookup is-off"><p><strong>' . esc_html__( 'Want a detailed map with roads, towns or satellite images?', 'trippost' ) . '</strong> ';
		echo esc_html__( 'Your maps now use the Simple style: countries and your route, drawn from a world map inside the plugin, so visitors load nothing from other sites. Switch on Online map tiles for the Map (OpenStreetMap), Satellite (Esri) and Terrain (OpenTopoMap) styles. Visitors\' browsers then load map images from those servers, which see their IP address and the part of the map they look at.', 'trippost' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( self::tiles_url() ) . '">' . esc_html__( 'Switch on Online map tiles', 'trippost' ) . '</a> ';
		echo '<a href="' . esc_url( self::url( 'map-tiles' ) ) . '">' . esc_html__( 'More about this setting', 'trippost' ) . '</a></p></div>';
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$layer   = self::get( 'layer' );
		$result  = get_transient( 'trippost_import_result_' . get_current_user_id() );
		$years   = Trips::year_categories();
		$pending = count( Field::pending_ids() );
		delete_transient( 'trippost_import_result_' . get_current_user_id() );
		?>
		<div class="wrap trippost-admin">
			<h1>Trippost</h1>
			<?php settings_errors(); // Own menu page: WordPress only shows "Settings saved" by itself under Settings. ?>

			<?php if ( $result ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html( Import::summary( $result ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['trippost_lookup'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a fixed message. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Place lookup is on. You can now search places in the Trippost panel in the editor, and place names in TP-location are looked up when you save a post.', 'trippost' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['trippost_tiles'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a fixed message. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Online map tiles are on. Your maps now start on the Map style; visitors can switch styles on every map.', 'trippost' ); ?></p></div>
			<?php endif; ?>

			<div class="card tp-how" id="how">
				<h2><?php esc_html_e( 'How to use', 'trippost' ); ?></h2>

				<h3><span class="tp-n">1</span><?php esc_html_e( 'Give a post a location', 'trippost' ); ?></h3>
				<p><?php esc_html_e( 'Use the Trippost panel in the post sidebar, or a custom field called TP-location:', 'trippost' ); ?></p>
				<ol>
					<li><?php echo wp_kses( __( 'Show the Custom Fields box once: in the post editor open <strong>⋮</strong> (top right) → <strong>Preferences</strong> → <strong>General</strong>, switch on <strong>Custom fields</strong> and click <strong>Show &amp; Reload Page</strong>.', 'trippost' ), array( 'strong' => array() ) ); ?></li>
					<li><?php echo wp_kses( __( 'Below the post, under <strong>Custom Fields</strong>, click <strong>Enter new</strong>. Name: <code>TP-location</code>. Value: a place, or coordinates. Click <strong>Add Custom Field</strong> and save the post.', 'trippost' ), array( 'strong' => array(), 'code' => array() ) ); ?></li>
				</ol>

				<?php self::lookup_box(); ?>

				<figure class="tp-cf" aria-label="<?php esc_attr_e( 'Example of the Custom Fields box', 'trippost' ); ?>">
					<div class="tp-cf-head"><?php esc_html_e( 'Custom Fields', 'trippost' ); ?></div>
					<table>
						<thead><tr><th><?php esc_html_e( 'Name', 'trippost' ); ?></th><th><?php esc_html_e( 'Value', 'trippost' ); ?></th></tr></thead>
						<tbody>
							<tr><td><span class="tp-input">TP-location</span></td><td><span class="tp-input">Arusha, Tanzania</span></td></tr>
							<tr class="tp-opt"><td><span class="tp-input">TP-odometer</span></td><td><span class="tp-input">245310</span></td></tr>
						</tbody>
					</table>
					<figcaption><?php esc_html_e( 'The post is on the map as soon as you save it. TP-odometer is optional.', 'trippost' ); ?></figcaption>
				</figure>

				<details>
					<summary><?php esc_html_e( 'What can I type in TP-location?', 'trippost' ); ?></summary>
					<table class="widefat striped tp-formats">
						<tbody>
							<tr><td><?php esc_html_e( 'A place (needs Place lookup, below)', 'trippost' ); ?></td><td><code>Arusha, Tanzania</code></td></tr>
							<tr><td><?php esc_html_e( 'Coordinates', 'trippost' ); ?></td><td><code>-3.3865, 36.6822</code> &nbsp; <code>-3.3865 36.6822</code></td></tr>
							<tr><td><?php esc_html_e( 'With N/S/E/W', 'trippost' ); ?></td><td><code>3.3865 S, 36.6822 E</code></td></tr>
							<tr><td><?php esc_html_e( 'Degrees, minutes, seconds', 'trippost' ); ?></td><td><code>3°23'11.4"S 36°40'55.9"E</code></td></tr>
							<tr><td><?php esc_html_e( 'A map link', 'trippost' ); ?></td><td><?php esc_html_e( 'Google Maps, Apple Maps or OpenStreetMap, when the coordinates are in the link', 'trippost' ); ?></td></tr>
							<tr><td><?php esc_html_e( 'Your own name on the map', 'trippost' ); ?></td><td><code>-3.3865, 36.6822 | Masai Camp</code></td></tr>
						</tbody>
					</table>
					<p class="description"><?php esc_html_e( 'With Place lookup on, places are looked up on OpenStreetMap when you save. Only the first line counts. If you later move the pin in the Trippost panel, that wins until you change TP-location again.', 'trippost' ); ?></p>
				</details>

				<h3><span class="tp-n">2</span><?php esc_html_e( 'Optional: distance driven', 'trippost' ); ?></h3>
				<p><?php echo wp_kses( __( 'Now and then, add a custom field <code>TP-odometer</code> with the reading of your odometer, for example <code>245310</code>. The globe then counts the real kilometres, from your first reading to your last.', 'trippost' ), array( 'code' => array() ) ); ?></p>

				<h3><span class="tp-n">3</span><?php esc_html_e( 'Posting from the WordPress app', 'trippost' ); ?></h3>
				<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: link to the iOS app, 2: link to the Android app */
						esc_html__( 'Writing on the road in the WordPress app for %1$s or %2$s? The app has no Custom Fields box. Type the location and odometer reading in the post itself instead, each on a line of its own:', 'trippost' ),
						'<a href="https://apps.apple.com/app/wordpress-website-builder/id335703880">iPhone/iPad</a>',
						'<a href="https://play.google.com/store/apps/details?id=org.wordpress.android">Android</a>'
					),
					array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ), 'code' => array() )
				);
				?>
				</p>
				<figure class="tp-cf tp-app" aria-label="<?php esc_attr_e( 'Example of a post written in the WordPress app', 'trippost' ); ?>">
					<div class="tp-cf-head"><?php esc_html_e( 'Post text in the app', 'trippost' ); ?></div>
					<div class="tp-app-body">
						<p><?php esc_html_e( 'We reached the foot of Mount Meru this afternoon…', 'trippost' ); ?></p>
						<p><span class="tp-input">TP-location: Arusha, Tanzania</span></p>
						<p><span class="tp-input tp-opt-line">TP-odometer: 245310</span></p>
					</div>
					<figcaption><?php esc_html_e( 'When you save or publish, these lines are taken out of the text and stored as the TP-location and TP-odometer custom fields. Readers never see them. TP-odometer is optional.', 'trippost' ); ?></figcaption>
				</figure>
				<ul class="tp-tips">
					<li><?php echo wp_kses( __( 'Start the line with <code>TP-</code>, so normal text is never mistaken for a location.', 'trippost' ), array( 'code' => array() ) ); ?></li>
					<li><?php esc_html_e( 'TP-location takes everything the custom field takes: a place, coordinates or a map link (see the list above).', 'trippost' ); ?></li>
					<li><?php esc_html_e( 'Followers get their notification with the location, just as when you post from your computer.', 'trippost' ); ?></li>
					<li><?php esc_html_e( 'To change the location later, type a new TP-location line and save again.', 'trippost' ); ?></li>
				</ul>

				<h3><span class="tp-n">4</span><?php esc_html_e( 'Show your route', 'trippost' ); ?></h3>
				<p><?php echo wp_kses( __( 'Add the <strong>Route map</strong> or <strong>Route globe</strong> block to a page or post.', 'trippost' ), array( 'strong' => array() ) ); ?></p>
				<?php self::tiles_box(); ?>

				<?php if ( $years && self::get( 'year_trips' ) ) : ?>
					<p class="tp-trips">
					<?php
					printf(
						/* translators: %d: number of categories */
						esc_html( _n( 'Trips: your %d category that starts with a year (like "2024 Africa") is used as a trip on the map.', 'Trips: your %d categories that start with a year (like "2024 Africa") are used as trips on the map.', count( $years ), 'trippost' ) ),
						count( $years )
					);
					?>
					</p>
				<?php endif; ?>
			</div>

			<?php if ( $pending ) : ?>
				<div class="card tp-pending">
					<h2><?php esc_html_e( 'Posts not on the map yet', 'trippost' ); ?></h2>
					<p>
					<?php
					printf(
						/* translators: %d: number of posts */
						esc_html( _n( '%d post has a TP-location that is not on the map yet.', '%d posts have a TP-location that is not on the map yet.', $pending, 'trippost' ) ),
						(int) $pending
					);
					?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="trippost_import">
						<?php wp_nonce_field( 'trippost_import' ); ?>
						<button class="button button-primary"><?php esc_html_e( 'Put them on the map', 'trippost' ); ?></button>
					</form>
				</div>
			<?php endif; ?>

			<div class="card tp-followers-link">
				<h2><?php esc_html_e( 'Posts for followers only', 'trippost' ); ?></h2>
				<p><?php esc_html_e( 'Set a trip or a single post to "Followers only". Others then see the title and photo, with a button to ask to follow. You approve requests, or send an invite link. No accounts or passwords needed.', 'trippost' ); ?></p>
				<p><a class="button" href="<?php echo esc_url( Followers_Admin::url() ); ?>"><?php esc_html_e( 'Followers', 'trippost' ); ?></a></p>
			</div>

			<div class="card tp-ps-link">
				<h2><?php esc_html_e( 'Coming from Polarsteps?', 'trippost' ); ?></h2>
				<p><?php esc_html_e( 'Bring your Polarsteps trips to your own site as draft posts, with text, photos and locations.', 'trippost' ); ?></p>
				<p><a class="button" href="<?php echo esc_url( \Trippost\Polarsteps\Admin::url() ); ?>"><?php esc_html_e( 'Import from Polarsteps', 'trippost' ); ?></a></p>
			</div>

			<form method="post" action="options.php" id="settings">
				<?php settings_fields( 'trippost' ); ?>
				<h2><?php esc_html_e( 'Settings', 'trippost' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="trippost-layer"><?php esc_html_e( 'Default map style', 'trippost' ); ?></label></th>
						<td>
							<select id="trippost-layer" name="<?php echo esc_attr( self::OPTION ); ?>[layer]">
								<?php foreach ( self::layers( true ) as $key => $l ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $layer, $key ); ?>><?php echo esc_html( empty( $l['local'] ) && ! self::get( 'tiles' ) ? sprintf( /* translators: %s: map style */ __( '%s (needs Online map tiles)', 'trippost' ), $l['name'] ) : $l['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Visitors can switch styles on every map. Simple needs nothing from other sites; the other styles need Online map tiles.', 'trippost' ); ?></p>
						</td>
					</tr>
					<tr id="map-tiles">
						<th scope="row"><?php esc_html_e( 'Online map tiles', 'trippost' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[tiles]" value="1" <?php checked( (bool) self::get( 'tiles' ) ); ?>>
							<?php esc_html_e( 'Offer the Map, Satellite and Terrain styles, loaded from outside tile servers', 'trippost' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default: then every map, also the one in the post editor, uses the Simple style from the plugin itself. When on, the browser of everyone who views a map loads map images from tile.openstreetmap.org (Map), server.arcgisonline.com (Satellite) or tile.opentopomap.org (Terrain). Those servers receive the visitor\'s IP address and the part of the map being viewed. Mention this in your privacy policy.', 'trippost' ); ?></p>
						</td>
					</tr>
					<?php if ( $years ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Trips', 'trippost' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[year_trips]" value="1" <?php checked( (bool) self::get( 'year_trips' ) ); ?>>
							<?php esc_html_e( 'Use categories that start with a year as trips', 'trippost' ); ?></label>
						</td>
					</tr>
					<?php else : ?>
						<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[year_trips]" value="<?php echo self::get( 'year_trips' ) ? '1' : ''; ?>">
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'TP- fields', 'trippost' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[tidy_fields]" value="1" <?php checked( (bool) self::get( 'tidy_fields' ) ); ?>>
							<?php esc_html_e( 'Remove TP-location and TP-odometer once they are stored in the Trippost panel', 'trippost' ); ?></label>
							<p class="description"><?php esc_html_e( 'Keeps a location in one place. A value that cannot be read stays, so you see it. Switch off if you use the classic editor and want to see the values in Custom Fields.', 'trippost' ); ?></p>
						</td>
					</tr>
					<tr id="place-lookup">
						<th scope="row"><?php esc_html_e( 'Place lookup', 'trippost' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[geocode]" value="1" <?php checked( (bool) self::get( 'geocode' ) ); ?>>
							<?php esc_html_e( 'Find places with OpenStreetMap Nominatim', 'trippost' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default. This setting controls all contact with nominatim.openstreetmap.org. When on: in the Trippost panel in the editor, your browser sends the text you search for, or the coordinates you click on the map (to fill in the place name and country); and when you save a post, your site sends a place name typed in TP-location (or the coordinates, to find the place name and country). When off, nothing is sent: you place a post by clicking on the map or with coordinates, and type the place name yourself.', 'trippost' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Notify followers', 'trippost' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[notify]" value="1" <?php checked( (bool) self::get( 'notify' ) ); ?>>
							<?php esc_html_e( 'Send a notification to people who follow this site in the Trippost app when I publish a new post with a location', 'trippost' ); ?></label>
							<p class="description">
							<?php
							echo wp_kses(
								sprintf(
									/* translators: %s: link to the privacy policy */
									esc_html__( 'Off by default. When on, your site sends its address and the post ID to the Trippost relay the first time a post with a location is published; the relay then reads that post from your public REST API. For a post for followers only, it also sends anonymous numbers for the followers who use the app, and when you approve a request from the app, the anonymous number of that follower. No names or email addresses are sent. See the %s. You can switch it off per post in the Trippost panel.', 'trippost' ),
									'<a href="' . esc_url( TRIPPOST_PRIVACY_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Trippost privacy policy', 'trippost' ) . '</a>'
								),
								array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ), 'code' => array() )
							);
							?>
							</p>
						</td>
					</tr>
					<tr id="follow-requests">
						<th scope="row"><?php esc_html_e( 'Follow requests on my iPhone', 'trippost' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[notify_owner]" value="1" <?php checked( (bool) self::get( 'notify_owner' ) ); ?>>
							<?php esc_html_e( 'Get a notification in the Trippost app on my linked iPhone when someone asks to follow', 'trippost' ); ?></label>
							<p class="description"><?php echo wp_kses( self::owner_notify_text(), array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ); ?></p>
						</td>
					</tr>
				</table>

				<details class="tp-advanced">
					<summary><?php esc_html_e( 'Advanced', 'trippost' ); ?></summary>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="trippost-relay"><?php esc_html_e( 'Relay URL', 'trippost' ); ?></label></th>
							<td>
								<input id="trippost-relay" type="url" class="regular-text" name="<?php echo esc_attr( self::OPTION ); ?>[relay_url]" value="<?php echo esc_attr( self::get( 'relay_url' ) ); ?>" placeholder="https://">
								<p class="description"><?php esc_html_e( 'Leave as is to use the free Trippost relay, run by Pamoja.Earth.', 'trippost' ); ?></p>
							</td>
						</tr>
					</table>
				</details>
				<?php submit_button(); ?>
			</form>

			<p class="tp-foot">
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: link to the Trippost website */
					esc_html__( 'Trippost is free. Your locations and trips stay in your own database. More at %s.', 'trippost' ),
					'<a href="https://trippost.app/" target="_blank" rel="noopener">trippost.app</a>'
				),
				array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ), 'code' => array() )
			);
			?>
			</p>
		</div>
		<?php
	}

	public static function handle_import() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'trippost' ) );
		}
		check_admin_referer( 'trippost_import' );

		$result = Import::run(
			array(
				'trips'   => self::get( 'year_trips' ),
				'dry_run' => false,
			)
		);
		set_transient( 'trippost_import_result_' . get_current_user_id(), $result, 300 );
		wp_safe_redirect( self::url() );
		exit;
	}
}
