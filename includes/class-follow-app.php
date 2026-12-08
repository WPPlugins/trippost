<?php
/**
 * Following from the Trippost app.
 *
 * The app makes a key pair per site (on an iPhone in the Secure Enclave, so
 * the private half never leaves the device) and signs every request:
 *
 *   Trippost-Key:       key id (first 32 hex of SHA-256 of the public key, DER)
 *   Trippost-Time:      unix time
 *   Trippost-Signature: base64 ECDSA P-256 / SHA-256 signature (DER) of
 *                       "METHOD\nREQUEST_URI\nTIME"
 *
 * The site keeps only the public half. Three ways in:
 * - POST /follow          ask to follow (waits for approval in WordPress);
 * - POST /follow/invite   with an invite link: approved at once;
 * - POST /follow/code + /follow/verify  already a follower on the website:
 *                         a 6-digit code by email links this device.
 * GET /follow tells the app its status, DELETE /follow forgets this device.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Follow_App {

	const MAX_SKEW      = 300; // Seconds a signed request may be off.
	const CODE_MINUTES  = 15;
	const MAX_CODE_TRY  = 5;  // Wrong codes per hour per address.
	const MAX_REQUESTS  = 5;  // Follow requests per hour per IP.

	/** @var object|false|null The follower behind this request's signature (any status). */
	private static $signed = null;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'no_cache' ) );
	}

	/* ---------- Keys and signatures ---------- */

	private static function header( $name ) {
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	/** This request carries a Trippost signature. */
	public static function is_signed() {
		return '' !== self::header( 'Trippost-Key' );
	}

	/** Keys are stored once the follower tables are at version 2. */
	private static function ready() {
		return (int) get_option( Followers::DB_OPTION, 0 ) >= 2;
	}

	/**
	 * A P-256 public key in PEM, or null. Accepts PEM or base64 DER.
	 *
	 * @param string $input From the app.
	 */
	public static function clean_key( $input ) {
		$input = trim( (string) $input );
		if ( '' === $input || strlen( $input ) > 1000 ) {
			return null;
		}
		if ( false === strpos( $input, 'BEGIN PUBLIC KEY' ) ) {
			$der = base64_decode( preg_replace( '/\s+/', '', $input ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a public key sent as base64.
			if ( false === $der ) {
				return null;
			}
			$input = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM is base64.
		}
		$key = openssl_pkey_get_public( $input );
		if ( ! $key ) {
			return null;
		}
		$details = openssl_pkey_get_details( $key );
		if ( ! $details || OPENSSL_KEYTYPE_EC !== $details['type'] || ( $details['ec']['curve_name'] ?? '' ) !== 'prime256v1' ) {
			return null;
		}
		return $details['key']; // Normalised PEM.
	}

	/** Key id: first 32 hex characters of SHA-256 over the DER form. */
	public static function key_id( $pem ) {
		$body = preg_replace( '/-----[A-Z ]+-----|\s+/', '', (string) $pem );
		return substr( hash( 'sha256', (string) base64_decode( $body ) ), 0, 32 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- PEM body.
	}

	/**
	 * Key id from the signature headers, when they are complete and the time
	 * is close to now; null otherwise. Follower and admin keys use the same headers.
	 */
	public static function signed_key_id() {
		$key_id = strtolower( self::header( 'Trippost-Key' ) );
		$time   = (int) self::header( 'Trippost-Time' );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $key_id ) || '' === self::header( 'Trippost-Signature' ) || abs( time() - $time ) > self::MAX_SKEW ) {
			return null;
		}
		return $key_id;
	}

	/**
	 * This request was signed with the private half of this public key:
	 * ECDSA over "METHOD\nREQUEST_URI\nTIME".
	 *
	 * @param string $pem Public key (PEM) stored for the key id.
	 */
	public static function signed_by( $pem ) {
		$sig = base64_decode( self::header( 'Trippost-Signature' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- signature from the app.
		if ( ! $sig ) {
			return false;
		}
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$uri     = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared byte for byte with what the app signed, never output.
		$message = $method . "\n" . $uri . "\n" . (int) self::header( 'Trippost-Time' );
		return 1 === openssl_verify( $message, $sig, $pem, OPENSSL_ALGO_SHA256 );
	}

	/** The follower whose key signed this request (any status), or false. */
	public static function signed_follower() {
		if ( null !== self::$signed ) {
			return self::$signed;
		}
		self::$signed = false;
		$key_id       = self::ready() ? self::signed_key_id() : null;
		if ( ! $key_id ) {
			return false;
		}
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, once per request.
			$wpdb->prepare(
				'SELECT f.*, k.id AS key_row, k.public_key, k.last_seen AS key_seen FROM %i k JOIN %i f ON f.id = k.follower_id WHERE k.key_id = %s',
				Followers::table( 'follower_keys' ),
				Followers::table( 'followers' ),
				$key_id
			)
		);
		if ( ! $row || ! self::signed_by( $row->public_key ) ) {
			return false;
		}
		if ( ! $row->key_seen || strtotime( $row->key_seen . ' UTC' ) < time() - DAY_IN_SECONDS ) {
			$wpdb->update( Followers::table( 'follower_keys' ), array( 'last_seen' => Followers::now() ), array( 'id' => $row->key_row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$wpdb->update( Followers::table( 'followers' ), array( 'last_seen' => Followers::now() ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		}
		self::$signed = $row;
		return $row;
	}

	/** The follower a public key belongs to (any status), or null. */
	private static function follower_by_key( $pem ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT f.* FROM %i k JOIN %i f ON f.id = k.follower_id WHERE k.key_id = %s', Followers::table( 'follower_keys' ), Followers::table( 'followers' ), self::key_id( $pem ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own tables, one row.
	}

	/** Link a device key to a follower (moves it when the key was linked before). */
	private static function add_key( $follower_id, $pem, $device ) {
		global $wpdb;
		$key_id = self::key_id( $pem );
		$wpdb->delete( Followers::table( 'follower_keys' ), array( 'key_id' => $key_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			Followers::table( 'follower_keys' ),
			array(
				'follower_id' => (int) $follower_id,
				'key_id'      => $key_id,
				'public_key'  => $pem,
				'device'      => substr( sanitize_text_field( (string) $device ), 0, 50 ),
				'created'     => Followers::now(),
				'last_seen'   => Followers::now(),
			)
		);
		return $key_id;
	}

	/** Devices per follower id: [ follower_id => [ device, ... ] ]. */
	public static function devices() {
		if ( ! self::ready() ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT follower_id, device FROM %i ORDER BY id', Followers::table( 'follower_keys' ) ) ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, admin screen.
			$out[ (int) $r->follower_id ][] = '' !== $r->device ? $r->device : 'App';
		}
		return $out;
	}

	/**
	 * Anonymous id the relay knows a follower by (never the real id or name).
	 *
	 * @param int $follower_id Follower.
	 */
	public static function notify_id( $follower_id ) {
		return substr( hash_hmac( 'sha256', 'follower-' . (int) $follower_id, wp_salt( 'auth' ) . '|trippost-notify' ), 0, 32 );
	}

	/** Notify ids of approved followers with the app. */
	public static function notify_ids() {
		if ( ! self::ready() ) {
			return array();
		}
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT f.id FROM %i f JOIN %i k ON k.follower_id = f.id WHERE f.status = 'approved'", Followers::table( 'followers' ), Followers::table( 'follower_keys' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own tables, once per published post.
		return array_map( array( __CLASS__, 'notify_id' ), $ids );
	}

	/* ---------- REST ---------- */

	public static function routes() {
		$open = '__return_true'; // Each route checks its own token, code or signature.
		register_rest_route(
			Rest::NS,
			'/follow',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $open,
					'callback'            => array( __CLASS__, 'status' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $open,
					'callback'            => array( __CLASS__, 'ask' ),
				),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => $open,
					'callback'            => array( __CLASS__, 'forget' ),
				),
			)
		);
		register_rest_route(
			Rest::NS,
			'/follow/invite',
			array(
				'methods'             => 'POST',
				'permission_callback' => $open,
				'callback'            => array( __CLASS__, 'invite' ),
			)
		);
		register_rest_route(
			Rest::NS,
			'/follow/code',
			array(
				'methods'             => 'POST',
				'permission_callback' => $open,
				'callback'            => array( __CLASS__, 'code' ),
			)
		);
		register_rest_route(
			Rest::NS,
			'/follow/verify',
			array(
				'methods'             => 'POST',
				'permission_callback' => $open,
				'callback'            => array( __CLASS__, 'verify' ),
			)
		);
	}

	/** Answers for signed requests must never land in a shared cache. */
	public static function no_cache( $response ) {
		if ( self::is_signed() && $response instanceof \WP_REST_Response ) {
			$response->header( 'Cache-Control', 'private, no-store' );
		}
		return $response;
	}

	private static function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'trippost_' . $code, $message, array( 'status' => $status ) );
	}

	/** Status for this device: none | pending | approved. */
	private static function answer( $f ) {
		if ( ! $f || 'revoked' === $f->status ) {
			return rest_ensure_response( array( 'status' => 'none' ) );
		}
		if ( 'declined' === $f->status ) {
			return rest_ensure_response(
				array(
					'status' => 'declined',
					'name'   => $f->name,
					'until'  => gmdate( 'Y-m-d\\TH:i:s\\Z', strtotime( Followers::decline_until( $f ) . ' UTC' ) ), // May ask again from (UTC).
				)
			);
		}
		$out = array(
			'status' => $f->status,
			'name'   => $f->name,
		);
		// The device subscribes to the relay with this id, also while waiting:
		// then it hears when the request is approved.
		$out['notify'] = self::notify_id( $f->id );
		return rest_ensure_response( $out );
	}

	private static function prepare( \WP_REST_Request $request ) {
		Followers::maybe_install();
		$pem = self::clean_key( $request->get_param( 'public_key' ) );
		if ( ! $pem ) {
			return self::error( 'bad_key', __( 'The app sent no valid key.', 'trippost' ) );
		}
		// Proof of possession: the request must be signed with the private half
		// of this key, so nobody can register (or move) a key that is not theirs.
		if ( self::signed_key_id() !== self::key_id( $pem ) || ! self::signed_by( $pem ) ) {
			return self::error( 'unsigned', __( 'The app could not prove this key is its own. Update the Trippost app and try again.', 'trippost' ), 401 );
		}
		return $pem;
	}

	private static function name( \WP_REST_Request $request ) {
		return substr( sanitize_text_field( (string) $request->get_param( 'name' ) ), 0, 100 );
	}

	public static function status() {
		Followers::maybe_install();
		return self::answer( self::is_signed() ? self::signed_follower() : false );
	}

	/** Ask to follow: waits for the blogger. */
	public static function ask( \WP_REST_Request $request ) {
		$pem = self::prepare( $request );
		if ( is_wp_error( $pem ) ) {
			return $pem;
		}
		$name = self::name( $request );
		$note = substr( sanitize_textarea_field( (string) $request->get_param( 'note' ) ), 0, 500 );
		if ( ! Followers::open_requests() ) {
			return self::error( 'invite_only', __( 'Following is by invitation only. Ask for an invite link.', 'trippost' ), 403 );
		}
		if ( '' === $name ) {
			return self::error( 'no_name', __( 'Please fill in your name.', 'trippost' ) );
		}
		if ( '' === trim( $note ) ) {
			return self::error( 'no_note', __( 'Please tell how you know us.', 'trippost' ) );
		}
		if ( Followers::limited( 'app_request', Followers::ip(), self::MAX_REQUESTS ) ) {
			return self::error( 'too_many', __( 'Too many requests. Try again in an hour.', 'trippost' ), 429 );
		}
		// This phone was declined before: no new request until the time is over.
		$before = self::follower_by_key( $pem );
		if ( $before && 'declined' === $before->status ) {
			if ( ! Followers::decline_over( $before ) ) {
				return self::answer( $before );
			}
			Followers::delete( $before->id );
		}
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			Followers::table( 'followers' ),
			array(
				'name'    => $name,
				'note'    => $note,
				'status'  => 'pending',
				'source'  => 'app',
				'created' => Followers::now(),
			)
		);
		$id = (int) $wpdb->insert_id;
		self::add_key( $id, $pem, $request->get_param( 'device' ) );
		if ( Followers::mail_on_request() ) {
			Followers::mail_owner( $name, $note, 0, true );
		}
		/** This hook is documented in includes/class-followers.php */
		do_action( 'trippost_follow_requested', $name, true );
		return self::answer( Followers::get( $id ) );
	}

	/** Follow with an invite link: approved at once. */
	public static function invite( \WP_REST_Request $request ) {
		$pem = self::prepare( $request );
		if ( is_wp_error( $pem ) ) {
			return $pem;
		}
		$name = self::name( $request );
		if ( '' === $name ) {
			return self::error( 'no_name', __( 'Please fill in your name.', 'trippost' ) );
		}
		if ( Followers::limited( 'invite', Followers::ip(), Followers::MAX_INVITE_PER_HR ) ) {
			return self::error( 'too_many', __( 'Too many tries. Try again in an hour.', 'trippost' ), 429 );
		}
		$inv = Followers::invite( (string) $request->get_param( 'token' ) );
		if ( ! $inv ) {
			return self::error( 'bad_invite', __( 'This invite link has expired or has been used up. Ask for a new one.', 'trippost' ) );
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET uses_left = uses_left - 1, used = used + 1 WHERE id = %d AND uses_left > 0', Followers::table( 'invites' ), $inv->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			Followers::table( 'followers' ),
			array(
				'name'     => $name,
				'note'     => $inv->label,
				'status'   => 'approved',
				'source'   => 'app',
				'created'  => Followers::now(),
				'approved' => Followers::now(),
			)
		);
		$id = (int) $wpdb->insert_id;
		self::add_key( $id, $pem, $request->get_param( 'device' ) );
		return self::answer( Followers::get( $id ) );
	}

	/** Hash of a sign-in code; only valid together with the follower id. */
	private static function code_hash( $follower_id, $code ) {
		return hash_hmac( 'sha256', (int) $follower_id . '|' . $code, wp_salt( 'auth' ) . '|trippost-code' );
	}

	/** Already a follower on the website: mail a code. Same answer for every address. */
	public static function code( \WP_REST_Request $request ) {
		Followers::maybe_install();
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$done  = rest_ensure_response( array( 'ok' => true ) );
		if ( ! is_email( $email ) || Followers::limited( 'code', Followers::ip(), Followers::MAX_PER_HOUR ) || Followers::limited( 'code', Followers::email_hmac( $email ), Followers::MAX_PER_HOUR ) ) {
			return $done;
		}
		$f = Followers::by_email( $email );
		if ( ! $f || 'approved' !== $f->status ) {
			return $done;
		}
		$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		global $wpdb;
		$wpdb->delete( Followers::table( 'follower_tokens' ), array( 'follower_id' => (int) $f->id, 'kind' => 'code' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one code at a time.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			Followers::table( 'follower_tokens' ),
			array(
				'follower_id' => (int) $f->id,
				'kind'        => 'code',
				'token_hash'  => self::code_hash( $f->id, $code ),
				'expires'     => Followers::later( self::CODE_MINUTES * MINUTE_IN_SECONDS ),
			)
		);
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: 1: code, 2: site name */
		$subject = sprintf( __( '%1$s is your code for %2$s', 'trippost' ), $code, $site );
		/* translators: 1: name, 2: code, 3: site name, 4: minutes */
		$body = sprintf( __( "Hi %1\$s,\n\nYour code for the Trippost app: %2\$s\n\nType it in the app to read the posts for followers on %3\$s. The code works once and for %4\$d minutes. Did you not ask for it? Then you can ignore this email.", 'trippost' ), $f->name, $code, $site, self::CODE_MINUTES );
		wp_mail( $email, $subject, $body );
		return $done;
	}

	/** Check the code and link this device. */
	public static function verify( \WP_REST_Request $request ) {
		$pem = self::prepare( $request );
		if ( is_wp_error( $pem ) ) {
			return $pem;
		}
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$code  = preg_replace( '/\D/', '', (string) $request->get_param( 'code' ) );
		$wrong = self::error( 'bad_code', __( 'This code is not right or has expired. Ask for a new one.', 'trippost' ) );
		if ( Followers::limited( 'verify', Followers::ip(), 20 ) || Followers::limited( 'verify', Followers::email_hmac( $email ), self::MAX_CODE_TRY ) ) {
			return self::error( 'too_many', __( 'Too many tries. Try again in an hour.', 'trippost' ), 429 );
		}
		$f = is_email( $email ) ? Followers::by_email( $email ) : null;
		if ( ! $f || 'approved' !== $f->status || 6 !== strlen( $code ) ) {
			return $wrong;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE token_hash = %s AND kind = 'code' AND follower_id = %d", Followers::table( 'follower_tokens' ), self::code_hash( $f->id, $code ), $f->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		if ( ! $row || strtotime( $row->expires . ' UTC' ) < time() ) {
			return $wrong;
		}
		$wpdb->delete( Followers::table( 'follower_tokens' ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time code.
		self::add_key( $f->id, $pem, $request->get_param( 'device' ) );
		return self::answer( $f );
	}

	/**
	 * Forget this device (unfollow in the app). Someone who only follows through
	 * the app (no email) and leaves on their last device goes from the list too:
	 * nothing could bring them back to that entry.
	 */
	public static function forget() {
		$f = self::is_signed() ? self::signed_follower() : false;
		if ( ! $f ) {
			return rest_ensure_response( array( 'status' => 'none' ) );
		}
		if ( 'declined' === $f->status ) {
			// Leaving does not undo a decline: the entry and key stay until the
			// six months are over, so the same phone cannot ask again at once.
			return self::answer( $f );
		}
		global $wpdb;
		$table = Followers::table( 'follower_keys' );
		$wpdb->delete( $table, array( 'id' => (int) $f->key_row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE follower_id = %d', $table, $f->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, rare write path.
		if ( 'app' === $f->source && 0 === $left ) {
			Followers::delete( $f->id );
		}
		return rest_ensure_response( array( 'status' => 'none' ) );
	}
}
