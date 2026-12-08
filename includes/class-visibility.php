<?php
/**
 * "Followers only": who may read a post.
 *
 * A trip is public or for followers (term meta). A post follows its trip,
 * unless it says otherwise (post meta). Visitors who are not a follower see a
 * teaser: title, featured image, month and year, and a way to follow. The
 * text and the location stay hidden everywhere: the post page, archives,
 * feeds, maps, the Trippost API and the WordPress REST API.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Visibility {

	const META      = '_trippost_visibility';
	const TERM_META = 'trippost_visibility';
	const VALUES    = array( 'inherit', 'public', 'followers' );

	private static $cache = array();

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_meta' ) );

		// Front end.
		add_filter( 'the_posts', array( __CLASS__, 'strip_posts' ), 99, 2 );
		add_filter( 'the_content', array( __CLASS__, 'content' ), 999 );
		add_filter( 'get_the_excerpt', array( __CLASS__, 'excerpt' ), 999, 2 );
		add_filter( 'comments_open', array( __CLASS__, 'closed' ), 99, 2 );
		add_filter( 'pings_open', array( __CLASS__, 'closed' ), 99, 2 );
		add_filter( 'comments_array', array( __CLASS__, 'no_comments' ), 99, 2 );
		add_filter( 'get_comments_number', array( __CLASS__, 'no_count' ), 99, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'no_cache' ), 1 );
		add_filter( 'post_class', array( __CLASS__, 'post_class' ), 10, 3 );

		// SEO plugins build descriptions from the content themselves.
		add_filter( 'the_seo_framework_generated_description', array( __CLASS__, 'seo_description' ), 99 );
		add_filter( 'wpseo_metadesc', array( __CLASS__, 'seo_description' ), 99 );
		add_filter( 'wpseo_opengraph_desc', array( __CLASS__, 'seo_description' ), 99 );

		// WordPress REST API (/wp/v2/posts): no text, no location.
		add_action( 'rest_api_init', array( __CLASS__, 'rest_hooks' ) );

		// Trip screen: Who can see this trip.
		add_action( Data::TAXONOMY . '_add_form_fields', array( __CLASS__, 'term_add_field' ) );
		add_action( Data::TAXONOMY . '_edit_form_fields', array( __CLASS__, 'term_edit_field' ) );
		add_action( 'created_' . Data::TAXONOMY, array( __CLASS__, 'term_save' ) );
		add_action( 'edited_' . Data::TAXONOMY, array( __CLASS__, 'term_save' ) );
		add_filter( 'manage_edit-' . Data::TAXONOMY . '_columns', array( __CLASS__, 'term_columns' ) );
		add_filter( 'manage_' . Data::TAXONOMY . '_custom_column', array( __CLASS__, 'term_column' ), 10, 3 );

		// Posts list: Who can read column and bulk edit.
		add_action( 'admin_init', array( __CLASS__, 'list_hooks' ) );
		add_action( 'bulk_edit_custom_box', array( __CLASS__, 'bulk_field' ), 10, 2 );
		add_action( 'bulk_edit_posts', array( __CLASS__, 'bulk_save' ), 10, 2 );
	}

	public static function register_meta() {
		foreach ( Data::post_types() as $type ) {
			register_post_meta(
				$type,
				self::META,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => 'inherit',
					'show_in_rest'      => array(
						'schema' => array(
							'type' => 'string',
							'enum' => self::VALUES,
						),
					),
					'sanitize_callback' => static fn( $v ) => in_array( $v, self::VALUES, true ) ? $v : 'inherit',
					'auth_callback'     => static fn( $a, $k, $id ) => current_user_can( 'edit_post', $id ),
				)
			);
		}
		register_term_meta(
			Data::TAXONOMY,
			self::TERM_META,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static fn( $v ) => 'followers' === $v ? 'followers' : 'public',
				'auth_callback'     => static fn() => current_user_can( 'manage_categories' ),
			)
		);
	}

	/** Is this trip for followers only? */
	public static function trip_is_followers( $term_id ) {
		return 'followers' === get_term_meta( (int) $term_id, self::TERM_META, true );
	}

	/** Is this post for followers only (by itself or through its trip)? */
	public static function is_followers_only( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}
		if ( isset( self::$cache[ $post->ID ] ) ) {
			return self::$cache[ $post->ID ];
		}
		$own = get_post_meta( $post->ID, self::META, true );
		if ( 'followers' === $own || 'public' === $own ) {
			$result = 'followers' === $own;
		} else {
			$result = false;
			$trips  = wp_get_post_terms( $post->ID, Data::TAXONOMY, array( 'fields' => 'ids' ) );
			foreach ( is_wp_error( $trips ) ? array() : $trips as $tid ) {
				if ( self::trip_is_followers( $tid ) ) {
					$result = true;
					break;
				}
			}
		}
		self::$cache[ $post->ID ] = $result;
		return $result;
	}

	/** Forget cached answers (after a change in the same request). */
	public static function flush() {
		self::$cache = array();
	}

	/** May the current visitor read this post in full? */
	public static function can_view( $post ) {
		$post = get_post( $post );
		if ( ! $post || ! self::is_followers_only( $post ) ) {
			return true;
		}
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			return true;
		}
		if ( is_feed() ) {
			return false; // Feeds are read by machines and copied around.
		}
		return (bool) Followers::current();
	}

	/**
	 * Should the current visitor see followers-only steps on maps? Followers,
	 * and users who may edit other people's posts (editors, administrators).
	 * Authors and contributors only see them when they follow the site.
	 */
	public static function viewer_sees_all() {
		return current_user_can( 'edit_others_posts' ) || Followers::current();
	}

	private static function front_end() {
		return ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Take text out of hidden posts as soon as they are queried, so themes
	 * that read $post->post_content directly do not show it either.
	 */
	public static function strip_posts( $posts, $query ) {
		if ( ! self::front_end() || ! is_array( $posts ) ) {
			return $posts;
		}
		if ( $query instanceof \WP_Query && $query->is_search() ) {
			// A search would otherwise reveal which hidden post contains a word.
			return array_values( array_filter( $posts, static fn( $p ) => ! ( $p instanceof \WP_Post ) || self::can_view( $p ) ) );
		}
		foreach ( $posts as $p ) {
			if ( $p instanceof \WP_Post && ! self::can_view( $p ) ) {
				$p->post_content          = '';
				$p->post_content_filtered = '';
				$p->post_excerpt          = self::label();
				$p->trippost_locked       = true;
			}
		}
		return $posts;
	}

	/** Short text instead of the excerpt. */
	public static function label() {
		return __( 'For followers', 'trippost' );
	}

	public static function content( $content ) {
		if ( is_admin() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post ) {
			return $content;
		}
		if ( ! self::can_view( $post ) ) {
			return Followers_Front::teaser( $post );
		}
		if ( self::is_followers_only( $post ) && ! is_feed() && in_the_loop() && is_singular() ) {
			return Followers_Front::follower_note( $post ) . $content;
		}
		return $content;
	}

	public static function excerpt( $excerpt, $post = null ) {
		if ( is_admin() ) {
			return $excerpt;
		}
		return self::can_view( $post ? $post : get_post() ) ? $excerpt : self::label();
	}

	public static function closed( $open, $post_id ) {
		return $open && ( is_admin() || self::can_view( $post_id ) );
	}

	public static function no_comments( $comments, $post_id ) {
		return self::can_view( $post_id ) ? $comments : array();
	}

	public static function no_count( $count, $post_id ) {
		return is_admin() || self::can_view( $post_id ) ? $count : 0;
	}

	public static function post_class( $classes, $css_class, $post_id ) {
		if ( self::is_followers_only( $post_id ) ) {
			$classes[] = 'trippost-followers';
		}
		return $classes;
	}

	/** Pages for followers must never end up in a shared page cache. */
	public static function no_cache() {
		$followers_page = is_singular() && self::is_followers_only( get_queried_object_id() );
		if ( $followers_page || Followers::current() ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- shared constant read by caching plugins.
			}
			nocache_headers();
		}
	}

	public static function seo_description( $desc ) {
		if ( is_singular() && ! self::can_view( get_queried_object_id() ) ) {
			return self::label();
		}
		return $desc;
	}

	public static function rest_hooks() {
		foreach ( Data::post_types() as $type ) {
			add_filter( 'rest_prepare_' . $type, array( __CLASS__, 'rest_prepare' ), 99, 2 );
		}
	}

	/** WordPress REST API: never show hidden text or locations without edit rights. */
	public static function rest_prepare( $response, $post ) {
		if ( ! self::is_followers_only( $post ) || current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( isset( $data['content'] ) ) {
			$data['content']['rendered'] = '';
			$data['content']['protected'] = true;
		}
		if ( isset( $data['excerpt'] ) ) {
			$data['excerpt']['rendered'] = '<p>' . esc_html( self::label() ) . '</p>';
		}
		if ( isset( $data['meta'] ) && is_array( $data['meta'] ) ) {
			foreach ( array_merge( array_values( Data::META ), array( Field::key() ) ) as $key ) {
				if ( array_key_exists( $key, $data['meta'] ) ) {
					$data['meta'][ $key ] = '';
				}
			}
		}
		$data['trippost_followers'] = true;
		$response->set_data( $data );
		return $response;
	}

	/* ---------- Trip screen ---------- */

	private static function options() {
		return array(
			'public'    => __( 'Everyone', 'trippost' ),
			'followers' => __( 'Followers only', 'trippost' ),
		);
	}

	public static function term_add_field() {
		?>
		<div class="form-field">
			<label for="trippost-visibility"><?php esc_html_e( 'Who can read the posts', 'trippost' ); ?></label>
			<select id="trippost-visibility" name="trippost_visibility">
				<?php foreach ( self::options() as $k => $label ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<p><?php esc_html_e( 'Followers only: others see the title and photo, not the text or the place. A post can override this in its Trippost panel.', 'trippost' ); ?></p>
			<?php wp_nonce_field( 'trippost_visibility', 'trippost_visibility_nonce' ); ?>
		</div>
		<?php
	}

	public static function term_edit_field( $term ) {
		$value = self::trip_is_followers( $term->term_id ) ? 'followers' : 'public';
		?>
		<tr class="form-field">
			<th scope="row"><label for="trippost-visibility"><?php esc_html_e( 'Who can read the posts', 'trippost' ); ?></label></th>
			<td>
				<select id="trippost-visibility" name="trippost_visibility">
					<?php foreach ( self::options() as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $value, $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'Followers only: others see the title and photo, not the text or the place. A post can override this in its Trippost panel.', 'trippost' ); ?></p>
				<?php wp_nonce_field( 'trippost_visibility', 'trippost_visibility_nonce' ); ?>
			</td>
		</tr>
		<?php
	}

	public static function term_save( $term_id ) {
		if ( ! isset( $_POST['trippost_visibility'], $_POST['trippost_visibility_nonce'] ) || ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['trippost_visibility_nonce'] ), 'trippost_visibility' ) ) {
			return;
		}
		$value = 'followers' === sanitize_key( $_POST['trippost_visibility'] ) ? 'followers' : 'public';
		self::set_trip( $term_id, $value );
	}

	public static function set_trip( $term_id, $value ) {
		if ( 'followers' === $value ) {
			update_term_meta( $term_id, self::TERM_META, 'followers' );
		} else {
			delete_term_meta( $term_id, self::TERM_META );
		}
		self::flush();
		Steps::bump();
	}

	public static function term_columns( $cols ) {
		$cols['trippost_visibility'] = __( 'Who can read', 'trippost' );
		return $cols;
	}

	public static function term_column( $out, $column, $term_id ) {
		if ( 'trippost_visibility' === $column ) {
			return esc_html( self::options()[ self::trip_is_followers( $term_id ) ? 'followers' : 'public' ] );
		}
		return $out;
	}

	/* ---------- Posts list ---------- */

	public static function list_hooks() {
		foreach ( Data::post_types() as $type ) {
			add_filter( 'manage_' . $type . '_posts_columns', array( __CLASS__, 'post_columns' ) );
			add_action( 'manage_' . $type . '_posts_custom_column', array( __CLASS__, 'post_column' ), 10, 2 );
		}
	}

	public static function post_columns( $cols ) {
		$cols['trippost_visibility'] = __( 'Who can read', 'trippost' );
		return $cols;
	}

	public static function post_column( $column, $post_id ) {
		if ( 'trippost_visibility' !== $column ) {
			return;
		}
		$own   = get_post_meta( $post_id, self::META, true );
		$label = self::options()[ self::is_followers_only( $post_id ) ? 'followers' : 'public' ];
		echo esc_html( $label );
		if ( 'followers' !== $own && 'public' !== $own ) {
			echo '<br><span class="description">' . esc_html__( 'like its trip', 'trippost' ) . '</span>';
		}
	}

	public static function bulk_field( $column, $post_type ) {
		if ( 'trippost_visibility' !== $column || ! in_array( $post_type, Data::post_types(), true ) ) {
			return;
		}
		$choices = array(
			''          => __( '— No Change —', 'trippost' ),
			'inherit'   => __( 'Like its trip', 'trippost' ),
			'public'    => __( 'Everyone', 'trippost' ),
			'followers' => __( 'Followers only', 'trippost' ),
		);
		?>
		<fieldset class="inline-edit-col-right">
			<div class="inline-edit-col">
				<label class="inline-edit-group">
					<span class="title" style="width:auto;margin-right:1em;white-space:nowrap"><?php esc_html_e( 'Who can read', 'trippost' ); ?></span>
					<select name="trippost_bulk_visibility">
						<?php foreach ( $choices as $k => $label ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</div>
		</fieldset>
		<?php
	}

	/** WordPress has checked the bulk-edit nonce before this runs. */
	public static function bulk_save( $updated, $data ) {
		$value = isset( $data['trippost_bulk_visibility'] ) ? sanitize_key( $data['trippost_bulk_visibility'] ) : '';
		if ( ! in_array( $value, self::VALUES, true ) ) {
			return;
		}
		foreach ( (array) $updated as $post_id ) {
			if ( ! current_user_can( 'edit_post', $post_id ) || ! in_array( get_post_type( $post_id ), Data::post_types(), true ) ) {
				continue;
			}
			if ( 'inherit' === $value ) {
				delete_post_meta( $post_id, self::META );
			} else {
				update_post_meta( $post_id, self::META, $value );
			}
		}
		self::flush();
	}
}
