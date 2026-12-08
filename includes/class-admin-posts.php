<?php
/**
 * New steps from the blogger's own iPhone, as drafts.
 *
 * Only for a phone linked with a WordPress application password (see Admin_App). The app sends
 * photos one by one, then the post with the photo ids. Every call carries an
 * id made by the app (client id), so sending it again after a lost
 * connection gives back the same photo or post instead of a second one.
 * Posts are always drafts: publishing happens in WordPress.
 *
 * - GET  /admin/trips          categories to pick from, and which one to suggest.
 * - POST /admin/media/<client> one photo (JPEG, PNG or WebP) as the request body.
 * - POST /admin/posts          title, text, photo ids, location, category, date → draft.
 * - GET  /admin/posts          drafts made from the app.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Admin_Posts {

	const META_CLIENT = '_trippost_app_client';
	const MAX_BYTES   = 20 * MB_IN_BYTES; // Per photo; the app sends about 1 MB.
	const MAX_PHOTOS  = 50;               // Per post.
	const MAX_TEXT    = 50000;            // Characters of text per post.
	const UUID        = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'trippost/v1',
			'/admin/trips',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'trips' ),
				'permission_callback' => array( __CLASS__, 'can_write' ),
			)
		);
		register_rest_route(
			'trippost/v1',
			'/admin/media/(?P<client>' . self::UUID . ')',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'media' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
			)
		);
		register_rest_route(
			'trippost/v1',
			'/admin/posts',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create' ),
					'permission_callback' => array( __CLASS__, 'can_write' ),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'drafts' ),
					'permission_callback' => array( __CLASS__, 'can_write' ),
				),
			)
		);
	}

	/* ---------- Permissions ---------- */

	/**
	 * The logged-in user (the app uses a WordPress application password, so
	 * WordPress itself authenticates the request) must manage the site and
	 * have this capability; WordPress then applies their rights (and kses).
	 */
	private static function as_user( $capability ) {
		$ok = Admin_App::can();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! current_user_can( $capability ) ) {
			return new \WP_Error( 'trippost_admin_forbidden', __( 'Your WordPress account may not do this.', 'trippost' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public static function can_write() {
		return self::as_user( 'edit_posts' );
	}

	public static function can_upload() {
		return self::as_user( 'upload_files' );
	}

	private static function answer( $data, $status = 200 ) {
		$response = rest_ensure_response( $data );
		$response->set_status( $status );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	private static function too_many() {
		return new \WP_Error( 'trippost_too_many', __( 'Too many uploads in a short time. Try again in an hour.', 'trippost' ), array( 'status' => 429 ) );
	}

	/* ---------- Trips ---------- */

	/** Categories, year categories (trips) first, newest first; plus the one of the latest post. */
	public static function trips() {
		$year = Trips::enabled();
		$cats = array();
		foreach ( get_categories( array( 'hide_empty' => false ) ) as $c ) {
			$cats[] = array(
				'id'   => (int) $c->term_id,
				'name' => html_entity_decode( $c->name, ENT_QUOTES, 'UTF-8' ),
				'trip' => $year && Trips::is_year( $c->name ),
			);
		}
		usort(
			$cats,
			static function ( $a, $b ) {
				if ( $a['trip'] !== $b['trip'] ) {
					return $a['trip'] ? -1 : 1;
				}
				return $a['trip'] ? strcmp( $b['name'], $a['name'] ) : strcasecmp( $a['name'], $b['name'] );
			}
		);
		// Suggest the trip of the latest posts (a stray "Uncategorized" post is skipped).
		$latest  = get_posts(
			array(
				'post_type'      => array( 'post' ),
				'post_status'    => array( 'publish', 'draft', 'private', 'future' ),
				'posts_per_page' => 10,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'fields'         => 'ids',
			)
		);
		$default = (int) get_option( 'default_category' );
		$suggest = 0;
		foreach ( $latest as $post_id ) {
			foreach ( wp_get_post_categories( $post_id ) as $id ) {
				$cat = get_category( $id );
				if ( $cat && $default !== (int) $id && ( ! $year || Trips::is_year( $cat->name ) ) ) {
					$suggest = (int) $id;
					break 2;
				}
			}
		}
		return self::answer(
			array(
				'categories' => $cats,
				'suggest'    => $suggest,
				'year_trips' => $year,
			)
		);
	}

	/* ---------- Photos ---------- */

	/** An attachment this user uploaded from the app with this client id. */
	private static function find_attachment( $client ) {
		$found = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'author'         => get_current_user_id(),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::META_CLIENT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup per upload.
				'meta_value'     => $client, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one lookup per upload.
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	private static function photo( $id, $status = 200 ) {
		return self::answer(
			array(
				'id'  => $id,
				'url' => (string) wp_get_attachment_image_url( $id, 'medium' ),
			),
			$status
		);
	}

	/** One photo, the request body itself. */
	public static function media( \WP_REST_Request $request ) {
		$client = strtolower( $request['client'] );
		$found  = self::find_attachment( $client );
		if ( $found ) {
			return self::photo( $found );
		}
		$body = $request->get_body();
		if ( '' === $body ) {
			return new \WP_Error( 'trippost_no_photo', __( 'No photo was sent.', 'trippost' ), array( 'status' => 400 ) );
		}
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return new \WP_Error( 'trippost_photo_too_big', __( 'This photo is too large.', 'trippost' ), array( 'status' => 413 ) );
		}
		if ( Followers::limited( 'admin_media', (string) get_current_user_id(), 300 ) ) {
			return self::too_many();
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = wp_tempnam( 'trippost-app' );
		if ( ! $tmp || false === file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temp file for media_handle_sideload.
			return new \WP_Error( 'trippost_photo_save', __( 'The site could not store the photo.', 'trippost' ), array( 'status' => 500 ) );
		}
		$types = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		);
		$mime  = wp_get_image_mime( $tmp );
		if ( ! isset( $types[ $mime ] ) ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'trippost_not_photo', __( 'Only JPEG, PNG and WebP photos can be added.', 'trippost' ), array( 'status' => 415 ) );
		}
		$name = 'trippost-' . wp_date( 'Ymd' ) . '-' . substr( $client, 0, 8 ) . '.' . $types[ $mime ];
		$id   = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $tmp,
			),
			0
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'trippost_photo_failed', $id->get_error_message(), array( 'status' => 400 ) );
		}
		update_post_meta( $id, self::META_CLIENT, $client );
		return self::photo( (int) $id, 201 );
	}

	/* ---------- Posts ---------- */

	/** A post this user made from the app with this client id. */
	private static function find_post( $client ) {
		$found = get_posts(
			array(
				'post_type'      => array( 'post', 'page' ), // An array: Front Page Category-style filters leave it alone.
				'post_status'    => 'any',
				'author'         => get_current_user_id(),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::META_CLIENT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup per post.
				'meta_value'     => $client, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one lookup per post.
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	/** Title, text, photos, location, category, date → a draft. */
	public static function create( \WP_REST_Request $request ) {
		$client = strtolower( (string) $request->get_param( 'client_id' ) );
		if ( ! preg_match( '/^' . self::UUID . '$/', $client ) ) {
			return new \WP_Error( 'trippost_bad_client', __( 'The app sent no valid id for this post.', 'trippost' ), array( 'status' => 400 ) );
		}
		$found = self::find_post( $client );
		if ( $found ) {
			return self::answer( self::about( $found ) );
		}
		if ( Followers::limited( 'admin_posts', (string) get_current_user_id(), 60 ) ) {
			return self::too_many();
		}

		// Photos: only the user's own uploads, each once, in the app's order.
		$photos = array();
		foreach ( (array) $request->get_param( 'photos' ) as $id ) {
			$id = absint( $id );
			if ( $id && ! in_array( $id, $photos, true ) && 'attachment' === get_post_type( $id ) && wp_attachment_is_image( $id ) && (int) get_post_field( 'post_author', $id ) === get_current_user_id() ) {
				$photos[] = $id;
			}
		}
		$photos = array_slice( $photos, 0, self::MAX_PHOTOS );

		$text  = substr( sanitize_textarea_field( (string) $request->get_param( 'text' ) ), 0, self::MAX_TEXT );
		$place = sanitize_text_field( (string) $request->get_param( 'place' ) );
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( '' === $title ) {
			$title = '' !== $place ? $place : wp_date( get_option( 'date_format' ) );
		}

		$gmt  = gmdate( 'Y-m-d H:i:s' );
		$time = strtotime( (string) $request->get_param( 'date' ) );
		if ( $time && $time <= time() + DAY_IN_SECONDS ) {
			$gmt = gmdate( 'Y-m-d H:i:s', $time );
		}

		$category = self::category( $request );
		if ( is_wp_error( $category ) ) {
			return $category;
		}

		$id = wp_insert_post(
			array(
				'post_type'     => 'post',
				'post_status'   => 'draft',
				'post_title'    => $title,
				'post_content'  => self::content( $text, $photos ),
				'post_author'   => get_current_user_id(),
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
				'edit_date'     => true,
				'meta_input'    => array( self::META_CLIENT => $client ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return new \WP_Error( 'trippost_post_failed', $id->get_error_message(), array( 'status' => 500 ) );
		}

		foreach ( $photos as $photo ) {
			if ( ! get_post_field( 'post_parent', $photo ) ) {
				wp_update_post(
					array(
						'ID'          => $photo,
						'post_parent' => $id,
					)
				);
			}
		}
		if ( $photos ) {
			set_post_thumbnail( $id, $photos[0] );
		}

		self::locate( $id, $request, $place );

		if ( $category ) {
			wp_set_post_categories( $id, array( $category ) );
			$cat = get_category( $category );
			if ( $cat && ! ( Trips::enabled() && Trips::is_year( $cat->name ) ) ) {
				// Not a year category: a trip of the same name, as the Polarsteps import does.
				$trip = term_exists( $cat->name, Data::TAXONOMY );
				if ( ! $trip ) {
					$trip = wp_insert_term( $cat->name, Data::TAXONOMY );
				}
				if ( ! is_wp_error( $trip ) ) {
					wp_set_object_terms( $id, (int) $trip['term_id'], Data::TAXONOMY, true );
				}
			}
		}

		return self::answer( self::about( $id ), 201 );
	}

	/**
	 * The chosen category, or a new one by name.
	 *
	 * @return int|\WP_Error Category id, or 0 for none.
	 */
	private static function category( \WP_REST_Request $request ) {
		$new = sanitize_text_field( (string) $request->get_param( 'new_category' ) );
		if ( '' !== $new ) {
			$found = term_exists( $new, 'category' );
			if ( $found ) {
				return (int) $found['term_id'];
			}
			if ( ! current_user_can( 'manage_categories' ) ) {
				return new \WP_Error( 'trippost_admin_forbidden', __( 'Your WordPress account may not add categories.', 'trippost' ), array( 'status' => 403 ) );
			}
			$made = wp_insert_term( $new, 'category' );
			return is_wp_error( $made ) ? new \WP_Error( 'trippost_bad_category', $made->get_error_message(), array( 'status' => 400 ) ) : (int) $made['term_id'];
		}
		$id = absint( $request->get_param( 'category' ) );
		return ( $id && get_category( $id ) ) ? $id : 0;
	}

	/** Location through the TP-location field, as if typed in the editor. */
	private static function locate( $id, \WP_REST_Request $request, $place ) {
		$lat = str_replace( ',', '.', trim( (string) $request->get_param( 'lat' ) ) );
		$lng = str_replace( ',', '.', trim( (string) $request->get_param( 'lng' ) ) );
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || abs( (float) $lat ) > 90 || abs( (float) $lng ) > 180 ) {
			return;
		}
		$country = strtolower( substr( sanitize_key( (string) $request->get_param( 'country' ) ), 0, 2 ) );
		$label   = str_replace( '|', '/', $place );
		$value   = round( (float) $lat, 6 ) . ', ' . round( (float) $lng, 6 ) . ( '' !== $label ? ' | ' . $label : '' );
		// The phone already named the place: no lookup on OpenStreetMap.
		$known = '' !== $label && '' !== $country;
		if ( $known ) {
			add_filter( 'trippost_reverse_geocode', '__return_false' );
		}
		update_post_meta( $id, Field::key(), $value );
		Field::apply( $id, $value, true );
		if ( $known ) {
			remove_filter( 'trippost_reverse_geocode', '__return_false' );
		}
		if ( '' !== $country ) {
			update_post_meta( $id, Data::META['country'], $country );
		}
	}

	/** Blocks: a paragraph per paragraph of text, then the photos. */
	private static function content( $text, $photos ) {
		$blocks = array();
		foreach ( preg_split( '/\n\s*\n/', str_replace( "\r", '', $text ) ) as $para ) {
			if ( '' !== trim( $para ) ) {
				$html     = str_replace( "\n", '<br>', make_clickable( esc_html( trim( $para ) ) ) );
				$blocks[] = "<!-- wp:paragraph -->\n<p>" . $html . "</p>\n<!-- /wp:paragraph -->";
			}
		}
		if ( 1 === count( $photos ) ) {
			$blocks[] = self::image( $photos[0] );
		} elseif ( $photos ) {
			$blocks[] = "<!-- wp:gallery {\"linkTo\":\"none\"} -->\n<figure class=\"wp-block-gallery has-nested-images columns-default is-cropped\">" . implode( "\n", array_map( array( __CLASS__, 'image' ), $photos ) ) . "</figure>\n<!-- /wp:gallery -->";
		}
		return implode( "\n\n", $blocks );
	}

	private static function image( $id ) {
		$src = wp_get_attachment_image_url( $id, 'large' );
		return '<!-- wp:image {"id":' . (int) $id . ",\"sizeSlug\":\"large\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"" . esc_url( $src ) . '" alt="" class="wp-image-' . (int) $id . "\"/></figure>\n<!-- /wp:image -->";
	}

	/** What the app shows of a post it made. */
	private static function about( $id ) {
		$post = get_post( $id );
		return array(
			'id'       => (int) $id,
			'client'   => (string) get_post_meta( $id, self::META_CLIENT, true ),
			'title'    => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'status'   => $post->post_status,
			'date'     => get_post_time( 'c', true, $post ),
			'place'    => (string) get_post_meta( $id, Data::META['place'], true ),
			'photos'   => count( get_attached_media( 'image', $id ) ),
			'edit_url' => (string) get_edit_post_link( $id, 'raw' ),
			'preview'  => (string) get_preview_post_link( $post ),
		);
	}

	/** Drafts made from the app by this user, newest first. */
	public static function drafts() {
		$ids = get_posts(
			array(
				'post_type'      => array( 'post' ),
				'post_status'    => 'draft',
				'author'         => get_current_user_id(),
				'posts_per_page' => 30,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'meta_key'       => self::META_CLIENT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a few drafts.
			)
		);
		return self::answer( array_map( array( __CLASS__, 'about' ), $ids ) );
	}
}
