<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	{{-- CSRF token for the site-editor's mutating REST requests; the
	     React client reads this meta tag and forwards it as the
	     `X-CSRF-TOKEN` header on POST/PUT/DELETE calls. --}}
	<meta name="csrf-token" content="{{ csrf_token() }}">
	<title>ArtisanPack Visual Editor — Site Editor</title>
	@viteReactRefresh
	{{-- D1 (#368). Site-editor shell entry. Mounts the SPA into the
	     `[data-ap-site-editor]` element below; the React app reads the
	     current URL pathname under `data-route-base` to resolve the
	     active section and entity. --}}
	@vite(['resources/js/visual-editor/site-editor/main.tsx'])
</head>
<body class="ap-visual-editor-site-editor-body">
	{{-- #446. `data-exit-url` / `data-exit-label` drive the top-bar
	     exit link. The dev app points it back at the post editor; CMS
	     hosts override this blade to point at their own admin
	     dashboard (and the link is optional — omit `data-exit-url` and
	     no link renders). --}}
	<div
		id="ap-visual-editor-site-editor"
		data-ap-site-editor
		data-route-base="/visual-editor/site"
		data-exit-url="{{ route('visual-editor.editor') }}"
		data-exit-label="{{ __('← Post editor') }}"
		data-api-base="/visual-editor/api"
		@can( \ArtisanPackUI\VisualEditor\Effects\BlockCssAccess::ABILITY ) data-can-edit-block-css="true" @endcan
		@can( \ArtisanPackUI\VisualEditor\Support\UnfilteredHtmlAccess::ABILITY ) data-can-use-unfiltered-html="true" @endcan
		@if( \ArtisanPackUI\VisualEditor\Support\MediaImportAccess::allows() ) data-can-import-media="true" @endif
		data-custom-css-allow-urls="{{ config( 'artisanpack.visual-editor.effects.custom_css_allow_urls', true ) ? 'true' : 'false' }}"
		data-theme="{{ config('artisanpack.visual-editor.global_styles.theme', 'default') }}"
		{{-- #617 — the merged breakpoint registry (config +
		     theme.json + defaults). The React shell hydrates the
		     viewport switcher's registry from this so host-configured
		     `label` / `previewWidthPx` overrides reach the UI. --}}
		data-breakpoints="{{ json_encode( app( \ArtisanPackUI\VisualEditor\Responsive\BreakpointRegistry::class )->toArray() ) }}"
		{{-- #1030 — sources the Visibility panel's Content rule offers,
		     including any registered through
		     `ap.visualEditor.visibility.registerContentSources`. --}}
		data-visibility-content-sources="{{ json_encode( app( \ArtisanPackUI\VisualEditor\Visibility\ContentSourceRegistry::class )->toEditorPayload(), JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS ) }}"
		{{-- #771 — registered taxonomies drive the post-terms inserter
		     variations + the Settings-sidebar taxonomy picker. Templates
		     live in the site editor, so the post-terms block needs the
		     taxonomy list here too. --}}
		data-taxonomies="{{ json_encode( \ArtisanPackUI\VisualEditor\Resources\TaxonomyRegistry::fromConfig(), JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS ) }}"
		{{-- #847 — Query Loop "Post type" picker options, resolved
		     through the `ap.visualEditor.query.postTypes` filter.
		     Archive templates are edited here, so the picker needs the
		     host's content types in the site editor too. --}}
		data-query-post-types="{{ json_encode( \ArtisanPackUI\VisualEditor\Resources\QueryPostTypeRegistry::resolve(), JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS ) }}"
		{{-- #1238 — registered content types drive the Single Content
		     inserter variations and its record picker. Templates are
		     where Single Content is used most, so the site editor needs
		     the list too. --}}
		data-content-types="{{ json_encode( \ArtisanPackUI\VisualEditor\Resources\ContentTypeRegistry::resolve(), JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS ) }}"
		{{-- #773 — host-provided palette / font-size / font-family /
		     spacing-size presets. The site editor also boots the block
		     inspector and needs the same seam so brand entries reach the
		     Color / Typography / Dimensions panels when editing
		     templates. Layered on top of theme.json by
		     `useThemedEditorSettings`; host entries override same-slug
		     entries from either theme.json or the package defaults. --}}
		data-presets="{{ json_encode( \ArtisanPackUI\VisualEditor\Resources\PresetRegistry::fromConfig(), JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS ) }}"
		{{-- #876 — block style variations for the Styles picker. --}}
		data-block-styles="{{ json_encode( app( \ArtisanPackUI\VisualEditor\BlockStyles\BlockStyleResolver::class )->editorPayload(), JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS ) }}"
		{{-- #896 — translations for the editor's text domain, from
		     `lang/vendor/visual-editor/{locale}.json`. --}}
		@php( $veLocaleData = \ArtisanPackUI\VisualEditor\Support\EditorLocaleData::resolve() )
		@if( null !== $veLocaleData ) data-locale-data="{{ json_encode( $veLocaleData, JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE ) }}" @endif
	></div>
</body>
</html>
