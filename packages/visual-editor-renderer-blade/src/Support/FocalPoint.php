<?php

/**
 * The CSS position for a media `focalPoint` attribute (#1054, #1241).
 *
 * The Image and Cover blocks store a focal point as `{x, y}` fractions from
 * 0 to 1. The editor turns it into `object-position` (or, for a parallax or
 * repeated cover, `background-position`) with `mediaPosition()`; this mirrors
 * that so the front end crops the media where the editor showed it.
 *
 * The React and Vue renderers mirror this in `support/focalPoint.ts`.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditorRendererBlade
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.22.2
 */

declare( strict_types=1 );

namespace ArtisanPackUI\VisualEditorRendererBlade\Support;

class FocalPoint
{
	/**
	 * The `X% Y%` position for a stored focal point, or null when there is
	 * none or it isn't valid.
	 *
	 * A missing axis defaults to the center, as in the editor's
	 * `mediaPosition()`. Anything but a number from 0 to 1 drops the whole
	 * value, so a stored attribute can't inject CSS.
	 *
	 * @since 1.22.2
	 *
	 * @param  mixed  $focalPoint  The stored `focalPoint` attribute.
	 *
	 * @return string|null The position, e.g. `20% 80%`.
	 */
	public static function position( mixed $focalPoint ): ?string
	{
		if ( ! is_array( $focalPoint ) ) {
			return null;
		}

		$percentages = [];

		foreach ( [ 'x', 'y' ] as $axis ) {
			$value = array_key_exists( $axis, $focalPoint ) ? $focalPoint[ $axis ] : 0.5;

			if ( ! ( is_int( $value ) || is_float( $value ) ) || ! ( $value >= 0 && $value <= 1 ) ) {
				return null;
			}

			$percentages[] = (int) round( $value * 100 ) . '%';
		}

		return implode( ' ', $percentages );
	}
}
