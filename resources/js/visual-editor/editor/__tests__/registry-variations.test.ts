/**
 * Registry-driven variations follow registries stamped after the block
 * modules load (#1238).
 *
 * The block modules are evaluated eagerly with the entry chunk, before
 * `ensureEditorRegistries()` stamps a host mount's registries. Single
 * Content and Post Terms must build their variations when the blocks
 * register, not when their modules load.
 */

import { afterEach, describe, expect, it, vi } from 'vitest';
import { getBlockType } from '@wordpress/blocks';

import { refreshContentTypes, getContentTypes } from '../content-type-registry';
import { discoverAndRegisterCustomBlocks } from '../custom-blocks';
import { ensureEditorRegistries } from '../registry-bootstrap';
import { refreshTaxonomies } from '../taxonomy-registry';

afterEach(() => {
    document.body.innerHTML = '';
    refreshContentTypes();
    refreshTaxonomies();
    vi.unstubAllGlobals();
});

describe('registry-driven variations (#1238)', () => {
    it('registers variations for registries stamped after the modules loaded', async () => {
        const mount = document.createElement('div');
        mount.setAttribute('data-ap-visual-editor', '');
        document.body.appendChild(mount);

        // A read before the fetch caches the built-in fallback, as an
        // eager module would.
        expect(getContentTypes().map((type) => type.slug)).toEqual(['post', 'page']);

        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response(JSON.stringify({
                contentTypes: [
                    { slug: 'post', plural: 'posts', label: 'Post' },
                    { slug: 'portfolio', plural: 'portfolio', label: 'Portfolio' },
                    { slug: 'videos', plural: 'videos', label: 'Video' },
                ],
                queryPostTypes: [{ value: 'post', label: 'Posts' }],
                taxonomies: [
                    { slug: 'category', label: 'Category', plural: 'Categories' },
                    { slug: 'video-topic', label: 'Video Topic', plural: 'Video Topics', postTypes: ['videos'] },
                ],
            }), { status: 200 }))
        );

        await ensureEditorRegistries(mount, '/visual-editor/api');

        discoverAndRegisterCustomBlocks();

        const singleContent = getBlockType('artisanpack/single-content') as
            | { variations?: Array<{ name: string; attributes?: Record<string, unknown> }> }
            | undefined;
        const postTerms = getBlockType('artisanpack/post-terms') as
            | { variations?: Array<{ name: string }> }
            | undefined;

        expect(singleContent?.variations?.map((variation) => variation.name)).toEqual([
            'single-post',
            'single-portfolio',
            'single-videos',
        ]);
        expect(
            singleContent?.variations?.find((variation) => variation.name === 'single-videos')?.attributes
        ).toEqual({ postType: 'videos', postId: 0 });
        expect(postTerms?.variations?.map((variation) => variation.name)).toEqual([
            'term-category',
            'term-video-topic',
        ]);
    });
});
