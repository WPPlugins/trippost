<?php
/**
 * Activation and updates: rebuild rewrite rules, and once per new version
 * bring existing TP-location values and year categories onto the map.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Activate {

	const FLUSH_OPTION   = 'trippost_flush_rewrite';
	const VERSION_OPTION = 'trippost_version';

	public static function init() {
		register_activation_hook( TRIPPOST_FILE, array( __CLASS__, 'on_activate' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( 'admin_init', array( __CLASS__, 'welcome' ) );
	}

	/**
	 * Coordinates in TP-location and year categories are applied without
	 * asking: nothing is overwritten and no outside service is called.
	 * Place names wait for the button on the settings page.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::VERSION_OPTION ) === TRIPPOST_VERSION || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		update_option( self::VERSION_OPTION, TRIPPOST_VERSION, false );
		Field::mark_existing();
		Field::copy_odometers();
		Import::run(
			array(
				'trips'   => Settings::get( 'year_trips' ),
				'dry_run' => false,
				'geocode' => 0,
			)
		);
	}

	public static function on_activate() {
		update_option( self::FLUSH_OPTION, 1, false );
		Followers::install();
		set_transient( 'trippost_welcome_' . get_current_user_id(), 1, 60 );
	}

	/** Right after activating, open How to use (not when several plugins are activated at once). */
	public static function welcome() {
		$key = 'trippost_welcome_' . get_current_user_id();
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks for a bulk activation.
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_safe_redirect( Settings::url() );
		exit;
	}

	public static function maybe_flush() {
		if ( get_option( self::FLUSH_OPTION ) ) {
			delete_option( self::FLUSH_OPTION );
			flush_rewrite_rules( false );
		}
	}
}
