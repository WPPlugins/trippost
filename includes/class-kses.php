<?php
/**
 * Allowed HTML for markup the plugin builds and prints, so it is escaped on output.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Kses {

	/** Post HTML plus the form fields used on the follower pages and in the admin. */
	public static function form() {
		$tags  = wp_kses_allowed_html( 'post' );
		$extra = array(
			'form'     => array(
				'action'          => true,
				'method'          => true,
				'class'           => true,
				'data-tp-confirm' => true,
			),
			'input'    => array(
				'type'         => true,
				'name'         => true,
				'value'        => true,
				'id'           => true,
				'class'        => true,
				'maxlength'    => true,
				'required'     => true,
				'autocomplete' => true,
				'tabindex'     => true,
				'aria-hidden'  => true,
			),
			'textarea' => array(
				'id'        => true,
				'name'      => true,
				'rows'      => true,
				'maxlength' => true,
				'class'     => true,
			),
			'label'    => array(
				'for'         => true,
				'class'       => true,
				'aria-hidden' => true,
			),
			'button'   => array(
				'type'  => true,
				'class' => true,
			),
		);
		foreach ( $extra as $tag => $attrs ) {
			$tags[ $tag ] = array_merge( $tags[ $tag ] ?? array(), $attrs );
		}
		return $tags;
	}

	/** The empty globe container; its options are in a data attribute. */
	public static function globe() {
		return array(
			'div' => array(
				'class'               => true,
				'data-trippost-globe' => true,
			),
		);
	}
}
