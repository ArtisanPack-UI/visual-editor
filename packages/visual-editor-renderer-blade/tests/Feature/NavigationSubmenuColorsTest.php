<?php

/**
 * Submenu colors on `core/navigation-submenu`.
 *
 * WordPress parity (`render_block_core_navigation_submenu()`): the parent
 * navigation's submenu & overlay colors — "Submenu background" and
 * "Submenu text" in the editor — color every submenu container below it,
 * nested ones included, not only the mobile overlay.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditor
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.22.3
 */

declare( strict_types=1 );

use ArtisanPackUI\VisualEditor\SiteEditor\NavigationBlockRefResolver;
use ArtisanPackUI\VisualEditorRendererBlade\BlockRenderer;
use ArtisanPackUI\VisualEditorRendererBlade\Services\NavigationOverlayTracker;
use Illuminate\Support\Facades\Blade;

/**
 * The menu items of a navigation: a `Services` submenu holding a nested
 * `Build` submenu.
 *
 * @since 1.22.3
 *
 * @param  array<string, mixed>  $submenuAttributes  Extra attributes for the `Services` submenu.
 *
 * @return array<int, array<string, mixed>>
 */
function submenuColorsItems( array $submenuAttributes = [] ): array
{
	return [
		[
			'name'        => 'core/navigation-submenu',
			'attributes'  => array_merge( [ 'label' => 'Services', 'url' => '/services' ], $submenuAttributes ),
			'innerBlocks' => [
				[
					'name'        => 'core/navigation-submenu',
					'attributes'  => [ 'label' => 'Build', 'url' => '/services/build' ],
					'innerBlocks' => [
						[ 'name' => 'core/navigation-link', 'attributes' => [ 'label' => 'Apps', 'url' => '/services/build/apps' ], 'innerBlocks' => [] ],
					],
				],
			],
		],
	];
}

/**
 * Render a navigation holding {@see submenuColorsItems()} through the
 * Blade renderer.
 *
 * @since 1.22.3
 *
 * @param  array<string, mixed>  $navigationAttributes  Navigation attributes.
 * @param  array<string, mixed>  $submenuAttributes     Extra attributes for the `Services` submenu.
 */
function renderSubmenuColors( array $navigationAttributes, array $submenuAttributes = [] ): string
{
	return app( BlockRenderer::class )->render( [
		[
			'name'        => 'core/navigation',
			'attributes'  => array_merge( [ 'overlayMenu' => 'never' ], $navigationAttributes ),
			'innerBlocks' => submenuColorsItems( $submenuAttributes ),
		],
	] );
}

beforeEach( function (): void {
	app( NavigationOverlayTracker::class )->reset();
} );

it( 'colors every submenu container with the preset submenu colors', function (): void {
	$html = renderSubmenuColors( [ 'overlayBackgroundColor' => 'dark-blue', 'overlayTextColor' => 'white' ] );

	expect( substr_count( $html, '<ul class="wp-block-navigation__submenu-container has-dark-blue-background-color has-background has-white-color has-text-color' ) )
		->toBe( 2 );
} );

it( 'colors the submenu containers with custom submenu colors', function (): void {
	$html = renderSubmenuColors( [ 'customOverlayBackgroundColor' => '#0a0d3a', 'customOverlayTextColor' => '#ffffff' ] );

	expect( substr_count( $html, '<ul class="wp-block-navigation__submenu-container has-background has-text-color" style="background-color: #0a0d3a; color: #ffffff">' ) )
		->toBe( 2 );
} );

it( 'drops a custom submenu color that is not a safe CSS value', function (): void {
	$html = renderSubmenuColors( [ 'customOverlayBackgroundColor' => 'red; position: fixed' ] );

	expect( $html )
		->toContain( '<ul class="wp-block-navigation__submenu-container">' )
		->not->toContain( 'position: fixed' );
} );

it( 'leaves the submenu containers uncolored without submenu colors', function (): void {
	$html = renderSubmenuColors( [ 'textColor' => 'text-muted', 'backgroundColor' => 'dark-blue' ] );

	expect( substr_count( $html, '<ul class="wp-block-navigation__submenu-container">' ) )->toBe( 2 );
} );

it( 'ignores submenu colors stored on the submenu itself', function (): void {
	$html = renderSubmenuColors( [], [ '_veNavigation' => [ 'overlayBackgroundColor' => 'red', 'customOverlayTextColor' => '#f00' ] ] );

	expect( $html )
		->not->toContain( 'has-red-background-color' )
		->not->toContain( '#f00' );
} );

it( 'colors the submenus of a location-based menu', function (): void {
	app()->bind( NavigationBlockRefResolver::class, fn () => new class extends NavigationBlockRefResolver {
		/**
		 * @param  array<string, mixed>  $block
		 *
		 * @return array<string, mixed>
		 */
		protected function resolveBlock( array $block, string $theme ): array
		{
			if ( 'core/navigation' === ( $block['name'] ?? null ) && isset( $block['attributes']['__unstableLocation'] ) ) {
				$block['innerBlocks'] = submenuColorsItems();
			}

			return $block;
		}
	} );

	$tree = [ [
		'name'        => 'core/navigation',
		'attributes'  => [ '__unstableLocation' => 'primary', 'overlayMenu' => 'never', 'overlayBackgroundColor' => 'dark-blue' ],
		'innerBlocks' => [],
	] ];

	$html = Blade::render( '<x-ve-blocks :tree="$tree" default-theme="site-theme" />', [ 'tree' => $tree ] );

	expect( substr_count( $html, 'wp-block-navigation__submenu-container has-dark-blue-background-color has-background' ) )->toBe( 2 );
} );
