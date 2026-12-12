<?php

/**
 * The Cover block's focal point, parallax and repeated background on the
 * front end (#1241): the editor's `save()` positions the background image
 * on the focal point and paints a parallax or repeated background as a
 * CSS background, and the renderer used to drop all three.
 *
 * @since 1.22.2
 */

declare( strict_types=1 );

use ArtisanPackUI\VisualEditorRendererBlade\Support\FocalPoint;
use Illuminate\Support\Facades\Blade;

/**
 * Render a tree through `<x-ve-blocks>`.
 *
 * @param  array<int, array<string, mixed>>  $tree
 */
function renderCoverFocalTree( array $tree ): string
{
	return Blade::render( '<x-ve-blocks :tree="$tree" :trust-resolved="true" />', [ 'tree' => $tree ] );
}

/**
 * Render a single cover through `<x-ve-blocks>`.
 *
 * @param  array<string, mixed>  $attributes
 */
function renderCoverFocalBlock( array $attributes, string $name = 'core/cover' ): string
{
	return renderCoverFocalTree( [ [ 'clientId' => 'c1', 'name' => $name, 'attributes' => $attributes, 'innerBlocks' => [] ] ] );
}

describe( 'FocalPoint::position()', function (): void {
	it( 'turns a focal point into a percentage position', function ( mixed $focalPoint, string $expected ): void {
		expect( FocalPoint::position( $focalPoint ) )->toBe( $expected );
	} )->with( [
		'off-centre'     => [ [ 'x' => 0.2, 'y' => 0.8 ], '20% 80%' ],
		'corners'        => [ [ 'x' => 0, 'y' => 1 ], '0% 100%' ],
		'rounds'         => [ [ 'x' => 0.333, 'y' => 0.6667 ], '33% 67%' ],
		'missing x'      => [ [ 'y' => 0.25 ], '50% 25%' ],
		'missing y'      => [ [ 'x' => 0.75 ], '75% 50%' ],
		'empty array'    => [ [], '50% 50%' ],
	] );

	it( 'drops an invalid focal point', function ( mixed $focalPoint ): void {
		expect( FocalPoint::position( $focalPoint ) )->toBeNull();
	} )->with( [
		'out-of-range axis' => [ [ 'x' => 1.5, 'y' => 0 ] ],
		'negative axis'     => [ [ 'x' => 0.5, 'y' => -0.1 ] ],
		'numeric string'    => [ [ 'x' => '0.5', 'y' => 0 ] ],
		'hostile string'    => [ [ 'x' => '0;position:fixed', 'y' => 0 ] ],
		'boolean'           => [ [ 'x' => true, 'y' => 0 ] ],
		'null axis'         => [ [ 'x' => null, 'y' => 0 ] ],
		'not-a-number'      => [ [ 'x' => NAN, 'y' => 0 ] ],
		'non-array'         => [ 'top' ],
		'null'              => [ null ],
	] );
} );

describe( 'cover focal point (#1241)', function (): void {
	it( 'positions the background image on the focal point', function ( string $name ): void {
		$html = renderCoverFocalBlock( [
			'url'        => 'https://example.com/cover.jpg',
			'focalPoint' => [ 'x' => 0.2, 'y' => 0.8 ],
		], $name );

		expect( $html )->toContain( '<img class="wp-block-cover__image-background" alt="" src="https://example.com/cover.jpg" style="object-position: 20% 80%;" data-object-fit="cover" data-object-position="20% 80%"' );
	} )->with( [ 'core/cover', 'artisanpack/cover' ] );

	it( 'leaves the image unpositioned without a focal point', function (): void {
		$html = renderCoverFocalBlock( [ 'url' => 'https://example.com/cover.jpg' ] );

		expect( $html )->toContain( '<img class="wp-block-cover__image-background" alt="" src="https://example.com/cover.jpg"' )
			->and( $html )->not->toContain( 'object-position' )
			->and( $html )->not->toContain( 'data-object-fit' );
	} );

	it( 'drops an invalid focal point', function ( mixed $focalPoint ): void {
		$html = renderCoverFocalBlock( [
			'url'        => 'https://example.com/cover.jpg',
			'focalPoint' => $focalPoint,
		] );

		expect( $html )->not->toContain( 'object-position' )
			->and( $html )->not->toContain( 'position:fixed' );
	} )->with( [
		'out-of-range axis' => [ [ 'x' => 1.5, 'y' => 0 ] ],
		'hostile string'    => [ [ 'x' => '0;position:fixed', 'y' => 0 ] ],
		'non-array'         => [ 'top' ],
	] );

	it( 'positions the featured image when "Use featured image" is on', function (): void {
		$html = renderCoverFocalBlock( [
			'useFeaturedImage'  => true,
			'_resolvedImageUrl' => 'https://example.com/featured.jpg',
			'_resolvedImageAlt' => 'Featured',
			'focalPoint'        => [ 'x' => 0.1, 'y' => 0.9 ],
		] );

		expect( $html )->toContain( '<img class="wp-block-cover__image-background" alt="Featured" src="https://example.com/featured.jpg" style="object-position: 10% 90%;"' );
	} );
} );

describe( 'cover parallax and repeated background (#1241)', function (): void {
	it( 'paints a parallax background on a div at the focal point', function (): void {
		$html = renderCoverFocalBlock( [
			'url'         => 'https://example.com/cover.jpg',
			'hasParallax' => true,
			'focalPoint'  => [ 'x' => 0.2, 'y' => 0.8 ],
		] );

		expect( $html )->toContain( '<div class="wp-block-cover__image-background has-parallax" style="background-position: 20% 80%; background-image: url(&#039;https://example.com/cover.jpg&#039;);"></div>' )
			->and( $html )->toContain( 'class="wp-block-cover is-dark is-layout-flex wp-block-cover-is-layout-flex has-parallax' )
			->and( $html )->not->toContain( '<img' );
	} );

	it( 'paints a repeated background on a div, centred without a focal point', function (): void {
		$html = renderCoverFocalBlock( [
			'url'        => 'https://example.com/cover.jpg',
			'isRepeated' => true,
		] );

		expect( $html )->toContain( '<div class="wp-block-cover__image-background is-repeated" style="background-position: 50% 50%; background-image: url(&#039;https://example.com/cover.jpg&#039;);"></div>' )
			->and( $html )->not->toContain( '<img' );
	} );

	it( 'carries both classes when the background is fixed and repeated', function (): void {
		$html = renderCoverFocalBlock( [
			'url'         => 'https://example.com/cover.jpg',
			'hasParallax' => true,
			'isRepeated'  => true,
		] );

		expect( $html )->toContain( 'class="wp-block-cover__image-background has-parallax is-repeated"' );
	} );

	it( 'labels the background with the alt text', function (): void {
		$html = renderCoverFocalBlock( [
			'url'         => 'https://example.com/cover.jpg',
			'alt'         => 'A "quoted" mountain',
			'hasParallax' => true,
		] );

		expect( $html )->toContain( '<div role="img" aria-label="A &quot;quoted&quot; mountain" class="wp-block-cover__image-background has-parallax"' );
	} );

	it( 'leaves an unlabelled background out of the accessibility tree', function (): void {
		$html = renderCoverFocalBlock( [
			'url'         => 'https://example.com/cover.jpg',
			'hasParallax' => true,
		] );

		expect( $html )->not->toContain( 'role="img"' )
			->and( $html )->not->toContain( 'aria-label' );
	} );

	it( 'keeps the URL inside the CSS url() token', function (): void {
		$html = renderCoverFocalBlock( [
			'url'         => "https://example.com/a b');background:red;x:url('.jpg",
			'hasParallax' => true,
		] );

		expect( $html )->toContain( 'url(&#039;https://example.com/a%20b%27%29%3Bbackground:red%3Bx:url%28%27.jpg&#039;)' )
			->and( $html )->not->toContain( 'background:red;' );
	} );

	it( 'renders no background for an unsafe URL', function ( string $url ): void {
		$html = renderCoverFocalBlock( [
			'url'        => $url,
			'isRepeated' => true,
		] );

		expect( $html )->not->toContain( 'wp-block-cover__image-background' )
			->and( $html )->not->toContain( 'javascript' );
	} )->with( [
		'javascript' => [ 'javascript:alert(1)' ],
		'data'       => [ 'data:image/svg+xml,<svg onload=alert(1)>' ],
	] );

	it( 'leaves the page priority image to the next image', function (): void {
		$html = renderCoverFocalTree( [
			[ 'clientId' => 'c1', 'name' => 'core/cover', 'attributes' => [ 'url' => 'https://example.com/cover.jpg', 'hasParallax' => true ], 'innerBlocks' => [] ],
			[ 'clientId' => 'c2', 'name' => 'core/cover', 'attributes' => [ 'url' => 'https://example.com/second.jpg' ], 'innerBlocks' => [] ],
		] );

		expect( $html )->toMatch( '/<img class="wp-block-cover__image-background" alt="" src="https:\/\/example\.com\/second\.jpg"[^>]*fetchpriority="high"/' );
	} );
} );
