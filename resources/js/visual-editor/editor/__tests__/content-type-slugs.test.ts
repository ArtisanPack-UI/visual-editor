/**
 * Tests for the content-type registry and the slug helpers that map a
 * block's `postType` to its resource collection (#1238).
 */

import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('@wordpress/i18n', () => ({
    __: (text: string) => text,
}));

import {
    getContentTypes,
    hasHostContentTypes,
    refreshContentTypes,
} from '../content-type-registry';
import { resolveCollection, resolvePostType } from '../content-type-slugs';

function mount(attribute: string, types: unknown): void {
    const element = document.createElement('div');
    element.setAttribute(attribute, '');
    element.setAttribute('data-content-types', JSON.stringify(types));
    document.body.appendChild(element);
}

afterEach(() => {
    document.body.innerHTML = '';
    refreshContentTypes();
});

describe('content-type registry', () => {
    it('serves the built-in fallback when no mount stamps content types', () => {
        expect(getContentTypes().map((type) => type.slug)).toEqual(['post', 'page']);
        expect(hasHostContentTypes()).toBe(false);
    });

    it('reads the post editor mount', () => {
        mount('data-ap-visual-editor', [{ slug: 'portfolio', plural: 'portfolio', label: 'Portfolio' }]);

        expect(getContentTypes().map((type) => type.slug)).toEqual(['portfolio']);
        expect(hasHostContentTypes()).toBe(true);
    });

    it('falls back to the site editor mount', () => {
        mount('data-ap-site-editor', [{ slug: 'videos', plural: 'videos', label: 'Video' }]);

        expect(getContentTypes().map((type) => type.plural)).toEqual(['videos']);
        expect(hasHostContentTypes()).toBe(true);
    });
});

describe('resolveCollection', () => {
    it('maps a registered type to its resource slug', () => {
        mount('data-ap-visual-editor', [
            { slug: 'post', plural: 'posts', label: 'Post' },
            { slug: 'videos', plural: 'videos', label: 'Video' },
        ]);

        expect(resolveCollection('post')).toBe('posts');
        expect(resolveCollection('videos')).toBe('videos');
    });

    it('uses an unregistered type as typed once the host published its types', () => {
        mount('data-ap-visual-editor', [{ slug: 'post', plural: 'posts', label: 'Post' }]);

        expect(resolveCollection('portfolio')).toBe('portfolio');
    });

    it('still pluralizes an unknown type on the built-in fallback', () => {
        expect(resolveCollection('portfolio')).toBe('portfolios');
        expect(resolveCollection('category')).toBe('categories');
    });

    it('rejects an unsafe slug', () => {
        mount('data-ap-visual-editor', [{ slug: 'post', plural: 'posts', label: 'Post' }]);

        expect(resolveCollection('../users')).toBe('posts');
    });
});

describe('resolvePostType', () => {
    it('maps a resource slug back to its post type', () => {
        mount('data-ap-visual-editor', [
            { slug: 'post', plural: 'posts', label: 'Post' },
            { slug: 'videos', plural: 'videos', label: 'Video' },
        ]);

        expect(resolvePostType('posts')).toBe('post');
        expect(resolvePostType('videos')).toBe('videos');
    });
});
