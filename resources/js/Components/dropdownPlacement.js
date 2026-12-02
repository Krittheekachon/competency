// Stay inside the visible intersection of the viewport and all clipping ancestors.
export function dropdownPlacement(anchor, bounds, itemCount, preferredHeight = 240) {
    const gap = 6;
    const desiredHeight = Math.min(preferredHeight, Math.max(52, itemCount * 56 + 8));
    const above = Math.max(0, anchor.top - bounds.top - gap);
    const below = Math.max(0, bounds.bottom - anchor.bottom - gap);
    const opensUp = below < desiredHeight && above > below;

    return { opensUp, maxHeight: Math.min(desiredHeight, opensUp ? above : below) };
}
