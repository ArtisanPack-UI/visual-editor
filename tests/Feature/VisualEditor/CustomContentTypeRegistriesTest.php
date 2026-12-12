<?php

/**
 * Custom content types in the editor registries (#1238).
 *
 * Resources a package contributes through `ap.visualEditor.resources`
 * must reach the content-type registry the Single Content block reads,
 * on both mounts and through the registries endpoint, and keep the
 * post-type slug the query runtime understands.
 *
 * @since 1.22.1
 */

declare( strict_types=1 );

use ArtisanPackUI\VisualEditor\Resources\ContentTypeRegistry;
use ArtisanPackUI\VisualEditor\Resources\QueryPostTypeRegistry;
use ArtisanPackUI\VisualEditor\Resources\TaxonomyRegistry;
use ArtisanPackUI\VisualEditor\SiteEditor\Gates\SiteEditorAccessGate;
use ArtisanPackUI\VisualEditor\VisualEditorServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\TestBlockContentModel;
use Tests\TestUser;

beforeEach( function (): void {
	removeAllFilters( 'ap.visualEditor.resources' );
	removeAllFilters( QueryPostTypeRegistry::FILTER );
	removeAllFilters( TaxonomyRegistry::FILTER );

	config()->set( 'artisanpack.visual-editor.resources', [
		'posts' => TestBlockContentModel::class,
	] );

	addFilter( 'ap.visualEditor.resources', fn ( array $resources ): array => array_merge( [
		'portfolio' => TestBlockContentModel::class,
		'videos'    => TestBlockContentModel::class,
		'packages'  => TestBlockContentModel::class,
	], $resources ) );

	// `videos` is a query post type in its own right (cms-framework
	// lists its content types under their own slug); `packages` isn't
	// listed, so it keeps the legacy singular mapping.
	addFilter( QueryPostTypeRegistry::FILTER, function ( array $options ): array {
		$options[] = [ 'value' => 'portfolio', 'label' => 'Portfolio' ];
		$options[] = [ 'value' => 'videos', 'label' => 'Videos' ];

		return $options;
	} );

	( new VisualEditorServiceProvider( app() ) )->registerResourceResolver();
} );

afterEach( function (): void {
	removeAllFilters( 'ap.visualEditor.resources' );
	removeAllFilters( QueryPostTypeRegistry::FILTER );
	removeAllFilters( TaxonomyRegistry::FILTER );
} );

it( 'lists resources contributed through the resources filter', function (): void {
	expect( ContentTypeRegistry::resolve() )->toBe( [
		[ 'slug' => 'portfolio', 'plural' => 'portfolio', 'label' => 'Portfolio' ],
		[ 'slug' => 'videos', 'plural' => 'videos', 'label' => 'Video' ],
		[ 'slug' => 'package', 'plural' => 'packages', 'label' => 'Package' ],
		[ 'slug' => 'post', 'plural' => 'posts', 'label' => 'Post' ],
	] );
} );

it( 'maps a resource or saved postType to the post type the query runtime knows', function ( string $value, string $expected ): void {
	expect( ContentTypeRegistry::postTypeFor( $value ) )->toBe( $expected );
} )->with( [
	'built-in plural'                      => [ 'posts', 'post' ],
	'built-in singular'                    => [ 'post', 'post' ],
	'plural registered as its own type'    => [ 'videos', 'videos' ],
	'singular of a plural-registered type' => [ 'video', 'video' ],
	'slug that is already singular'        => [ 'portfolio', 'portfolio' ],
	'unlisted plural keeps legacy mapping' => [ 'packages', 'package' ],
] );

it( 'stamps contributed content types onto the post-editor mount', function (): void {
	$model = TestBlockContentModel::create( [
		'title'   => 'Content types',
		'status'  => 'published',
		'content' => [],
	] );

	$html = Blade::render( '<x-visual-editor :model="$model" />', [ 'model' => $model ] );

	$expected = e( json_encode( ContentTypeRegistry::resolve(), JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS ) );

	expect( $html )->toContain( 'data-content-types="' . $expected . '"' )
		->and( $html )->toContain( 'portfolio' );
} );

it( 'stamps content types onto the site-editor mount', function (): void {
	$this->app->bind( SiteEditorAccessGate::class, fn () => new class implements SiteEditorAccessGate {
		public function check( Request $request ): ?Response
		{
			return null;
		}
	} );

	$this->withoutVite();

	$html = $this->get( '/visual-editor/site' )->assertOk()->getContent();

	expect( $html )->toContain( 'data-content-types=' )
		->and( $html )->toContain( 'portfolio' );
} );

describe( 'GET /visual-editor/api/editor/registries', function (): void {
	it( 'rejects unauthenticated requests', function (): void {
		$this->getJson( '/visual-editor/api/editor/registries' )->assertUnauthorized();
	} );

	it( 'rejects users without content-editor access', function (): void {
		config()->set( 'artisanpack.visual-editor.content_access.capability', 'edit_content' );
		Gate::define( 'edit_content', fn (): bool => false );

		$this->actingAs( registriesUser() );

		$this->getJson( '/visual-editor/api/editor/registries' )->assertForbidden();
	} );

	it( 'returns the content-type, query post-type and taxonomy registries', function (): void {
		config()->set( 'artisanpack.visual-editor.taxonomies', [] );

		addFilter( TaxonomyRegistry::FILTER, function ( array $taxonomies ): array {
			$taxonomies['video-topic'] = [ 'label' => 'Video Topic', 'postTypes' => [ 'videos' ] ];

			return $taxonomies;
		} );

		$this->actingAs( registriesUser() );

		$this->getJson( '/visual-editor/api/editor/registries' )
			->assertOk()
			->assertJsonPath( 'contentTypes', ContentTypeRegistry::resolve() )
			->assertJsonPath( 'queryPostTypes', QueryPostTypeRegistry::resolve() )
			->assertJsonPath( 'taxonomies.2.slug', 'video-topic' )
			->assertJsonPath( 'taxonomies.2.postTypes', [ 'videos' ] );
	} );
} );

function registriesUser(): TestUser
{
	return TestUser::create( [
		'name'     => 'Registries Tester',
		'email'    => 'registries+' . uniqid() . '@example.com',
		'password' => bcrypt( 'secret' ),
	] );
}
