<?php
/**
 * Polarsteps import: one import job. Keeps the trip, the chosen posts and the
 * progress in options, and works in small slices (one post or one photo at a
 * time), so a big trip also imports on shared hosting.
 */

namespace Trippost\Polarsteps;

use Trippost\Data;
use Trippost\Field;
use Trippost\Notify;
use Trippost\Steps;
use Trippost\Trips;
use Trippost\Visibility;

defined( 'ABSPATH' ) || exit;

class Job {

	const INDEX      = 'trippost_ps_imports';
	const META_STEP  = '_trippost_ps_step';
	const META_JOB   = '_trippost_ps_import';
	const META_MEDIA = '_trippost_ps_media';

	/** Steps older than this (seconds) never notify followers, also not when published later. */
	const NOTIFY_MAX_AGE = 7 * DAY_IN_SECONDS;

	/** All jobs: token => summary. */
	public static function all() {
		$all = get_option( self::INDEX, array() );
		return is_array( $all ) ? $all : array();
	}

	public static function get( $token ) {
		$all = self::all();
		return isset( $all[ $token ] ) ? $all[ $token ] : null;
	}

	private static function put( $token, $info ) {
		$all           = self::all();
		$all[ $token ] = $info;
		update_option( self::INDEX, $all, false );
	}

	public static function trip( $token ) {
		return self::load( $token, 'trip' );
	}

	public static function queue( $token ) {
		return self::load( $token, 'queue' );
	}

	private static function save_queue( $token, $q ) {
		return self::store( $token, 'queue', $q );
	}

	/**
	 * A trip can be several megabytes and full of emoji. Kept in a file in the
	 * closed import folder, because a database row that size (or that charset)
	 * fails on many hosts without an error.
	 */
	private static function data_file( $token, $part ) {
		return self::base_dir() . '/job-' . sanitize_key( $token ) . '-' . $part . '.json';
	}

	private static function load( $token, $part ) {
		$file = self::data_file( $token, $part );
		if ( file_exists( $file ) ) {
			$fs   = self::fs();
			$raw  = $fs ? $fs->get_contents( $file ) : false;
			$data = $raw ? json_decode( $raw, true ) : null;
			return is_array( $data ) ? $data : null;
		}
		// Jobs started before 0.9.1 kept their data in an option.
		$data = get_option( 'trippost_ps_' . $token . '_' . $part );
		return is_array( $data ) ? $data : null;
	}

	/** @return bool Whether the data can be read back. */
	private static function store( $token, $part, $data ) {
		$fs   = self::fs();
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( $fs && false !== $json && $fs->put_contents( self::data_file( $token, $part ), $json ) ) {
			delete_option( 'trippost_ps_' . $token . '_' . $part );
			return true;
		}
		// No writable folder: try the database instead.
		update_option( 'trippost_ps_' . $token . '_' . $part, $data, false );
		wp_cache_delete( 'trippost_ps_' . $token . '_' . $part, 'options' );
		return is_array( get_option( 'trippost_ps_' . $token . '_' . $part ) );
	}

	private static function forget( $token, $part ) {
		$file = self::data_file( $token, $part );
		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		delete_option( 'trippost_ps_' . $token . '_' . $part );
	}

	/** Folder for files of imports: wp-content/uploads/trippost-import, closed to visitors. */
	public static function base_dir() {
		$up  = wp_upload_dir( null, false );
		$dir = trailingslashit( $up['basedir'] ) . 'trippost-import';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$fs = self::fs();
		if ( $fs && ! file_exists( $dir . '/.htaccess' ) ) {
			$fs->put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
			$fs->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		return $dir;
	}

	/** File types the import reads from a Polarsteps export; everything else in the zip is skipped. */
	const EXPORT_TYPES = array( 'json', 'jpg', 'jpeg', 'png', 'webp', 'mp4', 'mov', 'm4v' );

	/**
	 * Unpack a Polarsteps export into a new folder under base_dir(), keeping only
	 * the data and media files the import uses (no scripts or other files).
	 *
	 * @param string $zip Path of the zip.
	 * @return string|\WP_Error Folder.
	 */
	public static function unpack_export( $zip ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'trippost_ps_zip', __( 'This server cannot open zip files (PHP zip extension missing).', 'trippost' ) );
		}
		$za = new \ZipArchive();
		if ( true !== $za->open( $zip ) ) {
			return new \WP_Error( 'trippost_ps_zip', __( 'This is not a valid zip file.', 'trippost' ) );
		}
		$keep  = array();
		$count = $za->count();
		for ( $i = 0; $i < $count; $i++ ) {
			$name = (string) $za->getNameIndex( $i );
			$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			// Only plain relative paths: no "..", no hidden files, no absolute or Windows paths.
			if ( '' === $name || '/' === substr( $name, -1 ) || 0 !== validate_file( $name ) || preg_match( '#(^|/)\.|\\\\|^/|:#', $name ) || ! in_array( $ext, self::EXPORT_TYPES, true ) ) {
				continue;
			}
			$keep[] = $name;
		}
		if ( ! $keep ) {
			$za->close();
			return new \WP_Error( 'trippost_ps_zip', __( 'No trip data found in this zip.', 'trippost' ) );
		}
		$dir = self::base_dir() . '/export-' . strtolower( wp_generate_password( 8, false ) );
		wp_mkdir_p( $dir );
		$ok = $za->extractTo( $dir, $keep );
		$za->close();
		if ( ! $ok ) {
			return new \WP_Error( 'trippost_ps_zip', __( 'Could not unpack the zip.', 'trippost' ) );
		}
		return $dir;
	}

	/** @return \WP_Filesystem_Base|null Null when WordPress cannot write files (for example FTP without login details). */
	public static function fs() {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		if ( ! $wp_filesystem || ( is_wp_error( $wp_filesystem->errors ) && $wp_filesystem->errors->has_errors() ) ) {
			return null;
		}
		return $wp_filesystem;
	}

	/**
	 * Start a job for a normalised trip.
	 *
	 * @param array  $trip   From Source.
	 * @param string $source api | export | json.
	 * @param string $dir    Folder that belongs to this job (removed on clean-up), or ''.
	 * @return string|\WP_Error Token.
	 */
	public static function create( $trip, $source, $dir = '' ) {
		$token = strtolower( wp_generate_password( 12, false ) );
		if ( ! self::store( $token, 'trip', $trip ) ) {
			return new \WP_Error( 'trippost_store', __( 'This trip could not be saved on your site, so the import cannot start. Check that wp-content/uploads is writable, or send us a message via https://trippost.app/support/.', 'trippost' ) );
		}
		self::put(
			$token,
			array(
				'token'   => $token,
				'source'  => $source,
				'name'    => $trip['trip']['name'],
				'link'    => $trip['link'] ?? '',
				'steps'   => count( $trip['steps'] ),
				'dir'     => $dir,
				'user'    => get_current_user_id(),
				'created' => time(),
				'status'  => 'ready',
				'posts'   => 0,
			)
		);
		return $token;
	}

	/**
	 * Proposed posts for a grouping, each with a status: new, exists (probably
	 * already on the site) or imported (by an earlier import).
	 */
	public static function groups( $token, $mode ) {
		$trip = self::trip( $token );
		if ( ! $trip ) {
			return array();
		}
		$steps  = $trip['steps'];
		$by_id  = array_column( $steps, null, 'id' );
		$groups = Grouper::group( $steps, $mode );
		$done   = self::imported_steps( array_column( $steps, 'id' ) );
		$near   = self::nearby_posts( $steps );

		foreach ( $groups as &$g ) {
			$g['status'] = 'new';
			$g['post']   = null;
			foreach ( $g['steps'] as $sid ) {
				if ( isset( $done[ $sid ] ) ) {
					$g['status'] = 'imported';
					$g['post']   = self::post_ref( $done[ $sid ] );
					break;
				}
			}
			if ( 'new' !== $g['status'] ) {
				continue;
			}
			foreach ( $near as $p ) {
				if ( $p['time'] < $g['start'] - DAY_IN_SECONDS || $p['time'] > $g['end'] + DAY_IN_SECONDS ) {
					continue;
				}
				foreach ( $g['steps'] as $sid ) {
					if ( self::km( $p['lat'], $p['lng'], $by_id[ $sid ]['lat'], $by_id[ $sid ]['lng'] ) <= 5 ) {
						$g['status'] = 'exists';
						$g['post']   = self::post_ref( $p['id'] );
						break 2;
					}
				}
			}
		}
		unset( $g );
		return $groups;
	}

	private static function post_ref( $id ) {
		return array(
			'id'     => (int) $id,
			'title'  => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'status' => get_post_status( $id ),
			'edit'   => get_edit_post_link( $id, 'raw' ),
			'view'   => get_permalink( $id ),
		);
	}

	/** step id => post id, for steps imported before (posts in the bin don't count). */
	public static function imported_steps( $ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one lookup per screen.
			$wpdb->prepare(
				"SELECT pm.meta_value AS step, pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_status <> 'trash' AND pm.meta_value IN ($in)", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
				array_merge( array( self::META_STEP ), array_map( 'strval', $ids ) )
			)
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r->step ] = (int) $r->post_id;
		}
		return $out;
	}

	/** Posts with a location in the period of the trip (any status but the bin). */
	private static function nearby_posts( $steps ) {
		if ( ! $steps ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'      => Data::post_types(),
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 2000,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => Data::META['lat'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin screen.
				'date_query'     => array(
					array(
						'after'     => gmdate( 'Y-m-d H:i:s', reset( $steps )['time'] - 2 * DAY_IN_SECONDS ),
						'before'    => gmdate( 'Y-m-d H:i:s', end( $steps )['time'] + 2 * DAY_IN_SECONDS ),
						'column'    => 'post_date_gmt',
						'inclusive' => true,
					),
				),
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			if ( get_post_meta( $id, self::META_STEP, true ) ) {
				continue; // Ours: handled as "imported".
			}
			$out[] = array(
				'id'   => $id,
				'time' => (int) get_post_time( 'U', true, $id ),
				'lat'  => (float) get_post_meta( $id, Data::META['lat'], true ),
				'lng'  => (float) get_post_meta( $id, Data::META['lng'], true ),
			);
		}
		return $out;
	}

	public static function km( $lat1, $lng1, $lat2, $lng2 ) {
		$r = M_PI / 180;
		$a = sin( ( $lat2 - $lat1 ) * $r / 2 ) ** 2 + cos( $lat1 * $r ) * cos( $lat2 * $r ) * sin( ( $lng2 - $lng1 ) * $r / 2 ) ** 2;
		return 12742 * asin( min( 1, sqrt( $a ) ) );
	}

	/**
	 * Fix what will be imported.
	 *
	 * @param string $token  Job.
	 * @param array  $posts  [ {steps: [ids], title, media: [keys], vis: public|followers} ].
	 * @param array  $opts   category (id) or new_category (name), author, remind.
	 * @return int|\WP_Error Number of posts queued.
	 */
	public static function plan( $token, $posts, $opts ) {
		$trip = self::trip( $token );
		$info = self::get( $token );
		if ( ! $trip || ! $info ) {
			return new \WP_Error( 'trippost_ps_job', __( 'This import was not found. Start again.', 'trippost' ) );
		}
		$by_id = array_column( $trip['steps'], null, 'id' );
		$done  = self::imported_steps( array_keys( $by_id ) );
		$seen  = array();
		$queue = array();

		foreach ( (array) $posts as $p ) {
			$ids = array();
			foreach ( (array) ( $p['steps'] ?? array() ) as $sid ) {
				$sid = (int) $sid;
				if ( isset( $by_id[ $sid ] ) && ! isset( $seen[ $sid ] ) && ! isset( $done[ $sid ] ) ) {
					$ids[]        = $sid;
					$seen[ $sid ] = true;
				}
			}
			if ( ! $ids ) {
				continue;
			}
			$allowed = array();
			foreach ( $ids as $sid ) {
				foreach ( $by_id[ $sid ]['media'] as $m ) {
					$allowed[ $m['k'] ] = true;
				}
			}
			$media = array_values( array_filter( array_map( 'strval', (array) ( $p['media'] ?? array() ) ), static fn( $k ) => isset( $allowed[ $k ] ) ) );
			$title = sanitize_text_field( (string) ( $p['title'] ?? '' ) );
			$queue[] = array(
				'vis'   => in_array( $p['vis'] ?? '', array( 'public', 'followers' ), true ) ? $p['vis'] : 'inherit',
				'steps' => $ids,
				'title' => '' !== $title ? $title : $by_id[ $ids[0] ]['title'],
				'media' => array_values( array_unique( $media ) ),
				'post'  => 0,
				'att'   => array(),
				'fail'  => array(),
				'done'  => false,
			);
		}
		if ( ! $queue ) {
			return new \WP_Error( 'trippost_ps_empty', __( 'Nothing selected to import.', 'trippost' ) );
		}

		$cat = (int) ( $opts['category'] ?? 0 );
		if ( ! $cat && ! empty( $opts['new_category'] ) ) {
			$name = sanitize_text_field( $opts['new_category'] );
			$t    = term_exists( $name, 'category' );
			if ( ! $t ) {
				$t = wp_insert_term( $name, 'category' );
			}
			if ( is_wp_error( $t ) ) {
				return $t;
			}
			$cat = (int) $t['term_id'];
		}
		$author = (int) ( $opts['author'] ?? 0 );
		if ( ! $author || ! user_can( $author, 'edit_posts' ) ) {
			$author = get_current_user_id();
		}

		$saved = self::save_queue(
			$token,
			array(
				'posts'    => $queue,
				'category' => $cat,
				'author'   => $author,
				'remind'   => ! empty( $opts['remind'] ) && 'api' === $info['source'],
				'errors'   => array(),
			)
		);
		if ( ! $saved ) {
			return new \WP_Error( 'trippost_store', __( 'The import list could not be saved on your site. Check that wp-content/uploads is writable, or send us a message via https://trippost.app/support/.', 'trippost' ) );
		}
		$info['status'] = 'running';
		self::put( $token, $info );
		return count( $queue );
	}

	/**
	 * Work for at most $budget seconds (0 = until done).
	 *
	 * @return array|\WP_Error Progress.
	 */
	public static function run( $token, $budget = 10 ) {
		$q    = self::queue( $token );
		$trip = self::trip( $token );
		if ( ! $q || ! $trip ) {
			return new \WP_Error( 'trippost_ps_job', __( 'This import was not found. Start again.', 'trippost' ) );
		}
		$lock = 'trippost_ps_lock_' . $token;
		if ( ! self::lock( $lock ) ) {
			return self::progress( $token, $q ); // Another tab or request is busy.
		}
		try {
			$q = self::queue( $token ); // Fresh copy: a request that just finished may have saved progress.
			self::run_posts( $token, $q, $trip, $budget );
		} finally {
			// Also after a PHP error: the next request may carry on straight away.
			self::unlock( $lock );
		}

		$progress = self::progress( $token, $q );
		if ( $progress['done'] ) {
			self::complete( $token, $q );
		}
		return $progress;
	}

	/**
	 * Take the lock for one import, atomically: the database adds the row for
	 * only one request (unique option_name). A lock older than 120 seconds is
	 * left over from a request that died, and is taken over in one UPDATE.
	 */
	private static function lock( $name ) {
		global $wpdb;
		$now = (string) time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic lock must not go through the options cache.
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $now ) ) ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value < %s", $now, $name, (string) ( time() - 120 ) ) );
	}

	private static function unlock( $name ) {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row, never cached.
	}

	private static function run_posts( $token, &$q, $trip, $budget ) {
		$by_id = array_column( $trip['steps'], null, 'id' );
		$start = microtime( true );
		foreach ( $q['posts'] as $i => &$p ) {
			if ( $p['done'] ) {
				continue;
			}
			while ( ! $p['done'] ) {
				if ( $budget && microtime( true ) - $start > $budget ) {
					break 2;
				}
				try {
					self::run_one( $token, $i, $p, $q, $by_id );
				} catch ( \Throwable $e ) {
					// Report it and go on with the next post, instead of failing the whole request.
					$q['errors'][] = $p['title'] . ': ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')';
					$p['done']     = true;
				}
				$q['posts'][ $i ] = $p;
				self::save_queue( $token, $q );
			}
		}
		unset( $p );
		self::save_queue( $token, $q );
	}

	/** One step of work for a post: create it, add one photo, or finish it. */
	private static function run_one( $token, $i, &$p, &$q, $by_id ) {
		if ( ! $p['post'] ) {
			// A post this import made before a request stopped: carry on with that one.
			$id = self::find_post( $token, $p['steps'][0] );
			if ( ! $id ) {
				$id = self::insert_post( $token, $p, $q, $by_id );
				if ( is_wp_error( $id ) ) {
					$q['errors'][] = $p['title'] . ': ' . $id->get_error_message();
					$p['done']     = true;
					return;
				}
			}
			// Saved right away, so that a later error never leads to a second post.
			$p['post']        = $id;
			$q['posts'][ $i ] = $p;
			self::save_queue( $token, $q );
		}
		if ( empty( $p['ready'] ) ) {
			// Location, category and who can read. Again after a request stopped halfway.
			self::setup_post( $p['post'], $p, $q, $by_id );
			$p['ready'] = true;
			return;
		}
		$next = null;
		foreach ( $p['media'] as $k ) {
			if ( ! isset( $p['att'][ $k ] ) && ! isset( $p['fail'][ $k ] ) ) {
				$next = $k;
				break;
			}
		}
		if ( null !== $next ) {
			$r = self::add_media( $token, $p['post'], $next, $by_id );
			if ( is_wp_error( $r ) ) {
				$p['fail'][ $next ] = $r->get_error_message();
			} else {
				$p['att'][ $next ] = $r;
			}
		} else {
			self::finish_post( $p, $by_id );
			$p['done'] = true;
		}
	}

	/** The post this import made for a step, if any (not in the bin). */
	private static function find_post( $token, $step_id ) {
		$ids = get_posts(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => array( 'draft', 'pending', 'publish', 'future', 'private' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one lookup per new post.
					array(
						'key'   => self::META_JOB,
						'value' => $token,
					),
					array(
						'key'   => self::META_STEP,
						'value' => (string) $step_id,
					),
				),
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	public static function progress( $token, $q = null ) {
		$q     = $q ? $q : self::queue( $token );
		$posts = array();
		$out   = array(
			'posts_total' => 0,
			'posts_done'  => 0,
			'media_total' => 0,
			'media_done'  => 0,
			'small'       => 0,
			'current'     => '',
			'done'        => false,
			'errors'      => array(),
			'list'        => array(),
		);
		if ( ! $q ) {
			return $out;
		}
		foreach ( $q['posts'] as $p ) {
			++$out['posts_total'];
			$out['media_total'] += count( $p['media'] );
			$out['media_done']  += count( $p['att'] ) + count( $p['fail'] );
			foreach ( $p['att'] as $att_id ) {
				$out['small'] += (int) get_post_meta( $att_id, '_trippost_ps_small', true );
			}
			if ( $p['done'] ) {
				++$out['posts_done'];
				if ( $p['post'] ) {
					$posts[] = self::post_ref( $p['post'] ) + array(
						'photos' => count( $p['att'] ),
						'failed' => count( $p['fail'] ),
					);
				}
			} elseif ( ! $out['current'] ) {
				$out['current'] = $p['title'];
			}
			foreach ( $p['fail'] as $k => $msg ) {
				if ( count( $out['errors'] ) < 20 ) {
					/* translators: 1: post title, 2: error */
					$out['errors'][] = sprintf( __( '%1$s: a photo could not be added (%2$s)', 'trippost' ), $p['title'], $msg );
				}
			}
		}
		$out['errors'] = array_merge( $q['errors'], $out['errors'] );
		$out['list']   = $posts;
		$out['done']   = $out['posts_done'] === $out['posts_total'];
		return $out;
	}

	/** A bare draft that can always be found again: import token and step ids come first. */
	private static function insert_post( $token, $p, $q, $by_id ) {
		$last = $by_id[ end( $p['steps'] ) ];
		$gmt   = gmdate( 'Y-m-d H:i:s', $last['time'] ); // Date of the last step: the post sits right in the timeline.
		$id    = wp_insert_post(
			array(
				'post_type'     => 'post',
				'post_status'   => 'draft',
				'post_title'    => $p['title'],
				'post_content'  => '',
				'post_author'   => $q['author'],
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
				'edit_date'     => true,
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, self::META_JOB, $token );
		foreach ( $p['steps'] as $sid ) {
			add_post_meta( $id, self::META_STEP, (string) $sid );
		}
		// Followers hear about a recent step when its post is published, never about
		// an old one (importing a past trip must not flood their phones).
		if ( (int) $last['time'] < time() - self::NOTIFY_MAX_AGE ) {
			update_post_meta( $id, Notify::META_SENT, time() );
		}
		return (int) $id;
	}

	/** Everything else on a new post. Safe to run again on the same post. */
	private static function setup_post( $id, $p, $q, $by_id ) {
		$first = $by_id[ $p['steps'][0] ];
		if ( ! empty( $p['vis'] ) && 'inherit' !== $p['vis'] ) {
			update_post_meta( $id, Visibility::META, $p['vis'] );
		}

		// Location of the first step, through the TP-location field (as if typed).
		// Polarsteps already gives place and country: no lookup on OpenStreetMap.
		$label = str_replace( '|', '/', $first['place'] );
		add_filter( 'trippost_reverse_geocode', '__return_false' );
		update_post_meta( $id, Field::key(), $first['lat'] . ', ' . $first['lng'] . ( '' !== $label ? ' | ' . $label : '' ) );
		Field::apply( $id, get_post_meta( $id, Field::key(), true ), false );
		remove_filter( 'trippost_reverse_geocode', '__return_false' );
		if ( $first['country'] ) {
			update_post_meta( $id, Data::META['country'], $first['country'] );
		}

		if ( $q['category'] ) {
			wp_set_post_categories( $id, array( $q['category'] ) );
			$cat = get_term( $q['category'], 'category' );
			if ( $cat && ! is_wp_error( $cat ) && ! ( Trips::enabled() && Trips::is_year( $cat->name ) ) ) {
				// Not a year category: give the post a trip of the same name directly.
				$trip = term_exists( $cat->name, Data::TAXONOMY );
				if ( ! $trip ) {
					$trip = wp_insert_term( $cat->name, Data::TAXONOMY );
				}
				if ( ! is_wp_error( $trip ) ) {
					wp_set_object_terms( $id, (int) $trip['term_id'], Data::TAXONOMY, true );
				}
			}
		}
	}

	private static function find_media( $key, $by_id ) {
		$sid = (int) strtok( $key, '-' );
		if ( ! isset( $by_id[ $sid ] ) ) {
			return null;
		}
		foreach ( $by_id[ $sid ]['media'] as $m ) {
			if ( $m['k'] === $key ) {
				return $m;
			}
		}
		return null;
	}

	/** Download or copy one photo/video and attach it to the post. */
	private static function add_media( $token, $post_id, $key, $by_id ) {
		$m     = self::find_media( $key, $by_id );
		$small = false;
		if ( ! $m ) {
			return new \WP_Error( 'trippost_ps_media', __( 'not found', 'trippost' ) );
		}
		if ( ! empty( $m['url'] ) ) {
			if ( ! Source::allowed_url( $m['url'] ) ) {
				return new \WP_Error( 'trippost_ps_host', __( 'not from Polarsteps', 'trippost' ) );
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$tmp  = download_url( $m['url'], 120 );
			$name = basename( (string) wp_parse_url( $m['url'], PHP_URL_PATH ) );
			if ( is_wp_error( $tmp ) && ! empty( $m['alt'] ) && Source::allowed_url( $m['alt'] ) ) {
				$tmp   = download_url( $m['alt'], 60 );
				$small = true;
			}
		} else {
			$file = self::safe_file( $m['file'] ?? '' );
			if ( ! $file ) {
				return new \WP_Error( 'trippost_ps_file', __( 'file missing', 'trippost' ) );
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$tmp = wp_tempnam( basename( $file ) );
			if ( ! $tmp || ! copy( $file, $tmp ) ) {
				return new \WP_Error( 'trippost_ps_copy', __( 'could not copy the file', 'trippost' ) );
			}
			$name = basename( $file );
		}
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		// Shorter, readable file names: "<step>-<n>.jpg".
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! $ext ) {
			$ext = 'video' === $m['type'] ? 'mp4' : 'jpg'; // Polarsteps video files have no extension.
		}
		$step = $by_id[ (int) strtok( $key, '-' ) ];
		$name = sanitize_file_name( sanitize_title( $step['title'] ) . '-' . substr( md5( $key ), 0, 6 ) . '.' . ( $ext ? $ext : 'jpg' ) );

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		if ( 'photo' === $m['type'] && ! is_callable( 'exif_read_data' ) ) {
			self::fix_orientation( $tmp );
		}
		$att = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $tmp,
			),
			$post_id,
			$step['title']
		);
		if ( is_wp_error( $att ) ) {
			wp_delete_file( $tmp );
			return $att;
		}
		update_post_meta( $att, self::META_MEDIA, $key );
		update_post_meta( $att, self::META_JOB, $token );
		if ( $small ) {
			update_post_meta( $att, '_trippost_ps_small', 1 );
		}
		return (int) $att;
	}

	/**
	 * Turn a phone photo upright before it goes into the media library.
	 *
	 * WordPress does this itself, but only when PHP has the exif extension. Without
	 * it, a portrait photo that the camera stored sideways (EXIF orientation 5-8)
	 * would stay landscape. Only called when exif_read_data() is missing.
	 *
	 * @param string $file JPEG to fix in place.
	 */
	public static function fix_orientation( $file ) {
		$o = self::jpeg_orientation( $file );
		if ( $o < 2 ) {
			return;
		}
		$ed = wp_get_image_editor( $file );
		if ( is_wp_error( $ed ) ) {
			return;
		}
		$give = static fn() => $o;
		add_filter( 'wp_image_maybe_exif_rotate', $give, PHP_INT_MAX );
		$done = $ed->maybe_exif_rotate();
		remove_filter( 'wp_image_maybe_exif_rotate', $give, PHP_INT_MAX );
		if ( true !== $done ) {
			return;
		}
		// Keep it a JPEG under the same name, whatever output format the site prefers.
		add_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
		$saved = $ed->save( $file, 'image/jpeg' );
		remove_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
		if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) && $saved['path'] !== $file && is_file( $saved['path'] ) ) {
			copy( $saved['path'], $file );
			wp_delete_file( $saved['path'] );
		}
	}

	/**
	 * EXIF orientation (1-8) of a JPEG, read without the exif extension; 0 if none.
	 *
	 * @param string $file Path.
	 */
	public static function jpeg_orientation( $file ) {
		$data = (string) file_get_contents( $file, false, null, 0, 131072 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp file.
		if ( "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
			return 0;
		}
		$pos = 2;
		$len = strlen( $data );
		while ( $pos + 4 <= $len && "\xFF" === $data[ $pos ] ) {
			$marker = ord( $data[ $pos + 1 ] );
			$size   = unpack( 'n', substr( $data, $pos + 2, 2 ) )[1];
			if ( 0xE1 === $marker && 'Exif' === substr( $data, $pos + 4, 4 ) ) {
				$tiff = substr( $data, $pos + 10, $size - 8 );
				$le   = 'II' === substr( $tiff, 0, 2 );
				$u16  = static fn( $s ) => unpack( $le ? 'v' : 'n', $s )[1];
				$u32  = static fn( $s ) => unpack( $le ? 'V' : 'N', $s )[1];
				if ( strlen( $tiff ) < 8 ) {
					return 0;
				}
				$ifd = $u32( substr( $tiff, 4, 4 ) );
				if ( $ifd + 2 > strlen( $tiff ) ) {
					return 0;
				}
				$count = $u16( substr( $tiff, $ifd, 2 ) );
				for ( $i = 0; $i < $count; $i++ ) {
					$entry = substr( $tiff, $ifd + 2 + $i * 12, 12 );
					if ( strlen( $entry ) < 12 ) {
						return 0;
					}
					if ( 0x0112 === $u16( substr( $entry, 0, 2 ) ) ) {
						$v = $u16( substr( $entry, 8, 2 ) );
						return ( $v >= 1 && $v <= 8 ) ? $v : 0;
					}
				}
				return 0;
			}
			if ( 0xDA === $marker ) {
				return 0; // Image data starts: no EXIF before it.
			}
			$pos += 2 + $size;
		}
		return 0;
	}

	/** A file inside the import folder, or ''. */
	public static function safe_file( $file ) {
		$real = $file ? realpath( $file ) : false;
		$base = realpath( self::base_dir() );
		return ( $real && $base && 0 === strpos( $real, $base . DIRECTORY_SEPARATOR ) && is_file( $real ) ) ? $real : '';
	}

	/** Write the blocks: text and photos per step; first photo becomes the featured image. */
	private static function finish_post( $p, $by_id ) {
		$multi   = count( $p['steps'] ) > 1;
		$blocks  = array();
		$feature = 0;
		foreach ( $p['steps'] as $n => $sid ) {
			$s = $by_id[ $sid ];
			if ( $multi ) {
				$blocks[] = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $s['title'] ) . "</h2>\n<!-- /wp:heading -->";
				if ( $n > 0 ) {
					$blocks[] = self::paragraph( '📍 ' . $s['lat'] . ', ' . $s['lng'] );
				}
			}
			foreach ( preg_split( '/\n\s*\n/', $s['text'] ) as $para ) {
				if ( '' !== trim( $para ) ) {
					$blocks[] = self::paragraph( trim( $para ) );
				}
			}
			$photos = array();
			$videos = array();
			foreach ( $s['media'] as $m ) {
				if ( empty( $p['att'][ $m['k'] ] ) ) {
					continue;
				}
				if ( 'video' === $m['type'] ) {
					$videos[] = (int) $p['att'][ $m['k'] ];
				} else {
					$photos[] = (int) $p['att'][ $m['k'] ];
				}
			}
			if ( $photos && ! $feature ) {
				$feature = $photos[0];
			}
			if ( 1 === count( $photos ) ) {
				$blocks[] = self::image( $photos[0] );
			} elseif ( $photos ) {
				$blocks[] = "<!-- wp:gallery {\"linkTo\":\"none\"} -->\n<figure class=\"wp-block-gallery has-nested-images columns-default is-cropped\">" . implode( "\n", array_map( array( __CLASS__, 'image' ), $photos ) ) . "</figure>\n<!-- /wp:gallery -->";
			}
			foreach ( $videos as $v ) {
				$blocks[] = '<!-- wp:video {"id":' . $v . "} -->\n<figure class=\"wp-block-video\"><video controls src=\"" . esc_url( wp_get_attachment_url( $v ) ) . "\"></video></figure>\n<!-- /wp:video -->";
			}
		}
		wp_update_post(
			array(
				'ID'           => $p['post'],
				'post_content' => implode( "\n\n", $blocks ),
			)
		);
		if ( $feature ) {
			set_post_thumbnail( $p['post'], $feature );
		}
	}

	private static function paragraph( $text ) {
		$html = make_clickable( esc_html( $text ) );
		$html = str_replace( "\n", '<br>', $html );
		return "<!-- wp:paragraph -->\n<p>" . $html . "</p>\n<!-- /wp:paragraph -->";
	}

	private static function image( $id ) {
		$src = wp_get_attachment_image_url( $id, 'large' );
		return '<!-- wp:image {"id":' . (int) $id . ",\"sizeSlug\":\"large\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"" . esc_url( $src ) . '" alt="" class="wp-image-' . (int) $id . "\"/></figure>\n<!-- /wp:image -->";
	}

	private static function complete( $token, $q ) {
		$info = self::get( $token );
		if ( ! $info || 'done' === $info['status'] ) {
			return;
		}
		$info['status'] = 'done';
		$info['posts']  = count( array_filter( $q['posts'], static fn( $p ) => $p['post'] ) );
		self::put( $token, $info );
		Trips::repair();
		update_option( Steps::CACHE_VERSION_OPTION, time(), false );
		if ( ! empty( $q['remind'] ) ) {
			self::remind( $info, $q );
		}
	}

	/** Email: the trip can be set back to private in Polarsteps. */
	private static function remind( $info, $q ) {
		$user = get_userdata( (int) $info['user'] );
		if ( ! $user || ! $user->user_email ) {
			return;
		}
		/* translators: %s: trip name */
		$subject = sprintf( __( 'Your Polarsteps trip "%s" has been imported', 'trippost' ), $info['name'] );
		$lines   = array(
			/* translators: 1: trip name, 2: number of draft posts, 3: site name */
			sprintf( __( 'Your Polarsteps trip "%1$s" has been imported into %3$s as %2$d draft posts.', 'trippost' ), $info['name'], $info['posts'], get_bloginfo( 'name' ) ? get_bloginfo( 'name' ) : home_url() ),
			'',
			__( 'You can set the trip back to private in Polarsteps now: open the trip in the Polarsteps app → trip settings → Privacy.', 'trippost' ),
			'',
			__( 'Your drafts:', 'trippost' ) . ' ' . admin_url( 'edit.php?post_status=draft&post_type=post' ),
		);
		if ( $info['link'] ) {
			$lines[] = __( 'Your trip:', 'trippost' ) . ' ' . $info['link'];
		}
		wp_mail( $user->user_email, $subject, implode( "\n", $lines ) );
	}

	/**
	 * Undo: drafts of this import go to the bin; their imported photos are removed.
	 * Posts that were published or scheduled in the meantime stay.
	 *
	 * @return array trashed, kept, media
	 */
	public static function undo( $token ) {
		$out = array(
			'trashed' => 0,
			'kept'    => 0,
			'media'   => 0,
		);
		$ids = get_posts(
			array(
				'post_type'      => Data::post_types(),
				'post_status'    => array( 'draft', 'pending', 'publish', 'future', 'private' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::META_JOB, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin action.
				'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- admin action.
			)
		);
		foreach ( $ids as $id ) {
			if ( ! in_array( get_post_status( $id ), array( 'draft', 'pending' ), true ) ) {
				++$out['kept'];
				continue;
			}
			$atts = get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_parent'    => $id,
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_key'       => self::META_JOB, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin action.
					'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- admin action.
				)
			);
			foreach ( $atts as $a ) {
				if ( wp_delete_attachment( $a, true ) ) {
					++$out['media'];
				}
			}
			if ( wp_trash_post( $id ) ) {
				++$out['trashed'];
			}
		}
		$info = self::get( $token );
		if ( $info ) {
			$info['status'] = 'undone';
			self::put( $token, $info );
		}
		self::forget( $token, 'queue' );
		update_option( Steps::CACHE_VERSION_OPTION, time(), false );
		return $out;
	}

	/** Remove the job's stored data and files. The imported posts stay. */
	public static function cleanup( $token ) {
		$info = self::get( $token );
		$fs   = self::fs();
		$base = realpath( self::base_dir() );
		$dirs = array( $base . '/thumbs-' . $token );
		if ( $info && $info['dir'] ) {
			$shared = false;
			foreach ( self::all() as $t => $j ) {
				$shared = $shared || ( $t !== $token && $j['dir'] === $info['dir'] );
			}
			if ( ! $shared ) {
				$dirs[] = $info['dir'];
			}
		}
		foreach ( $dirs as $d ) {
			$d = realpath( $d );
			if ( $d && $fs && $base && 0 === strpos( $d, $base . DIRECTORY_SEPARATOR ) ) {
				$fs->rmdir( $d, true );
			}
		}
		self::forget( $token, 'trip' );
		self::forget( $token, 'queue' );
		$all = self::all();
		unset( $all[ $token ] );
		update_option( self::INDEX, $all, false );
	}
}
