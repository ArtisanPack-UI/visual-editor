/**
 * Tests for the editor registry bootstrap (#1238).
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { ensureEditorRegistries } from '../registry-bootstrap';

const payload = {
    contentTypes: [{ slug: 'portfolio', plural: 'portfolio', label: 'Portfolio' }],
    queryPostTypes: [{ value: 'portfolio', label: 'Portfolio' }],
    taxonomies: [{ slug: 'portfolio-category', label: 'Category', plural: 'Categories', postTypes: ['portfolio'] }],
};

let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
    fetchMock = vi.fn(async () => new Response(JSON.stringify(payload), { status: 200 }));
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('ensureEditorRegistries', () => {
    it('fetches once and stamps every missing registry', async () => {
        const element = document.createElement('div');

        await ensureEditorRegistries(element, '/visual-editor/api/');

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0][0]).toBe('/visual-editor/api/editor/registries');
        expect(JSON.parse(element.dataset.contentTypes ?? '')).toEqual(payload.contentTypes);
        expect(JSON.parse(element.dataset.queryPostTypes ?? '')).toEqual(payload.queryPostTypes);
        expect(JSON.parse(element.dataset.taxonomies ?? '')).toEqual(payload.taxonomies);
    });

    it('leaves a registry the host stamped alone, even an empty one', async () => {
        const element = document.createElement('div');
        element.dataset.taxonomies = '[]';
        element.dataset.contentTypes = '[{"slug":"post","plural":"posts","label":"Post"}]';

        await ensureEditorRegistries(element, '/visual-editor/api');

        expect(element.dataset.taxonomies).toBe('[]');
        expect(element.dataset.contentTypes).toContain('"posts"');
        expect(JSON.parse(element.dataset.queryPostTypes ?? '')).toEqual(payload.queryPostTypes);
    });

    it('makes no request when every registry is stamped', async () => {
        const element = document.createElement('div');
        element.dataset.taxonomies = '[]';
        element.dataset.contentTypes = '[]';
        element.dataset.queryPostTypes = '[]';

        await ensureEditorRegistries(element, '/visual-editor/api');

        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('resolves without stamping when the request fails', async () => {
        vi.spyOn(console, 'warn').mockImplementation(() => undefined);
        fetchMock.mockResolvedValueOnce(new Response('', { status: 403 }));
        const element = document.createElement('div');

        await expect(ensureEditorRegistries(element, '/visual-editor/api')).resolves.toBeUndefined();

        expect(element.dataset.contentTypes).toBeUndefined();
        expect(console.warn).toHaveBeenCalled();
    });

    it('skips a registry the response does not carry as a list', async () => {
        fetchMock.mockResolvedValueOnce(
            new Response(JSON.stringify({ contentTypes: 'nope', taxonomies: payload.taxonomies }), { status: 200 })
        );
        const element = document.createElement('div');

        await ensureEditorRegistries(element, '/visual-editor/api');

        expect(element.dataset.contentTypes).toBeUndefined();
        expect(element.dataset.taxonomies).toBeDefined();
    });
});
