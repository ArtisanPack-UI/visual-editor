<?php

/**
 * The icon a navigation link or submenu prints before its label (#1229).
 *
 * The SVG arrives on the `_resolvedIconSvg` attribute, stamped by
 * {@see \ArtisanPackUI\VisualEditorRendererBlade\BlockRenderer} from the
 * item's `icon` reference through the icon registry. Mirrors
 * `navigationItemIcon()` in the React and Vue navigation renderers, so
 * all three print the same markup.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditor
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.22.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\VisualEditorRendererBlade\Support;

/**
 * Builds the navigation item icon span.
 *
 * @since 1.22.0
 */
final class NavigationItemIcon
{
	/**
	 * The resolved SVG for an item, or `''` when it has none. Only a
	 * value that is an `<svg>` element is used.
	 *
	 * @since 1.22.0
	 *
	 * @param  array<string, mixed>  $attributes  The item's attributes.
	 */
	public static function svg( array $attributes ): string
	{
		$svg = $attributes['_resolvedIconSvg'] ?? null;

		if ( ! is_string( $svg ) ) {
			return '';
		}

		$svg = trim( $svg );

		return 1 === preg_match( '/^<svg[\x09-\x0D\x20\/>]/i', $svg ) ? $svg : '';
	}

	/**
	 * The icon span, or `''` when the item has no icon.
	 *
	 * @since 1.22.0
	 *
	 * @param  array<string, mixed>  $attributes  The item's attributes.
	 */
	public static function html( array $attributes ): string
	{
		$svg = self::svg( $attributes );

		return '' === $svg
			? ''
			: '<span class="wp-block-navigation-item__icon" aria-hidden="true">' . $svg . '</span>';
	}
}
