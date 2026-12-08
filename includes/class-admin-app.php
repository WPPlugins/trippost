<?php
/**
 * The blogger's own iPhone, linked to their WordPress account with a
 * WordPress application password.
 *
 * The plugin does not log anyone in itself. The app sends the owner through
 * WordPress's own "Authorize application" screen
 * (wp-admin/authorize-application.php, with app_id = Admin_App::APP_ID).
 * WordPress makes the application password and hands it to the app, and
 * authenticates every later request (HTTPS, Basic auth), so login limits and
 * security plugins apply as usual. What the app may do follows the
 * WordPress user's own capabilities.
 *
 * The app cannot manage the site: a Trippost application password (made with
 * APP_ID) only works for the plugin's own routes under /trippost/v1/admin/,
 * which read (GET /admin/me, /admin/trips) and send new steps as drafts
 * (Admin_Posts). Every other REST route (also inside batch requests) and
 * XML-RPC refuse it, whatever the user's own rights. Only the owner, in
 * WordPress, revokes the password: with Remove on the Followers screen, or
 * under Users → Profile → Application Passwords.
 *
 * - GET /admin/me  who this phone is linked to, what it may do, follower
 *                  counts, and the owner id for follow-request pushes.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Admin_App {

	const APP_ID     = 'e37de213-56b5-4af6-9585-824b0c1449dc'; // The Trippost iPhone app.
	const CAPABILITY = 'manage_options';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_trippost_admin_remove', array( __CLASS__, 'remove' ) );
		add_action( 'wp_delete_application_password', array( __CLASS__, 'on_delete' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'limit_rest' ), 10, 3 );
		add_filter( 'wp_authenticate_application_password_errors', array( __CLASS__, 'limit_login' ), 10, 3 );
	}

	/* ---------- Scope of the app's password ---------- */

	/** Routes a Trippost application password may use. */
	const ROUTES = '/trippost/v1/admin/';

	/**
	 * A request made with a Trippost application password only reaches the
	 * plugin's own app routes. Runs for every handler, also for each request
	 * inside a batch request.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 */
	public static function limit_rest( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! self::current_password() ) {
			return $response;
		}
		if ( 0 === strpos( (string) $request->get_route(), self::ROUTES ) ) {
			return $response;
		}
		return new \WP_Error( 'trippost_app_scope', __( 'The Trippost app may only use its own routes on this site.', 'trippost' ), array( 'status' => 403 ) );
	}

	/**
	 * Trippost application passwords never work for XML-RPC (or any non-REST
	 * use).
	 *
	 * @param \WP_Error $error Errors so far.
	 * @param \WP_User  $user  User.
	 * @param array     $item  Application password.
	 */
	public static function limit_login( $error, $user, $item ) {
		$rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		if ( self::APP_ID === ( $item['app_id'] ?? '' ) && ! $rest ) {
			$error->add( 'trippost_app_scope', __( 'The Trippost app may only use its own routes on this site.', 'trippost' ) );
		}
		return $error;
	}

	/** Can this site hand out application passwords (HTTPS, not switched off)? */
	public static function available() {
		return function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available();
	}

	/* ---------- Permission ---------- */

	/** The request comes from a logged-in user (application password or cookie) who manages the site. */
	public static function can() {
		if ( current_user_can( self::CAPABILITY ) ) {
			return true;
		}
		if ( is_user_logged_in() ) {
			return new \WP_Error( 'trippost_admin_forbidden', __( 'Your WordPress account may not do this.', 'trippost' ), array( 'status' => 403 ) );
		}
		return new \WP_Error( 'trippost_admin_unlinked', __( 'This iPhone is no longer linked to WordPress. Link it again on the Followers screen.', 'trippost' ), array( 'status' => 401 ) );
	}

	/** The Trippost application password this request was made with, or null. */
	private static function current_password() {
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		if ( ! $uuid ) {
			return null;
		}
		$item = \WP_Application_Passwords::get_user_application_password( get_current_user_id(), $uuid );
		return ( $item && self::APP_ID === ( $item['app_id'] ?? '' ) ) ? $item : null;
	}

	/* ---------- REST ---------- */

	public static function routes() {
		register_rest_route(
			'trippost/v1',
			'/admin/me',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'me' ),
				'permission_callback' => array( __CLASS__, 'can' ),
			)
		);
	}

	private static function answer( $data ) {
		$response = rest_ensure_response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Who this phone belongs to and what it may do. Called with the Trippost
	 * application password, it also turns on follow-request pushes for this user.
	 */
	public static function me() {
		$user = get_current_user_id();
		$data = self::about( $user );
		if ( self::current_password() ) {
			Owner_App::mark_linked( $user );
			$data['notify'] = Owner_App::notify_id( $user );
		}
		return self::answer( $data );
	}

	private static function about( $user_id ) {
		$user = get_userdata( $user_id );
		return array(
			'linked'    => true,
			'user'      => $user ? $user->display_name : '',
			'site'      => get_bloginfo( 'name' ),
			'can'       => array(
				'manage'  => user_can( $user_id, self::CAPABILITY ),
				'edit'    => user_can( $user_id, 'edit_posts' ),
				'upload'  => user_can( $user_id, 'upload_files' ),
				'publish' => user_can( $user_id, 'publish_posts' ),
			),
			'followers' => self::counts(),
		);
	}

	/** Followers per status: pending, approved, declined, … */
	private static function counts() {
		global $wpdb;
		$out = array(
			'pending'  => 0,
			'approved' => 0,
			'declined' => 0,
		);
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', Followers::table( 'followers' ) ) ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, small.
			$out[ sanitize_key( $r->status ) ] = (int) $r->n;
		}
		return $out;
	}

	/* ---------- Linked phones (Trippost application passwords) ---------- */

	/**
	 * Trippost application passwords of one user, newest first.
	 *
	 * @param int $user_id User.
	 */
	public static function devices( $user_id ) {
		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return array();
		}
		$out = array();
		foreach ( \WP_Application_Passwords::get_user_application_passwords( (int) $user_id ) as $item ) {
			if ( self::APP_ID === ( $item['app_id'] ?? '' ) ) {
				$out[] = $item;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return (int) $b['created'] - (int) $a['created'];
			}
		);
		return $out;
	}

	/** A Trippost password went (here, in the profile, or by WordPress): with none left, pushes stop. */
	public static function on_delete( $user_id, $item ) {
		if ( self::APP_ID === ( $item['app_id'] ?? '' ) && ! self::devices( $user_id ) ) {
			Owner_App::stop( (int) $user_id );
		}
	}

	/** Revoke all Trippost passwords of a user (Unlink all). */
	public static function forget_user( $user_id ) {
		foreach ( self::devices( $user_id ) as $item ) {
			\WP_Application_Passwords::delete_application_password( (int) $user_id, $item['uuid'] );
		}
	}

	/** Remove button on the Followers screen (own phones only). */
	public static function remove() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Not allowed.', 'trippost' ) );
		}
		$uuid = isset( $_POST['uuid'] ) ? sanitize_key( wp_unslash( $_POST['uuid'] ) ) : '';
		check_admin_referer( 'trippost_admin_remove_' . $uuid );
		$user = get_current_user_id();
		$item = \WP_Application_Passwords::get_user_application_password( $user, $uuid );
		if ( $item && self::APP_ID === ( $item['app_id'] ?? '' ) ) {
			\WP_Application_Passwords::delete_application_password( $user, $uuid );
		}
		wp_safe_redirect( Followers_Admin::url() );
		exit;
	}

	/** Table of this user's linked phones, in the owner box on the Followers screen. */
	public static function devices_table() {
		if ( ! self::available() ) {
			echo '<p class="description">' . esc_html__( 'Linking the app needs application passwords, which WordPress only offers on a site with HTTPS.', 'trippost' ) . '</p>';
			return;
		}
		$devices = self::devices( get_current_user_id() );
		if ( ! $devices ) {
			return;
		}
		$format = get_option( 'date_format' );
		?>
		<h3><?php esc_html_e( 'Linked phones', 'trippost' ); ?></h3>
		<table class="widefat striped" style="max-width:720px">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Device', 'trippost' ); ?></th>
					<th><?php esc_html_e( 'Linked', 'trippost' ); ?></th>
					<th><?php esc_html_e( 'Last used', 'trippost' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $devices as $d ) : ?>
				<tr>
					<td><?php echo esc_html( $d['name'] ); ?></td>
					<td><?php echo esc_html( wp_date( $format, (int) $d['created'] ) ); ?></td>
					<td><?php echo esc_html( $d['last_used'] ? wp_date( $format, (int) $d['last_used'] ) : '—' ); ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tp-inline">
							<?php wp_nonce_field( 'trippost_admin_remove_' . $d['uuid'] ); ?>
							<input type="hidden" name="action" value="trippost_admin_remove">
							<input type="hidden" name="uuid" value="<?php echo esc_attr( $d['uuid'] ); ?>">
							<button class="button-link button-link-delete" type="submit"><?php esc_html_e( 'Remove', 'trippost' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Each phone has its own application password. You also find them under Users → Profile → Application Passwords.', 'trippost' ); ?></p>
		<?php
	}
}
