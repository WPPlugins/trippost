<?php
/**
 * Notifications for the site owner: a push in the Trippost app for each new
 * follow request. Current apps link with a WordPress application password
 * (see Admin_App) and get the owner id from GET /admin/me; the one-time code
 * below is kept for older apps, which only get the owner id with it. The owner opens a secret link on their iPhone, or scans it
 * as a QR code on the computer (trippost://owner?site=…&token=…, made only
 * when asked, one use, ten minutes); the app trades
 * the code for an anonymous id of that WordPress user and subscribes to the relay with it. On a new request
 * the site asks the relay to tell the devices with that id.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Owner_App {

	const OPT_CODES  = 'trippost_owner_codes';  // sha256(code) => [ user, expires ].
	const OPT_OWNERS = 'trippost_owner_users';  // user_id => [ round, linked ].
	const CODE_TTL   = 10 * MINUTE_IN_SECONDS;
	const MAX_TRIES  = 10; // Claims per hour per IP.

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'trippost_follow_requested', array( __CLASS__, 'on_request' ), 10, 2 );
		add_action( 'trippost_followers_admin_top', array( __CLASS__, 'admin_box' ) );
		add_action( 'admin_post_trippost_owner_reset', array( __CLASS__, 'reset' ) );
		add_action( 'admin_post_trippost_owner_notify', array( __CLASS__, 'notify_on' ) );
		add_action( 'wp_ajax_trippost_owner_link', array( __CLASS__, 'ajax_link' ) );
		add_action( 'wp_ajax_trippost_owner_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'scripts' ) );
		add_action( 'delete_user', array( __CLASS__, 'forget_user' ) );
	}

	private static function owners() {
		$o = get_option( self::OPT_OWNERS, array() );
		return is_array( $o ) ? $o : array();
	}

	/** Anonymous id the relay knows this user's devices by. A reset gives a new one. */
	public static function notify_id( $user_id ) {
		$o     = self::owners();
		$round = (int) ( $o[ $user_id ]['round'] ?? 0 );
		return substr( hash_hmac( 'sha256', 'owner-' . (int) $user_id . '-' . $round, wp_salt( 'auth' ) . '|trippost-owner' ), 0, 32 );
	}

	/** One-time link for the current user, valid for ten minutes. Only its hash is stored. */
	public static function link() {
		$code  = bin2hex( random_bytes( 32 ) );
		$codes = get_option( self::OPT_CODES, array() );
		$codes = array_filter(
			is_array( $codes ) ? $codes : array(),
			function ( $c ) {
				return (int) ( $c['expires'] ?? 0 ) > time();
			}
		);
		$codes[ hash( 'sha256', $code ) ] = array(
			'user'    => get_current_user_id(),
			'expires' => time() + self::CODE_TTL,
		);
		update_option( self::OPT_CODES, $codes, false );
		return add_query_arg(
			array(
				'site'  => rawurlencode( home_url( '/' ) ),
				'token' => $code,
			),
			'trippost://owner'
		);
	}

	/** The Link my iPhone button: a fresh one-time link, only when asked. */
	public static function ajax_link() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'trippost_owner_link' );
		nocache_headers();
		wp_send_json_success(
			array(
				'link'   => self::link(),
				'ttl'    => self::CODE_TTL,
				'linked' => self::linked( get_current_user_id() ),
			)
		);
	}

	/** When this user's app last traded a code; the screen asks while the QR code is shown. */
	public static function ajax_status() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'trippost_owner_link' );
		nocache_headers();
		wp_send_json_success( array( 'linked' => self::linked( get_current_user_id() ) ) );
	}

	private static function linked( $user_id ) {
		$owners = self::owners();
		return (int) ( $owners[ $user_id ]['linked'] ?? 0 );
	}

	public static function scripts( $hook ) {
		if ( 'trippost_page_' . Followers_Admin::SLUG !== $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_script( 'trippost-qrcode', TRIPPOST_URL . 'assets/vendor/qrcode/qrcode.js', array(), '1.4.4', true );
		wp_enqueue_script( 'trippost-owner-link', TRIPPOST_URL . 'assets/js/owner-link.js', array( 'trippost-qrcode' ), TRIPPOST_VERSION, true );
		wp_localize_script(
			'trippost-owner-link',
			'trippostOwner',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'trippost_owner_link' ),
				'scan'    => __( 'Scan this code with the camera of your iPhone and open it in the Trippost app. It works once, for ten minutes.', 'trippost' ),
				'alt'     => __( 'QR code to link the Trippost app', 'trippost' ),
				'expired' => __( 'This code has expired. Click the button again for a new one.', 'trippost' ),
				'error'   => __( 'Could not make a link. Reload the page and try again.', 'trippost' ),
				'done'    => Settings::get( 'notify_owner' ) ? __( 'Linked. This iPhone now gets a notification for each new follow request.', 'trippost' ) : __( 'Linked. Switch on Follow requests on my iPhone (above) to get a notification for each new follow request.', 'trippost' ),
			)
		);
	}

	public static function routes() {
		register_rest_route(
			'trippost/v1',
			'/owner',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'claim' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** Older apps send the code from the owner link and get only the owner id back (no device key). */
	public static function claim( \WP_REST_Request $request ) {
		$user = self::take_code( $request->get_param( 'token' ) );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		self::mark_linked( $user );
		$response = rest_ensure_response( array( 'notify' => self::notify_id( $user ) ) );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Use up a one-time code from the owner link: the WordPress user it was made
	 * for, or an error (too many tries, unknown, expired, or no longer an admin).
	 *
	 * @param string $token Code from the link.
	 * @return int|\WP_Error
	 */
	public static function take_code( $token ) {
		if ( Followers::limited( 'owner', Followers::ip(), self::MAX_TRIES ) ) {
			return new \WP_Error( 'trippost_too_many', __( 'Too many tries. Try again in an hour.', 'trippost' ), array( 'status' => 429 ) );
		}
		$hash  = hash( 'sha256', (string) $token );
		$codes = get_option( self::OPT_CODES, array() );
		$codes = is_array( $codes ) ? $codes : array();
		$found = $codes[ $hash ] ?? null;
		if ( $found ) {
			unset( $codes[ $hash ] ); // One use only.
			update_option( self::OPT_CODES, $codes, false );
		}
		$user = $found ? (int) $found['user'] : 0;
		if ( ! $found || (int) $found['expires'] < time() || ! user_can( $user, 'manage_options' ) ) {
			return new \WP_Error( 'trippost_bad_owner_link', __( 'This link is no longer valid. Open the Followers screen in WordPress for a new one.', 'trippost' ), array( 'status' => 403 ) );
		}
		return $user;
	}

	/** This user's devices get follow requests from now on. */
	public static function mark_linked( $user ) {
		$owners                    = self::owners();
		$owners[ $user ]['round']  = (int) ( $owners[ $user ]['round'] ?? 0 );
		$owners[ $user ]['linked'] = time();
		update_option( self::OPT_OWNERS, $owners, false );
	}

	/** No more follow requests on any of this user's devices: a new owner id, unlinked. */
	public static function stop( $user ) {
		$owners          = self::owners();
		$owners[ $user ] = array(
			'round'  => (int) ( $owners[ $user ]['round'] ?? 0 ) + 1,
			'linked' => 0,
		);
		update_option( self::OPT_OWNERS, $owners, false );
	}

	/** New follow request: tell the owner's devices through the relay. */
	public static function on_request( $name, $from_app = false ) {
		$relay = Settings::get( 'relay_url' );
		if ( ! $relay || ! Settings::get( 'notify_owner' ) ) {
			return; // Only with Follow requests on my iPhone switched on (off by default): the name goes to the relay.
		}
		foreach ( self::owners() as $user => $owner ) {
			if ( empty( $owner['linked'] ) || ! user_can( (int) $user, 'manage_options' ) ) {
				continue;
			}
			wp_remote_post(
				trailingslashit( $relay ) . 'request',
				array(
					'blocking' => false,
					'timeout'  => 5,
					'headers'  => array( 'Content-Type' => 'application/json' ),
					'body'     => wp_json_encode(
						array(
							'site' => home_url( '/' ),
							'id'   => self::notify_id( (int) $user ),
							'name' => wp_strip_all_tags( (string) $name ),
						)
					),
				)
			);
		}
	}

	/** Box on the Followers screen with the link for the owner's iPhone. */
	public static function admin_box() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$owners = self::owners();
		$linked = (int) ( $owners[ get_current_user_id() ]['linked'] ?? 0 );
		?>
		<div class="card" style="max-width:none">
			<h2 style="margin-top:0"><?php esc_html_e( 'Follow requests on your iPhone', 'trippost' ); ?></h2>
			<p><?php esc_html_e( 'Link the Trippost app to your WordPress account: send new steps from your iPhone as drafts and, if you switch it on, get a notification for each new follow request. On a computer, click the button and scan the QR code with your iPhone. On your iPhone (with the Trippost app installed), tap the button. The app then opens WordPress, where you approve Trippost; WordPress gives the app its own application password. The app only reads and sends drafts: its password works only for the Trippost app routes, so it cannot change settings, users or plugins. To unlink a phone, click Remove below or revoke its password in your profile.', 'trippost' ); ?></p>
			<?php self::notify_box(); ?>
			<p>
				<button type="button" class="button button-primary" id="tp-owner-link"><?php esc_html_e( 'Link my iPhone', 'trippost' ); ?></button>
				<?php if ( $linked ) : ?>
					<span class="description" style="margin-left:8px">
						<?php
						/* translators: %s: date */
						echo esc_html( sprintf( __( 'Last linked: %s', 'trippost' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $linked ) ) );
						?>
					</span>
				<?php endif; ?>
			</p>
			<div id="tp-owner-qr" aria-live="polite"></div>
			<?php Admin_App::devices_table(); ?>
			<?php if ( $linked ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'trippost_owner_reset' ); ?>
					<input type="hidden" name="action" value="trippost_owner_reset">
					<p><button class="button-link" type="submit"><?php esc_html_e( 'Unlink all my devices and stop notifications', 'trippost' ); ?></button></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Follow requests on my iPhone: on, or what it sends and a button to switch it on. */
	private static function notify_box() {
		if ( isset( $_GET['trippost_owner_notify'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a fixed message.
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Follow requests on my iPhone is on. Your linked iPhone now gets a notification for each new follow request.', 'trippost' ) . '</p></div>';
		}
		if ( Settings::get( 'notify_owner' ) ) {
			echo '<p class="tp-lookup is-on">✓ ' . esc_html__( 'Follow requests on my iPhone is on: your linked iPhone gets a notification for each new follow request.', 'trippost' ) . ' <a href="' . esc_url( Settings::url( 'follow-requests' ) ) . '">' . esc_html__( 'Change', 'trippost' ) . '</a></p>';
			return;
		}
		echo '<div class="tp-lookup is-off"><p><strong>' . esc_html__( 'Notifications for follow requests are off.', 'trippost' ) . '</strong> ';
		echo wp_kses( Settings::owner_notify_text(), array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( self::notify_url() ) . '">' . esc_html__( 'Switch on Follow requests on my iPhone', 'trippost' ) . '</a></p></div>';
	}

	/** One-click link that switches on Follow requests on my iPhone. */
	public static function notify_url() {
		return add_query_arg(
			array(
				'action'   => 'trippost_owner_notify',
				'_wpnonce' => wp_create_nonce( 'trippost_owner_notify' ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public static function notify_on() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'trippost' ) );
		}
		check_admin_referer( 'trippost_owner_notify' );
		$opts                 = (array) get_option( Settings::OPTION, array() );
		$opts['notify_owner'] = true;
		update_option( Settings::OPTION, $opts );
		wp_safe_redirect( add_query_arg( 'trippost_owner_notify', 'on', Followers_Admin::url() ) );
		exit;
	}

	public static function reset() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'trippost' ) );
		}
		check_admin_referer( 'trippost_owner_reset' );
		self::stop( get_current_user_id() );
		Admin_App::forget_user( get_current_user_id() );
		wp_safe_redirect( Followers_Admin::url() );
		exit;
	}

	/** Deleted user: their devices get no more requests. */
	public static function forget_user( $user_id ) {
		$owners = self::owners();
		if ( isset( $owners[ $user_id ] ) ) {
			unset( $owners[ $user_id ] );
			update_option( self::OPT_OWNERS, $owners, false );
		}
	}
}
