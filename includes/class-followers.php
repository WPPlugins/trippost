<?php
/**
 * Followers: people who may read followers-only posts.
 *
 * No WordPress accounts and no passwords. A follower signs in with a link by
 * email; the browser then keeps a random cookie. The database holds nothing
 * an intruder could use on its own:
 * - email addresses only as an HMAC (keyed with the salts in wp-config.php),
 *   readable only while a request waits for approval;
 * - login links, sessions and invite links only as a SHA-256 hash (an invite
 *   also keeps a random seed: with the salt from wp-config.php it rebuilds the link);
 * - app devices only as the public half of a key (see Follow_App).
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Followers {

	const DB_VERSION        = '5';
	const DB_OPTION         = 'trippost_followers_db';
	const MAIL_OPTION       = 'trippost_follow_mail';
	const OPEN_OPTION       = 'trippost_follow_open'; // Anyone may ask (else: invite links only).
	const COOKIE            = 'trippost_follower';
	const SESSION_DAYS      = 90;
	const LOGIN_MINUTES     = 15;
	const WELCOME_DAYS      = 7;
	const MAX_PER_HOUR      = 5;
	const MAX_INVITE_PER_HR = 20;
	const DECLINE_DAYS      = 182; // A declined person may ask again after about six months.

	/** @var object|false|null Current follower (memoised per request). */
	private static $current = null;

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/* ---------- Tables ---------- */

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'trippost_' . $name;
	}

	/** Tables exist (any version; the key table comes with version 2). */
	public static function installed() {
		return (int) get_option( self::DB_OPTION, 0 ) >= 1;
	}

	public static function maybe_install() {
		if ( get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$f       = self::table( 'followers' );
		$t       = self::table( 'follower_tokens' );
		$i       = self::table( 'invites' );
		$k       = self::table( 'follower_keys' );
		$a       = self::table( 'admin_keys' );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE $f (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(100) NOT NULL DEFAULT '',
				note text NULL,
				status varchar(10) NOT NULL DEFAULT 'pending',
				source varchar(10) NOT NULL DEFAULT 'web',
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				email_hmac char(64) NOT NULL DEFAULT '',
				email_pending varchar(190) NULL,
				created datetime NOT NULL,
				approved datetime NULL,
				declined datetime NULL,
				last_seen datetime NULL,
				PRIMARY KEY  (id),
				KEY email_hmac (email_hmac),
				KEY status (status)
			) $charset;
			CREATE TABLE $t (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				follower_id bigint(20) unsigned NOT NULL,
				kind varchar(10) NOT NULL,
				token_hash char(64) NOT NULL,
				expires datetime NOT NULL,
				last_seen datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token_hash (token_hash),
				KEY follower_id (follower_id)
			) $charset;
			CREATE TABLE $i (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				label varchar(100) NOT NULL DEFAULT '',
				token_hash char(64) NOT NULL,
				seed char(32) NOT NULL DEFAULT '',
				expires datetime NOT NULL,
				uses_left int(11) NOT NULL DEFAULT 1,
				used int(11) NOT NULL DEFAULT 0,
				created datetime NOT NULL,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY token_hash (token_hash)
			) $charset;
			CREATE TABLE $k (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				follower_id bigint(20) unsigned NOT NULL,
				key_id char(32) NOT NULL,
				public_key text NOT NULL,
				device varchar(50) NOT NULL DEFAULT '',
				created datetime NOT NULL,
				last_seen datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY key_id (key_id),
				KEY follower_id (follower_id)
			) $charset;
			CREATE TABLE $a (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				key_id char(32) NOT NULL,
				public_key text NOT NULL,
				device varchar(50) NOT NULL DEFAULT '',
				created datetime NOT NULL,
				last_seen datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY key_id (key_id),
				KEY user_id (user_id)
			) $charset;"
		);
		update_option( self::DB_OPTION, self::DB_VERSION );
	}

	/* ---------- Helpers ---------- */

	public static function email_hmac( $email ) {
		return hash_hmac( 'sha256', strtolower( trim( (string) $email ) ), wp_salt( 'auth' ) . '|trippost-email' );
	}

	/** A new random token and its hash: [ token, hash ]. */
	public static function new_token() {
		$token = bin2hex( random_bytes( 32 ) );
		return array( $token, hash( 'sha256', $token ) );
	}

	public static function hash_token( $token ) {
		return preg_match( '/^[a-f0-9]{64}$/', (string) $token ) ? hash( 'sha256', $token ) : '';
	}

	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	public static function later( $seconds ) {
		return gmdate( 'Y-m-d H:i:s', time() + $seconds );
	}

	/**
	 * Simple rate limit. True when the limit is reached.
	 *
	 * @param string $what   Action name.
	 * @param string $who    IP address, email HMAC, ...
	 * @param int    $max    Allowed per hour.
	 */
	public static function limited( $what, $who, $max ) {
		$key   = 'trippost_rl_' . md5( $what . '|' . $who );
		$count = (int) get_transient( $key );
		if ( $count >= $max ) {
			return true;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return false;
	}

	public static function ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	public static function mail_on_request() {
		return (bool) get_option( self::MAIL_OPTION, true );
	}

	/** May anyone ask to follow? When off, only people with an invite link can follow. */
	public static function open_requests() {
		return (bool) get_option( self::OPEN_OPTION, true );
	}

	/* ---------- Reading ---------- */

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table( 'followers' ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, single row.
	}

	public static function by_email( $email ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email_hmac = %s ORDER BY id DESC LIMIT 1', self::table( 'followers' ), self::email_hmac( $email ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * Followers with a status, newest first.
	 *
	 * @param string $status pending | approved | declined | revoked.
	 */
	public static function all( $status ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY id DESC', self::table( 'followers' ), $status ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, admin screen.
	}

	public static function count( $status ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', self::table( 'followers' ), $status ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, admin menu badge.
	}

	/** The signed-in follower of this browser or app, or false. */
	public static function current() {
		if ( null !== self::$current ) {
			return self::$current;
		}
		self::$current = false;
		if ( Follow_App::is_signed() ) {
			// An app request: its signature decides, never a cookie.
			$f             = Follow_App::signed_follower();
			self::$current = ( $f && 'approved' === $f->status ) ? $f : false;
			return self::$current;
		}
		$hash          = isset( $_COOKIE[ self::COOKIE ] ) ? self::hash_token( sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) ) : '';
		if ( ! $hash || ! self::installed() ) {
			return false;
		}
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, once per request.
			$wpdb->prepare(
				"SELECT f.*, t.id AS token_id, t.last_seen AS token_seen FROM %i t JOIN %i f ON f.id = t.follower_id WHERE t.token_hash = %s AND t.kind = 'session' AND t.expires > %s AND f.status = 'approved'",
				self::table( 'follower_tokens' ),
				self::table( 'followers' ),
				$hash,
				self::now()
			)
		);
		if ( ! $row ) {
			return false;
		}
		// Remember "last seen" at most once a day.
		if ( ! $row->token_seen || strtotime( $row->token_seen ) < time() - DAY_IN_SECONDS ) {
			$wpdb->update( self::table( 'follower_tokens' ), array( 'last_seen' => self::now() ), array( 'id' => $row->token_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$wpdb->update( self::table( 'followers' ), array( 'last_seen' => self::now() ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		}
		self::$current = $row;
		return $row;
	}

	/* ---------- Writing ---------- */

	/**
	 * A visitor asks to follow. Always ends quietly: the visitor sees the same
	 * message whether the address is new, waiting, approved or revoked.
	 *
	 * @return bool False when rate-limited.
	 */
	public static function request( $name, $email, $note, $post_id ) {
		if ( self::limited( 'request', self::ip(), self::MAX_PER_HOUR ) || self::limited( 'request', self::email_hmac( $email ), self::MAX_PER_HOUR ) ) {
			return false;
		}
		$existing = self::by_email( $email );
		if ( $existing && 'declined' === $existing->status && self::decline_over( $existing ) ) {
			// Declined long enough ago: this is a new request.
			self::delete( $existing->id );
			$existing = null;
		}
		if ( $existing ) {
			if ( 'approved' === $existing->status ) {
				self::send_login( $existing, $email, self::LOGIN_MINUTES * MINUTE_IN_SECONDS, $post_id );
			}
			return true; // Pending, declined or revoked: nothing to do, and no mail to the blogger.
		}
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			self::table( 'followers' ),
			array(
				'name'          => $name,
				'note'          => $note,
				'status'        => 'pending',
				'source'        => 'web',
				'post_id'       => (int) $post_id,
				'email_hmac'    => self::email_hmac( $email ),
				'email_pending' => $email,
				'created'       => self::now(),
			)
		);
		if ( self::mail_on_request() ) {
			self::mail_owner( $name, $note, $post_id );
		}
		/**
		 * Fires when someone asks to follow (website or app).
		 *
		 * @param string $name     Name the visitor gave.
		 * @param bool   $from_app Asked in the Trippost app.
		 */
		do_action( 'trippost_follow_requested', $name, false );
		return true;
	}

	public static function approve( $id ) {
		$f = self::get( $id );
		if ( ! $f || 'pending' !== $f->status ) {
			return false;
		}
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			self::table( 'followers' ),
			array(
				'status'        => 'approved',
				'approved'      => self::now(),
				'email_pending' => null,
			),
			array( 'id' => $f->id )
		);
		if ( $f->email_pending ) {
			self::send_login( $f, $f->email_pending, self::WELCOME_DAYS * DAY_IN_SECONDS, $f->post_id, true );
		}
		/**
		 * Fires when the site owner approves a follow request.
		 *
		 * @param int $follower_id Follower id.
		 */
		do_action( 'trippost_follower_approved', (int) $f->id );
		return true;
	}

	/**
	 * Decline a request. The entry stays as "declined" with only the name and a
	 * fingerprint of the email address, so the same person cannot keep asking.
	 * After DECLINE_DAYS it is removed and they may ask again.
	 */
	public static function decline( $id ) {
		self::maybe_install();
		$f = self::get( $id );
		if ( ! $f || 'pending' !== $f->status ) {
			return false;
		}
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			self::table( 'followers' ),
			array(
				'status'        => 'declined',
				'declined'      => self::now(),
				'email_pending' => null,
			),
			array( 'id' => $f->id )
		);
		$wpdb->delete( self::table( 'follower_tokens' ), array( 'follower_id' => (int) $f->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		return true;
	}

	/** Undo a decline: the request waits again. */
	public static function undecline( $id ) {
		global $wpdb;
		return (bool) $wpdb->update( self::table( 'followers' ), array( 'status' => 'pending', 'declined' => null ), array( 'id' => (int) $id, 'status' => 'declined' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/** Has a declined entry waited long enough to ask again? */
	public static function decline_over( $f ) {
		$at = isset( $f->declined ) ? strtotime( $f->declined . ' UTC' ) : 0;
		return ! $at || $at < time() - self::DECLINE_DAYS * DAY_IN_SECONDS;
	}

	/** Date (GMT) from which a declined person may ask again. */
	public static function decline_until( $f ) {
		$at = isset( $f->declined ) ? strtotime( $f->declined . ' UTC' ) : time();
		return gmdate( 'Y-m-d H:i:s', $at + self::DECLINE_DAYS * DAY_IN_SECONDS );
	}

	/** Stop a follower: all sessions end at once. */
	public static function revoke( $id ) {
		global $wpdb;
		$wpdb->update( self::table( 'followers' ), array( 'status' => 'revoked' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->delete( self::table( 'follower_tokens' ), array( 'follower_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		return true;
	}

	public static function restore( $id ) {
		global $wpdb;
		return (bool) $wpdb->update( self::table( 'followers' ), array( 'status' => 'approved' ), array( 'id' => (int) $id, 'status' => 'revoked' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}

	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( self::table( 'follower_tokens' ), array( 'follower_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		if ( (int) get_option( self::DB_OPTION, 0 ) >= 2 ) {
			$wpdb->delete( self::table( 'follower_keys' ), array( 'follower_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		}
		return (bool) $wpdb->delete( self::table( 'followers' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/** "Send me a link": quiet for unknown addresses. */
	public static function request_link( $email, $post_id ) {
		if ( self::limited( 'link', self::ip(), self::MAX_PER_HOUR ) || self::limited( 'link', self::email_hmac( $email ), self::MAX_PER_HOUR ) ) {
			return false;
		}
		$f = self::by_email( $email );
		if ( $f && 'approved' === $f->status ) {
			self::send_login( $f, $email, self::LOGIN_MINUTES * MINUTE_IN_SECONDS, $post_id );
		}
		return true;
	}

	/** Create a one-time login link and mail it. */
	private static function send_login( $f, $email, $ttl, $post_id, $welcome = false ) {
		global $wpdb;
		list( $token, $hash ) = self::new_token();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			self::table( 'follower_tokens' ),
			array(
				'follower_id' => (int) $f->id,
				'kind'        => 'login',
				'token_hash'  => $hash,
				'expires'     => self::later( $ttl ),
			)
		);
		$args = array( 'trippost_login' => $token );
		if ( $post_id ) {
			$args['to'] = (int) $post_id;
		}
		$link = add_query_arg( $args, home_url( '/' ) );
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		if ( $welcome ) {
			/* translators: %s: site name */
			$subject = sprintf( __( 'You can now follow %s', 'trippost' ), $site );
			/* translators: 1: name, 2: site name, 3: link, 4: days */
			$body = sprintf( __( "Hi %1\$s,\n\nYou can now read the posts for followers on %2\$s.\n\nOpen this link to sign in on this device:\n%3\$s\n\nThe link works once and for %4\$d days. Later you can always ask for a new link on any post for followers.", 'trippost' ), $f->name, $site, $link, self::WELCOME_DAYS );
		} else {
			/* translators: %s: site name */
			$subject = sprintf( __( 'Your link for %s', 'trippost' ), $site );
			/* translators: 1: name, 2: site name, 3: link, 4: minutes */
			$body = sprintf( __( "Hi %1\$s,\n\nOpen this link to read the posts for followers on %2\$s:\n%3\$s\n\nThe link works once and for %4\$d minutes. Did you not ask for it? Then you can ignore this email.", 'trippost' ), $f->name, $site, $link, self::LOGIN_MINUTES );
		}
		wp_mail( $email, $subject, $body );
	}

	public static function mail_owner( $name, $note, $post_id, $from_app = false ) {
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: 1: site name, 2: name */
		$subject = sprintf( __( '[%1$s] %2$s would like to follow you', 'trippost' ), $site, $name );
		$lines   = array(
			/* translators: %s: name */
			sprintf( __( '%s asks to read your posts for followers.', 'trippost' ), $name ),
		);
		if ( $from_app ) {
			$lines[] = __( 'Asked in the Trippost app.', 'trippost' );
		}
		if ( $note ) {
			/* translators: %s: message from the visitor */
			$lines[] = sprintf( __( 'Message: %s', 'trippost' ), $note );
		}
		if ( $post_id ) {
			/* translators: %s: post title */
			$lines[] = sprintf( __( 'Asked on: %s', 'trippost' ), get_the_title( $post_id ) );
		}
		/* translators: %s: link to the admin screen */
		$lines[] = sprintf( __( 'Approve or decline: %s', 'trippost' ), Followers_Admin::url() );
		wp_mail( get_option( 'admin_email' ), $subject, implode( "\n\n", $lines ) );
	}

	/**
	 * Use a login link: start a session in this browser.
	 *
	 * @return object|false The follower.
	 */
	public static function use_login( $token ) {
		$hash = self::hash_token( $token );
		if ( ! $hash || ! self::installed() ) {
			return false;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE token_hash = %s AND kind = 'login'", self::table( 'follower_tokens' ), $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		if ( ! $row ) {
			return false;
		}
		$wpdb->delete( self::table( 'follower_tokens' ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time link.
		if ( strtotime( $row->expires . ' UTC' ) < time() ) {
			return false;
		}
		$f = self::get( $row->follower_id );
		if ( ! $f || 'approved' !== $f->status ) {
			return false;
		}
		list( $session, $shash ) = self::new_token();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			self::table( 'follower_tokens' ),
			array(
				'follower_id' => (int) $f->id,
				'kind'        => 'session',
				'token_hash'  => $shash,
				'expires'     => self::later( self::SESSION_DAYS * DAY_IN_SECONDS ),
				'last_seen'   => self::now(),
			)
		);
		$wpdb->update( self::table( 'followers' ), array( 'last_seen' => self::now() ), array( 'id' => $f->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		self::set_cookie( $session, time() + self::SESSION_DAYS * DAY_IN_SECONDS );
		self::$current = null;
		return $f;
	}

	public static function sign_out() {
		$hash = isset( $_COOKIE[ self::COOKIE ] ) ? self::hash_token( sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) ) : '';
		if ( $hash && self::installed() ) {
			global $wpdb;
			$wpdb->delete( self::table( 'follower_tokens' ), array( 'token_hash' => $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		}
		self::set_cookie( '', time() - YEAR_IN_SECONDS );
		self::$current = false;
	}

	private static function set_cookie( $value, $expires ) {
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/** Remove expired login links and sessions. */
	public static function cleanup() {
		if ( ! self::installed() ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires < %s', self::table( 'follower_tokens' ), self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, housekeeping.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires < %s OR uses_left < 1', self::table( 'invites' ), gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, housekeeping.
		if ( (int) get_option( self::DB_OPTION, 0 ) >= 3 ) {
			// Declined long ago: forget them; they may ask again.
			$old = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'declined' AND declined < %s", self::table( 'followers' ), gmdate( 'Y-m-d H:i:s', time() - self::DECLINE_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, housekeeping.
			foreach ( $old as $id ) {
				self::delete( (int) $id );
			}
		}
	}

	/* ---------- Invites ---------- */

	/**
	 * Invite token from its seed and the site's secret salt (in wp-config.php,
	 * not in the database). So the link can be shown again, while a copy of
	 * the database alone still does not reveal it.
	 */
	private static function invite_token( $seed ) {
		return hash_hmac( 'sha256', 'trippost-invite|' . $seed, wp_salt( 'auth' ) );
	}

	/** @return string The invite link; only its hash and seed are stored. */
	public static function create_invite( $label, $days, $uses ) {
		global $wpdb;
		$seed  = bin2hex( random_bytes( 16 ) );
		$token = self::invite_token( $seed );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			self::table( 'invites' ),
			array(
				'label'      => $label,
				'token_hash' => hash( 'sha256', $token ),
				'seed'       => $seed,
				'expires'    => self::later( max( 1, min( 90, (int) $days ) ) * DAY_IN_SECONDS ),
				'uses_left'  => max( 1, min( 100, (int) $uses ) ),
				'created'    => self::now(),
				'created_by' => get_current_user_id(),
			)
		);
		return add_query_arg( 'trippost_invite', $token, home_url( '/' ) );
	}

	/** The link of an invite row again, or '' (made before 0.9.8, or the salts changed). */
	public static function invite_link( $row ) {
		if ( empty( $row->seed ) ) {
			return '';
		}
		$token = self::invite_token( $row->seed );
		if ( ! hash_equals( (string) $row->token_hash, hash( 'sha256', $token ) ) ) {
			return '';
		}
		return add_query_arg( 'trippost_invite', $token, home_url( '/' ) );
	}

	public static function invites() {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', self::table( 'invites' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, admin screen.
	}

	public static function delete_invite( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::table( 'invites' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/** A valid invite for this token, or null. */
	public static function invite( $token ) {
		$hash = self::hash_token( $token );
		if ( ! $hash || ! self::installed() ) {
			return null;
		}
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s AND expires > %s AND uses_left > 0', self::table( 'invites' ), $hash, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}

	/**
	 * Accept an invite: approved at once, a login link goes to the address
	 * (which also proves the address is theirs).
	 *
	 * @return bool False when the invite is not valid or rate-limited.
	 */
	public static function accept_invite( $token, $name, $email ) {
		if ( self::limited( 'invite', self::ip(), self::MAX_INVITE_PER_HR ) ) {
			return false;
		}
		$inv = self::invite( $token );
		if ( ! $inv ) {
			return false;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET uses_left = uses_left - 1, used = used + 1 WHERE id = %d AND uses_left > 0', self::table( 'invites' ), $inv->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.

		$f = self::by_email( $email );
		if ( $f && 'revoked' === $f->status ) {
			return true; // Stopped by the blogger: an invite does not undo that.
		}
		if ( $f ) {
			if ( 'pending' === $f->status || 'declined' === $f->status ) {
				// An invite is the blogger's own choice: it also lifts a decline.
				$wpdb->update( self::table( 'followers' ), array( 'status' => 'approved', 'approved' => self::now(), 'declined' => null, 'email_pending' => null, 'source' => 'invite' ), array( 'id' => $f->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			}
		} else {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
				self::table( 'followers' ),
				array(
					'name'       => $name,
					'note'       => $inv->label,
					'status'     => 'approved',
					'source'     => 'invite',
					'email_hmac' => self::email_hmac( $email ),
					'created'    => self::now(),
					'approved'   => self::now(),
				)
			);
		}
		$f = self::by_email( $email );
		self::send_login( $f, $email, self::WELCOME_DAYS * DAY_IN_SECONDS, 0, true );
		return true;
	}

	/* ---------- Privacy tools ---------- */

	public static function register_exporter( $exporters ) {
		$exporters['trippost-followers'] = array(
			'exporter_friendly_name' => __( 'Trippost followers', 'trippost' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['trippost-followers'] = array(
			'eraser_friendly_name' => __( 'Trippost followers', 'trippost' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	public static function export( $email ) {
		$f    = self::installed() ? self::by_email( $email ) : null;
		$data = array();
		if ( $f ) {
			$data[] = array(
				'group_id'    => 'trippost-followers',
				'group_label' => __( 'Trippost followers', 'trippost' ),
				'item_id'     => 'trippost-follower-' . $f->id,
				'data'        => array(
					array(
						'name'  => __( 'Name', 'trippost' ),
						'value' => $f->name,
					),
					array(
						'name'  => __( 'Status', 'trippost' ),
						'value' => $f->status,
					),
					array(
						'name'  => __( 'Message', 'trippost' ),
						'value' => (string) $f->note,
					),
					array(
						'name'  => __( 'Since', 'trippost' ),
						'value' => $f->created,
					),
					array(
						'name'  => __( 'Last seen', 'trippost' ),
						'value' => (string) $f->last_seen,
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	public static function erase( $email ) {
		$f = self::installed() ? self::by_email( $email ) : null;
		if ( $f ) {
			self::delete( $f->id );
		}
		return array(
			'items_removed'  => (bool) $f,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
