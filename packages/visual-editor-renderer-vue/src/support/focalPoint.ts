/**
 * The CSS position for a media `focalPoint` attribute (#1054, #1241),
 * mirroring `FocalPoint::position()` in the Blade renderer.
 *
 * A missing axis defaults to the center, as in the editor's
 * `mediaPosition()`, and anything but a number from 0 to 1 drops the whole
 * value, so a stored attribute can't inject CSS.
 *
 * @since 1.22.2
 */
export function focalPosition(focalPoint: unknown): string | null {
    if (typeof focalPoint !== 'object' || focalPoint === null) {
        return null;
    }

    const { x, y } = focalPoint as { x?: unknown; y?: unknown };
    const percentages: string[] = [];

    for (const axis of [x, y]) {
        const value = axis === undefined ? 0.5 : axis;

        if (typeof value !== 'number' || !(value >= 0 && value <= 1)) {
            return null;
        }

        percentages.push(`${Math.round(value * 100)}%`);
    }

    return percentages.join(' ');
}
