import { render, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import '../src/index';
import { BlockTree } from '../src/BlockTree';
import {
    registerBlockRenderer,
    resetBlockRegistry,
    unregisterBlockRenderer,
} from '../src/registry';
import { TabsBlock } from '../src/blocks/artisanpack/tabs';
import { registerCoreBlocks } from '../src/blocks/registerCoreBlocks';
import { setBreakpoints } from '../src/visibility';
import { makeBlock, normalizeHtml } from './helpers';

function renderTree(tree: unknown): string {
    const { container } = render(
        <BlockTree tree={tree as Parameters<typeof BlockTree>[0]['tree']} />
    );

    return normalizeHtml(container.innerHTML);
}

afterEach(() => {
    resetBlockRegistry();
    registerCoreBlocks();
});

describe('BlockTree normalization', () => {
    it('renders nothing for an empty tree', () => {
        expect(renderTree([])).toBe('');
    });

    it('renders nothing for null or undefined', () => {
        expect(renderTree(null)).toBe('');
        expect(renderTree(undefined)).toBe('');
    });

    it('parses a JSON-encoded string tree', () => {
        const json = JSON.stringify([makeBlock('core/paragraph', { content: 'Hi' })]);

        expect(renderTree(json)).toBe('<p class="wp-block-paragraph">Hi</p>');
    });

    it('skips entries that are not block-shaped objects', () => {
        const tree = [
            'not-a-block',
            null,
            42,
            makeBlock('core/paragraph', { content: 'Good' }),
        ];

        expect(renderTree(tree)).toContain('Good');
    });

    it('skips blocks with missing or empty names', () => {
        const tree = [
            { clientId: 'a', name: '', attributes: {}, innerBlocks: [] },
            { clientId: 'b', attributes: {}, innerBlocks: [] } as unknown,
        ];

        expect(renderTree(tree)).toBe('');
    });

    it('filters non-block entries out of innerBlocks before recursion', () => {
        const tree = [
            makeBlock(
                'core/group',
                {},
                [
                    makeBlock('core/paragraph', { content: 'Real' }, [], 'p-1'),
                    'not-a-block' as unknown as never,
                    null as unknown as never,
                    { clientId: 'x', name: '', attributes: {}, innerBlocks: [] },
                ]
            ),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<p class="wp-block-paragraph">Real</p>');
    });
});

describe('Core text blocks', () => {
    it('renders a paragraph block', () => {
        const tree = [makeBlock('core/paragraph', { content: 'Hello <strong>world</strong>' })];

        expect(renderTree(tree)).toBe('<p class="wp-block-paragraph">Hello <strong>world</strong></p>');
    });

    it('renders a heading at the configured level', () => {
        const tree = [makeBlock('core/heading', { level: 3, content: 'Section' })];

        // The auto anchor matches Blade's `TocResolver` stamp (#888).
        expect(renderTree(tree)).toBe('<h3 class="wp-block-heading" id="section">Section</h3>');
    });

    it('clamps invalid heading levels to the allowed range', () => {
        expect(renderTree([makeBlock('core/heading', { level: 99, content: 'X' })])).toContain('<h6');
        expect(renderTree([makeBlock('core/heading', { level: 0, content: 'Y' })])).toContain('<h1');
    });

    it('renders a quote with citation', () => {
        const tree = [
            makeBlock('core/quote', { citation: 'Someone Famous' }, [
                makeBlock('core/paragraph', { content: 'Quoted text' }, [], 'p1'),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<blockquote class="wp-block-quote is-layout-flow wp-block-quote-is-layout-flow">');
        expect(html).toContain('<p class="wp-block-paragraph">Quoted text</p>');
        expect(html).toContain('<cite>Someone Famous</cite>');
    });

    it('renders a code block', () => {
        const tree = [makeBlock('core/code', { content: 'echo 1;' })];

        expect(renderTree(tree)).toBe('<pre class="wp-block-code"><code>echo 1;</code></pre>');
    });

    it('renders a preformatted block preserving whitespace', () => {
        const tree = [makeBlock('core/preformatted', { content: 'line 1\nline 2' })];

        const html = render(
            <BlockTree tree={tree} />
        ).container.innerHTML;

        expect(html).toContain('<pre class="wp-block-preformatted">');
        expect(html).toContain('line 1\nline 2');
    });

    it('renders a verse block', () => {
        const tree = [makeBlock('core/verse', { content: 'Roses are red' })];

        expect(renderTree(tree)).toContain('<pre class="wp-block-verse">Roses are red</pre>');
    });

    it('renders a pullquote with value and citation', () => {
        const tree = [
            makeBlock('core/pullquote', {
                value: 'Be bold',
                citation: 'Editor',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<figure class="wp-block-pullquote">');
        expect(html).toContain('Be bold');
        expect(html).toContain('<cite>Editor</cite>');
    });

    it('renders an unordered list with list items', () => {
        const tree = [
            makeBlock('core/list', { ordered: false }, [
                makeBlock('core/list-item', { content: 'One' }, [], 'li-1'),
                makeBlock('core/list-item', { content: 'Two' }, [], 'li-2'),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<ul class="wp-block-list">');
        expect(html).toContain('<li>One</li>');
        expect(html).toContain('<li>Two</li>');
        expect(html).toContain('</ul>');
    });

    it('renders an ordered list with start + reversed attributes', () => {
        const tree = [
            makeBlock('core/list', { ordered: true, start: 5, reversed: true }, [
                makeBlock('core/list-item', { content: 'A' }, [], 'li-1'),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<ol ');
        expect(html).toContain('start="5"');
        expect(html).toContain('reversed');
    });
});

describe('Core media blocks', () => {
    it('renders an image block with caption and link', () => {
        const tree = [
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                alt: 'An image',
                caption: 'A <em>caption</em>',
                href: 'https://example.test/full.jpg',
                id: 42,
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<figure class="wp-block-image">');
        expect(html).toContain('src="https://example.test/image.jpg"');
        expect(html).toContain('alt="An image"');
        expect(html).toContain('class="wp-image-42"');
        expect(html).toContain('href="https://example.test/full.jpg"');
        expect(html).toContain('<figcaption class="wp-element-caption">A <em>caption</em></figcaption>');
    });

    it('prints the focal point after object-fit (#1054)', () => {
        const html = renderTree([
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                alt: 'x',
                aspectRatio: '16/10',
                scale: 'cover',
                focalPoint: { x: 0.5, y: 0 },
                width: '300px',
            }),
        ]);

        expect(html).toContain('object-fit: cover; object-position: 50% 0%; width: 300px');
    });

    it('defaults a missing focal point axis to the center (#1054)', () => {
        const html = renderTree([
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                alt: 'x',
                scale: 'cover',
                focalPoint: { y: 1 },
            }),
        ]);

        expect(html).toContain('object-position: 50% 100%');
    });

    it.each([
        ['an out-of-range axis', { x: 1.5, y: 0 }],
        ['a negative axis', { x: 0.5, y: -0.1 }],
        ['a numeric string', { x: '0.5', y: 0 }],
        ['a hostile string', { x: '0;position:fixed', y: 0 }],
        ['a boolean', { x: true, y: 0 }],
        ['a null axis', { x: null, y: 0 }],
        ['a non-object', 'top'],
    ])('drops a focal point with %s (#1054)', (_label, focalPoint) => {
        const html = renderTree([
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                alt: 'x',
                scale: 'cover',
                focalPoint,
            }),
        ]);

        expect(html).toContain('object-fit: cover');
        expect(html).not.toContain('object-position');
    });

    it('ignores the focal point without a known scale (#1054)', () => {
        const html = renderTree([
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                alt: 'x',
                focalPoint: { x: 0.5, y: 0 },
            }),
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                alt: 'x',
                scale: 'stretch',
                focalPoint: { x: 0.5, y: 0 },
            }),
        ]);

        expect(html).not.toContain('object-position');
    });

    it('paints the border and shadow on the image, not the figure (#1052)', () => {
        const html = renderTree([
            makeBlock('core/image', {
                id: 42,
                url: 'https://example.test/image.jpg',
                alt: 'x',
                caption: 'Caption',
                borderColor: 'primary',
                style: {
                    border: { width: '3px', radius: '12px' },
                    shadow: 'var:preset|shadow|natural',
                    spacing: { margin: { top: '1rem' } },
                },
            }),
        ]);

        expect(html).toContain('<figure class="wp-block-image has-custom-border" style="margin-top: 1rem;">');
        expect(html).toContain('class="has-border-color has-primary-border-color wp-image-42"');
        expect(html).toMatch(/<img[^>]*style="[^"]*border-radius: 12px[^"]*box-shadow: var\(--wp--preset--shadow--natural\)/);
        expect(html).toContain('<figcaption class="wp-element-caption">Caption</figcaption>');
    });

    it('prints a structured shadow on the image and leaves a gradient one out (#1052)', () => {
        const structured = renderTree([
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                style: { shadow: { offsetY: '4px', blur: '8px', color: 'rgba(0, 0, 0, 0.5)', inset: true } },
            }),
        ]);
        const gradient = renderTree([
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                style: { shadow: { blur: '8px', gradient: 'linear-gradient(red, blue)' } },
            }),
        ]);

        expect(structured).toContain('box-shadow: inset 0px 4px 8px 0px rgba(0, 0, 0, 0.5)');
        expect(structured).toContain('<figure class="wp-block-image">');
        expect(gradient).not.toContain('box-shadow');
    });

    it('keeps the border on the figure for a hover or breakpoint gradient (#1052)', () => {
        for (const overrides of [
            { states: { _scopeId: 'a', 'style.border.gradient': { hover: 'linear-gradient(red, blue)' } } },
            { responsive: { 'border.gradient': { md: 'linear-gradient(red, blue)' } } },
        ]) {
            const html = renderTree([
                makeBlock('core/image', {
                    url: 'https://example.test/image.jpg',
                    style: { border: { width: '2px' } },
                    ...overrides,
                }),
            ]);

            expect(html).toMatch(/<figure class="wp-block-image" style="[^"]*border-width: 2px/);
        }
    });

    it('moves responsive border overrides to the image (#1052)', () => {
        const html = renderTree([
            makeBlock('core/image', {
                id: 7,
                url: 'https://example.test/image.jpg',
                caption: 'Caption',
                style: { border: { width: '1px' } },
                responsive: {
                    'style.border.width': { mobile: '6px' },
                    'style.spacing.margin': { mobile: { top: '2rem' } },
                },
            }),
        ]);

        const imgClass = /<img[^>]*class="([^"]*)"/.exec(html)?.[1] ?? '';
        const figureClass = /<figure[^>]*class="([^"]*)"/.exec(html)?.[1] ?? '';
        const imgScope = /ve-r-[0-9a-f]+/.exec(imgClass)?.[0] ?? '';
        const figureScope = /ve-r-[0-9a-f]+/.exec(figureClass)?.[0] ?? '';

        expect(imgScope).not.toBe('');
        expect(imgClass).toMatch(new RegExp(`${imgScope} wp-image-7$`));
        // The figure keeps its other overrides, under a different scope.
        expect(figureScope).not.toBe('');
        expect(figureScope).not.toBe(imgScope);
        expect(html).toMatch(new RegExp(`\\.${imgScope}\\.${imgScope}\\.${imgScope}\\s*\\{\\s*border-width:\\s*6px`));
        expect(html).not.toMatch(new RegExp(`\\.${figureScope}[^}]*border-width`));
    });

    it('ignores a saved image responsive scope (#1052)', () => {
        const html = renderTree([
            makeBlock('core/image', { url: 'https://example.test/image.jpg', _veImgResponsiveScope: 'injected"x' }),
        ]);

        expect(html).not.toContain('injected');
    });

    it('resolves a camelCase structured shadow preset the way Blade does (#1052)', () => {
        const html = renderTree([
            makeBlock('core/image', { url: 'https://example.test/image.jpg', style: { shadow: { preset: 'softGlow' } } }),
        ]);

        expect(html).toMatch(/<img[^>]*style="[^"]*box-shadow: var\(--wp--preset--shadow--soft-glow\)/);
    });

    it('keeps a gradient border on the figure (#1052)', () => {
        const html = renderTree([
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                style: { border: { gradient: 'linear-gradient(red, blue)', width: '2px' } },
            }),
        ]);

        expect(html).toMatch(/<figure class="wp-block-image" style="[^"]*border-width: 2px/);
        expect(html).not.toContain('has-custom-border');
    });

    it('renders the image link class, target and rel (#1022)', () => {
        const html = renderTree([
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                alt: 'Linked',
                href: 'https://example.test/page',
                linkClass: 'promo-link',
                linkTarget: '_blank',
                rel: 'nofollow',
            }),
        ]);

        expect(html).toContain(
            '<a class="promo-link" href="https://example.test/page" target="_blank" rel="nofollow noopener noreferrer">'
        );
    });

    it('renders a bare image link when no link extras are set (#1022)', () => {
        const html = renderTree([
            makeBlock('core/image', {
                url: 'https://example.test/image.jpg',
                href: 'https://example.test/page',
            }),
        ]);

        expect(html).toContain('<a href="https://example.test/page"><img');
    });

    it('drops unsafe URL schemes from image hrefs', () => {
        const tree = [
            makeBlock('core/image', {
                url: 'https://example.test/safe.jpg',
                href: 'javascript:void(0)',
                alt: 'safe',
            }),
        ];

        const html = renderTree(tree);

        expect(html).not.toContain('javascript:');
        expect(html).toContain('src="https://example.test/safe.jpg"');
        expect(html).not.toContain('<a ');
    });

    it('renders a video block with controls + poster', () => {
        const tree = [
            makeBlock('core/video', {
                src: 'https://example.test/movie.mp4',
                poster: 'https://example.test/poster.jpg',
                controls: true,
                loop: true,
                muted: true,
            }),
        ];

        const { container } = render(<BlockTree tree={tree} />);
        const video = container.querySelector('video');

        expect(video).not.toBeNull();
        expect(video?.getAttribute('src')).toBe('https://example.test/movie.mp4');
        expect(video?.getAttribute('poster')).toBe('https://example.test/poster.jpg');
        expect(video?.controls).toBe(true);
        expect(video?.loop).toBe(true);
        expect(video?.muted).toBe(true);
    });

    it('renders an audio block', () => {
        const tree = [
            makeBlock('core/audio', {
                src: 'https://example.test/track.mp3',
                preload: 'metadata',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<figure class="wp-block-audio">');
        expect(html).toContain('src="https://example.test/track.mp3"');
        expect(html).toContain('preload="metadata"');
    });

    it('renders a file block with download button', () => {
        const tree = [
            makeBlock('core/file', {
                href: 'https://example.test/doc.pdf',
                fileName: 'doc.pdf',
                downloadButtonText: 'Download PDF',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<div class="wp-block-file">');
        expect(html).toContain('<a href="https://example.test/doc.pdf">doc.pdf</a>');
        expect(html).toContain('class="wp-block-file__button wp-element-button"');
        expect(html).toContain('Download PDF');
        expect(html).not.toContain('aria-describedby');
    });

    it('links the file download button to the file name for its description', () => {
        const tree = [
            makeBlock('core/file', {
                href: 'https://example.test/doc.pdf',
                fileId: 'wp-block-file--media-1',
                fileName: 'doc.pdf',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('id="wp-block-file--media-1"');
        expect(html).toContain('aria-describedby="wp-block-file--media-1"');
    });

    it('renders a gallery with columns class and nested images', () => {
        const tree = [
            makeBlock(
                'core/gallery',
                { columns: 3, imageCrop: true },
                [
                    makeBlock(
                        'core/image',
                        { url: 'https://example.test/a.jpg', alt: 'a' },
                        [],
                        'img-a'
                    ),
                    makeBlock(
                        'core/image',
                        { url: 'https://example.test/b.jpg', alt: 'b' },
                        [],
                        'img-b'
                    ),
                ]
            ),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<figure class="wp-block-gallery has-nested-images is-layout-flex wp-block-gallery-is-layout-flex columns-3 is-cropped">');
        expect(html).toContain('src="https://example.test/a.jpg"');
        expect(html).toContain('src="https://example.test/b.jpg"');
    });

    it('renders an embed block with provider and aspect classes', () => {
        const tree = [
            makeBlock('core/embed', {
                url: 'https://youtu.be/abc123',
                providerNameSlug: 'youtube',
                aspectRatio: '16/9',
                type: 'video',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('is-provider-youtube');
        expect(html).toContain('wp-block-embed-youtube');
        expect(html).toContain('is-type-video');
        expect(html).toContain('wp-embed-aspect-16-9');
        expect(html).toContain('wp-has-aspect-ratio');
    });
});

describe('Core layout blocks', () => {
    it('renders nested inner blocks for a group', () => {
        const tree = [
            makeBlock('core/group', {}, [
                makeBlock('core/paragraph', { content: 'Inner' }, [], 'inner-1'),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).toContain(
            '<div class="wp-block-group is-layout-flow wp-block-group-is-layout-flow">'
        );
        expect(html).toContain('<p class="wp-block-paragraph">Inner</p>');
    });

    it('renders a row with is-horizontal class', () => {
        const tree = [makeBlock('core/row', {}, [makeBlock('core/paragraph', { content: 'Row' }, [], 'r1')])];

        expect(renderTree(tree)).toContain(
            '<div class="wp-block-group is-layout-flex wp-block-group-is-layout-flex is-horizontal">'
        );
    });

    it('renders a stack with is-vertical class', () => {
        const tree = [makeBlock('core/stack', {}, [makeBlock('core/paragraph', { content: 'Stacked' }, [], 's1')])];

        expect(renderTree(tree)).toContain(
            '<div class="wp-block-group is-layout-flex wp-block-group-is-layout-flex is-vertical">'
        );
    });

    it('renders columns with column widths', () => {
        const tree = [
            makeBlock('core/columns', {}, [
                makeBlock(
                    'core/column',
                    { width: 60 },
                    [makeBlock('core/paragraph', { content: 'Left' }, [], 'l-1')],
                    'col-1'
                ),
                makeBlock(
                    'core/column',
                    {},
                    [makeBlock('core/paragraph', { content: 'Right' }, [], 'r-1')],
                    'col-2'
                ),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).toContain('wp-block-columns');
        expect(html).toContain('flex-basis: 60%');
        expect(html).toContain('<p class="wp-block-paragraph">Left</p>');
        expect(html).toContain('<p class="wp-block-paragraph">Right</p>');
    });

    it('renders a button with safe URL and forces noopener on _blank', () => {
        const tree = [
            makeBlock('core/button', {
                text: 'External',
                url: 'https://example.com',
                linkTarget: '_blank',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('target="_blank"');
        expect(html).toContain('rel="noopener noreferrer"');
    });

    it('renders a span fallback when a button URL is unsafe', () => {
        const tree = [
            makeBlock('core/button', { text: 'Click', url: 'javascript:alert(1)' }),
        ];

        const html = renderTree(tree);

        expect(html).not.toContain('javascript:');
        expect(html).not.toContain('<a ');
        expect(html).toContain('<span class="wp-block-button__link');
    });

    it('renders buttons wrapper with justify class', () => {
        const tree = [
            makeBlock(
                'core/buttons',
                { layout: { justifyContent: 'center' } },
                [
                    makeBlock(
                        'core/button',
                        { text: 'Go', url: 'https://example.com' },
                        [],
                        'b1'
                    ),
                ]
            ),
        ];

        expect(renderTree(tree)).toContain('is-content-justification-center');
    });
});

describe('Core design blocks', () => {
    it('renders a separator block with style class', () => {
        const tree = [makeBlock('core/separator', { style: 'wide' })];

        expect(renderTree(tree)).toBe('<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide">');
    });

    it('renders a spacer with numeric height as px', () => {
        const tree = [makeBlock('core/spacer', { height: 48 })];

        expect(renderTree(tree)).toContain('height: 48px');
    });

    it('drops unsafe cover background URLs', () => {
        const tree = [
            makeBlock('core/cover', {
                url: 'javascript:alert(1)',
            }),
        ];

        const html = renderTree(tree);

        expect(html).not.toContain('javascript:');
        expect(html).not.toContain('<img');
    });

    it('clamps cover dimRatio and whitelists minHeightUnit', () => {
        const tree = [
            makeBlock('core/cover', {
                dimRatio: 250,
                minHeight: 40,
                minHeightUnit: 'javascript:alert(1)',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('opacity: 1');
        expect(html).toContain('min-height: 40px');
        expect(html).not.toContain('javascript:');
    });

    it('prints sanitised table cell colspan, rowspan and scope', () => {
        const tree = [
            makeBlock('core/table', {
                head: [
                    {
                        cells: [
                            { content: 'Name', tag: 'th', scope: 'col' },
                            { content: 'Bad', tag: 'th', scope: 'col" onclick="x' },
                        ],
                    },
                ],
                body: [
                    {
                        cells: [
                            { content: 'Ada', tag: 'td', scope: 'row', rowspan: '2' },
                            { content: 'Zero', tag: 'td', colspan: '0' },
                            { content: 'Junk', tag: 'td', colspan: '2" onclick="x' },
                        ],
                    },
                ],
                foot: [{ cells: [{ content: 'Note', tag: 'td', colspan: '3' }] }],
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<th scope="col">Name</th>');
        expect(html).toContain('<th>Bad</th>');
        expect(html).toContain('<td rowspan="2">Ada</td>');
        expect(html).toContain('<td>Zero</td>');
        expect(html).toContain('<td>Junk</td>');
        expect(html).toContain('<td colspan="3">Note</td>');
        expect(html).not.toContain('onclick');
    });

    it('puts has-fixed-layout on the table, defaulting to on', () => {
        const body = [{ cells: [{ content: 'A', tag: 'td' }] }];

        const defaulted = renderTree([makeBlock('core/table', { body })]);
        const auto = renderTree([makeBlock('core/table', { body, hasFixedLayout: false })]);

        expect(defaulted).toContain('<table class="has-fixed-layout">');
        expect(defaulted).toContain('<figure class="wp-block-table">');
        expect(auto).toContain('<table>');
        expect(auto).not.toContain('has-fixed-layout');
    });

    it('validates table cell alignment against an allowlist', () => {
        const tree = [
            makeBlock('core/table', {
                body: [
                    {
                        cells: [
                            { content: 'A', tag: 'td', align: 'center' },
                            { content: 'B', tag: 'td', align: 'expression(alert(1))' },
                        ],
                    },
                ],
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('text-align: center');
        expect(html).not.toContain('expression');
    });

    it('renders media-text with right-side grid template', () => {
        const tree = [
            makeBlock('core/media-text', {
                mediaUrl: 'https://example.test/photo.jpg',
                mediaPosition: 'right',
                mediaWidth: 30,
            }),
        ];

        expect(renderTree(tree)).toContain('grid-template-columns: auto 30%');
    });

    it('drops unsafe media-text mediaUrl schemes', () => {
        const tree = [
            makeBlock('core/media-text', {
                mediaUrl: 'javascript:alert(1)',
                mediaType: 'image',
                mediaAlt: 'x',
            }),
        ];

        const html = renderTree(tree);

        expect(html).not.toContain('javascript:');
        expect(html).not.toContain('<img');
    });

    it('renders a details block with showContent=true open', () => {
        const tree = [
            makeBlock('core/details', { summary: 'Click me', showContent: true }, [
                makeBlock('core/paragraph', { content: 'Hidden' }, [], 'p1'),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).toMatch(/<details class="wp-block-details is-layout-flow wp-block-details-is-layout-flow" open(="")?>/);
        expect(html).toContain('<summary>Click me</summary>');
        expect(html).toContain('Hidden');
    });

    it('generates unique ids for multiple search blocks on the same page', () => {
        const tree = [
            makeBlock('core/search', { label: 'First', buttonText: 'Go' }, [], 's-1'),
            makeBlock('core/search', { label: 'Second', buttonText: 'Find' }, [], 's-2'),
        ];

        const html = renderTree(tree);
        const ids = Array.from(html.matchAll(/id="(wp-block-search-input-[\w-]+)"/g)).map((m) => m[1]);

        expect(ids).toHaveLength(2);
        expect(ids[0]).not.toBe(ids[1]);
    });

    it('gives two search blocks with identical attributes different ids', () => {
        const identicalAttrs = { label: 'Same', buttonText: 'Go' };
        const tree = [
            makeBlock('core/search', identicalAttrs, [], 'a'),
            makeBlock('core/search', identicalAttrs, [], 'b'),
        ];

        const html = renderTree(tree);
        const ids = Array.from(html.matchAll(/id="(wp-block-search-input-[\w-]+)"/g)).map((m) => m[1]);

        expect(ids).toHaveLength(2);
        expect(ids[0]).not.toBe(ids[1]);
    });

    it('renders an icon-only submit button with accessible name when buttonUseIcon is true', () => {
        const tree = [makeBlock('core/search', { buttonText: 'Go', buttonUseIcon: true })];

        const html = renderTree(tree);

        expect(html).toContain('class="wp-block-search__button has-icon"');
        expect(html).toContain('aria-label="Go"');
        expect(html).toContain('<svg class="wp-block-search__button-icon"');
        expect(html).not.toContain('<button type="submit" class="wp-block-search__button"></button>');
    });

    it('falls back to label when buttonText is empty and buttonUseIcon is true', () => {
        const tree = [
            makeBlock('core/search', {
                label: 'Find stuff',
                buttonText: '',
                buttonUseIcon: true,
            }),
        ];

        expect(renderTree(tree)).toContain('aria-label="Find stuff"');
    });

    it('carries the #338 a11y fix forward to artisanpack/search (I4 fork)', () => {
        const tree = [makeBlock('artisanpack/search', { buttonText: 'Go', buttonUseIcon: true })];

        const html = renderTree(tree);

        expect(html).toContain('class="wp-block-search__button has-icon"');
        expect(html).toContain('aria-label="Go"');
        expect(html).toContain('<svg class="wp-block-search__button-icon"');
        expect(html).not.toContain('<button type="submit" class="wp-block-search__button"></button>');
    });

    it('renders the artisanpack/callout reference block', () => {
        const tree = [
            makeBlock('artisanpack/callout', {
                severity: 'success',
                icon: 'check',
                content: 'Nice work.',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('class="wp-block-artisanpack-callout ap-callout ap-callout--success"');
        expect(html).toContain('data-severity="success"');
        expect(html).toContain('<div class="ap-callout__body">Nice work.</div>');
        expect(html).toContain('<svg');
    });

    it('normalizes invalid callout severity and icon to safe defaults', () => {
        const tree = [
            makeBlock('artisanpack/callout', {
                severity: 'galactic',
                icon: 'rocket',
                content: 'fallback',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('ap-callout--info');
        expect(html).toContain('data-severity="info"');
    });

    it('renders the artisanpack/breadcrumbs block with a resolved trail and schema microdata', () => {
        const tree = [
            makeBlock('artisanpack/breadcrumbs', {
                separatorIcon: 'chevron-right',
                breadcrumbsSchema: true,
                _resolvedTrail: [
                    { label: 'Home', url: '/' },
                    { label: 'Blog', url: '/blog' },
                    { label: 'Hello World', current: true },
                ],
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('<nav');
        expect(html).toContain('class="wp-block-artisanpack-breadcrumbs ap-breadcrumbs"');
        expect(html).toContain('aria-label="Breadcrumb"');
        expect(html).toContain('itemtype="https://schema.org/BreadcrumbList"');
        expect(html).toContain('itemtype="https://schema.org/ListItem"');
        expect(html).toContain('<a class="ap-breadcrumbs__link" href="/"');
        expect(html).toContain('<a class="ap-breadcrumbs__link" href="/blog"');
        expect(html).toContain('Hello World');
        expect(html).toContain('aria-current="page"');
        expect(html).toContain('itemprop="position" content="1"');
        expect(html).toContain('itemprop="position" content="3"');
        expect(html).toContain('d="m9 6 6 6-6 6"');
    });

    it('normalizes invalid breadcrumbs separator and omits schema when disabled', () => {
        const tree = [
            makeBlock('artisanpack/breadcrumbs', {
                separatorIcon: 'spinning-rocket',
                breadcrumbsSchema: false,
                _resolvedTrail: [
                    { label: 'Home', url: '/' },
                    { label: 'Page', current: true },
                ],
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('d="m9 6 6 6-6 6"');
        expect(html).not.toContain('schema.org/BreadcrumbList');
        expect(html).not.toContain('itemprop="position"');
    });

    it('omits breadcrumbs schema microdata when the attribute was never saved', () => {
        const tree = [
            makeBlock('artisanpack/breadcrumbs', {
                _resolvedTrail: [
                    { label: 'Home', url: '/' },
                    { label: 'Page', current: true },
                ],
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('ap-breadcrumbs__link');
        expect(html).not.toContain('schema.org/BreadcrumbList');
        expect(html).not.toContain('schema.org/ListItem');
        expect(html).not.toContain('itemprop=');
        expect(html).not.toContain('itemscope');
    });

    it('drops unsafe URLs from breadcrumbs trail entries', () => {
        const tree = [
            makeBlock('artisanpack/breadcrumbs', {
                _resolvedTrail: [
                    { label: 'Home', url: '/' },
                    { label: 'XSS', url: 'javascript:alert(1)' },
                    { label: 'Page', current: true },
                ],
            }),
        ];

        const html = renderTree(tree);

        expect(html).not.toContain('javascript:');
        expect(html).toContain('href="/"');
        expect(html).toContain('>XSS<');
        expect((html.match(/ap-breadcrumbs__current/g) ?? []).length).toBe(1);
    });

    it('renders an empty breadcrumbs list when the trail is missing', () => {
        const tree = [makeBlock('artisanpack/breadcrumbs', {})];

        const html = renderTree(tree);

        expect(html).toContain('ap-breadcrumbs__list');
        expect(html).not.toContain('<li class="ap-breadcrumbs__item');
    });

    // Business-info cluster (#761). Reads a server-stamped
    // `_resolvedBusinessInfo` envelope; when the envelope is missing the
    // renderers fall through to an empty wrapper so a host that forgot
    // to populate the filter gets a well-formed but empty document
    // rather than an exception.

    it('renders the artisanpack/business-phone block as a tel: link when the envelope is populated', () => {
        const tree = [
            makeBlock('artisanpack/business-phone', {
                _resolvedBusinessInfo: { phone: '+1 (555) 123-4567' },
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('ap-business-phone');
        expect(html).toContain('href="tel:+15551234567"');
        expect(html).toContain('+1 (555) 123-4567');
    });

    it('renders an empty artisanpack/business-phone wrapper when the envelope is missing', () => {
        const tree = [makeBlock('artisanpack/business-phone', {})];

        const html = renderTree(tree);

        expect(html).toContain('ap-business-phone');
        expect(html).not.toContain('href="tel:');
    });

    it('surfaces attributes.ariaLabel on the artisanpack/business-phone wrapper', () => {
        const tree = [
            makeBlock('artisanpack/business-phone', {
                ariaLabel: 'Call our support line',
                _resolvedBusinessInfo: { phone: '+1 (555) 123-4567' },
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('aria-label="Call our support line"');
    });

    it('percent-encodes mailto local + domain so specials cannot inject headers', () => {
        const tree = [
            makeBlock('artisanpack/business-email', {
                _resolvedBusinessInfo: { email: 'a?b&c#d%e@ex.test' },
            }),
        ];

        const html = renderTree(tree);

        // Local part encoded — no raw ?, &, #, or % remain before the @.
        expect(html).toContain('href="mailto:a%3Fb%26c%23d%25e@ex.test"');
        expect(html).not.toContain('mailto:a?b&c#d%e@');
    });

    it('renders the artisanpack/business-email block as a mailto: link for a valid address', () => {
        const tree = [
            makeBlock('artisanpack/business-email', {
                _resolvedBusinessInfo: { email: 'hello@example.test' },
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('href="mailto:hello@example.test"');
        expect(html).toContain('hello@example.test');
    });

    it('drops the mailto: link on an invalid email address', () => {
        const tree = [
            makeBlock('artisanpack/business-email', {
                _resolvedBusinessInfo: { email: 'not-an-email' },
            }),
        ];

        const html = renderTree(tree);

        expect(html).not.toContain('mailto:');
    });

    it('renders the artisanpack/business-hours weekly table', () => {
        const tree = [
            makeBlock('artisanpack/business-hours', {
                _resolvedBusinessInfo: {
                    hours: {
                        monday: { open: '09:00', close: '17:00' },
                        sunday: { closed: true },
                    },
                },
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('Monday');
        expect(html).toContain('09:00');
        expect(html).toContain('17:00');
        expect(html).toContain('Sunday');
        expect(html).toContain('Closed');
    });

    it('renders artisanpack/business-hours special-hours overrides when supplied', () => {
        const tree = [
            makeBlock('artisanpack/business-hours', {
                showSpecialHours: true,
                _resolvedBusinessInfo: {
                    hours: { monday: { open: '09:00', close: '17:00' } },
                    specialHours: [
                        { date: '2030-12-25', label: 'Christmas', closed: true },
                    ],
                },
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('Christmas');
        expect(html).toContain('Closed');
    });

    it('renders the artisanpack/business-address block with an iframe when mapEmbedUrl is set', () => {
        const tree = [
            makeBlock('artisanpack/business-address', {
                _resolvedBusinessInfo: {
                    address: { street: '123 Main St', city: 'Springfield' },
                    mapEmbedUrl:
                        'https://www.openstreetmap.org/export/embed.html?bbox=0,0,1,1',
                },
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('123 Main St');
        expect(html).toContain('Springfield');
        expect(html).toContain('<iframe');
        expect(html).toContain('openstreetmap.org');
        expect(html).toContain('referrerpolicy="no-referrer"');
        expect(html).not.toContain('no-referrer-when-downgrade');
        expect(html).toContain('sandbox="allow-scripts allow-same-origin allow-popups"');
    });

    it('renders the artisanpack/business-address block without an iframe when mapEmbedUrl is absent', () => {
        const tree = [
            makeBlock('artisanpack/business-address', {
                _resolvedBusinessInfo: {
                    address: { street: '123 Main St' },
                },
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('123 Main St');
        expect(html).not.toContain('<iframe');
    });

    it('renders an empty artisanpack/business-address wrapper when the envelope is missing', () => {
        const tree = [makeBlock('artisanpack/business-address', {})];

        const html = renderTree(tree);

        expect(html).toContain('ap-business-address');
        expect(html).not.toContain('<iframe');
        expect(html).not.toContain('<address');
    });

    it('emits no JSON-LD from any business-info block', () => {
        const tree = [
            makeBlock('artisanpack/business-hours', {
                _resolvedBusinessInfo: {
                    hours: { monday: { open: '09:00', close: '17:00' } },
                },
            }),
            makeBlock('artisanpack/business-address', {
                _resolvedBusinessInfo: {
                    address: { street: '123 Main St' },
                    mapEmbedUrl: 'https://openstreetmap.org/x',
                },
            }),
            makeBlock('artisanpack/business-phone', {
                _resolvedBusinessInfo: { phone: '+1 555-000-1111' },
            }),
            makeBlock('artisanpack/business-email', {
                _resolvedBusinessInfo: { email: 'hello@example.test' },
            }),
        ];

        const html = renderTree(tree);

        expect(html).not.toContain('application/ld+json');
        expect(html).not.toContain('schema.org/LocalBusiness');
    });

    describe('artisanpack/copyright (year is read at render time)', () => {
        // Pin the clock so these specs don't drift on the Dec 31 → Jan 1
        // boundary; the renderer reads `new Date().getUTCFullYear()` so
        // any test that hard-codes a year would otherwise need a real
        // calendar to stay accurate.
        const PINNED_YEAR = 2030;
        const PINNED_DATE = new Date(Date.UTC(PINNED_YEAR, 5, 15));

        beforeEach(() => {
            vi.useFakeTimers();
            vi.setSystemTime(PINNED_DATE);
        });

        afterEach(() => {
            vi.useRealTimers();
        });

        it('renders the artisanpack/copyright block with © text and the current year', () => {
            const tree = [
                makeBlock('artisanpack/copyright', {
                    copyrightType: 'icon-text',
                    copyrightText: 'Acme, Inc.',
                }),
            ];

            const html = renderTree(tree);

            expect(html).toContain('class="wp-block-artisanpack-copyright ap-copyright"');
            expect(html).toContain(`© Acme, Inc. ${PINNED_YEAR}`);
        });

        it('omits the text when copyright type is icon-only and drops the © when text-only', () => {
            const iconOnly = renderTree([
                makeBlock('artisanpack/copyright', {
                    copyrightType: 'icon-only',
                    copyrightText: 'Should not appear',
                }),
            ]);
            const textOnly = renderTree([
                makeBlock('artisanpack/copyright', {
                    copyrightType: 'text-only',
                    copyrightText: 'Plain',
                }),
            ]);

            expect(iconOnly).toContain(`© ${PINNED_YEAR}`);
            expect(iconOnly).not.toContain('Should not appear');
            expect(textOnly).toContain(`Plain ${PINNED_YEAR}`);
            expect(textOnly).not.toContain('©');
        });

        it('falls back to icon-text when copyright type is invalid', () => {
            const html = renderTree([
                makeBlock('artisanpack/copyright', {
                    copyrightType: 'made-up-mode',
                    copyrightText: 'Fallback',
                }),
            ]);

            expect(html).toContain(`© Fallback ${PINNED_YEAR}`);
        });
    });

    it('renders the artisanpack/marquee block with width + animation styles applied', () => {
        const tree = [
            makeBlock('artisanpack/marquee', {
                marqueeContent: 'Breaking news',
                marqueeWidth: 60,
                marqueeSpeed: 10,
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('class="wp-block-artisanpack-marquee ap-marquee"');
        expect(html).toContain('width: 60%');
        expect(html).toContain('animation: ap-marquee-scroll 10s linear infinite');
        expect(html).toContain('class="ap-marquee__text"');
        expect(html).toContain('Breaking news');
    });

    it('clamps marquee width and speed to their valid range and falls back on non-numeric input', () => {
        const html = renderTree([
            makeBlock('artisanpack/marquee', {
                marqueeContent: 'x',
                marqueeWidth: 999,
                marqueeSpeed: 'fast',
            }),
        ]);

        expect(html).toContain('width: 100%');
        expect(html).toContain('animation: ap-marquee-scroll 5s linear infinite');
    });

    it('renders the artisanpack/comments-number block with resolved count + plural label', () => {
        const html = renderTree([
            makeBlock('artisanpack/comments-number', {
                _resolvedCommentCount: 5,
                singularCommentText: 'Reply',
                pluralCommentText: 'Replies',
            }),
        ]);

        expect(html).toContain('class="wp-block-artisanpack-comments-number ap-comments-number"');
        expect(html).toContain('5 Replies');
        expect(html).not.toContain('Reply<');
    });

    it('uses the singular comments-number label when the resolved count is exactly one', () => {
        const html = renderTree([
            makeBlock('artisanpack/comments-number', {
                _resolvedCommentCount: 1,
                singularCommentText: 'Reply',
                pluralCommentText: 'Replies',
            }),
        ]);

        expect(html).toContain('1 Reply');
    });

    it('falls back to zero comments and default labels when the resolved count is missing', () => {
        const html = renderTree([makeBlock('artisanpack/comments-number', {})]);

        expect(html).toContain('0 Comments');
    });

    it('renders the artisanpack/accordions family with nested grandchildren', () => {
        const tree = [
            makeBlock('artisanpack/accordions', {}, [
                makeBlock(
                    'artisanpack/accordion',
                    { panelId: 'faq-1', panelIcon: 'arrows' },
                    [
                        makeBlock('artisanpack/accordion-title', {}, [
                            makeBlock('core/heading', {
                                level: 3,
                                content: 'Question',
                            }),
                        ]),
                        makeBlock('artisanpack/accordion-body', {}, [
                            makeBlock('core/paragraph', { content: 'Answer.' }),
                        ]),
                    ]
                ),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).toContain('class="wp-block-artisanpack-accordions ap-accordions"');
        expect(html).toContain('class="wp-block-artisanpack-accordion ap-accordion"');
        expect(html).toContain('data-panel-id="faq-1"');
        expect(html).toContain('data-panel-icon="arrows"');
        expect(html).toContain('id="faq-1-control"');
        expect(html).toContain('aria-controls="faq-1"');
        expect(html).toContain('aria-expanded="false"');
        expect(html).toContain('ap-accordion__icon--arrows');
        expect(html).toContain('id="faq-1"');
        expect(html).toContain('aria-labelledby="faq-1-control"');
        expect(html).toContain('<p class="wp-block-paragraph">Answer.</p>');
    });

    it('falls back to safe defaults when accordion panelIcon is invalid', () => {
        const tree = [
            makeBlock('artisanpack/accordion', {
                panelId: 'faq-1',
                panelIcon: 'evil"><script>',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('data-panel-icon="plus-minus"');
        expect(html).not.toContain('<script>');
    });

    it('omits accordion aria wiring when the parent panel id is empty', () => {
        const tree = [
            makeBlock(
                'artisanpack/accordion',
                { panelId: '', panelIcon: 'plus-minus' },
                [
                    makeBlock('artisanpack/accordion-title', {}),
                    makeBlock('artisanpack/accordion-body', {}),
                ]
            ),
        ];

        const html = renderTree(tree);

        expect(html).not.toContain('aria-controls=');
        expect(html).not.toContain('aria-labelledby=');
        expect(html).not.toContain('id="-control"');
    });

    it('starts an accordion panel open when defaultOpen is set', () => {
        const panel = (defaultOpen: boolean) =>
            makeBlock('artisanpack/accordion', { panelId: 'faq-1', defaultOpen }, [
                makeBlock('artisanpack/accordion-title', {}),
                makeBlock('artisanpack/accordion-body', {}),
            ]);

        const open = renderTree([panel(true)]);
        const closed = renderTree([panel(false)]);

        expect(open).toContain('aria-expanded="true"');
        expect(open).toMatch(/<div class="wp-block-artisanpack-accordion-body ap-accordion__body"[^>]*role="region"(?![^>]*hidden)[^>]*>/);
        expect(closed).toContain('aria-expanded="false"');
        expect(closed).toMatch(/<div class="wp-block-artisanpack-accordion-body ap-accordion__body"[^>]*hidden[^>]*>/);
    });

    it('renders the artisanpack/tabs family with triggers derived from tab-section children', () => {
        const tree = [
            makeBlock(
                'artisanpack/tabs',
                {
                    tabsAlign: 'horizontal',
                    tabsSpacing: 'center',
                },
                [
                    makeBlock(
                        'artisanpack/tab-section',
                        { label: 'Overview', tabId: 'overview' },
                        [makeBlock('core/paragraph', { content: 'Tab body' })]
                    ),
                    makeBlock('artisanpack/tab-section', {
                        label: 'Specs',
                        tabId: 'specs',
                    }),
                ]
            ),
        ];

        const html = renderTree(tree);

        expect(html).toContain('align-tabs-horizontal');
        expect(html).toContain('space-tabs-center');
        expect(html).toContain('data-ap-tabs');
        expect(html).toContain('role="tablist"');
        expect(html).toContain('href="#tabs-panel-overview"');
        expect(html).toContain('aria-controls="tabs-panel-overview"');
        expect(html).toContain('id="tabs-tab-overview"');
        expect(html).toContain('aria-selected="true"');
        expect(html).toContain('aria-selected="false"');
        expect(html).toContain('>Overview</a>');
        expect(html).toContain('>Specs</a>');
        expect(html).toContain('id="tabs-panel-overview"');
        expect(html).toContain('aria-labelledby="tabs-tab-overview"');
        expect(html).toContain('role="tabpanel"');
        expect(html).toContain('Tab body');
    });

    it('falls back to safe defaults when tabsAlign / tabsSpacing are invalid', () => {
        const tree = [
            makeBlock('artisanpack/tabs', {
                tabsAlign: 'diagonal',
                tabsSpacing: 'sprawl',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('align-tabs-horizontal');
        expect(html).toContain('space-tabs-start');
    });

    it('deduplicates tab ids when two sections share the same slug', () => {
        const tree = [
            makeBlock('artisanpack/tabs', {}, [
                makeBlock('artisanpack/tab-section', {
                    label: 'One',
                    tabId: 'overview',
                }),
                makeBlock('artisanpack/tab-section', {
                    label: 'Two',
                    tabId: 'overview',
                }),
                makeBlock('artisanpack/tab-section', {
                    label: 'Three',
                    tabId: 'overview',
                }),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).toContain('id="tabs-panel-overview"');
        expect(html).toContain('id="tabs-panel-overview-2"');
        expect(html).toContain('id="tabs-panel-overview-3"');
        expect(html).toContain('href="#tabs-panel-overview-2"');
        expect(html).toContain('href="#tabs-panel-overview-3"');
    });

    it('auto-fills tab labels and ids by position when sections leave them blank', () => {
        const tree = [
            makeBlock('artisanpack/tabs', {}, [
                makeBlock('artisanpack/tab-section', {}),
                makeBlock('artisanpack/tab-section', {}),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).toContain('>Tab 1</a>');
        expect(html).toContain('>Tab 2</a>');
        expect(html).toContain('href="#tabs-panel-tab-1"');
        expect(html).toContain('href="#tabs-panel-tab-2"');
        // Triggers and panels MUST share the same resolved id so the
        // aria-controls / id hookup actually resolves.
        expect(html).toContain('id="tabs-panel-tab-1"');
        expect(html).toContain('id="tabs-panel-tab-2"');
        expect(html).toContain('aria-labelledby="tabs-tab-tab-1"');
        expect(html).toContain('aria-labelledby="tabs-tab-tab-2"');
    });

    it('keeps ids unique across Tabs blocks that share tabId values', () => {
        const tabs = (): ReturnType<typeof makeBlock> =>
            makeBlock('artisanpack/tabs', {}, [
                makeBlock('artisanpack/tab-section', { label: 'Overview', tabId: 'overview' }),
                makeBlock('artisanpack/tab-section', { label: 'Specs', tabId: 'specs' }),
            ]);

        const html = renderTree([tabs(), tabs()]);
        const ids = [...html.matchAll(/\bid="(tabs-(?:tab|panel)-[^"]*)"/g)].map((match) => match[1]);

        expect(ids).toHaveLength(8);
        expect(new Set(ids).size).toBe(8);
        expect(html).toContain('id="tabs-panel-overview"');
        expect(html).toContain('id="tabs-panel-overview-2"');
        expect(html).toContain('href="#tabs-panel-overview-2"');
        expect(html).toContain('aria-controls="tabs-panel-specs-2"');
        expect(html).toContain('aria-labelledby="tabs-tab-specs-2"');
    });

    it('keeps ids unique across Tabs blocks whose sections have no tabId', () => {
        const tabs = (): ReturnType<typeof makeBlock> =>
            makeBlock('artisanpack/tabs', {}, [
                makeBlock('artisanpack/tab-section', { label: 'One' }),
                makeBlock('artisanpack/tab-section', { label: 'Two' }),
            ]);

        const html = renderTree([tabs(), tabs()]);

        expect(html).toContain('id="tabs-panel-tab-1"');
        expect(html).toContain('id="tabs-panel-tab-1-2"');
        expect(html).toContain('id="tabs-panel-tab-2-2"');
    });

    it('ignores an id stored on a tab section', () => {
        const html = renderTree([
            makeBlock('artisanpack/tabs', {}, [
                makeBlock('artisanpack/tab-section', { tabId: 'overview', _resolvedTabId: 'forged' }),
            ]),
        ]);

        expect(html).toContain('id="tabs-panel-overview"');
        expect(html).not.toContain('forged');
    });

    it('keeps ids unique within a Tabs block rendered on its own', () => {
        const { container } = render(
            <TabsBlock
                name="artisanpack/tabs"
                attributes={{}}
                innerBlocks={[
                    makeBlock('artisanpack/tab-section', { _resolvedTabId: 'same' }),
                    makeBlock('artisanpack/tab-section', { tabId: 'same' }),
                    makeBlock('artisanpack/tab-section', { _resolvedTabId: 'same' }),
                ]}
            />
        );
        const html = container.innerHTML;

        expect(html).toContain('id="tabs-panel-same"');
        expect(html).toContain('id="tabs-panel-same-2"');
        expect(html).toContain('id="tabs-panel-same-3"');
    });

    it('renders a tab-section without aria wiring when tabId is empty', () => {
        const tree = [
            makeBlock('artisanpack/tab-section', { tabId: '' }, [
                makeBlock('core/paragraph', { content: 'Naked' }),
            ]),
        ];

        const html = renderTree(tree);

        expect(html).not.toContain('id="tabs-panel-"');
        expect(html).not.toContain('aria-labelledby=');
        expect(html).toContain('Naked');
    });

    it('renders an artisanpack/grid tree with per-breakpoint column + span classes', () => {
        const tree = [
            makeBlock(
                'artisanpack/grid',
                { numColumns: 4 },
                [
                    makeBlock(
                        'artisanpack/grid-item',
                        {
                            innerLayout: 'center',
                            gridColumnSpan: 2,
                            gridRowSpan: 1,
                        },
                        [makeBlock('core/paragraph', { content: 'Cell content' })]
                    ),
                ]
            ),
        ];

        const html = renderTree(tree);

        expect(html).toContain('ap-grid');
        expect(html).toContain('ap-grid-has-4-base-columns');
        expect(html).toContain('ap-grid-item');
        expect(html).toContain('ap-grid-item-layout-center');
        expect(html).toContain('ap-grid-item-span-2-base-columns');
        expect(html).toContain('ap-grid-item-span-1-base-row');
        expect(html).toContain('Cell content');
    });

    it('emits per-breakpoint grid column classes from responsive.numColumns', () => {
        const html = renderTree([
            makeBlock('artisanpack/grid', {
                numColumns: 1,
                responsive: { numColumns: { md: 2, lg: 4 } },
            }),
        ]);

        expect(html).toContain('ap-grid-has-1-base-columns');
        expect(html).toContain('ap-grid-has-2-md-columns');
        expect(html).toContain('ap-grid-has-4-lg-columns');
    });

    it('emits per-breakpoint span classes from responsive.gridColumnSpan / gridRowSpan', () => {
        const html = renderTree([
            makeBlock('artisanpack/grid-item', {
                gridColumnSpan: 1,
                gridRowSpan: 1,
                responsive: {
                    gridColumnSpan: { md: 2, lg: 3 },
                    gridRowSpan: { md: 2 },
                },
            }),
        ]);

        expect(html).toContain('ap-grid-item-span-1-base-columns');
        expect(html).toContain('ap-grid-item-span-1-base-row');
        expect(html).toContain('ap-grid-item-span-2-md-columns');
        expect(html).toContain('ap-grid-item-span-3-lg-columns');
        expect(html).toContain('ap-grid-item-span-2-md-row');
    });

    it('clamps grid column counts outside 1-12 to safe defaults', () => {
        const tooHigh = renderTree([
            makeBlock('artisanpack/grid', { numColumns: 99 }),
        ]);
        const tooLow = renderTree([
            makeBlock('artisanpack/grid', { numColumns: 0 }),
        ]);

        expect(tooHigh).toContain('ap-grid-has-12-base-columns');
        expect(tooLow).toContain('ap-grid-has-1-base-columns');
    });

    it('clamps grid-item spans outside 1-12 to safe defaults', () => {
        const tooHigh = renderTree([
            makeBlock('artisanpack/grid-item', {
                gridColumnSpan: 99,
                gridRowSpan: 0,
            }),
        ]);

        expect(tooHigh).toContain('ap-grid-item-span-12-base-columns');
        expect(tooHigh).toContain('ap-grid-item-span-1-base-row');
    });

    it('skips non-numeric responsive.numColumns overrides instead of clamping them to 1', () => {
        const html = renderTree([
            makeBlock('artisanpack/grid', {
                numColumns: 3,
                responsive: { numColumns: { md: 'evil', lg: 4 } },
            }),
        ]);

        expect(html).toContain('ap-grid-has-3-base-columns');
        expect(html).not.toContain('ap-grid-has-1-md-columns');
        expect(html).not.toContain('md-columns');
        expect(html).toContain('ap-grid-has-4-lg-columns');
    });

    it('emits the masonry layout-mode class + data-ap-cols on the grid wrapper when layoutMode is masonry (#593)', () => {
        const html = renderTree([
            makeBlock('artisanpack/grid', {
                numColumns: 3,
                layoutMode: 'masonry',
            }),
        ]);

        expect(html).toContain('ap-grid-layout-masonry');
        expect(html).toContain('data-ap-cols="3"');
        expect(html).not.toContain('ap-grid-layout-fixed');
    });

    it('emits the fixed layout-mode class on the grid wrapper by default (#593)', () => {
        const html = renderTree([
            makeBlock('artisanpack/grid', { numColumns: 3 }),
        ]);

        expect(html).toContain('ap-grid-layout-fixed');
        expect(html).not.toContain('ap-grid-layout-masonry');
        expect(html).not.toContain('data-ap-cols');
    });

    it('falls back to a safe default when grid-item innerLayout is invalid', () => {
        const tree = [
            makeBlock('artisanpack/grid-item', {
                innerLayout: 'evil"><script>',
            }),
        ];

        const html = renderTree(tree);

        expect(html).toContain('ap-grid-item-layout-normal');
        expect(html).not.toContain('<script>');
        expect(html).not.toContain('ap-grid-item-layout-evil');
    });

    it('renders artisanpack/next-post wrapper around its inner blocks when an adjacent post is resolved', () => {
        const tree = [
            makeBlock(
                'artisanpack/next-post',
                { _resolvedHasAdjacent: true },
                [makeBlock('core/paragraph', { content: 'Adjacent body' })]
            ),
        ];

        const html = renderTree(tree);

        expect(html).toContain('wp-block-artisanpack-next-post');
        expect(html).toContain('navigation-post');
        expect(html).toContain('Adjacent body');
    });

    it('emits nothing for artisanpack/next-post when no adjacent post is resolved', () => {
        const tree = [
            makeBlock(
                'artisanpack/next-post',
                { _resolvedHasAdjacent: false },
                [makeBlock('core/paragraph', { content: 'Hidden' })]
            ),
        ];

        const html = renderTree(tree);

        expect(html).toBe('');
    });

    it('renders artisanpack/previous-post wrapper around its inner blocks when an adjacent post is resolved', () => {
        const tree = [
            makeBlock(
                'artisanpack/previous-post',
                { _resolvedHasAdjacent: true },
                [makeBlock('core/paragraph', { content: 'Older neighbor' })]
            ),
        ];

        const html = renderTree(tree);

        expect(html).toContain('wp-block-artisanpack-previous-post');
        expect(html).toContain('navigation-post');
        expect(html).toContain('Older neighbor');
    });

    it('emits nothing for artisanpack/previous-post when no adjacent post is resolved', () => {
        const tree = [
            makeBlock(
                'artisanpack/previous-post',
                { _resolvedHasAdjacent: false },
                [makeBlock('core/paragraph', { content: 'Hidden' })]
            ),
        ];

        const html = renderTree(tree);

        expect(html).toBe('');
    });
});

describe('Registry + dynamic fallback', () => {
    it('invokes a custom registered renderer instead of the default', () => {
        registerBlockRenderer('acme/sticker', ({ attributes }) => (
            <span data-sticker="yes">{(attributes.label as string) ?? ''}</span>
        ));

        const tree = [makeBlock('acme/sticker', { label: 'Ship it' })];

        expect(renderTree(tree)).toBe('<span data-sticker="yes">Ship it</span>');

        unregisterBlockRenderer('acme/sticker');
    });

    it('falls back to DynamicBlock when no renderer is registered', async () => {
        const fetchFn = vi.fn().mockRejectedValue(new TypeError('offline'));
        vi.stubGlobal('fetch', fetchFn);

        try {
            const tree = [makeBlock('acme/unregistered', { label: 'test' })];
            const { container } = render(<BlockTree tree={tree} />);

            expect(container.innerHTML).toContain('data-ve-dynamic-block="acme/unregistered"');

            await waitFor(() => {
                expect(container.innerHTML).toContain('data-ve-unknown-block="acme/unregistered"');
            });
        } finally {
            vi.unstubAllGlobals();
        }
    });
});
describe('Visibility scope on list-item blocks (#806)', () => {
    beforeEach(() => {
        setBreakpoints([
            { key: 'sm', minWidthPx: 640 },
            { key: 'md', minWidthPx: 768 },
            { key: 'lg', minWidthPx: 1024 },
        ]);
    });

    function listChildTagNames(html: string): string[] {
        const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html');

        return Array.from(doc.querySelectorAll('ul, ol')).flatMap((list) =>
            Array.from(list.children).map((child) => child.tagName.toLowerCase())
        );
    }

    it('merges the scope class onto a navigation-link <li> instead of wrapping it in a <div>', () => {
        const html = renderTree([
            makeBlock('core/navigation', {}, [
                makeBlock('core/navigation-link', { label: 'Home', url: '/' }),
                makeBlock('core/navigation-link', { label: 'Contact', url: '/contact', _veHiddenBreakpoints: ['md'] }),
            ]),
        ]);

        expect(html).not.toContain('data-ve-vis-scope');
        expect(html).toMatch(/<li class="[^"]*wp-block-navigation-link[^"]*\bve-vis-\d+"/);
        expect(new Set(listChildTagNames(html))).toEqual(new Set(['li']));
    });

    it('merges the scope class onto a navigation-submenu <li>', () => {
        const html = renderTree([
            makeBlock('core/navigation', {}, [
                makeBlock('core/navigation-submenu', { label: 'Products', url: '/products', _veHiddenBreakpoints: ['md'] }, [
                    makeBlock('core/navigation-link', { label: 'Plans', url: '/plans' }),
                ]),
            ]),
        ]);

        expect(html).not.toContain('data-ve-vis-scope');
        expect(html).toMatch(/<li class="[^"]*wp-block-navigation-submenu[^"]*\bve-vis-\d+"/);
        expect(new Set(listChildTagNames(html))).toEqual(new Set(['li']));
    });

    it('merges the scope class onto a list-item <li>, keeping any custom className', () => {
        const html = renderTree([
            makeBlock('core/list', {}, [
                makeBlock('core/list-item', { content: 'First' }),
                makeBlock('core/list-item', { content: 'Second', className: 'is-featured', _veHiddenBreakpoints: ['md'] }),
            ]),
        ]);

        expect(html).not.toContain('data-ve-vis-scope');
        expect(html).toContain('<li>First</li>');
        expect(html).toMatch(/<li class="is-featured ve-vis-\d+">Second<\/li>/);
        expect(new Set(listChildTagNames(html))).toEqual(new Set(['li']));
    });

    it('merges the scope class onto an artisanpack/list-item <li>', () => {
        const html = renderTree([
            makeBlock('artisanpack/list', {}, [
                makeBlock('artisanpack/list-item', { content: 'Only', _veHiddenBreakpoints: ['md'] }),
            ]),
        ]);

        expect(html).not.toContain('data-ve-vis-scope');
        expect(html).toMatch(/<li class="ve-vis-\d+">Only<\/li>/);
        expect(new Set(listChildTagNames(html))).toEqual(new Set(['li']));
    });

    it('keeps the display-contents <div> wrapper for non-list-item blocks', () => {
        const html = renderTree([
            makeBlock('core/paragraph', { content: 'Hello', _veHiddenBreakpoints: ['md'] }),
        ]);

        expect(html).toMatch(/<div class="ve-vis-\d+" data-ve-vis-scope="[^"]*" style="display: contents;"><p class="wp-block-paragraph">Hello<\/p><\/div>/);
    });
});

describe('BlockTree effects options', () => {
    const tree = [
        makeBlock('core/paragraph', {
            content: 'Hi',
            artisanpackEffects: { opacity: 50, customCss: 'background: url("a.png");' },
        }),
    ];

    it('keeps Custom CSS URLs by default', () => {
        const { container } = render(<BlockTree tree={tree} />);

        expect(container.querySelector('style[data-ve-effects]')?.textContent).toContain('url("a.png")');
    });

    it('drops Custom CSS that loads a URL when customCssAllowUrls is false', () => {
        const { container } = render(<BlockTree tree={tree} customCssAllowUrls={false} />);
        const css = container.querySelector('style[data-ve-effects]')?.textContent ?? '';

        expect(css).toMatch(/^\.ve-fx-[0-9a-f]{12}\{opacity:0\.5\}$/);
    });
});

describe('cover focal point, parallax and repeat (#1241)', () => {
    it('positions the featured image on the focal point with its alt', () => {
        const html = renderTree([
            makeBlock('core/cover', {
                useFeaturedImage: true,
                _resolvedImageUrl: 'https://example.test/featured.jpg',
                _resolvedImageAlt: 'Featured',
                focalPoint: { x: 0.1, y: 0.9 },
            }),
        ]);

        expect(html).toContain('alt="Featured"');
        expect(html).toContain('src="https://example.test/featured.jpg"');
        expect(html).toContain('data-object-position="10% 90%"');
        expect(html).toMatch(/object-position: ?10% 90%/);
    });

    it("prefers the cover's own alt over the featured image's", () => {
        const html = renderTree([
            makeBlock('core/cover', {
                alt: 'Own',
                useFeaturedImage: true,
                _resolvedImageUrl: 'https://example.test/featured.jpg',
                _resolvedImageAlt: 'Featured',
            }),
        ]);

        expect(html).toContain('alt="Own"');
    });

    it.each([
        ['an out-of-range axis', { x: 1.5, y: 0 }],
        ['a hostile string', { x: '0;position:fixed', y: 0 }],
        ['a non-object', 'top'],
    ])('drops a focal point with %s', (_label, focalPoint) => {
        const html = renderTree([makeBlock('core/cover', { url: 'https://example.test/cover.jpg', focalPoint })]);

        expect(html).not.toContain('object-position');
        expect(html).not.toContain('position:fixed');
    });

    it('keeps a hostile URL inside the background url() token', () => {
        const html = renderTree([
            makeBlock('core/cover', {
                url: "https://example.test/a b');background:red;x:url('.jpg",
                hasParallax: true,
            }),
        ]);

        expect(html).toContain('https://example.test/a%20b%27%29%3Bbackground:red%3Bx:url%28%27.jpg');
        expect(html).not.toContain('background:red;');
    });

    it('renders no background for an unsafe URL', () => {
        const html = renderTree([makeBlock('core/cover', { url: 'javascript:alert(1)', isRepeated: true })]);

        expect(html).not.toContain('wp-block-cover__image-background');
    });
});
