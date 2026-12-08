<?php
/**
 * WP-CLI: wp trippost polarsteps <link|zip|folder|json> [--run] ...
 */

namespace Trippost\Polarsteps;

defined( 'ABSPATH' ) || exit;

class Command {

	/**
	 * Import a Polarsteps trip as draft posts.
	 *
	 * Without --run you only see the proposed posts.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : A public trip link (or trip id), a data export (.zip or unpacked
	 * folder), or a trip saved as JSON.
	 *
	 * [--trip=<id>]
	 * : For an export with more trips: the Polarsteps trip id.
	 *
	 * [--group=<mode>]
	 * : step, day or week (7 days from the first step). Default: chosen from
	 * how often you posted.
	 *
	 * [--category=<name>]
	 * : Category for the posts (created when missing). Default: "<year> <trip name>".
	 *
	 * [--author=<id>]
	 * : Author of the posts. Default: the user given with --user.
	 *
	 * [--max-photos=<n>]
	 * : Photos per post, 0 = all. Default: all per step, 30 per day/week.
	 *
	 * [--videos]
	 * : Also import videos.
	 *
	 * [--limit=<n>]
	 * : Import only the first n new posts (for a test).
	 *
	 * [--run]
	 * : Actually import (with --user=<login>). Make a database backup first.
	 *
	 * @when after_wp_load
	 */
	public function __invoke( $args, $assoc ) {
		$src  = $args[0];
		$dir  = '';
		$kind = 'api';
		if ( is_file( $src ) && 'json' === strtolower( pathinfo( $src, PATHINFO_EXTENSION ) ) ) {
			$trip = Source::from_json_file( $src );
			$kind = 'json';
		} elseif ( is_file( $src ) || is_dir( $src ) ) {
			$kind = 'export';
			$path = $src;
			if ( is_file( $src ) ) {
				Job::fs();
				$dir = Job::unpack_export( $src );
				if ( is_wp_error( $dir ) ) {
					\WP_CLI::error( $dir->get_error_message() );
				}
				$path = $dir;
			}
			$trips = Source::export_trips( $path );
			if ( ! $trips ) {
				\WP_CLI::error( 'No trip.json found.' );
			}
			$pick = $trips[0];
			if ( count( $trips ) > 1 ) {
				$want = (int) ( $assoc['trip'] ?? 0 );
				$pick = null;
				foreach ( $trips as $t ) {
					if ( $t['id'] === $want ) {
						$pick = $t;
					}
				}
				if ( ! $pick ) {
					\WP_CLI::log( 'This export has more trips. Choose one with --trip=<id>:' );
					\WP_CLI\Utils\format_items( 'table', $trips, array( 'id', 'name', 'steps' ) );
					return;
				}
			}
			$trip = Source::from_export( $pick['path'] );
		} else {
			$trip = Source::from_api( $src );
		}
		if ( is_wp_error( $trip ) ) {
			\WP_CLI::error( $trip->get_error_message() );
		}

		$t = $trip['trip'];
		\WP_CLI::log( sprintf( '%s: %d steps, %d km. Skipped: %d deleted, %d without location.', $t['name'], count( $trip['steps'] ), $t['km'], $trip['skipped']['deleted'], $trip['skipped']['location'] ) );

		$mode  = $assoc['group'] ?? Grouper::default_mode( $trip['steps'] );
		$max   = isset( $assoc['max-photos'] ) ? (int) $assoc['max-photos'] : Grouper::default_max( $mode );
		$video = ! empty( $assoc['videos'] );
		$token = Job::create( $trip, $kind, $dir );
		if ( is_wp_error( $token ) ) {
			\WP_CLI::error( $token->get_error_message() );
		}
		$by_id = array_column( $trip['steps'], null, 'id' );

		$rows  = array();
		$posts = array();
		$limit = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 0;
		foreach ( Job::groups( $token, $mode ) as $g ) {
			$keys = array();
			foreach ( $g['steps'] as $sid ) {
				foreach ( $by_id[ $sid ]['media'] as $m ) {
					if ( 'photo' === $m['type'] || $video ) {
						$keys[] = $m['k'];
					}
				}
			}
			$pick   = Grouper::sample( $keys, $max );
			$rows[] = array(
				'date'    => wp_date( 'Y-m-d', $g['start'] ),
				'title'   => $g['title'],
				'country' => $g['country'],
				'steps'   => count( $g['steps'] ),
				'photos'  => count( $pick ) . '/' . count( $keys ),
				'status'  => $g['status'] . ( $g['post'] ? ' #' . $g['post']['id'] : '' ),
			);
			if ( 'new' === $g['status'] && ( ! $limit || count( $posts ) < $limit ) ) {
				$posts[] = array(
					'steps' => $g['steps'],
					'title' => $g['title'],
					'media' => $pick,
				);
			}
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'date', 'title', 'country', 'steps', 'photos', 'status' ) );
		\WP_CLI::log( sprintf( 'Grouping: %s, max %s photos per post. %d new posts to import.', $mode, $max ? $max : 'all', count( $posts ) ) );

		if ( empty( $assoc['run'] ) ) {
			Job::cleanup( $token );
			\WP_CLI::log( 'PREVIEW: nothing changed. Add --run to import.' );
			return;
		}

		$catname = $assoc['category'] ?? trim( ( $t['start'] ? wp_date( 'Y', $t['start'] ) : '' ) . ' ' . $t['name'] );
		// WP-CLI's own --user=<login> logs in; the posts are made as that user.
		$author = get_current_user_id();
		if ( ! $author || ! current_user_can( 'edit_posts' ) || ! current_user_can( 'upload_files' ) ) {
			\WP_CLI::error( 'Run the import as a WordPress user who may write posts and upload files: add --user=<login>.' );
		}
		if ( ! empty( $assoc['author'] ) ) {
			$author = (int) $assoc['author'];
			if ( ! get_userdata( $author ) ) {
				\WP_CLI::error( 'Unknown --author.' );
			}
		}
		$n = Job::plan(
			$token,
			$posts,
			array(
				'new_category' => $catname,
				'author'       => $author,
			)
		);
		if ( is_wp_error( $n ) ) {
			\WP_CLI::error( $n->get_error_message() );
		}
		do {
			$p = Job::run( $token, 30 );
			if ( is_wp_error( $p ) ) {
				\WP_CLI::error( $p->get_error_message() );
			}
			\WP_CLI::log( sprintf( '  %d/%d posts, %d/%d photos', $p['posts_done'], $p['posts_total'], $p['media_done'], $p['media_total'] ) );
		} while ( ! $p['done'] );
		foreach ( $p['errors'] as $e ) {
			\WP_CLI::warning( $e );
		}
		foreach ( $p['list'] as $r ) {
			\WP_CLI::log( sprintf( '  #%d %s (%d photos)', $r['id'], $r['title'], $r['photos'] ) );
		}
		\WP_CLI::success( sprintf( '%d draft posts. Import token: %s (undo: wp trippost polarsteps-undo %s).', count( $p['list'] ), $token, $token ) );
	}

	/**
	 * Undo a Polarsteps import: its drafts go to the bin, their photos are deleted.
	 *
	 * ## OPTIONS
	 *
	 * <token>
	 * : The import token.
	 *
	 * @when after_wp_load
	 */
	public static function undo( $args ) {
		if ( ! Job::get( $args[0] ) ) {
			\WP_CLI::error( 'Unknown import.' );
		}
		$r = Job::undo( $args[0] );
		\WP_CLI::success( sprintf( '%d drafts to the bin, %d photos deleted, %d published posts kept.', $r['trashed'], $r['media'], $r['kept'] ) );
	}
}
