export const WORKLINE_SCOPE = '__workline_positions__';

export const worklineKind = (name = '') => String(name).replace(/^สายงาน\s*/, '').replace(/^สาย\s*/, '').trim();

const uniquePositions = (names) => [...new Set((names || []).filter(Boolean))]
    .sort((left, right) => left.localeCompare(right, 'th'));

// Match Admin's workline-position list: explicitly enabled, with no department/unit placement.
export const worklinePositionTitles = (titles, worklineName) => (titles || []).filter((title) =>
    title.worklineName === worklineName && title.isWorklinePosition && Number(title.placementCount) === 0);

export function positionScopes(props, worklineName) {
    if (worklineKind(worklineName) === 'สนับสนุน') {
        return Object.entries(props.supportOrg || {}).flatMap(([division, works]) =>
            (works || []).flatMap((work) => (work.units || []).map((unit) => ({
                key: unit.key || [division, work.work, unit.name].join('|||'),
                unitId: unit.id || null,
                label: [division, work.work, unit.name].join(' > '),
                kind: 'unit',
                positions: uniquePositions(unit.positions),
            }))));
    }

    const scopes = Object.entries(props.jobFamiliesByWorkline?.[worklineName] || {})
        .map(([name, positions]) => ({ key: name, label: name, kind: 'department', positions: uniquePositions(positions) }));
    const titles = worklineKind(worklineName) === 'บริหาร' ? worklinePositionTitles(props.positionTitles, worklineName) : [];

    return titles.length ? [{
        key: WORKLINE_SCOPE, label: 'ตำแหน่งระดับสายงาน (ไม่สังกัดหน่วยงาน)',
        kind: 'workline', positions: uniquePositions(titles.map((title) => title.name)),
    }, ...scopes] : scopes;
}

export function scopedPosition(lookup, worklineName, scope, positionName) {
    if (!scope || scope.kind === 'workline' || !scope.positions.includes(positionName)) return null;

    return (lookup || []).find((position) => position.worklineName === worklineName && position.name === positionName
        && (scope.kind === 'unit' ? position.supportUnitKey === scope.key
            : !position.supportUnitKey && position.jobFamilyName === scope.key)) || null;
}
