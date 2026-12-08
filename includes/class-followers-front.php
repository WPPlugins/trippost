<?php
/**
 * Followers on the site: the teaser with "Follow to read", the forms, and the
 * small pages for a login link and an invite link.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Followers_Front {

	public static function init() {
		foreach ( array( 'trippost_follow', 'trippost_follow_link', 'trippost_follow_login', 'trippost_follow_invite', 'trippost_follow_out' ) as $action ) {
			add_action( 'admin_post_nopriv_' . $action, array( __CLASS__, 'handle' ) );
			add_action( 'admin_post_' . $action, array( __CLASS__, 'handle' ) );
		}
		add_action( 'template_redirect', array( __CLASS__, 'pages' ), 0 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_style' ) );
	}

	public static function register_style() {
		wp_register_style( 'trippost-followers', TRIPPOST_URL . 'assets/css/followers.css', array(), TRIPPOST_VERSION );
	}

	private static function style() {
		if ( ! wp_style_is( 'trippost-followers', 'registered' ) ) {
			self::register_style();
		}
		wp_enqueue_style( 'trippost-followers' );
	}

	private static function site() {
		return get_bloginfo( 'name' );
	}

	/** Message after a form, from ?trippost_msg=. */
	private static function message() {
		$msg = isset( $_GET['trippost_msg'] ) ? sanitize_key( $_GET['trippost_msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a fixed message to show.
		$all = array(
			'requested' => __( 'Thank you! Your request has been sent. If it is approved, you get an email with a link.', 'trippost' ),
			'link'      => __( 'If this address belongs to a follower, a link is on its way. Check your inbox (and spam folder).', 'trippost' ),
			'invited'   => __( 'Done! Check your inbox for the link to start reading.', 'trippost' ),
			'busy'      => __( 'Too many attempts. Please try again in an hour.', 'trippost' ),
			'invalid'   => __( 'Please fill in your name, a valid email address and how you know us.', 'trippost' ),
			'closed'    => __( 'Following is by invitation only. Ask for an invite link.', 'trippost' ),
			'expired'   => __( 'This link has expired or was already used. Ask for a new one below.', 'trippost' ),
			'out'       => __( 'You are signed out on this device.', 'trippost' ),
		);
		return isset( $all[ $msg ] ) ? array( $msg, $all[ $msg ] ) : null;
	}

	private static function notice() {
		$m = self::message();
		if ( ! $m ) {
			return '';
		}
		$bad = in_array( $m[0], array( 'busy', 'invalid', 'expired' ), true );
		return '<p class="tp-f-notice' . ( $bad ? ' is-error' : '' ) . '" role="status">' . esc_html( $m[1] ) . '</p>';
	}

	private static function form_open( $action, $post_id ) {
		return '<form class="tp-f-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">'
			. '<input type="hidden" name="post_id" value="' . (int) $post_id . '">'
			. wp_nonce_field( $action, '_tpnonce', false, false )
			// Honeypot: people do not see it, simple bots fill it in.
			. '<p class="tp-f-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></p>';
	}

	private static function field( $name, $label, $type = 'text', $required = true, $auto = '' ) {
		$id = 'tp-f-' . $name . '-' . wp_rand( 100, 999999 );
		if ( 'textarea' === $type ) {
			$input = '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="3" maxlength="500"' . ( $required ? ' required' : '' ) . '></textarea>';
		} else {
			$input = '<input id="' . esc_attr( $id ) . '" type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" maxlength="' . ( 'email' === $type ? 190 : 100 ) . '"' . ( $required ? ' required' : '' ) . ( $auto ? ' autocomplete="' . esc_attr( $auto ) . '"' : '' ) . '>';
		}
		return '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . $input . '</p>';
	}

	/** What a visitor who is not a follower sees instead of the post. */
	public static function teaser( $post ) {
		$post = get_post( $post );
		$link = get_permalink( $post );
		if ( is_feed() ) {
			return '<p>' . esc_html__( 'This post is for followers.', 'trippost' ) . ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Read it on the site', 'trippost' ) . '</a></p>';
		}
		self::style();
		$month = wp_date( 'F Y', get_post_time( 'U', true, $post ) );

		// In lists (home, archives, search): short.
		if ( ! is_singular() || get_queried_object_id() !== $post->ID ) {
			return '<div class="trippost-teaser is-short"><p><span class="tp-f-lock" aria-hidden="true">🔒</span> '
				. esc_html__( 'For followers', 'trippost' ) . ' · ' . esc_html( $month )
				. ' · <a href="' . esc_url( $link ) . '">' . esc_html__( 'Follow to read', 'trippost' ) . '</a></p></div>';
		}

		$html  = '<div class="trippost-teaser" id="follow">';
		$html .= '<p class="tp-f-month">' . esc_html( $month ) . '</p>';
		$html .= '<h2 class="tp-f-title"><span aria-hidden="true">🔒</span> ' . esc_html__( 'This post is for followers', 'trippost' ) . '</h2>';
		/* translators: %s: site name */
		$html .= '<p>' . esc_html( sprintf( __( 'Ask to follow %s. Once your request is approved you can read all posts for followers.', 'trippost' ), self::site() ) ) . '</p>';
		$html .= self::notice();
		$sent  = self::message();
		$sent  = $sent && in_array( $sent[0], array( 'requested', 'link' ), true );

		if ( Followers::open_requests() ) {
			$html .= '<details class="tp-f-box"' . ( $sent ? '' : ' open' ) . '><summary>' . esc_html__( 'Follow to read', 'trippost' ) . '</summary>';
			$html .= self::form_open( 'trippost_follow', $post->ID );
			$html .= self::field( 'name', __( 'Your name', 'trippost' ), 'text', true, 'name' );
			$html .= self::field( 'email', __( 'Your email', 'trippost' ), 'email', true, 'email' );
			$html .= self::field( 'note', __( 'How do you know us?', 'trippost' ), 'textarea', true );
			$html .= '<p><button type="submit" class="tp-f-button">' . esc_html__( 'Ask to follow', 'trippost' ) . '</button></p>';
			$html .= '<p class="tp-f-small">' . esc_html__( 'Your email address is only used to send you a link to sign in. You do not need a password.', 'trippost' ) . '</p>';
			$html .= '</form></details>';
		} else {
			$html .= '<p class="tp-f-small">' . esc_html__( 'Following is by invitation only. Ask for an invite link.', 'trippost' ) . '</p>';
		}

		$html .= '<details class="tp-f-box"><summary>' . esc_html__( 'Already a follower? Send me a link', 'trippost' ) . '</summary>';
		$html .= self::form_open( 'trippost_follow_link', $post->ID );
		$html .= self::field( 'email', __( 'Your email', 'trippost' ), 'email', true, 'email' );
		$html .= '<p><button type="submit" class="tp-f-button">' . esc_html__( 'Send me a link', 'trippost' ) . '</button></p>';
		$html .= '</form></details>';
		$html .= '</div>';
		return $html;
	}

	/** Small line above a followers-only post for a signed-in follower. */
	public static function follower_note( $post ) {
		$f = Followers::current();
		self::style();
		$html = '<p class="trippost-follower-note"><span aria-hidden="true">🔒</span> ' . esc_html__( 'For followers', 'trippost' );
		if ( $f ) {
			/* translators: %s: follower name */
			$html .= ' · ' . esc_html( sprintf( __( 'Signed in as %s', 'trippost' ), $f->name ) );
			$html .= ' · <a href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'trippost_follow_out', 'post_id' => $post->ID ), admin_url( 'admin-post.php' ) ), 'trippost_follow_out', '_tpnonce' ) ) . '">' . esc_html__( 'Sign out', 'trippost' ) . '</a>';
		}
		return $html . '</p>';
	}

	/* ---------- Form handlers (admin-post.php) ---------- */

	private static function back( $post_id, $msg, $anchor = '#follow' ) {
		$url = $post_id && get_post( $post_id ) ? get_permalink( $post_id ) : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'trippost_msg', $msg, $url ) . $anchor );
		exit;
	}

	public static function handle() {
		Followers::maybe_install();
		$action  = isset( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked per action below.
		$post_id = isset( $_REQUEST['post_id'] ) ? absint( $_REQUEST['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked per action below.

		// Login link and invite: the secret token in the form proves the request.
		if ( 'trippost_follow_login' === $action ) {
			$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the one-time token is the proof.
			$f     = Followers::use_login( $token );
			if ( ! $f ) {
				self::back( $post_id, 'expired' );
			}
			$url = $post_id && get_post( $post_id ) ? get_permalink( $post_id ) : home_url( '/' );
			wp_safe_redirect( $url );
			exit;
		}

		if ( 'trippost_follow_invite' === $action ) {
			$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the invite token is the proof.
			$name  = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the invite token is the proof.
			$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the invite token is the proof.
			$back  = add_query_arg( 'trippost_invite', $token, home_url( '/' ) );
			if ( ! empty( $_POST['website'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- honeypot.
				wp_safe_redirect( add_query_arg( 'trippost_msg', 'invited', $back ) );
				exit;
			}
			if ( '' === $name || ! is_email( $email ) ) {
				wp_safe_redirect( add_query_arg( 'trippost_msg', 'invalid', $back ) );
				exit;
			}
			$ok = Followers::accept_invite( $token, mb_substr( $name, 0, 100 ), $email );
			wp_safe_redirect( add_query_arg( 'trippost_msg', $ok ? 'invited' : 'expired', $back ) );
			exit;
		}

		if ( ! isset( $_REQUEST['_tpnonce'] ) || ! wp_verify_nonce( sanitize_key( $_REQUEST['_tpnonce'] ), $action ) ) {
			self::back( $post_id, 'expired' );
		}

		if ( 'trippost_follow_out' === $action ) {
			Followers::sign_out();
			self::back( $post_id, 'out' );
		}

		// Bots that fill the hidden field get the normal answer and nothing happens.
		if ( ! empty( $_POST['website'] ) ) {
			self::back( $post_id, 'trippost_follow' === $action ? 'requested' : 'link' );
		}
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( ! is_email( $email ) ) {
			self::back( $post_id, 'invalid' );
		}

		if ( 'trippost_follow' === $action ) {
			$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
			$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
			if ( ! Followers::open_requests() ) {
				self::back( $post_id, 'closed' );
			}
			if ( '' === $name || '' === trim( $note ) ) {
				self::back( $post_id, 'invalid' );
			}
			$ok = Followers::request( mb_substr( $name, 0, 100 ), $email, mb_substr( $note, 0, 500 ), $post_id );
			self::back( $post_id, $ok ? 'requested' : 'busy' );
		}

		if ( 'trippost_follow_link' === $action ) {
			$ok = Followers::request_link( $email, $post_id );
			self::back( $post_id, $ok ? 'link' : 'busy' );
		}

		self::back( $post_id, 'expired' );
	}

	/* ---------- Pages for ?trippost_login= and ?trippost_invite= ---------- */

	public static function pages() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- these links carry their own secret token.
		if ( isset( $_GET['trippost_login'] ) ) {
			$token = sanitize_text_field( wp_unslash( $_GET['trippost_login'] ) );
			$to    = isset( $_GET['to'] ) ? absint( $_GET['to'] ) : 0;
			// A button instead of signing in right away: mail scanners that open
			// links would otherwise use up the one-time link.
			$body  = '<p>' . esc_html__( 'Click the button to start reading on this device.', 'trippost' ) . '</p>';
			$body .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="trippost_follow_login">'
				. '<input type="hidden" name="token" value="' . esc_attr( $token ) . '">'
				. '<input type="hidden" name="post_id" value="' . (int) $to . '">'
				. '<p><button type="submit" class="tp-f-button">' . esc_html__( 'Continue', 'trippost' ) . '</button></p></form>';
			/* translators: %s: site name */
			self::page( sprintf( __( 'Sign in to %s', 'trippost' ), self::site() ), $body );
		}
		if ( isset( $_GET['trippost_invite'] ) ) {
			$token = sanitize_text_field( wp_unslash( $_GET['trippost_invite'] ) );
			$inv   = Followers::invite( $token );
			$msg   = self::message();
			if ( $msg && 'invited' === $msg[0] ) {
				$body = self::notice();
			} elseif ( ! $inv ) {
				$body = '<p class="tp-f-notice is-error">' . esc_html__( 'This invite link has expired or has been used up. Ask for a new one.', 'trippost' ) . '</p>';
			} else {
				/* translators: %s: site name */
				$body  = '<p>' . esc_html( sprintf( __( 'You are invited to follow %s and read the posts for followers.', 'trippost' ), self::site() ) ) . '</p>';
				$body .= self::notice();
				// The Trippost app opens trippost://invite links; elsewhere follow on the site.
				$app   = 'trippost://invite?' . http_build_query(
					array(
						'site'  => home_url( '/' ),
						'token' => $token,
					)
				);
				$body .= '<p><a class="tp-f-button" href="' . esc_url( $app, array( 'trippost' ) ) . '">' . esc_html__( 'Open in the Trippost app', 'trippost' ) . '</a></p>'
					. '<p class="tp-f-small">' . esc_html__( 'Or follow here on the website:', 'trippost' ) . '</p>';
				$body .= '<form class="tp-f-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
					. '<input type="hidden" name="action" value="trippost_follow_invite">'
					. '<input type="hidden" name="token" value="' . esc_attr( $token ) . '">'
					. '<p class="tp-f-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></p>'
					. self::field( 'name', __( 'Your name', 'trippost' ), 'text', true, 'name' )
					. self::field( 'email', __( 'Your email', 'trippost' ), 'email', true, 'email' )
					. '<p><button type="submit" class="tp-f-button">' . esc_html__( 'Follow', 'trippost' ) . '</button></p>'
					. '<p class="tp-f-small">' . esc_html__( 'You get an email with a link to sign in. You do not need a password.', 'trippost' ) . '</p></form>';
			}
			/* translators: %s: site name */
			self::page( sprintf( __( 'Follow %s', 'trippost' ), self::site() ), $body );
		}
		// phpcs:enable
	}

	/** A small page inside the theme. */
	private static function page( $title, $body ) {
		Visibility::no_cache();
		nocache_headers();
		header( 'X-Robots-Tag: noindex' );
		self::style();
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		add_filter( 'pre_get_document_title', static fn() => $title );
		$html = '<div class="trippost-page"><div class="trippost-teaser"><h1 class="tp-f-title">' . esc_html( $title ) . '</h1>' . $body . '</div></div>';
		// trippost:// opens the app (invite links).
		$protocols = array_merge( wp_allowed_protocols(), array( 'trippost' ) );

		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			// Block themes have no header.php: a plain page with the site's styles.
			?><!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="<?php bloginfo( 'charset' ); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><?php wp_head(); ?></head>
<body <?php body_class( 'trippost-follow-page' ); ?>>
<p class="trippost-page"><a href="<?php echo esc_url( home_url( '/' ) ); ?>">&larr; <?php echo esc_html( self::site() ); ?></a></p>
<?php echo wp_kses( $html, Kses::form(), $protocols ); ?>
<?php wp_footer(); ?>
</body>
</html>
			<?php
		} else {
			get_header();
			echo wp_kses( $html, Kses::form(), $protocols );
			get_footer();
		}
		exit;
	}
}
