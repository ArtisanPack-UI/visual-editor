/**
 * The background image URL a Cover renders, mirroring `cover.blade.php`.
 *
 * With "Use featured image" on, the cover shows the stamped
 * `_resolvedImageUrl` (the current post's featured image) and ignores its
 * saved `url`, as in WordPress (#942).
 *
 * @since 1.15.2
 */

import { attrBoolean, attrString } from './attributes';
import { encodeBackgroundUrl } from './background';
import { focalPosition } from './focalPoint';
import { safeUrl } from './urlSanitizer';

export function coverImageUrl(attributes: Record<string, unknown>): string {
    return attrBoolean(attributes.useFeaturedImage)
        ? safeUrl(attrString(attributes._resolvedImageUrl))
        : safeUrl(attributes.url);
}

/**
 * The background image's alt text, mirroring `cover.blade.php`: the cover's
 * own `alt`, or with "Use featured image" on and no `alt` of its own, the
 * stamped `_resolvedImageAlt` (#942).
 *
 * @since 1.22.2
 */
export function coverImageAlt(attributes: Record<string, unknown>): string {
    const alt = attrString(attributes.alt);

    if (alt !== '' || !attrBoolean(attributes.useFeaturedImage)) {
        return alt;
    }

    return typeof attributes._resolvedImageAlt === 'string' ? attributes._resolvedImageAlt : '';
}

/**
 * How a Cover paints its background image (#1241), mirroring
 * `cover.blade.php` and the editor's `save()`. An `<img>` takes the focal
 * point as `object-position`; a parallax or repeated cover can't be an
 * `<img>`, so it paints the image as a CSS background on a `<div>`, with
 * the focal point (default centre) as `background-position`.
 *
 * @since 1.22.2
 */
export type CoverImageElement =
    | { element: 'img'; focalPosition: string | null }
    | { element: 'div'; className: string; style: { backgroundPosition: string; backgroundImage: string } };

export function coverImageElement(attributes: Record<string, unknown>, url: string): CoverImageElement {
    const hasParallax = attrBoolean(attributes.hasParallax);
    const isRepeated = attrBoolean(attributes.isRepeated);
    const position = focalPosition(attributes.focalPoint);

    if (!hasParallax && !isRepeated) {
        return { element: 'img', focalPosition: position };
    }

    return {
        element: 'div',
        className: [
            'wp-block-cover__image-background',
            hasParallax ? 'has-parallax' : null,
            isRepeated ? 'is-repeated' : null,
        ]
            .filter((token): token is string => token !== null)
            .join(' '),
        style: {
            backgroundPosition: position ?? '50% 50%',
            backgroundImage: `url('${encodeBackgroundUrl(url)}')`,
        },
    };
}
