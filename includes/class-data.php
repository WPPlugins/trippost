<?php
/**
 * Data model: location meta on posts and the Trip taxonomy.
 *
 * Everything lives in standard WordPress tables, so backups and migrations
 * need nothing special.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Data {

	const TAXONOMY = 'trippost_trip';

	/** Post meta keys. Underscore = hidden from the classic Custom Fields box. */
	const META = array(
		'lat'     => '_trippost_lat',
		'lng'     => '_trippost_lng',
		'place'   => '_trippost_place',
		'country'  => '_trippost_country',
		'odometer' => '_trippost_odometer',
	);

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	/** Post types that can carry a location. */
	public static function post_types() {
		return apply_filters( 'trippost_post_types', array( 'post', 'page' ) );
	}

	public static function register() {
		$can_edit = static function ( $allowed, $meta_key, $post_id ) {
			return current_user_can( 'edit_post', $post_id );
		};

		foreach ( self::post_types() as $type ) {
			// Stored as strings: an empty "number" field would read back as 0,0.
			foreach ( array( 'lat' => 90, 'lng' => 180 ) as $key => $max ) {
				register_post_meta(
					$type,
					self::META[ $key ],
					array(
						'type'              => 'string',
						'single'            => true,
						'show_in_rest'      => true,
						'sanitize_callback' => static function ( $v ) use ( $max ) {
							$v = str_replace( ',', '.', trim( (string) $v ) );
							return ( is_numeric( $v ) && abs( (float) $v ) <= $max ) ? (string) round( (float) $v, 6 ) : '';
						},
						'auth_callback'     => $can_edit,
					)
				);
			}
			register_post_meta(
				$type,
				self::META['place'],
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => 'sanitize_text_field',
					'auth_callback'     => $can_edit,
				)
			);
			register_post_meta(
				$type,
				self::META['country'],
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => static fn( $v ) => strtolower( substr( sanitize_key( $v ), 0, 2 ) ),
					'auth_callback'     => $can_edit,
				)
			);
			register_post_meta(
				$type,
				self::META['odometer'],
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => static function ( $v ) {
						$km = (int) preg_replace( '/\D/', '', (string) $v );
						return $km > 0 ? (string) $km : '';
					},
					'auth_callback'     => $can_edit,
				)
			);
		}

		register_taxonomy(
			self::TAXONOMY,
			self::post_types(),
			array(
				'labels'            => array(
					'name'          => __( 'Trips', 'trippost' ),
					'singular_name' => __( 'Trip', 'trippost' ),
					'add_new_item'  => __( 'Add new trip', 'trippost' ),
					'edit_item'     => __( 'Edit trip', 'trippost' ),
					'search_items'  => __( 'Search trips', 'trippost' ),
					'not_found'     => __( 'No trips found', 'trippost' ),
				),
				'hierarchical'      => true, // Checkbox UI in the editor, easier than tags.
				'public'            => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'rewrite'           => array( 'slug' => 'trip' ),
			)
		);

		register_term_meta(
			self::TAXONOMY,
			'trippost_color',
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_hex_color',
			)
		);
	}

	/** Colour for a trip; falls back to a fixed palette by term id. */
	public static function trip_color( $term_id ) {
		$color = get_term_meta( $term_id, 'trippost_color', true );
		if ( $color ) {
			return $color;
		}
		$palette = array( '#e4572e', '#2e86ab', '#f3a712', '#29bf12', '#a23b72', '#3f88c5', '#d1495b', '#00798c', '#edae49', '#6a4c93' );
		return $palette[ $term_id % count( $palette ) ];
	}
}
