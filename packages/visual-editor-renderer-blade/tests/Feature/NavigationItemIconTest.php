<?php

/**
 * The optional icon on `core/navigation-link` and
 * `core/navigation-submenu` (#1229).
 *
 * An `icon` reference (`{ set, name }`, the Icon block's `iconRef` shape)
 * renders as an `aria-hidden` span holding the registry SVG, inside the
 * item's content and before its label. An unknown or invalid icon renders
 * nothing, and a `_resolvedIconSvg` saved in the tree is never trusted.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditorRendererBlade
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.22.0
 */

declare( strict_types=1 );

use ArtisanPackUI\VisualEditorRendererBlade\BlockRenderer;
use Illuminate\Support\Facades\Blade;

/**
 * @param  string                $name        Block name.
 * @param  array<string, mixed>  $attributes  Block attributes.
 * @param  array<int, mixed>     $inner       Inner blocks.
 *
 * @return array<string, mixed>
 */
function navigationIconItem( string $name, array $attributes, array $inner = [] ): array
{
	return [ 'name' => $name, 'attributes' => $attributes, 'innerBlocks' => $inner ];
}

it( 'renders a link icon inside the content, before the label', function (): void {
	$html = app( BlockRenderer::class )->render( [
		navigationIconItem( 'core/navigation-link', [
			'label'       => 'Design',
			'url'         => '/design',
			'description' => 'Sites that convert',
			'icon'        => [ 'set' => 'fas', 'name' => 'house' ],
		] ),
	] );

	expect( $html )
		->toMatch( '#<a class="wp-block-navigation-item__content" href="/design"><span class="wp-block-navigation-item__icon" aria-hidden="true"><svg width="100%" height="100%" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">.*?</svg></span><span class="wp-block-navigation-item__label">Design</span><span class="wp-block-navigation-item__description">Sites that convert</span></a>#s' );
} );

it( 'renders a submenu icon inside its own content only', function (): void {
	$html = app( BlockRenderer::class )->render( [
		navigationIconItem( 'core/navigation-submenu', [
			'label' => 'Services',
			'url'   => '/services',
			'icon'  => [ 'set' => 'fas', 'name' => 'house' ],
		], [
			navigationIconItem( 'core/navigation-link', [ 'label' => 'Design', 'url' => '/design' ] ),
		] ),
	] );

	expect( $html )
		->toMatch( '#<a class="wp-block-navigation-item__content" href="/services"><span class="wp-block-navigation-item__icon" aria-hidden="true"><svg [^>]*>.*?</svg></span><span class="wp-block-navigation-item__label">Services</span></a>#s' )
		->and( substr_count( $html, 'wp-block-navigation-item__icon' ) )->toBe( 1 );
} );

it( 'accepts a JSON-encoded icon reference', function (): void {
	$html = app( BlockRenderer::class )->render( [
		navigationIconItem( 'core/navigation-link', [
			'label' => 'Home',
			'icon'  => '{"set":"fab","name":"github"}',
		] ),
	] );

	expect( $html )->toContain( '<span class="wp-block-navigation-item__icon" aria-hidden="true"><svg width="100%" height="100%"' );
} );

it( 'renders nothing for an unknown or invalid icon', function ( mixed $icon ): void {
	$html = app( BlockRenderer::class )->render( [
		navigationIconItem( 'core/navigation-link', [ 'label' => 'Home', 'url' => '/home', 'icon' => $icon ] ),
	] );

	expect( $html )
		->not->toContain( 'wp-block-navigation-item__icon' )
		->toContain( '<a class="wp-block-navigation-item__content" href="/home"><span class="wp-block-navigation-item__label">Home</span></a>' );
} )->with( [
	'unknown name'   => [ [ 'set' => 'fas', 'name' => 'no-such-icon-anywhere' ] ],
	'unknown set'    => [ [ 'set' => 'nope', 'name' => 'house' ] ],
	'path traversal' => [ [ 'set' => 'fas', 'name' => '../../../composer' ] ],
	'missing name'   => [ [ 'set' => 'fas' ] ],
	'not an object'  => [ 'fas:house' ],
] );

it( 'ignores a saved _resolvedIconSvg and re-resolves the icon', function (): void {
	$rendered = Blade::render( '<x-ve-blocks :tree="$tree" />', [
		'tree' => [
			navigationIconItem( 'core/navigation-link', [
				'label'            => 'Home',
				'_resolvedIconSvg' => '<svg onload="alert(1)"></svg>',
			] ),
			navigationIconItem( 'core/navigation-link', [
				'label'            => 'About',
				'icon'             => [ 'set' => 'fas', 'name' => 'house' ],
				'_resolvedIconSvg' => '<svg onload="alert(2)"></svg>',
			] ),
		],
	] );

	expect( $rendered )
		->not->toContain( 'onload' )
		->and( substr_count( $rendered, 'wp-block-navigation-item__icon' ) )->toBe( 1 );
} );

it( 'prints only an svg element from a trusted _resolvedIconSvg', function (): void {
	$html = app( BlockRenderer::class )->render( [
		navigationIconItem( 'core/navigation-link', [
			'label'            => 'Home',
			'_resolvedIconSvg' => '<img src="x" onerror="alert(1)">',
		] ),
		navigationIconItem( 'core/navigation-link', [
			'label'            => 'About',
			'_resolvedIconSvg' => '  <svg viewBox="0 0 1 1"></svg> ',
		] ),
	] );

	expect( $html )
		->not->toContain( 'onerror' )
		->toContain( '<span class="wp-block-navigation-item__icon" aria-hidden="true"><svg viewBox="0 0 1 1"></svg></span><span class="wp-block-navigation-item__label">About</span>' );
} );
