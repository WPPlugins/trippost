<?php
/**
 * TP-location and TP-odometer typed in the post text.
 *
 * Apps like WordPress for iOS have no Custom Fields box. There you can type
 * "TP-location: Arusha, Tanzania" or "TP-odometer: 245310" on a line of its
 * own in the post. On save the line is taken out of the text and stored in
 * the custom field, as if you had used the Custom Fields box.
 */

namespace Trippost;

defined( 'ABSPATH' ) || exit;

class Content_Fields {

	/** Values found in the post that is being saved right now. */
	private static $found = array();

	public static function init() {
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'strip' ), 20, 2 );
		add_action( 'save_post', array( __CLASS__, 'store' ), 5, 2 );
	}

	/** Field name for each word that may follow "TP-". */
	private static function keys() {
		return array(
			'location' => Field::key(),
			'odometer' => Globe::odometer_key(),
		);
	}

	/** "TP-location: …" on its own line. Also "TP location", "tp–Location =" and the like. */
	private static function line_re() {
		return '/^TP\s*[-\x{2010}-\x{2014}]?\s*(location|odometer)\s*[:=]\s*(\S.*)$/iu';
	}

	public static function strip( $data, $postarr ) {
		if ( ! in_array( $data['post_type'] ?? '', Data::post_types(), true ) ) {
			return $data;
		}
		$content = wp_unslash( (string) ( $data['post_content'] ?? '' ) );
		if ( false === stripos( $content, 'tp' ) ) {
			return $data;
		}
		$found = array();
		$new   = self::take( $content, $found );
		if ( $found ) {
			self::$found         = $found;
			$data['post_content'] = wp_slash( $new );
		}
		return $data;
	}

	/**
	 * Take the TP- lines out of the text.
	 *
	 * @param string $content Post content.
	 * @param array  $found   Filled with word => value (the first one counts).
	 * @return string Content without those lines.
	 */
	public static function take( $content, &$found ) {
		$re = self::line_re();

		// Paragraphs, with or without block comments. Lines inside one
		// paragraph are split by <br>.
		$content = preg_replace_callback(
			'~(<!--\s*wp:paragraph\b[^>]*?-->\s*)?<p\b([^>]*)>(.*?)</p>(\s*<!--\s*/wp:paragraph\s*-->)?~is',
			static function ( $m ) use ( $re, &$found ) {
				$keep = array();
				$hit  = false;
				foreach ( preg_split( '~<br\s*/?>|\R~i', $m[3] ) as $part ) {
					$text = trim( html_entity_decode( wp_strip_all_tags( $part ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), " \t\n\r\0\x0B\u{00A0}" );
					if ( preg_match( $re, $text, $t ) ) {
						$hit = true;
						$w   = strtolower( $t[1] );
						if ( ! isset( $found[ $w ] ) ) {
							$found[ $w ] = sanitize_text_field( $t[2] );
						}
						continue;
					}
					$keep[] = $part;
				}
				if ( ! $hit ) {
					return $m[0];
				}
				while ( $keep && '' === trim( wp_strip_all_tags( end( $keep ) ) ) ) {
					array_pop( $keep );
				}
				while ( $keep && '' === trim( wp_strip_all_tags( $keep[0] ) ) ) {
					array_shift( $keep );
				}
				if ( ! $keep ) {
					return '';
				}
				return ( $m[1] ?? '' ) . '<p' . $m[2] . '>' . implode( '<br>', $keep ) . '</p>' . ( $m[4] ?? '' );
			},
			$content
		);

		// Plain text without blocks (classic editor, some apps).
		if ( false === strpos( $content, '<!-- wp:' ) ) {
			$content = preg_replace_callback(
				'/^[ \t]*(TP\s*[-\x{2010}-\x{2014}]?\s*(?:location|odometer)\s*[:=].*)$\R?/imu',
				static function ( $m ) use ( $re, &$found ) {
					$text = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					if ( ! preg_match( $re, $text, $t ) ) {
						return $m[0];
					}
					$w = strtolower( $t[1] );
					if ( ! isset( $found[ $w ] ) ) {
						$found[ $w ] = sanitize_text_field( $t[2] );
					}
					return '';
				},
				$content
			);
		}

		if ( $found ) {
			$content = trim( preg_replace( "/\n{3,}/", "\n\n", $content ) );
		}
		return $content;
	}

	public static function store( $post_id, $post ) {
		if ( ! self::$found || wp_is_post_revision( $post_id ) || ! in_array( $post->post_type, Data::post_types(), true ) ) {
			return;
		}
		$found       = self::$found;
		self::$found = array();
		foreach ( self::keys() as $word => $key ) {
			if ( isset( $found[ $word ] ) && '' !== $found[ $word ] ) {
				update_post_meta( $post_id, $key, $found[ $word ] );
			}
		}
	}
}
