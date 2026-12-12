<?php

declare( strict_types=1 );

use ArtisanPackUI\VisualEditor\Resources\TaxonomyRegistry;

it( 'falls back to the category/post_tag defaults when the config is empty', function (): void {
	config()->set( 'artisanpack.visual-editor.taxonomies', [] );

	expect( TaxonomyRegistry::fromConfig() )->toBe( [
		[ 'slug' => 'category', 'label' => 'Category', 'plural' => 'Categories' ],
		[ 'slug' => 'post_tag', 'label' => 'Tag', 'plural' => 'Tags' ],
	] );
} );

it( 'normalises string-label entries and derives the plural', function (): void {
	config()->set( 'artisanpack.visual-editor.taxonomies', [
		'category' => 'Category',
		'genre'    => 'Genre',
	] );

	expect( TaxonomyRegistry::fromConfig() )->toBe( [
		[ 'slug' => 'category', 'label' => 'Category', 'plural' => 'Categories' ],
		[ 'slug' => 'genre', 'label' => 'Genre', 'plural' => 'Genres' ],
	] );
} );

it( 'honours an explicit label and plural from an array entry', function (): void {
	config()->set( 'artisanpack.visual-editor.taxonomies', [
		'topic' => [ 'label' => 'Topic', 'plural' => 'Topical Areas' ],
	] );

	expect( TaxonomyRegistry::fromConfig() )->toBe( [
		[ 'slug' => 'topic', 'label' => 'Topic', 'plural' => 'Topical Areas' ],
	] );
} );

it( 'derives a title-cased label from the slug when none is given', function (): void {
	config()->set( 'artisanpack.visual-editor.taxonomies', [
		'product_line' => [ 'plural' => 'Product Lines' ],
	] );

	expect( TaxonomyRegistry::fromConfig() )->toBe( [
		[ 'slug' => 'product_line', 'label' => 'Product Line', 'plural' => 'Product Lines' ],
	] );
} );

it( 'deduplicates entries whose keys collapse to the same normalised slug', function (): void {
	config()->set( 'artisanpack.visual-editor.taxonomies', [
		'Genre'   => 'Genre',
		' genre ' => 'Padded',
		'genre'   => 'Duplicate',
		'topic'   => 'Topic',
	] );

	expect( TaxonomyRegistry::fromConfig() )->toBe( [
		[ 'slug' => 'genre', 'label' => 'Genre', 'plural' => 'Genres' ],
		[ 'slug' => 'topic', 'label' => 'Topic', 'plural' => 'Topics' ],
	] );
} );

it( 'drops entries whose slug is outside the safe identifier set', function (): void {
	config()->set( 'artisanpack.visual-editor.taxonomies', [
		'bad slug' => 'Bad',
		'genre'    => 'Genre',
	] );

	expect( TaxonomyRegistry::fromConfig() )->toBe( [
		[ 'slug' => 'genre', 'label' => 'Genre', 'plural' => 'Genres' ],
	] );
} );

it( 'keeps a declared postTypes list', function (): void {
	config()->set( 'artisanpack.visual-editor.taxonomies', [
		'package' => [ 'label' => 'Package', 'postTypes' => [ 'post', 'case-study' ] ],
	] );

	expect( TaxonomyRegistry::fromConfig() )->toBe( [
		[ 'slug' => 'package', 'label' => 'Package', 'plural' => 'Packages', 'postTypes' => [ 'post', 'case-study' ] ],
	] );
} );

it( 'drops unsafe and duplicate postTypes values', function (): void {
	config()->set( 'artisanpack.visual-editor.taxonomies', [
		'package' => [ 'label' => 'Package', 'postTypes' => [ ' post ', 'post', 'bad type', 7 ] ],
	] );

	expect( TaxonomyRegistry::fromConfig()[0]['postTypes'] )->toBe( [ 'post' ] );
} );

it( 'omits postTypes when none survive', function (): void {
	config()->set( 'artisanpack.visual-editor.taxonomies', [
		'package' => [ 'label' => 'Package', 'postTypes' => [ 'bad type' ] ],
		'genre'   => [ 'label' => 'Genre', 'postTypes' => 'post' ],
	] );

	expect( TaxonomyRegistry::fromConfig() )->toBe( [
		[ 'slug' => 'package', 'label' => 'Package', 'plural' => 'Packages' ],
		[ 'slug' => 'genre', 'label' => 'Genre', 'plural' => 'Genres' ],
	] );
} );

describe( 'ap.visualEditor.taxonomies filter (#1238)', function (): void {
	afterEach( function (): void {
		removeAllFilters( TaxonomyRegistry::FILTER );
	} );

	it( 'adds contributed taxonomies after the defaults when the config is empty', function (): void {
		config()->set( 'artisanpack.visual-editor.taxonomies', [] );

		addFilter( TaxonomyRegistry::FILTER, function ( array $taxonomies ): array {
			$taxonomies['portfolio-category'] = [ 'label' => 'Portfolio Category', 'postTypes' => [ 'portfolio' ] ];

			return $taxonomies;
		} );

		expect( array_column( TaxonomyRegistry::fromConfig(), 'slug' ) )
			->toBe( [ 'category', 'post_tag', 'portfolio-category' ] )
			->and( TaxonomyRegistry::fromConfig()[2] )->toBe( [
				'slug'      => 'portfolio-category',
				'label'     => 'Portfolio Category',
				'plural'    => 'Portfolio Categories',
				'postTypes' => [ 'portfolio' ],
			] );
	} );

	it( 'lets a config entry win over a contributed one with the same slug', function (): void {
		config()->set( 'artisanpack.visual-editor.taxonomies', [ 'genre' => 'Genre' ] );

		addFilter( TaxonomyRegistry::FILTER, function ( array $taxonomies ): array {
			$taxonomies['genre'] = 'Contributed Genre';
			$taxonomies['topic'] = 'Topic';

			return $taxonomies;
		} );

		expect( TaxonomyRegistry::fromConfig() )->toBe( [
			[ 'slug' => 'genre', 'label' => 'Genre', 'plural' => 'Genres' ],
			[ 'slug' => 'topic', 'label' => 'Topic', 'plural' => 'Topics' ],
		] );
	} );

	it( 'ignores a filter that returns a non-array', function (): void {
		config()->set( 'artisanpack.visual-editor.taxonomies', [ 'genre' => 'Genre' ] );

		addFilter( TaxonomyRegistry::FILTER, fn (): string => 'nope' );

		expect( array_column( TaxonomyRegistry::fromConfig(), 'slug' ) )->toBe( [ 'genre' ] );
	} );

	it( 'drops contributed entries with unsafe slugs', function (): void {
		config()->set( 'artisanpack.visual-editor.taxonomies', [ 'genre' => 'Genre' ] );

		addFilter( TaxonomyRegistry::FILTER, function ( array $taxonomies ): array {
			$taxonomies['../evil'] = 'Evil';

			return $taxonomies;
		} );

		expect( array_column( TaxonomyRegistry::fromConfig(), 'slug' ) )->toBe( [ 'genre' ] );
	} );
} );
