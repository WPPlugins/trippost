<?php
/**
 * Polarsteps import: the screen under Tools → Import → Polarsteps, and the
 * AJAX calls behind the list.
 */

namespace Trippost\Polarsteps;

defined( 'ABSPATH' ) || exit;

class Admin {

	const SLUG  = 'trippost-polarsteps';
	const NONCE = 'trippost_ps';

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_trippost_ps_link', array( __CLASS__, 'start_link' ) );
		add_action( 'admin_post_trippost_ps_export', array( __CLASS__, 'start_export' ) );
		add_action( 'admin_post_trippost_ps_choose', array( __CLASS__, 'choose_trip' ) );
		foreach ( array( 'groups', 'plan', 'run', 'undo', 'cleanup', 'thumb' ) as $a ) {
			add_action( 'wp_ajax_trippost_ps_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	public static function register() {
		if ( function_exists( 'register_importer' ) ) {
			register_importer(
				self::SLUG,
				__( 'Polarsteps (Trippost)', 'trippost' ),
				__( 'Import your Polarsteps trips as draft posts, with text, photos, locations and trips.', 'trippost' ),
				array( __CLASS__, 'page' )
			);
		}
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'import' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private static function fail( $msg ) {
		set_transient( 'trippost_ps_error_' . get_current_user_id(), $msg, 300 );
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function check_form( $action ) {
		if ( ! current_user_can( 'import' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'trippost' ) );
		}
		check_admin_referer( $action );
	}

	/** Start from a public trip link. */
	public static function start_link() {
		self::check_form( 'trippost_ps_link' );
		$link = isset( $_POST['ps_link'] ) ? sanitize_text_field( wp_unslash( $_POST['ps_link'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in check_form().
		$trip = Source::from_api( $link );
		if ( is_wp_error( $trip ) ) {
			self::fail( $trip->get_error_message() );
		}
		if ( ! $trip['steps'] ) {
			self::fail( __( 'This trip has no steps with a location.', 'trippost' ) );
		}
		$token = Job::create( $trip, 'api' );
		if ( is_wp_error( $token ) ) {
			self::fail( $token->get_error_message() );
		}
		wp_safe_redirect( self::url( array( 'token' => $token ) ) );
		exit;
	}

	/** Start from a data export: an uploaded zip, or a zip/folder already in the import folder. */
	public static function start_export() {
		self::check_form( 'trippost_ps_export' );
		$base = Job::base_dir();
		$pick = isset( $_POST['ps_pick'] ) ? sanitize_file_name( wp_unslash( $_POST['ps_pick'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in check_form().
		$zip  = '';
		$dir  = '';
		$own  = false;

		if ( ! empty( $_FILES['ps_zip']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in check_form().
			$name = sanitize_file_name( wp_unslash( $_FILES['ps_zip']['name'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in check_form().
			$tmp  = $_FILES['ps_zip']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- path from PHP, checked below; nonce verified in check_form().
			if ( 'zip' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) || ! is_uploaded_file( $tmp ) ) {
				self::fail( __( 'Choose the .zip file you got from Polarsteps.', 'trippost' ) );
			}
			$zip = $tmp;
		} elseif ( $pick ) {
			$path = Job::safe_file( $base . '/' . $pick );
			if ( $path && 'zip' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
				$zip = $path;
			} elseif ( is_dir( $base . '/' . $pick ) && realpath( $base . '/' . $pick ) ) {
				$dir = realpath( $base . '/' . $pick );
			}
		}
		if ( $zip ) {
			if ( ! Job::fs() ) {
				self::fail( __( 'WordPress cannot write files here, so the zip cannot be unpacked. Unpack it yourself into wp-content/uploads/trippost-import/.', 'trippost' ) );
			}
			$dir = Job::unpack_export( $zip );
			if ( is_wp_error( $dir ) ) {
				self::fail( __( 'Could not unpack the zip:', 'trippost' ) . ' ' . $dir->get_error_message() );
			}
			$own = true;
		}
		if ( ! $dir ) {
			self::fail( __( 'Choose your Polarsteps data export.', 'trippost' ) );
		}
		$trips = Source::export_trips( $dir );
		if ( ! $trips ) {
			self::fail( __( 'No trips found in this export (no trip.json).', 'trippost' ) );
		}
		set_transient(
			'trippost_ps_choose_' . get_current_user_id(),
			array(
				'dir'   => $dir,
				'own'   => $own,
				'trips' => $trips,
			),
			DAY_IN_SECONDS
		);
		if ( 1 === count( $trips ) ) {
			self::create_from_export( 0 );
		}
		wp_safe_redirect( self::url( array( 'choose' => 1 ) ) );
		exit;
	}

	public static function choose_trip() {
		self::check_form( 'trippost_ps_choose' );
		self::create_from_export( isset( $_POST['ps_trip'] ) ? (int) $_POST['ps_trip'] : -1 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in check_form().
	}

	private static function create_from_export( $i ) {
		$c = get_transient( 'trippost_ps_choose_' . get_current_user_id() );
		if ( ! $c || ! isset( $c['trips'][ $i ] ) ) {
			self::fail( __( 'Choose a trip.', 'trippost' ) );
		}
		$trip = Source::from_export( $c['trips'][ $i ]['path'] );
		if ( is_wp_error( $trip ) ) {
			self::fail( $trip->get_error_message() );
		}
		$token = Job::create( $trip, 'export', $c['own'] ? $c['dir'] : '' );
		if ( is_wp_error( $token ) ) {
			self::fail( $token->get_error_message() );
		}
		wp_safe_redirect( self::url( array( 'token' => $token ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ */

	public static function page() {
		if ( ! current_user_can( 'import' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only reads which screen to show.
		$token  = isset( $_GET['token'] ) ? sanitize_key( wp_unslash( $_GET['token'] ) ) : '';
		$choose = ! empty( $_GET['choose'] );
		// phpcs:enable
		$error = get_transient( 'trippost_ps_error_' . get_current_user_id() );
		delete_transient( 'trippost_ps_error_' . get_current_user_id() );

		echo '<div class="wrap trippost-ps">';
		echo '<h1>' . esc_html__( 'Import from Polarsteps', 'trippost' ) . '</h1>';
		if ( $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		}
		if ( $token && Job::get( $token ) && Job::trip( $token ) ) {
			self::app( $token );
		} elseif ( $choose ) {
			self::choose_screen();
		} else {
			self::start_screen();
		}
		echo '</div>';
	}

	private static function start_screen() {
		$base  = Job::base_dir();
		$picks = array();
		foreach ( (array) glob( $base . '/*' ) as $f ) {
			$b = basename( $f );
			if ( 0 === strpos( $b, 'export-' ) || 0 === strpos( $b, 'thumbs-' ) || 'index.php' === $b ) {
				continue;
			}
			if ( is_dir( $f ) || 'zip' === strtolower( pathinfo( $f, PATHINFO_EXTENSION ) ) ) {
				$picks[] = $b;
			}
		}
		$max = size_format( wp_max_upload_size() );
		?>
		<p class="tp-ps-intro"><?php esc_html_e( 'Bring your Polarsteps trips to your own site. Every step becomes a draft post with its text, photos, date and location, and the trip shows on your Trippost maps. Nothing is published until you do it yourself.', 'trippost' ); ?></p>

		<div class="tp-ps-cards">
			<div class="card">
				<h2><?php esc_html_e( 'From a trip link', 'trippost' ); ?></h2>
				<p><?php esc_html_e( 'The easiest way. Open your trip on polarsteps.com (or share it from the app) and paste the link here.', 'trippost' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="trippost_ps_link">
					<?php wp_nonce_field( 'trippost_ps_link' ); ?>
					<p><input type="text" inputmode="url" autocomplete="off" spellcheck="false" name="ps_link" class="large-text" required placeholder="https://www.polarsteps.com/yourname/12345678-your-trip"></p>
					<p class="description"><?php esc_html_e( 'The trip has to be public for a moment: in the Polarsteps app, open the trip → trip settings → Privacy → Public. After the import you get a reminder to set it back.', 'trippost' ); ?></p>
					<p class="description"><?php esc_html_e( 'Light on mobile data: photos and videos go straight from Polarsteps to your website. This device only loads small previews.', 'trippost' ); ?></p>
					<p><button class="button button-primary"><?php esc_html_e( 'Read trip', 'trippost' ); ?></button></p>
				</form>
			</div>

			<div class="card">
				<h2><?php esc_html_e( 'From your data export', 'trippost' ); ?></h2>
				<p><?php esc_html_e( 'Works for private trips too. In the Polarsteps app: Profile → Settings → Privacy → Download my data. You get a zip by email.', 'trippost' ); ?></p>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="trippost_ps_export">
					<?php wp_nonce_field( 'trippost_ps_export' ); ?>
					<div class="notice notice-warning inline"><p><?php esc_html_e( 'Uploading sends the whole zip from this device, often hundreds of MB. On mobile data abroad, use the trip link instead, or upload the zip later on Wi-Fi or with FTP.', 'trippost' ); ?></p></div>
					<p><input type="file" name="ps_zip" accept=".zip"></p>
					<p class="description">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: 1: maximum upload size, 2: folder */
							esc_html__( 'Up to %1$s. Bigger export? Upload the zip (or the unpacked folder) with FTP to %2$s and choose it below.', 'trippost' ),
							esc_html( $max ),
							'<code>wp-content/uploads/trippost-import/</code>'
						),
						array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ), 'code' => array() )
					);
					?>
					</p>
					<?php if ( $picks ) : ?>
						<p><label><?php esc_html_e( 'Or choose:', 'trippost' ); ?>
							<select name="ps_pick"><option value=""></option>
							<?php foreach ( $picks as $p ) : ?>
								<option value="<?php echo esc_attr( $p ); ?>"><?php echo esc_html( $p ); ?></option>
							<?php endforeach; ?>
							</select></label></p>
					<?php endif; ?>
					<p><button class="button button-primary"><?php esc_html_e( 'Read export', 'trippost' ); ?></button></p>
				</form>
			</div>
		</div>
		<?php
		$jobs = Job::all();
		if ( $jobs ) :
			uasort( $jobs, static fn( $a, $b ) => $b['created'] <=> $a['created'] );
			$labels = array(
				'ready'   => __( 'Not imported yet', 'trippost' ),
				'running' => __( 'Busy, not finished', 'trippost' ),
				/* translators: %d: number of posts */
			'done'    => __( 'Imported', 'trippost' ),
				/* translators: 1: drafts, 2: photos, 3: published posts */
			'undone'  => __( 'Undone', 'trippost' ),
			);
			?>
			<h2><?php esc_html_e( 'Earlier imports', 'trippost' ); ?></h2>
			<table class="widefat striped tp-ps-jobs">
				<thead><tr><th><?php esc_html_e( 'Trip', 'trippost' ); ?></th><th><?php esc_html_e( 'Started', 'trippost' ); ?></th><th><?php esc_html_e( 'Status', 'trippost' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $jobs as $j ) : ?>
					<tr>
						<td><?php echo esc_html( $j['name'] ); ?></td>
						<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $j['created'] ) ); ?></td>
						<td><?php echo esc_html( $labels[ $j['status'] ] ?? $j['status'] ); ?><?php echo $j['posts'] ? ' (' . (int) $j['posts'] . ')' : ''; ?></td>
						<td><a href="<?php echo esc_url( self::url( array( 'token' => $j['token'] ) ) ); ?>"><?php esc_html_e( 'Open', 'trippost' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		endif;
	}

	private static function choose_screen() {
		$c = get_transient( 'trippost_ps_choose_' . get_current_user_id() );
		if ( ! $c ) {
			self::start_screen();
			return;
		}
		?>
		<div class="card">
			<h2><?php esc_html_e( 'Which trip?', 'trippost' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="trippost_ps_choose">
				<?php wp_nonce_field( 'trippost_ps_choose' ); ?>
				<?php foreach ( $c['trips'] as $i => $t ) : ?>
					<p><label><input type="radio" name="ps_trip" value="<?php echo (int) $i; ?>" <?php checked( 0, $i ); ?>>
					<?php
					echo esc_html( $t['name'] ) . ' — ';
					/* translators: %d: number of steps */
					echo esc_html( sprintf( _n( '%d step', '%d steps', $t['steps'], 'trippost' ), $t['steps'] ) );
					echo $t['start'] ? ', ' . esc_html( wp_date( 'M Y', $t['start'] ) ) : '';
					?>
					</label></p>
				<?php endforeach; ?>
				<p><button class="button button-primary"><?php esc_html_e( 'Next', 'trippost' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/** The list: data for assets/js/polarsteps.js. */
	private static function app( $token ) {
		$info  = Job::get( $token );
		$trip  = Job::trip( $token );
		$steps = $trip['steps'];
		$mode  = Grouper::default_mode( $steps );
		$thumb = add_query_arg(
			array(
				'action'   => 'trippost_ps_thumb',
				'token'    => $token,
				'_wpnonce' => wp_create_nonce( self::NONCE ),
			),
			admin_url( 'admin-ajax.php' )
		);

		$client = array();
		$photos = 0;
		$videos = 0;
		foreach ( $steps as $s ) {
			$media = array();
			foreach ( $s['media'] as $m ) {
				'video' === $m['type'] ? ++$videos : ++$photos;
				$media[] = array(
					'k'  => $m['k'],
					't'  => 'video' === $m['type'] ? 'v' : 'p',
					// Previews always come from this site, never straight from Polarsteps.
					'th' => $m['thumb'] || ( ! empty( $m['file'] ) && 'video' !== $m['type'] ) ? add_query_arg( 'k', rawurlencode( $m['k'] ), $thumb ) : '',
				);
			}
			$client[] = array(
				'id'      => $s['id'],
				'title'   => $s['title'],
				'date'    => self::date( $s['time'], $s['time'], $s['tz'] ),
				'place'   => $s['place'],
				'country' => $s['country'],
				'cname'   => $s['country_name'],
				'text'    => $s['text'],
				'words'   => str_word_count( wp_strip_all_tags( $s['text'] ) ),
				'media'   => $media,
			);
		}

		$year    = $trip['trip']['start'] ? wp_date( 'Y', $trip['trip']['start'] ) : '';
		$newcat  = trim( $year . ' ' . $trip['trip']['name'] );
		$cats    = array();
		$catpick = 0;
		foreach ( get_categories( array( 'hide_empty' => false ) ) as $c ) {
			$cats[] = array(
				'id'   => $c->term_id,
				'name' => html_entity_decode( $c->name, ENT_QUOTES, 'UTF-8' ),
			);
			if ( 0 === strcasecmp( $c->name, $newcat ) ) {
				$catpick = $c->term_id;
			}
		}
		$authors = array();
		foreach ( get_users(
			array(
				'capability' => array( 'edit_posts' ),
				'fields'     => array( 'ID', 'display_name' ),
			)
		) as $u ) {
			$authors[] = array(
				'id'   => (int) $u->ID,
				'name' => html_entity_decode( $u->display_name, ENT_QUOTES, 'UTF-8' ),
			);
		}

		$config = array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( self::NONCE ),
			'token'     => $token,
			'startUrl'  => self::url(),
			'flags'     => TRIPPOST_URL . 'assets/vendor/flags/',
			'source'    => $info['source'],
			'status'    => $info['status'],
			'link'      => $info['link'],
			'trip'      => array(
				'name'   => $trip['trip']['name'],
				'dates'  => self::date( $trip['trip']['start'] ? $trip['trip']['start'] : reset( $steps )['time'], $trip['trip']['end'] ? $trip['trip']['end'] : end( $steps )['time'], $trip['trip']['tz'] ),
				'photos' => $photos,
				'videos' => $videos,
				'km'     => $trip['trip']['km'],
			),
			/* translators: 1: deleted steps, 2: steps without location */
			'skipped'   => $trip['skipped'],
			/* translators: %d: number of steps */
			'steps'     => $client,
			'mode'      => $mode,
			'groups'    => self::client_groups( $token, $mode ),
			'cats'      => $cats,
			'catPick'   => $catpick,
			'newCat'    => $newcat,
			'authors'   => $authors,
			'me'        => get_current_user_id(),
			/* translators: 1: posts done, 2: all posts, 3: photos done, 4: all photos */
			'progress'  => in_array( $info['status'], array( 'running', 'done' ), true ) ? Job::progress( $token ) : null,
			'drafts'    => admin_url( 'edit.php?post_status=draft&post_type=post' ),
			'i18n'      => self::strings(),
		);

		wp_enqueue_style( 'trippost-polarsteps', TRIPPOST_URL . 'assets/css/polarsteps.css', array(), TRIPPOST_VERSION );
		wp_enqueue_script( 'trippost-polarsteps', TRIPPOST_URL . 'assets/js/polarsteps.js', array(), TRIPPOST_VERSION, true );
		wp_add_inline_script( 'trippost-polarsteps', 'window.trippostPolarsteps = ' . wp_json_encode( $config ) . ';', 'before' );
		echo '<div id="tp-ps-app"><p>' . esc_html__( 'Loading…', 'trippost' ) . '</p></div>';
	}

	/** "3 Mar 2025" or "3 – 9 Mar 2025" in the step's own time zone. */
	private static function date( $from, $to, $tz ) {
		try {
			$zone = new \DateTimeZone( $tz ? $tz : 'UTC' );
		} catch ( \Exception $e ) {
			$zone = new \DateTimeZone( 'UTC' );
		}
		$a = wp_date( 'j M Y', $from, $zone );
		$b = wp_date( 'j M Y', $to, $zone );
		if ( $a === $b ) {
			return $a;
		}
		if ( wp_date( 'Y', $from, $zone ) === wp_date( 'Y', $to, $zone ) ) {
			return wp_date( 'j M', $from, $zone ) . ' – ' . $b;
		}
		return $a . ' – ' . $b;
	}

	private static function client_groups( $token, $mode ) {
		$trip  = Job::trip( $token );
		$by_id = array_column( $trip['steps'], null, 'id' );
		$out   = array();
		foreach ( Job::groups( $token, $mode ) as $g ) {
			$first = $by_id[ $g['steps'][0] ];
			$out[] = array(
				'id'      => $g['id'],
				'steps'   => $g['steps'],
				'title'   => $g['title'],
				'date'    => self::date( $g['start'], $g['end'], $first['tz'] ),
				'country' => $g['country'],
				'status'  => $g['status'],
				'post'    => $g['post'],
			);
		}
		return $out;
	}

	private static function strings() {
		return array(
			'groupBy'      => __( 'Posts', 'trippost' ),
			'perStep'      => __( 'One post per step', 'trippost' ),
			'perDay'       => __( 'One post per day', 'trippost' ),
			'perWeek'      => __( 'One post per 7 days', 'trippost' ),
			'border'       => __( 'Crossing a border always starts a new post.', 'trippost' ),
			'category'     => __( 'Category', 'trippost' ),
			'newCategory'  => __( 'New category:', 'trippost' ),
			'yearHint'     => __( 'A category that starts with a year becomes a trip on your maps.', 'trippost' ),
			'author'       => __( 'Author', 'trippost' ),
			'maxPhotos'    => __( 'Photos per post', 'trippost' ),
			'all'          => __( 'all', 'trippost' ),
			'maxHint'      => __( 'More photos? They are picked evenly across the post. Click a row to choose them yourself.', 'trippost' ),
			'videos'       => __( 'Include videos', 'trippost' ),
			'remind'       => __( 'Email me a reminder to set the trip back to private in Polarsteps', 'trippost' ),
			'selectAll'    => __( 'All', 'trippost' ),
			'selectNone'   => __( 'None', 'trippost' ),
			'selectNew'    => __( 'Only new', 'trippost' ),
			/* translators: 1: selected posts, 2: all posts, 3: photos */
			'summary'      => __( '%1$d of %2$d posts selected, %3$d photos', 'trippost' ),
			'colPost'      => __( 'Post', 'trippost' ),
			'colDate'      => __( 'Date', 'trippost' ),
			'colPlace'     => __( 'Where', 'trippost' ),
			'colPhotos'    => __( 'Photos', 'trippost' ),
			'colWords'     => __( 'Words', 'trippost' ),
			'colStatus'    => __( 'Status', 'trippost' ),
			'colWho'       => __( 'Who can read', 'trippost' ),
			'who'          => __( 'Who can read', 'trippost' ),
			'everyone'     => __( 'Everyone', 'trippost' ),
			'followers'    => __( 'Followers only', 'trippost' ),
			'whoHint'      => __( 'Like in Polarsteps: followers only means others see the title and photo, not the text or the place. You can change it per post below, and later in the editor.', 'trippost' ),
			'stNew'        => __( 'New', 'trippost' ),
			'stExists'     => __( 'Probably on your site', 'trippost' ),
			'stImported'   => __( 'Already imported', 'trippost' ),
			/* translators: %d: number of steps */
			'steps'        => __( '%d steps', 'trippost' ),
			/* translators: 1: selected photos, 2: all photos */
			'photosOf'     => __( '%1$d of %2$d', 'trippost' ),
			'noText'       => __( '(no text)', 'trippost' ),
			/* translators: %d: number of posts */
			'import'       => __( 'Import %d posts as drafts', 'trippost' ),
			'importing'    => __( 'Importing…', 'trippost' ),
			/* translators: 1: posts done, 2: all posts, 3: photos done, 4: all photos */
			'progress'     => __( '%1$d of %2$d posts, %3$d of %4$d photos', 'trippost' ),
			/* translators: %s: post title */
			'now'          => __( 'Now: %s', 'trippost' ),
			'keepOpen'     => __( 'Keep this page open. If it stops, open it again: the import continues where it stopped.', 'trippost' ),
			'continue'     => __( 'Continue import', 'trippost' ),
			'retrying'     => __( 'No answer from the server, trying again…', 'trippost' ),
			'stopped'      => __( 'The import stopped. Your drafts so far are safe.', 'trippost' ),
			/* translators: %d: number of draft posts */
			'done'         => __( 'Done: %d draft posts.', 'trippost' ),
			'doneHint'     => __( 'Check the drafts and publish them when you like. Followers in the Trippost app get no notification for these old steps.', 'trippost' ),
			'privateAgain' => __( 'You can set the trip back to private in Polarsteps now: trip settings → Privacy.', 'trippost' ),
			'openDrafts'   => __( 'Open drafts', 'trippost' ),
			'edit'         => __( 'Edit', 'trippost' ),
			'undo'         => __( 'Undo this import', 'trippost' ),
			'undoConfirm'  => __( 'Move the drafts of this import to the bin and delete their imported photos? Posts you already published stay.', 'trippost' ),
			/* translators: 1: drafts moved to the bin, 2: photos deleted, 3: published posts kept */
			'undone'       => __( '%1$d drafts moved to the bin, %2$d photos deleted, %3$d published posts kept.', 'trippost' ),
			'cleanup'      => __( 'Clean up import files', 'trippost' ),
			'cleanupHint'  => __( 'Removes the stored trip data and unpacked files of this import. Your posts stay.', 'trippost' ),
			'cleaned'      => __( 'Cleaned up.', 'trippost' ),
			/* translators: %d: number of photos */
			'small'        => __( '%d photos came in at 1280 pixels: Polarsteps only shares the original of these through your data export.', 'trippost' ),
			'errors'       => __( 'Problems', 'trippost' ),
			/* translators: 1: deleted steps, 2: steps without a location */
			'skipped'      => __( 'Skipped: %1$d deleted steps, %2$d steps without a location.', 'trippost' ),
			/* translators: 1: dates, 2: steps, 3: photos, 4: videos */
			'tripInfo'     => __( '%1$s · %2$d steps · %3$d photos · %4$d videos', 'trippost' ),
			'back'         => __( 'Other trip', 'trippost' ),
			'error'        => __( 'Something went wrong:', 'trippost' ),
			'video'        => __( 'video', 'trippost' ),
		);
	}

	/* ------------------------------------------------------------------ */

	private static function ajax_check() {
		if ( ! current_user_can( 'import' ) || ! check_ajax_referer( self::NONCE, '_wpnonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed. Reload the page.', 'trippost' ) ), 403 );
		}
		$token = isset( $_REQUEST['token'] ) ? sanitize_key( wp_unslash( $_REQUEST['token'] ) ) : '';
		if ( ! Job::get( $token ) ) {
			wp_send_json_error( array( 'message' => __( 'This import was not found. Start again.', 'trippost' ) ), 404 );
		}
		return $token;
	}

	public static function ajax_groups() {
		$token = self::ajax_check();
		$mode  = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'step'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_check().
		wp_send_json_success( self::client_groups( $token, $mode ) );
	}

	public static function ajax_plan() {
		$token = self::ajax_check();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_check().
		$posts = isset( $_POST['posts'] ) ? json_decode( wp_unslash( $_POST['posts'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, every field is sanitised in Job::plan().
		$opts  = array(
			'category'     => isset( $_POST['category'] ) ? (int) $_POST['category'] : 0,
			'new_category' => isset( $_POST['new_category'] ) ? sanitize_text_field( wp_unslash( $_POST['new_category'] ) ) : '',
			'author'       => isset( $_POST['author'] ) ? (int) $_POST['author'] : 0,
			'remind'       => ! empty( $_POST['remind'] ),
		);
		// phpcs:enable
		$n = Job::plan( $token, is_array( $posts ) ? $posts : array(), $opts );
		if ( is_wp_error( $n ) ) {
			wp_send_json_error( array( 'message' => $n->get_error_message() ) );
		}
		wp_send_json_success( Job::progress( $token ) );
	}

	public static function ajax_run() {
		$token = self::ajax_check();
		// A fatal PHP error (time or memory limit) can't be caught. WordPress then shows its
		// "critical error" message: make that JSON with the real error, so the screen can say it.
		add_filter(
			'wp_php_error_message',
			static function ( $message, $error ) use ( $token ) {
				delete_transient( 'trippost_ps_lock_' . $token );
				$text = is_array( $error ) && ! empty( $error['message'] ) ? wp_strip_all_tags( $error['message'] ) . ' (' . basename( $error['file'] ) . ':' . $error['line'] . ')' : wp_strip_all_tags( $message );
				return wp_json_encode(
					array(
						'success' => false,
						'data'    => array( 'message' => $text ),
					)
				);
			},
			10,
			2
		);
		try {
			$r = Job::run( $token, 10 );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')' ) );
		}
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( $r );
	}

	public static function ajax_undo() {
		$token = self::ajax_check();
		wp_send_json_success( Job::undo( $token ) );
	}

	public static function ajax_cleanup() {
		$token = self::ajax_check();
		Job::cleanup( $token );
		wp_send_json_success( array( 'url' => self::url() ) );
	}

	/**
	 * Small preview of a photo, made once on this site and kept until the import
	 * is cleaned up: from the export, or (trip link) the small Polarsteps
	 * thumbnail, downloaded by the server. The browser never loads from Polarsteps.
	 */
	public static function ajax_thumb() {
		$token  = self::ajax_check();
		$key    = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in ajax_check().
		$trip   = Job::trip( $token );
		$file   = '';
		$remote = '';
		foreach ( $trip['steps'] as $s ) {
			foreach ( $s['media'] as $m ) {
				if ( $m['k'] !== $key ) {
					continue;
				}
				if ( ! empty( $m['file'] ) ) {
					$file = Job::safe_file( $m['file'] );
				} elseif ( ! empty( $m['thumb'] ) && Source::allowed_url( $m['thumb'] ) ) {
					$remote = $m['thumb'];
				}
			}
		}
		if ( ! $file && ! $remote ) {
			status_header( 404 );
			exit;
		}
		$dir = Job::base_dir() . '/thumbs-' . $token;
		wp_mkdir_p( $dir );
		$out = $dir . '/' . md5( $key ) . '.jpg';
		if ( ! file_exists( $out ) ) {
			$tmp = '';
			if ( ! $file ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				$tmp = download_url( $remote, 30 );
				if ( is_wp_error( $tmp ) ) {
					status_header( 404 );
					exit;
				}
				$file = $tmp;
			}
			$ed = wp_get_image_editor( $file );
			if ( ! is_wp_error( $ed ) ) {
				$ed->resize( 240, 240, true );
				$ed->save( $out, 'image/jpeg' );
			}
			if ( $tmp ) {
				wp_delete_file( $tmp );
			}
			if ( is_wp_error( $ed ) || ! file_exists( $out ) ) {
				status_header( 404 );
				exit;
			}
		}
		$fs = Job::fs();
		header( 'Content-Type: image/jpeg' );
		header( 'Cache-Control: private, max-age=86400' );
		echo $fs ? $fs->get_contents( $out ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- image bytes.
		exit;
	}
}
