<?php

/**
 * The submenu & overlay colors of a navigation block.
 *
 * `core/navigation` ships an `overlayTextColor` / `overlayBackgroundColor`
 * (preset slugs) and `customOverlayTextColor` /
 * `customOverlayBackgroundColor` (custom values) family, which the editor
 * labels "Submenu text" and "Submenu background". As in WordPress, they
 * color both the responsive overlay container and every submenu
 * container below the navigation (`render_block_core_navigation_submenu()`
 * copies them onto the submenu `<ul>`). A preset slug wins over the
 * matching custom value. Mirrors `overlayColors()` in the React and Vue
 * navigation renderers.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditor
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.22.3
 */

declare( strict_types=1 );

namespace ArtisanPackUI\VisualEditorRendererBlade\Support;

use ArtisanPackUI\VisualEditor\Resources\PresetRegistry;

/**
 * Resolves a navigation's submenu & overlay color attributes.
 *
 * @since 1.22.3
 */
final class NavigationOverlayColors
{
	/**
	 * The attributes that carry the submenu & overlay colors.
	 *
	 * @since 1.22.3
	 *
	 * @var array<int, string>
	 */
	public const ATTRIBUTES = [
		'overlayBackgroundColor',
		'customOverlayBackgroundColor',
		'overlayTextColor',
		'customOverlayTextColor',
	];

	/**
	 * The color classes and inline declarations for a set of attributes.
	 *
	 * Preset slugs go straight into class names, so they are reduced to
	 * `[a-z0-9-]` and a stored value like `x is-menu-open` can't inject
	 * extra classes. Custom values land in an inline `style`, so anything
	 * outside the CSS-value whitelist is dropped and a stored value can't
	 * add declarations (#804).
	 *
	 * @since 1.22.3
	 *
	 * @param  array<string, mixed>  $attributes  The navigation's attributes, or the color subset a submenu was handed.
	 *
	 * @return array{classes: array<int, string>, styles: array<int, string>}
	 */
	public static function resolve( array $attributes ): array
	{
		$classes = [];
		$styles  = [];

		$backgroundSlug   = self::slug( $attributes['overlayBackgroundColor'] ?? null );
		$backgroundCustom = self::custom( $attributes['customOverlayBackgroundColor'] ?? null );
		$textSlug         = self::slug( $attributes['overlayTextColor'] ?? null );
		$textCustom       = self::custom( $attributes['customOverlayTextColor'] ?? null );

		if ( '' !== $backgroundSlug ) {
			$classes[] = 'has-' . $backgroundSlug . '-background-color';
			$classes[] = 'has-background';
		} elseif ( '' !== $backgroundCustom ) {
			$styles[]  = 'background-color: ' . $backgroundCustom;
			$classes[] = 'has-background';
		}

		if ( '' !== $textSlug ) {
			$classes[] = 'has-' . $textSlug . '-color';
			$classes[] = 'has-text-color';

			$pickClass = PresetRegistry::presetPickClass( $textSlug );

			if ( null !== $pickClass ) {
				$classes[] = $pickClass;
			}
		} elseif ( '' !== $textCustom ) {
			$styles[]  = 'color: ' . $textCustom;
			$classes[] = 'has-text-color';
		}

		return [ 'classes' => $classes, 'styles' => $styles ];
	}

	/**
	 * The color attributes a navigation hands to its submenus: the string
	 * ones among {@see self::ATTRIBUTES}.
	 *
	 * @since 1.22.3
	 *
	 * @param  array<string, mixed>  $attributes  The navigation's attributes.
	 *
	 * @return array<string, string>
	 */
	public static function contextFrom( array $attributes ): array
	{
		$context = [];

		foreach ( self::ATTRIBUTES as $key ) {
			if ( isset( $attributes[ $key ] ) && is_string( $attributes[ $key ] ) ) {
				$context[ $key ] = $attributes[ $key ];
			}
		}

		return $context;
	}

	/**
	 * A preset slug reduced to `[a-z0-9-]`, or `''`.
	 *
	 * @since 1.22.3
	 *
	 * @param  mixed  $value  The stored value.
	 */
	private static function slug( mixed $value ): string
	{
		return is_string( $value ) ? BlockSupports::slugify( $value ) : '';
	}

	/**
	 * A custom color that passes the CSS-value whitelist, or `''`.
	 *
	 * @since 1.22.3
	 *
	 * @param  mixed  $value  The stored value.
	 */
	private static function custom( mixed $value ): string
	{
		return is_string( $value ) ? ( BlockSupports::safeCssValue( trim( $value ) ) ?? '' ) : '';
	}
}
