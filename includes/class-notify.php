<?php
/**
 * Follower notifications: when a post with a location is published for the
 * first time, tell the relay, which pushes it to the followers' phones.
 * Off by default: the site owner switches it on in Settings > Trippost.
 * Only the site address and post ID are sent; the relay fetches the step from
 * the public REST API itself. A followers-only post goes only to followers
 * with the app, named by anonymous ids (Follow_App::notify_id).
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Notify {

	const META_SKIP = '_trippost_no_notify';
	const META_SENT = '_trippost_notified';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_meta' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 20, 3 );
		add_action( 'trippost_follower_approved', array( __CLASS__, 'on_approved' ) );
	}

	/**
	 * A request from the app was approved: the relay tells that device, named
	 * by its anonymous id only. Followers without the app get the email.
	 */
	public static function on_approved( $follower_id ) {
		$relay = Settings::get( 'relay_url' );
		if ( ! $relay || ! Settings::get( 'notify' ) || ! in_array( Follow_App::notify_id( $follower_id ), Follow_App::notify_ids(), true ) ) {
			return;
		}
		wp_remote_post(
			trailingslashit( $relay ) . 'approved',
			array(
				'blocking' => false,
				'timeout'  => 5,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode(
					array(
						'site' => home_url( '/' ),
						'id'   => Follow_App::notify_id( $follower_id ),
					)
				),
			)
		);
	}

	public static function register_meta() {
		foreach ( Data::post_types() as $type ) {
			register_post_meta(
				$type,
				self::META_SKIP,
				array(
					'type'          => 'boolean',
					'single'        => true,
					'default'       => false,
					'show_in_rest'  => true,
					'auth_callback' => static fn( $a, $k, $id ) => current_user_can( 'edit_post', $id ),
				)
			);
		}
	}

	public static function on_transition( $new, $old, $post ) {
		if ( 'publish' !== $new || 'publish' === $old ) {
			return;
		}
		if ( ! in_array( $post->post_type, Data::post_types(), true ) ) {
			return;
		}
		// Block editor saves meta in a separate request after the status
		// change, so wait until the end of this request to read it.
		add_action(
			'shutdown',
			static function () use ( $post ) {
				self::maybe_send( $post->ID );
			}
		);
	}

	public static function maybe_send( $post_id ) {
		if ( get_post_meta( $post_id, self::META_SENT, true ) || get_post_meta( $post_id, self::META_SKIP, true ) || ! Steps::is_published( $post_id ) ) {
			return;
		}
		$step = Steps::format( $post_id );
		if ( ! $step ) {
			return;
		}
		$followers = Visibility::is_followers_only( $post_id );
		$body      = array(
			'site' => home_url( '/' ),
			'step' => (int) $step['id'],
		);
		if ( $followers ) {
			$body['audience'] = 'followers';
			$body['ids']      = Follow_App::notify_ids();
		} else {
			/**
			 * Fires once when a public step is published. Other plugins (email,
			 * web push) can hook in here.
			 */
			do_action( 'trippost_step_published', $step );
		}

		$relay = Settings::get( 'relay_url' );
		if ( $relay && Settings::get( 'notify' ) && ( ! $followers || $body['ids'] ) ) {
			wp_remote_post(
				trailingslashit( $relay ) . 'notify',
				array(
					'blocking' => false,
					'timeout'  => 5,
					'headers'  => array( 'Content-Type' => 'application/json' ),
					'body'     => wp_json_encode( $body ),
				)
			);
		}
		update_post_meta( $post_id, self::META_SENT, time() );
	}
}
