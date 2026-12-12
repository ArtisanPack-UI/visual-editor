<?php

/**
 * Submenu toggles on `core/navigation-submenu` (#1228).
 *
 * WordPress parity (`render_block_core_navigation_submenu()`): the parent
 * navigation's `showSubmenuIcon` and submenu visibility reach every
 * submenu below it. Hover submenus get `open-on-hover-click` and a
 * chevron toggle after their link while the icon is on; `click` submenus
 * render the parent item as the toggle button with `open-on-click`; with
 * the icon off, hover submenus render the link alone. The navigation's
 * inline controller flips the toggles' `aria-expanded`, so it is emitted
 * for a navigation without an overlay too.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditor
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.22.0
 */

declare( strict_types=1 );

use ArtisanPackUI\VisualEditor\SiteEditor\NavigationBlockRefResolver;
use ArtisanPackUI\VisualEditorRendererBlade\BlockRenderer;
use ArtisanPackUI\VisualEditorRendererBlade\Services\NavigationOverlayTracker;
use Illuminate\Support\Facades\Blade;

/**
 * The chevron WordPress prints in a submenu toggle.
 *
 * @since 1.22.0
 */
function submenuToggleIcon(): string
{
	return '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true" focusable="false"><path d="M1.50002 4L6.00002 8L10.5 4" stroke-width="1.5"></path></svg>';
}

/**
 * A `core/navigation` holding a `Services` submenu (with a nested `Build`
 * submenu) and a `Home` link.
 *
 * @since 1.22.0
 *
 * @param  array<string, mixed>  $navigationAttributes  Navigation attributes.
 * @param  array<string, mixed>  $submenuAttributes     Extra attributes for the `Services` submenu.
 *
 * @return array<int, array<string, mixed>>
 */
function submenuToggleTree( array $navigationAttributes = [], array $submenuAttributes = [] ): array
{
	return [
		[
			'name'        => 'core/navigation',
			'attributes'  => array_merge( [ 'overlayMenu' => 'never' ], $navigationAttributes ),
			'innerBlocks' => [
				[ 'name' => 'core/navigation-link', 'attributes' => [ 'label' => 'Home', 'url' => '/' ], 'innerBlocks' => [] ],
				[
					'name'        => 'core/navigation-submenu',
					'attributes'  => array_merge( [ 'label' => 'Services', 'url' => '/services' ], $submenuAttributes ),
					'innerBlocks' => [
						[ 'name' => 'core/navigation-link', 'attributes' => [ 'label' => 'Design', 'url' => '/services/design' ], 'innerBlocks' => [] ],
						[
							'name'        => 'core/navigation-submenu',
							'attributes'  => [ 'label' => 'Build', 'url' => '/services/build' ],
							'innerBlocks' => [
								[ 'name' => 'core/navigation-link', 'attributes' => [ 'label' => 'Apps', 'url' => '/services/build/apps' ], 'innerBlocks' => [] ],
							],
						],
					],
				],
			],
		],
	];
}

/**
 * Render a block tree through the Blade renderer.
 *
 * @since 1.22.0
 *
 * @param  array<int, array<string, mixed>>  $tree  Block tree.
 */
function renderSubmenuToggleTree( array $tree ): string
{
	return app( BlockRenderer::class )->render( $tree );
}

beforeEach( function (): void {
	app( NavigationOverlayTracker::class )->reset();
} );

it( 'renders a hover-click toggle after the link by default', function (): void {
	$html = renderSubmenuToggleTree( submenuToggleTree() );

	expect( $html )
		->toContain( 'class="wp-block-navigation-item wp-block-navigation-submenu has-child open-on-hover-click"' )
		->toContain(
			'<a class="wp-block-navigation-item__content" href="/services"><span class="wp-block-navigation-item__label">Services</span></a>'
			. '<button aria-label="Services submenu" class="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle" aria-expanded="false">'
			. submenuToggleIcon() . '</button>',
		)
		->not->toContain( 'open-on-click' );
} );

it( 'hands the navigation settings to nested submenus', function (): void {
	$html = renderSubmenuToggleTree( submenuToggleTree() );

	expect( substr_count( $html, 'open-on-hover-click' ) )->toBe( 2 )
		->and( $html )->toContain( 'aria-label="Build submenu" class="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle"' );
} );

it( 'renders the parent item as the toggle button when submenus open on click', function (): void {
	$html = renderSubmenuToggleTree( submenuToggleTree( [ 'openSubmenusOnClick' => true ] ) );

	expect( $html )
		->toContain( 'class="wp-block-navigation-item wp-block-navigation-submenu has-child open-on-click"' )
		->toContain(
			'<button aria-label="Services submenu" class="wp-block-navigation-item__content wp-block-navigation-submenu__toggle" aria-expanded="false">'
			. '<span class="wp-block-navigation-item__label">Services</span></button>'
			. '<span class="wp-block-navigation__submenu-icon">' . submenuToggleIcon() . '</span>',
		)
		->not->toContain( 'href="/services"' )
		->not->toContain( 'open-on-hover-click' )
		->and( substr_count( $html, 'open-on-click' ) )->toBe( 2 );
} );

it( 'reads the editor\'s submenuVisibility, with the legacy openSubmenusOnClick winning', function (): void {
	$click  = renderSubmenuToggleTree( submenuToggleTree( [ 'submenuVisibility' => 'click' ] ) );
	$legacy = renderSubmenuToggleTree( submenuToggleTree( [ 'submenuVisibility' => 'click', 'openSubmenusOnClick' => false ] ) );
	$always = renderSubmenuToggleTree( submenuToggleTree( [ 'submenuVisibility' => 'always' ] ) );

	expect( $click )->toContain( 'has-child open-on-click"' )
		->and( $legacy )->toContain( 'has-child open-on-hover-click"' )->not->toContain( 'open-on-click' )
		->and( $always )->toContain( 'has-child open-always"' )
		->and( $always )->toContain( 'href="/services"' )
		->and( $always )->toContain( 'class="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle"' );
} );

it( 'renders the link alone when the navigation hides submenu icons', function (): void {
	$html = renderSubmenuToggleTree( submenuToggleTree( [ 'showSubmenuIcon' => false ] ) );

	expect( $html )
		->toContain( 'class="wp-block-navigation-item wp-block-navigation-submenu has-child"' )
		->toContain( '<a class="wp-block-navigation-item__content" href="/services"><span class="wp-block-navigation-item__label">Services</span></a>' )
		->not->toContain( 'wp-block-navigation-submenu__toggle' )
		->not->toContain( 'open-on-' )
		->not->toContain( '<script>' );
} );

it( 'overwrites a stored _veNavigation with the navigation settings', function (): void {
	$html = renderSubmenuToggleTree( submenuToggleTree( [], [ '_veNavigation' => [ 'showSubmenuIcon' => false, 'submenuVisibility' => 'click' ] ] ) );

	expect( $html )
		->toContain( 'aria-label="Services submenu" class="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle"' )
		->not->toContain( 'open-on-click' );
} );

it( 'prints no toggle for a submenu outside a navigation or one with no items', function (): void {
	$outside = renderSubmenuToggleTree( [
		[ 'name' => 'core/navigation-submenu', 'attributes' => [ 'label' => 'Loose', 'url' => '/loose' ], 'innerBlocks' => [
			[ 'name' => 'core/navigation-link', 'attributes' => [ 'label' => 'Child', 'url' => '/child' ], 'innerBlocks' => [] ],
		] ],
	] );

	$empty = renderSubmenuToggleTree( [
		[ 'name' => 'core/navigation', 'attributes' => [ 'overlayMenu' => 'never' ], 'innerBlocks' => [
			[ 'name' => 'core/navigation-submenu', 'attributes' => [ 'label' => 'Empty', 'url' => '/empty' ], 'innerBlocks' => [] ],
		] ],
	] );

	expect( $outside )->not->toContain( 'wp-block-navigation-submenu__toggle' )->not->toContain( 'open-on-' )
		->and( $empty )->toContain( 'has-child open-on-hover-click"' )->not->toContain( 'wp-block-navigation-submenu__toggle' );
} );

it( 'lets a nested navigation hand its own settings to its submenus', function (): void {
	$tree = submenuToggleTree( [ 'openSubmenusOnClick' => true ] );

	$tree[0]['innerBlocks'][] = [
		'name'        => 'core/navigation',
		'attributes'  => [ 'overlayMenu' => 'never', 'showSubmenuIcon' => false ],
		'innerBlocks' => [
			[ 'name' => 'core/navigation-submenu', 'attributes' => [ 'label' => 'Inner', 'url' => '/inner' ], 'innerBlocks' => [
				[ 'name' => 'core/navigation-link', 'attributes' => [ 'label' => 'Child', 'url' => '/child' ], 'innerBlocks' => [] ],
			] ],
		],
	];

	$html = renderSubmenuToggleTree( $tree );

	expect( $html )
		->toContain( '<a class="wp-block-navigation-item__content" href="/inner">' )
		->not->toContain( 'Inner submenu' )
		->and( substr_count( $html, 'open-on-click' ) )->toBe( 2 );
} );

it( 'emits the toggle controller once for a navigation without an overlay', function (): void {
	$html = renderSubmenuToggleTree( [ ...submenuToggleTree(), ...submenuToggleTree() ] );

	expect( substr_count( $html, '<script>' ) )->toBe( 1 )
		->and( $html )->toContain( 'window.__apNavSubmenuInit' )
		->and( $html )->toContain( 'wp-block-navigation-submenu__toggle' );
} );

it( 'emits the toggle controller with the overlay controller', function (): void {
	$html = renderSubmenuToggleTree( submenuToggleTree( [ 'overlayMenu' => 'mobile' ] ) );

	expect( substr_count( $html, '<script>' ) )->toBe( 1 )
		->and( $html )->toContain( 'window.__apNavSubmenuInit' )
		->and( $html )->toContain( 'window.__apNavOverlayInit' );
} );

it( 'hands the settings to the submenus of a location-based menu', function (): void {
	app()->bind( NavigationBlockRefResolver::class, fn () => new class extends NavigationBlockRefResolver {
		/**
		 * @param  array<string, mixed>  $block
		 *
		 * @return array<string, mixed>
		 */
		protected function resolveBlock( array $block, string $theme ): array
		{
			if ( 'core/navigation' === ( $block['name'] ?? null ) && isset( $block['attributes']['__unstableLocation'] ) ) {
				$block['innerBlocks'] = submenuToggleTree()[0]['innerBlocks'];
			}

			return $block;
		}
	} );

	$tree = [ [ 'name' => 'core/navigation', 'attributes' => [ '__unstableLocation' => 'primary', 'overlayMenu' => 'never', 'openSubmenusOnClick' => true ], 'innerBlocks' => [] ] ];

	$html = Blade::render( '<x-ve-blocks :tree="$tree" default-theme="site-theme" />', [ 'tree' => $tree ] );

	expect( $html )
		->toContain( 'aria-label="Services submenu" class="wp-block-navigation-item__content wp-block-navigation-submenu__toggle"' )
		->and( substr_count( $html, 'open-on-click' ) )->toBe( 2 );
} );
