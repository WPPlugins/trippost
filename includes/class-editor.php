<?php
/**
 * Block editor: the "Location" panel in the post sidebar.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Editor {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_assets' ), 5 ); // Before blocks register.
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue' ) );
	}

	/** Leaflet and the shared map helper, used by the editor and the front end. */
	public static function register_assets() {
		wp_register_style( 'trippost-leaflet', TRIPPOST_URL . 'assets/vendor/leaflet/leaflet.css', array(), '1.9.4' );
		wp_register_script( 'trippost-leaflet', TRIPPOST_URL . 'assets/vendor/leaflet/leaflet.js', array(), '1.9.4', true );

		wp_register_style( 'trippost-map', TRIPPOST_URL . 'assets/css/map.css', array( 'trippost-leaflet' ), TRIPPOST_VERSION );
		wp_register_script( 'trippost-topojson', TRIPPOST_URL . 'assets/vendor/d3/topojson-client.min.js', array(), '3.1.0', true );
		wp_register_script( 'trippost-map', TRIPPOST_URL . 'assets/js/map.js', array( 'trippost-leaflet', 'trippost-topojson' ), TRIPPOST_VERSION, true );
		wp_add_inline_script(
			'trippost-map',
			'window.tripPostConfig = ' . wp_json_encode( Settings::map_config() ) . ';',
			'before'
		);
	}

	public static function enqueue() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->post_type, Data::post_types(), true ) ) {
			return;
		}

		wp_enqueue_style( 'trippost-map' );
		wp_enqueue_script(
			'trippost-editor-panel',
			TRIPPOST_URL . 'assets/js/editor-panel.js',
			array( 'trippost-map', 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-data', 'wp-core-data', 'wp-components', 'wp-element', 'wp-i18n' ),
			TRIPPOST_VERSION,
			true
		);
		// A TP-location place name waiting because Place lookup is off: the
		// panel says so, with a one-click button for administrators.
		$post    = get_post();
		$waiting = '';
		if ( $post && ! Settings::get( 'geocode' ) ) {
			$value = (string) get_post_meta( $post->ID, Field::key(), true );
			$p     = '' !== $value ? Field::parse( $value ) : null;
			if ( $p && isset( $p['query'] ) ) {
				$waiting = $p['query'];
			}
		}
		wp_add_inline_script(
			'trippost-editor-panel',
			'window.tripPostLookup = ' . wp_json_encode(
				array(
					'on'       => (bool) Settings::get( 'geocode' ),
					'waiting'  => $waiting,
					'canTurn'  => current_user_can( 'manage_options' ),
					'turnOn'   => $post ? Settings::lookup_url( $post->ID ) : '',
					'settings' => Settings::url( 'place-lookup' ),
				)
			) . ';',
			'before'
		);
		wp_add_inline_script(
			'trippost-editor-panel',
			'window.tripPostNotify = ' . wp_json_encode( (bool) ( Settings::get( 'notify' ) && Settings::get( 'relay_url' ) ) ) . ';',
			'before'
		);
		wp_set_script_translations( 'trippost-editor-panel', 'trippost' );
	}
}
