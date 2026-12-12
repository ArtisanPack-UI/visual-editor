<?php

/**
 * {@see NavigationIconResolver} — the navigation item icon lookup the
 * Blade renderer uses and React / Vue hosts run over their trees (#1229).
 *
 * @since 1.22.0
 */

declare( strict_types=1 );

use ArtisanPackUI\VisualEditor\Services\Icon\IconSvgResolver;
use ArtisanPackUI\VisualEditor\Services\Icon\NavigationIconResolver;

/**
 * A resolver over the bundled Font Awesome Free `fas` set.
 */
function navigationIconResolverFixture(): NavigationIconResolver
{
	return new NavigationIconResolver( new IconSvgResolver( [
		'fas' => dirname( __DIR__, 5 ) . '/resources/icons/font-awesome/fas',
	] ) );
}

it( 'resolves an icon reference to wrapper-filling svg', function (): void {
	expect( navigationIconResolverFixture()->resolve( [ 'set' => 'fas', 'name' => 'house' ] ) )
		->toStartWith( '<svg width="100%" height="100%" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">' )
		->toEndWith( '</svg>' );
} );

it( 'accepts object and JSON-string references', function ( mixed $icon ): void {
	expect( navigationIconResolverFixture()->resolve( $icon ) )->toStartWith( '<svg width="100%"' );
} )->with( [
	'stdClass' => [ (object) [ 'set' => 'fas', 'name' => 'house' ] ],
	'json'     => [ '{"set":"fas","name":"house"}' ],
] );

it( 'resolves nothing for an unknown or invalid reference', function ( mixed $icon ): void {
	expect( navigationIconResolverFixture()->resolve( $icon ) )->toBe( '' );
} )->with( [
	'unknown name' => [ [ 'set' => 'fas', 'name' => 'missing' ] ],
	'unknown set'  => [ [ 'set' => 'far', 'name' => 'house' ] ],
	'parent hop'   => [ [ 'set' => 'fas', 'name' => 'a..b' ] ],
	'bad set'      => [ [ 'set' => '../fas', 'name' => 'house' ] ],
	'null'         => [ null ],
	'string'       => [ 'fas:house' ],
] );

it( 'stamps every navigation item at any depth and leaves other blocks alone', function (): void {
	$tree = navigationIconResolverFixture()->stampTree( [
		[
			'name'        => 'core/navigation',
			'attributes'  => [],
			'innerBlocks' => [
				[
					'name'        => 'core/navigation-submenu',
					'attributes'  => [ 'label' => 'Services', 'icon' => [ 'set' => 'fas', 'name' => 'house' ] ],
					'innerBlocks' => [
						[
							'name'        => 'core/navigation-link',
							'attributes'  => [ 'label' => 'Design', 'icon' => [ 'set' => 'fas', 'name' => 'house' ] ],
							'innerBlocks' => [],
						],
					],
				],
				[ 'blockName' => 'core/navigation-link', 'attrs' => [ 'icon' => [ 'set' => 'fas', 'name' => 'house' ] ], 'innerBlocks' => [] ],
			],
		],
		[ 'name' => 'core/paragraph', 'attributes' => [ 'icon' => [ 'set' => 'fas', 'name' => 'house' ] ], 'innerBlocks' => [] ],
	] );

	$items = $tree[0]['innerBlocks'];

	expect( $items[0]['attributes']['_resolvedIconSvg'] )->toStartWith( '<svg width="100%"' )
		->and( $items[0]['innerBlocks'][0]['attributes']['_resolvedIconSvg'] )->toStartWith( '<svg width="100%"' )
		->and( $items[1]['attrs']['_resolvedIconSvg'] )->toStartWith( '<svg width="100%"' )
		->and( $tree[0]['attributes'] )->not->toHaveKey( '_resolvedIconSvg' )
		->and( $tree[1]['attributes'] )->not->toHaveKey( '_resolvedIconSvg' );
} );

it( 'replaces a saved _resolvedIconSvg and removes one that no longer resolves', function (): void {
	$tree = navigationIconResolverFixture()->stampTree( [
		[
			'name'        => 'core/navigation-link',
			'attributes'  => [ 'icon' => [ 'set' => 'fas', 'name' => 'house' ], '_resolvedIconSvg' => '<svg onload="x"/>' ],
			'innerBlocks' => [],
		],
		[
			'name'        => 'core/navigation-link',
			'attributes'  => [ 'icon' => [ 'set' => 'fas', 'name' => 'missing' ], '_resolvedIconSvg' => '<svg onload="x"/>' ],
			'innerBlocks' => [],
		],
		[
			'name'        => 'core/navigation-link',
			'attributes'  => [ '_resolvedIconSvg' => '<svg onload="x"/>' ],
			'innerBlocks' => [],
		],
	] );

	expect( $tree[0]['attributes']['_resolvedIconSvg'] )->not->toContain( 'onload' )
		->and( $tree[1]['attributes'] )->not->toHaveKey( '_resolvedIconSvg' )
		->and( $tree[2]['attributes'] )->not->toHaveKey( '_resolvedIconSvg' );
} );

it( 'sizes svg to its wrapper whatever the width / height quoting', function (): void {
	expect( IconSvgResolver::fillWrapper( '<svg width=24 height="24" viewBox="0 0 24 24"><path/></svg>' ) )
		->toBe( '<svg width="100%" height="100%" viewBox="0 0 24 24"><path/></svg>' );
} );
