<?php

/**
 * Resolves the optional icon on navigation items (#1229).
 *
 * `core/navigation-link` and `core/navigation-submenu` carry an `icon`
 * attribute shaped like the Icon block's `iconRef` (`{ set, name }`). The
 * renderers print it as
 *
 *     <span class="wp-block-navigation-item__icon" aria-hidden="true"><svg…/></span>
 *
 * before the item's label. The SVG is read from the icon registry through
 * {@see IconSvgResolver} — the same resolver, set coverage and sizing the
 * Icon block uses — and handed to the renderers as the `_resolvedIconSvg`
 * attribute. The Blade renderer stamps it while rendering; a React or Vue
 * host runs {@see stampTree()} over the tree it passes to `<BlockTree>`,
 * the same way it resolves the navigation's menu items.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditor
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.22.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\VisualEditor\Services\Icon;

use ArrayObject;
use stdClass;

/**
 * Turns a navigation item's `icon` reference into inline SVG.
 *
 * @since 1.22.0
 */
class NavigationIconResolver
{
	/**
	 * Attribute the resolved SVG is stamped on.
	 *
	 * @since 1.22.0
	 */
	public const ATTRIBUTE = '_resolvedIconSvg';

	/**
	 * Blocks that take an icon.
	 *
	 * @since 1.22.0
	 *
	 * @var array<int, string>
	 */
	public const BLOCKS = [
		'core/navigation-link',
		'core/navigation-submenu',
	];

	/**
	 * @since 1.22.0
	 *
	 * @param  IconSvgResolver  $resolver  The icon registry lookup.
	 */
	public function __construct( protected IconSvgResolver $resolver )
	{
	}

	/**
	 * The inline SVG for an `icon` attribute value, or `''` when the value
	 * isn't a valid reference or names an icon no registered set serves.
	 *
	 * @since 1.22.0
	 *
	 * @param  mixed  $icon  The `icon` attribute (array, object or JSON string).
	 */
	public function resolve( mixed $icon ): string
	{
		$ref = self::normalizeIconRef( $icon );

		if ( null === $ref ) {
			return '';
		}

		$svg = $this->resolver->resolve( $ref['set'], $ref['name'] );

		return null === $svg ? '' : trim( IconSvgResolver::fillWrapper( $svg ) );
	}

	/**
	 * Stamp `_resolvedIconSvg` onto every navigation item with an icon,
	 * at any depth, for the React and Vue renderers.
	 *
	 * The value is always re-resolved from the `icon` reference, so a
	 * `_resolvedIconSvg` saved in the tree is replaced (or removed when
	 * the icon no longer resolves) rather than trusted. Reads both the
	 * `attributes` and the `parse_blocks()` `attrs` shape.
	 *
	 * @since 1.22.0
	 *
	 * @param  array<int|string, mixed>  $tree  A block tree.
	 *
	 * @return array<int|string, mixed> The tree with icons resolved.
	 */
	public function stampTree( array $tree ): array
	{
		foreach ( $tree as $index => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$name = $block['name'] ?? $block['blockName'] ?? null;

			if ( is_string( $name ) && in_array( $name, self::BLOCKS, true ) ) {
				foreach ( [ 'attributes', 'attrs' ] as $key ) {
					if ( isset( $block[ $key ] ) && is_array( $block[ $key ] ) ) {
						$block[ $key ] = $this->stampAttributes( $block[ $key ] );
					}
				}
			}

			if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->stampTree( $block['innerBlocks'] );
			}

			$tree[ $index ] = $block;
		}

		return $tree;
	}

	/**
	 * Normalize an `icon` value to `{ set, name }`, or `null` when it isn't
	 * one. Accepts the same shapes and character classes as the Icon
	 * block's `iconRef`.
	 *
	 * @since 1.22.0
	 *
	 * @param  mixed  $value  The raw attribute value.
	 *
	 * @return array{set: string, name: string}|null
	 */
	public static function normalizeIconRef( mixed $value ): ?array
	{
		if ( is_string( $value ) && str_starts_with( ltrim( $value ), '{' ) ) {
			$value = json_decode( $value, true );
		} elseif ( $value instanceof ArrayObject ) {
			$value = $value->getArrayCopy();
		} elseif ( $value instanceof stdClass ) {
			$value = (array) $value;
		}

		if ( ! is_array( $value ) ) {
			return null;
		}

		$set  = is_string( $value['set'] ?? null ) ? trim( $value['set'] ) : '';
		$name = is_string( $value['name'] ?? null ) ? trim( $value['name'] ) : '';

		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/i', $set ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_.-]*$/i', $name ) || str_contains( $name, '..' ) ) {
			return null;
		}

		return [ 'set' => $set, 'name' => $name ];
	}

	/**
	 * Stamp or clear `_resolvedIconSvg` on one item's attributes.
	 *
	 * @since 1.22.0
	 *
	 * @param  array<string, mixed>  $attributes  The item's attributes.
	 *
	 * @return array<string, mixed>
	 */
	protected function stampAttributes( array $attributes ): array
	{
		$svg = $this->resolve( $attributes['icon'] ?? null );

		if ( '' === $svg ) {
			unset( $attributes[ self::ATTRIBUTE ] );

			return $attributes;
		}

		$attributes[ self::ATTRIBUTE ] = $svg;

		return $attributes;
	}
}
