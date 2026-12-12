<?php

/**
 * Content-type registry.
 *
 * Lists the content types the editor stamps onto its mounts as the
 * `data-content-types` JSON attribute: one `{ slug, plural, label }`
 * descriptor per registered resource. The `artisanpack/single-content`
 * block registers one inserter variation per entry, and its record
 * picker maps a block's `postType` to the resource collection through
 * the same list.
 *
 * The list comes from the filter-merged resource map that
 * {@see ResourceResolver} is built from — config merged with the
 * `ap.visualEditor.resources` filter — so resources a package such as
 * cms-framework contributes at runtime are listed alongside the host's
 * config entries.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditor
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.22.1
 */

declare( strict_types=1 );

namespace ArtisanPackUI\VisualEditor\Resources;

use Illuminate\Support\Str;

class ContentTypeRegistry
{
	/**
	 * Character set a resource slug must match to be listed. The plural
	 * lands verbatim in the REST collection URL the record picker
	 * fetches, so anything else is dropped. Mirrors the JS registry's
	 * `SAFE_PLURAL_PATTERN`.
	 */
	protected const SAFE_SLUG_PATTERN = '/^[a-z0-9_-]+$/';

	/**
	 * Resolve the registered content types.
	 *
	 * @since 1.22.1
	 *
	 * @return array<int, array{slug: string, plural: string, label: string}>
	 */
	public static function resolve(): array
	{
		$knownPostTypes = self::knownPostTypes();
		$types          = [];
		$seen           = [];

		foreach ( app( ResourceResolver::class )->slugs() as $resource ) {
			if ( 1 !== preg_match( self::SAFE_SLUG_PATTERN, $resource ) ) {
				continue;
			}

			$slug = self::postTypeFor( $resource, $knownPostTypes );

			if ( isset( $seen[ $slug ] ) ) {
				continue;
			}

			$seen[ $slug ] = true;
			$types[]       = [
				// Match the WP convention — `postType` on a block is the
				// post type slug (`post`, `page`) so `useEntityProp` /
				// `getEntityRecord` find a matching entity descriptor.
				'slug'   => $slug,
				'plural' => $resource,
				'label'  => ucwords( str_replace( [ '-', '_' ], ' ', Str::singular( $resource ) ) ),
			];
		}

		return $types;
	}

	/**
	 * The post type a resource slug (or a saved block's `postType`) stands
	 * for.
	 *
	 * Resource slugs are usually the plural of the post type (`posts` →
	 * `post`), but a package may register a content type under its own
	 * slug, plural or not (cms-framework registers `videos` as `videos`).
	 * A value the Query Loop's post-type registry lists as a post type in
	 * its own right — while its singular form isn't listed — is kept as
	 * is. Anything else is singularized, as blocks saved before #501
	 * expect.
	 *
	 * @since 1.22.1
	 *
	 * @param  string             $value           Resource slug or saved `postType`.
	 * @param  list<string>|null  $knownPostTypes  Query post-type values. Resolved
	 *                                             from {@see QueryPostTypeRegistry}
	 *                                             when omitted.
	 */
	public static function postTypeFor( string $value, ?array $knownPostTypes = null ): string
	{
		$knownPostTypes ??= self::knownPostTypes();
		$singular         = Str::singular( $value );

		if ( $singular !== $value && in_array( $value, $knownPostTypes, true ) && ! in_array( $singular, $knownPostTypes, true ) ) {
			return $value;
		}

		return $singular;
	}

	/**
	 * The post-type values the Query Loop's picker offers.
	 *
	 * @since 1.22.1
	 *
	 * @return list<string>
	 */
	public static function knownPostTypes(): array
	{
		return array_values( array_map(
			static fn ( array $option ): string => $option['value'],
			QueryPostTypeRegistry::resolve(),
		) );
	}
}
