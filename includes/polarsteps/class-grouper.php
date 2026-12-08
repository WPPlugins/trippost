<?php
/**
 * Polarsteps import: steps → proposed posts. One post per step, per day, or
 * per 7 days counted from the first step. Crossing a border always starts a
 * new post.
 */

namespace Trippost\Polarsteps;

defined( 'ABSPATH' ) || exit;

class Grouper {

	const MODES = array( 'step', 'day', 'week' );

	/** Default: per step for quiet travellers, per week for busy ones. */
	public static function default_mode( $steps ) {
		if ( count( $steps ) < 2 ) {
			return 'step';
		}
		$days = max( 1, ( end( $steps )['time'] - reset( $steps )['time'] ) / DAY_IN_SECONDS );
		return count( $steps ) / $days < 1 ? 'step' : 'week';
	}

	/** Default photo limit per post: all for single steps, 30 when combined. */
	public static function default_max( $mode ) {
		return 'step' === $mode ? 0 : 30;
	}

	/**
	 * @param array[] $steps Normalised steps, oldest first.
	 * @param string  $mode  step | day | week.
	 * @return array[] id, mode, steps (ids), title, start, end, country, country_name
	 */
	public static function group( $steps, $mode ) {
		$mode   = in_array( $mode, self::MODES, true ) ? $mode : 'step';
		$groups = array();
		$first  = $steps ? self::local_day( reset( $steps ) ) : 0;
		$prev   = null;

		foreach ( $steps as $s ) {
			$day = self::local_day( $s );
			if ( 'step' === $mode ) {
				$key = 's' . $s['id'];
			} elseif ( 'day' === $mode ) {
				$key = 'd' . $day;
			} else {
				$key = 'w' . intdiv( $day - $first, 7 );
			}
			if ( $prev && $prev['key'] === $key && $prev['country'] === $s['country'] ) {
				$g                     = &$groups[ count( $groups ) - 1 ];
				$g['steps'][]          = $s['id'];
				$g['end']              = $s['time'];
				$g['last_title']       = $s['title'];
				unset( $g );
			} else {
				$groups[] = array(
					'id'           => $mode . '-' . $s['id'],
					'mode'         => $mode,
					'steps'        => array( $s['id'] ),
					'start'        => $s['time'],
					'end'          => $s['time'],
					'country'      => $s['country'],
					'country_name' => $s['country_name'],
					'first_title'  => $s['title'],
					'last_title'   => $s['title'],
					'week'         => 'week' === $mode ? intdiv( $day - $first, 7 ) + 1 : 0,
				);
			}
			$prev = array(
				'key'     => $key,
				'country' => $s['country'],
			);
		}

		foreach ( $groups as &$g ) {
			$g['title'] = self::title( $g );
			unset( $g['first_title'], $g['last_title'] );
		}
		unset( $g );
		return $groups;
	}

	private static function title( $g ) {
		if ( 'week' === $g['mode'] ) {
			$where = $g['country_name'] ? $g['country_name'] : $g['first_title'];
			/* translators: 1: week number in the trip, 2: country */
			return sprintf( __( 'Week %1$d: %2$s', 'trippost' ), $g['week'], $where );
		}
		if ( 1 === count( $g['steps'] ) || $g['first_title'] === $g['last_title'] ) {
			return $g['first_title'];
		}
		/* translators: 1: first place, 2: last place */
		return sprintf( __( '%1$s to %2$s', 'trippost' ), $g['first_title'], $g['last_title'] );
	}

	/** Day number (days since 1970) in the step's own time zone. */
	public static function local_day( $s ) {
		try {
			$tz = new \DateTimeZone( $s['tz'] ? $s['tz'] : 'UTC' );
		} catch ( \Exception $e ) {
			$tz = new \DateTimeZone( 'UTC' );
		}
		$d = ( new \DateTime( '@' . (int) $s['time'] ) )->setTimezone( $tz );
		return intdiv( (int) ( new \DateTime( $d->format( 'Y-m-d' ), new \DateTimeZone( 'UTC' ) ) )->format( 'U' ), DAY_IN_SECONDS );
	}

	/**
	 * Evenly spread pick of at most $max keys (0 = all), keeping the order.
	 *
	 * @param string[] $keys Media keys in order.
	 * @return string[]
	 */
	public static function sample( $keys, $max ) {
		$keys = array_values( $keys );
		$n    = count( $keys );
		if ( $max <= 0 || $n <= $max ) {
			return $keys;
		}
		$out = array();
		for ( $i = 0; $i < $max; $i++ ) {
			$out[] = $keys[ (int) floor( $i * $n / $max ) ];
		}
		return $out;
	}
}
