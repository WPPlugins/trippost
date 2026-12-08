<?php
/**
 * Users > Followers: approve requests, manage followers and invite links.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Followers_Admin {

	const SLUG = 'trippost-followers';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 ); // After the Trippost menu exists.
		add_action( 'admin_post_trippost_followers', array( __CLASS__, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'css' ) );
	}

	public static function url( $tab = '' ) {
		return add_query_arg( array_filter( array( 'page' => self::SLUG, 'tab' => $tab ) ), admin_url( 'admin.php' ) );
	}

	public static function menu() {
		$pending = Followers::count( 'pending' );
		$label   = __( 'Followers', 'trippost' );
		if ( $pending ) {
			$label .= ' <span class="awaiting-mod">' . (int) $pending . '</span>';
		}
		add_submenu_page( 'trippost', __( 'Followers', 'trippost' ), $label, 'manage_options', self::SLUG, array( __CLASS__, 'page' ), 3 );
	}

	public static function css( $hook ) {
		if ( 'trippost_page_' . self::SLUG === $hook ) {
			wp_enqueue_style( 'trippost-admin', TRIPPOST_URL . 'assets/css/admin.css', array(), TRIPPOST_VERSION );
			// Ask before a destructive button submits its form.
			wp_register_script( 'trippost-followers-admin', false, array(), TRIPPOST_VERSION, true );
			wp_enqueue_script( 'trippost-followers-admin' );
			wp_add_inline_script(
				'trippost-followers-admin',
				'document.addEventListener("submit",function(e){var m=e.target.getAttribute&&e.target.getAttribute("data-tp-confirm");if(m&&!window.confirm(m)){e.preventDefault();}});'
			);
		}
	}

	private static function button( $op, $id, $label, $class = 'button', $confirm = '' ) {
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tp-inline"' . ( $confirm ? ' data-tp-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		$html .= '<input type="hidden" name="action" value="trippost_followers">';
		$html .= '<input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		$html .= '<input type="hidden" name="id" value="' . (int) $id . '">';
		$html .= wp_nonce_field( 'trippost_followers', '_wpnonce', true, false );
		$html .= '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
		return $html;
	}

	private static function date( $gmt ) {
		return $gmt ? wp_date( get_option( 'date_format' ), strtotime( $gmt . ' UTC' ) ) : '—';
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		Followers::maybe_install();
		Followers::cleanup();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'requests'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab choice only.
		$done = isset( $_GET['done'] ) ? sanitize_key( $_GET['done'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message choice only.
		$tabs = array(
			'requests'  => __( 'Requests', 'trippost' ),
			'followers' => __( 'Followers', 'trippost' ),
			'declined'  => __( 'Declined', 'trippost' ),
			'invites'   => __( 'Invite links', 'trippost' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'requests';
		}
		$messages = array(
			'approved' => __( 'Approved. The follower gets an email with a link to sign in.', 'trippost' ),
			'declined'   => __( 'Request declined. You find it under Declined.', 'trippost' ),
			'undeclined' => __( 'Moved back to Requests.', 'trippost' ),
			'revoked'  => __( 'Stopped. This person is signed out everywhere.', 'trippost' ),
			'restored' => __( 'Follower restored. They can ask for a new link on any post for followers.', 'trippost' ),
			'deleted'  => __( 'Removed.', 'trippost' ),
			'saved'    => __( 'Saved.', 'trippost' ),
		);
		$link = get_transient( 'trippost_invite_link_' . get_current_user_id() );
		delete_transient( 'trippost_invite_link_' . get_current_user_id() );
		?>
		<div class="wrap trippost-admin">
			<h1><?php esc_html_e( 'Followers', 'trippost' ); ?></h1>
			<p class="tp-intro"><?php esc_html_e( 'Followers can read posts and trips that you set to "Followers only". They have no account and no password: they sign in with a link by email.', 'trippost' ); ?></p>
			<?php do_action( 'trippost_followers_admin_top' ); ?>

			<?php if ( isset( $messages[ $done ] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $messages[ $done ] ); ?></p></div>
			<?php endif; ?>
			<?php if ( $link ) : ?>
				<div class="notice notice-success">
					<p><strong><?php esc_html_e( 'New invite link. You can copy it again under Links as long as it is valid.', 'trippost' ); ?></strong></p>
					<p><input type="text" class="large-text code" readonly value="<?php echo esc_attr( $link ); ?>" onfocus="this.select()"> <button type="button" class="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value);this.textContent='<?php echo esc_js( __( 'Copied', 'trippost' ) ); ?>'"><?php esc_html_e( 'Copy', 'trippost' ); ?></button></p>
				</div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<a class="nav-tab <?php echo $tab === $k ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url( $k ) ); ?>">
						<?php
						echo esc_html( $label );
						$counts = array(
							'requests'  => 'pending',
							'followers' => 'approved',
							'declined'  => 'declined',
						);
						$n      = isset( $counts[ $k ] ) ? Followers::count( $counts[ $k ] ) : 0;
						if ( $n ) {
							echo ' <span class="count">(' . (int) $n . ')</span>';
						}
						?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php
			if ( 'requests' === $tab ) {
				self::tab_requests();
			} elseif ( 'followers' === $tab ) {
				self::tab_followers();
			} elseif ( 'declined' === $tab ) {
				self::tab_declined();
			} else {
				self::tab_invites();
			}
			?>
		</div>
		<?php
	}

	private static function tab_requests() {
		$rows = Followers::all( 'pending' );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tp-follow-settings">
			<input type="hidden" name="action" value="trippost_followers">
			<input type="hidden" name="op" value="settings">
			<?php wp_nonce_field( 'trippost_followers' ); ?>
			<label><input type="checkbox" name="open" value="1" <?php checked( Followers::open_requests() ); ?>> <?php esc_html_e( 'Anyone may ask to follow (off: only people with an invite link)', 'trippost' ); ?></label>
			<label><input type="checkbox" name="mail" value="1" <?php checked( Followers::mail_on_request() ); ?>> <?php esc_html_e( 'Email me when someone asks to follow', 'trippost' ); ?></label>
			<button class="button button-small"><?php esc_html_e( 'Save', 'trippost' ); ?></button>
		</form>
		<?php if ( ! $rows ) : ?>
			<p><?php esc_html_e( 'No requests waiting.', 'trippost' ); ?></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Name', 'trippost' ); ?></th><th><?php esc_html_e( 'Email', 'trippost' ); ?></th><th><?php esc_html_e( 'Message', 'trippost' ); ?></th><th><?php esc_html_e( 'Asked on', 'trippost' ); ?></th><th><?php esc_html_e( 'Date', 'trippost' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php foreach ( $rows as $r ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $r->name ); ?></strong></td>
					<td><?php echo esc_html( $r->email_pending ? (string) $r->email_pending : ( 'app' === $r->source ? __( 'Trippost app', 'trippost' ) : '' ) ); ?></td>
					<td><?php echo esc_html( (string) $r->note ); ?></td>
					<td><?php echo $r->post_id && get_post( $r->post_id ) ? '<a href="' . esc_url( get_permalink( $r->post_id ) ) . '">' . esc_html( get_the_title( $r->post_id ) ) . '</a>' : '—'; ?></td>
					<td><?php echo esc_html( self::date( $r->created ) ); ?></td>
					<td class="tp-actions">
						<?php
						echo wp_kses( self::button( 'approve', $r->id, __( 'Approve', 'trippost' ), 'button button-primary' ), Kses::form() );
						echo wp_kses( self::button( 'decline', $r->id, __( 'Decline', 'trippost' ), 'button', __( 'Decline this request? This person cannot ask again for six months.', 'trippost' ) ), Kses::form() );
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'The email address is kept readable only until you approve or decline. After that only a fingerprint of it is stored.', 'trippost' ); ?></p>
		<?php
	}

	private static function tab_followers() {
		$rows    = Followers::all( 'approved' );
		$revoked = Followers::all( 'revoked' );
		$devices = Follow_App::devices();
		$sources = array(
			'web'    => __( 'Request', 'trippost' ),
			'invite' => __( 'Invite', 'trippost' ),
			'app'    => __( 'App', 'trippost' ),
		);
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No followers yet. Approve a request, or send someone an invite link.', 'trippost' ) . '</p>';
		} else {
			?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Name', 'trippost' ); ?></th><th><?php esc_html_e( 'Via', 'trippost' ); ?></th><th><?php esc_html_e( 'Since', 'trippost' ); ?></th><th><?php esc_html_e( 'Last seen', 'trippost' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $r->name ); ?></strong><?php echo $r->note ? '<br><span class="description">' . esc_html( $r->note ) . '</span>' : ''; ?></td>
						<td><?php echo esc_html( $sources[ $r->source ] ?? $r->source ); ?><?php echo isset( $devices[ (int) $r->id ] ) ? '<br><span class="description">' . esc_html( __( 'App on', 'trippost' ) . ' ' . implode( ', ', $devices[ (int) $r->id ] ) ) . '</span>' : ''; ?></td>
						<td><?php echo esc_html( self::date( $r->approved ? $r->approved : $r->created ) ); ?></td>
						<td><?php echo esc_html( self::date( $r->last_seen ) ); ?></td>
						<td class="tp-actions"><?php echo wp_kses( self::button( 'revoke', $r->id, __( 'Stop', 'trippost' ), 'button', __( 'Stop this follower? They are signed out everywhere at once.', 'trippost' ) ), Kses::form() ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		}
		if ( $revoked ) {
			?>
			<h2><?php esc_html_e( 'Stopped', 'trippost' ); ?></h2>
			<table class="widefat striped">
				<tbody>
				<?php foreach ( $revoked as $r ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $r->name ); ?></strong></td>
						<td class="tp-actions">
							<?php
							echo wp_kses( self::button( 'restore', $r->id, __( 'Restore', 'trippost' ) ), Kses::form() );
							echo wp_kses( self::button( 'delete', $r->id, __( 'Remove', 'trippost' ), 'button-link button-link-delete', __( 'Remove for good? They can then ask to follow again.', 'trippost' ) ), Kses::form() );
							?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		}
	}

	private static function tab_declined() {
		$rows    = Followers::all( 'declined' );
		$sources = array(
			'web' => __( 'Website', 'trippost' ),
			'app' => __( 'App', 'trippost' ),
		);
		?>
		<p><?php esc_html_e( 'Declined requests stay here for six months. In that time the same person cannot ask again, and you get no email about it. After that they are removed and may ask again. Only the name and a fingerprint of the email address are kept.', 'trippost' ); ?></p>
		<?php if ( ! $rows ) : ?>
			<p><?php esc_html_e( 'No declined requests.', 'trippost' ); ?></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Name', 'trippost' ); ?></th><th><?php esc_html_e( 'Via', 'trippost' ); ?></th><th><?php esc_html_e( 'Declined on', 'trippost' ); ?></th><th><?php esc_html_e( 'May ask again from', 'trippost' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php foreach ( $rows as $r ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $r->name ); ?></strong><?php echo $r->note ? '<br><span class="description">' . esc_html( $r->note ) . '</span>' : ''; ?></td>
					<td><?php echo esc_html( $sources[ $r->source ] ?? $r->source ); ?></td>
					<td><?php echo esc_html( self::date( $r->declined ) ); ?></td>
					<td><?php echo esc_html( self::date( Followers::decline_until( $r ) ) ); ?></td>
					<td class="tp-actions">
						<?php
						echo wp_kses( self::button( 'undecline', $r->id, __( 'Undo', 'trippost' ) ), Kses::form() );
						echo wp_kses( self::button( 'forget', $r->id, __( 'Forget now', 'trippost' ), 'button-link button-link-delete', __( 'Remove for good? This person may then ask to follow again straight away.', 'trippost' ) ), Kses::form() );
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Undo puts the request back under Requests. A request from the website then no longer has the email address: after you approve it, the person signs in with "Send me a link" on a post for followers.', 'trippost' ); ?></p>
		<?php
	}

	private static function tab_invites() {
		$rows = Followers::invites();
		?>
		<div class="card">
			<h2><?php esc_html_e( 'New invite link', 'trippost' ); ?></h2>
			<p><?php esc_html_e( 'Whoever opens the link and fills in name and email is a follower right away. Handy for family and friends.', 'trippost' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="trippost_followers">
				<input type="hidden" name="op" value="invite">
				<?php wp_nonce_field( 'trippost_followers' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="tp-inv-label"><?php esc_html_e( 'Label', 'trippost' ); ?></label></th>
						<td><input id="tp-inv-label" name="label" type="text" class="regular-text" maxlength="100" placeholder="<?php esc_attr_e( 'For example: Family', 'trippost' ); ?>"></td></tr>
					<tr><th scope="row"><label for="tp-inv-days"><?php esc_html_e( 'Valid for', 'trippost' ); ?></label></th>
						<td><input id="tp-inv-days" name="days" type="number" min="1" max="90" value="7" class="small-text"> <?php esc_html_e( 'days', 'trippost' ); ?></td></tr>
					<tr><th scope="row"><label for="tp-inv-uses"><?php esc_html_e( 'Can be used', 'trippost' ); ?></label></th>
						<td><input id="tp-inv-uses" name="uses" type="number" min="1" max="100" value="1" class="small-text"> <?php esc_html_e( 'times', 'trippost' ); ?>
						<p class="description"><?php esc_html_e( 'One person: 1. A group (for example a family app group): set it a bit higher than the group.', 'trippost' ); ?></p></td></tr>
				</table>
				<?php submit_button( __( 'Create link', 'trippost' ), 'primary', 'submit', false ); ?>
			</form>
		</div>
		<?php if ( $rows ) : ?>
			<h2><?php esc_html_e( 'Links', 'trippost' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Label', 'trippost' ); ?></th><th><?php esc_html_e( 'Link', 'trippost' ); ?></th><th><?php esc_html_e( 'Used', 'trippost' ); ?></th><th><?php esc_html_e( 'Left', 'trippost' ); ?></th><th><?php esc_html_e( 'Valid until', 'trippost' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<?php
					$active = (int) $r->uses_left > 0 && strtotime( $r->expires . ' UTC' ) > time();
					$url    = $active ? Followers::invite_link( $r ) : '';
					?>
					<tr>
						<td><?php echo esc_html( $r->label ? $r->label : '—' ); ?></td>
						<td class="tp-invite-link">
							<?php if ( $url ) : ?>
								<input type="text" class="regular-text code" readonly value="<?php echo esc_attr( $url ); ?>" onfocus="this.select()" aria-label="<?php esc_attr_e( 'Invite link', 'trippost' ); ?>"> <button type="button" class="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value);this.textContent='<?php echo esc_js( __( 'Copied', 'trippost' ) ); ?>'"><?php esc_html_e( 'Copy', 'trippost' ); ?></button>
							<?php elseif ( $active ) : ?>
								<span class="description"><?php esc_html_e( 'Not shown: made before Trippost 0.9.8. It still works; create a new link to copy one.', 'trippost' ); ?></span>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
						<td><?php echo (int) $r->used; ?></td>
						<td><?php echo (int) $r->uses_left; ?></td>
						<td><?php echo $active ? esc_html( self::date( $r->expires ) ) : esc_html__( 'Not valid any more', 'trippost' ); ?></td>
						<td class="tp-actions"><?php echo wp_kses( self::button( 'uninvite', $r->id, $active ? __( 'Cancel link', 'trippost' ) : __( 'Remove', 'trippost' ), 'button-link button-link-delete' ), Kses::form() ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		endif;
	}

	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'trippost' ) );
		}
		check_admin_referer( 'trippost_followers' );
		Followers::maybe_install();
		$op  = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		$id  = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$tab = 'requests';
		$msg = '';

		switch ( $op ) {
			case 'approve':
				$msg = Followers::approve( $id ) ? 'approved' : '';
				break;
			case 'decline':
				$msg = Followers::decline( $id ) ? 'declined' : '';
				break;
			case 'undecline':
				$tab = 'declined';
				$msg = Followers::undecline( $id ) ? 'undeclined' : '';
				break;
			case 'forget':
				$tab = 'declined';
				$f   = Followers::get( $id );
				$msg = $f && 'declined' === $f->status && Followers::delete( $id ) ? 'deleted' : '';
				break;
			case 'revoke':
				Followers::revoke( $id );
				$tab = 'followers';
				$msg = 'revoked';
				break;
			case 'restore':
				$tab = 'followers';
				$msg = Followers::restore( $id ) ? 'restored' : '';
				break;
			case 'delete':
				$tab = 'followers';
				$msg = Followers::delete( $id ) ? 'deleted' : '';
				break;
			case 'invite':
				$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
				$days  = isset( $_POST['days'] ) ? absint( $_POST['days'] ) : 7;
				$uses  = isset( $_POST['uses'] ) ? absint( $_POST['uses'] ) : 1;
				$link  = Followers::create_invite( mb_substr( $label, 0, 100 ), $days, $uses );
				set_transient( 'trippost_invite_link_' . get_current_user_id(), $link, 120 );
				$tab = 'invites';
				break;
			case 'uninvite':
				Followers::delete_invite( $id );
				$tab = 'invites';
				$msg = 'deleted';
				break;
			case 'settings':
				update_option( Followers::MAIL_OPTION, ! empty( $_POST['mail'] ) ? 1 : 0, false );
				update_option( Followers::OPEN_OPTION, ! empty( $_POST['open'] ) ? 1 : 0, false );
				$msg = 'saved';
				break;
		}
		wp_safe_redirect( add_query_arg( array_filter( array( 'done' => $msg ) ), self::url( $tab ) ) );
		exit;
	}
}
