import assert from 'node:assert/strict';
import { test } from 'node:test';
import { positionScopes, scopedPosition, WORKLINE_SCOPE } from '../../resources/js/Pages/HR/positionScopes.js';

const support = 'สายสนับสนุน';
const management = 'สายบริหาร';

test('support scopes show only Admin-assigned unit positions, including an empty unit', () => {
    const scopes = positionScopes({
        supportPositionGroups: { catalog: ['Global title', 'Unassigned title'] },
        supportOrg: { Division: [{ work: 'Work', units: [
            { id: 1, name: 'Unit A', positions: ['A title'] },
            { id: 2, name: 'Unit B', positions: ['B title'] },
            { id: 3, name: 'Empty unit', positions: [] },
        ] }] },
    }, support);
    assert.deepEqual(scopes.map((scope) => scope.positions), [['A title'], ['B title'], []]);
    assert.equal(scopes[0].label, 'Division > Work > Unit A');
    assert.equal(scopes[0].unitId, 1);
});

test('same-named positions resolve to the selected unit, never the global or another unit row', () => {
    const lookup = [
        { id: 1, worklineName: support, name: 'Shared title', supportUnitKey: null },
        { id: 2, worklineName: support, name: 'Shared title', supportUnitKey: 'unit-b' },
        { id: 3, worklineName: support, name: 'Shared title', supportUnitKey: 'unit-a' },
    ];
    const scope = { kind: 'unit', key: 'unit-a', positions: ['Shared title'] };
    assert.equal(scopedPosition(lookup, support, scope, 'Shared title').id, 3);
    assert.equal(scopedPosition(lookup.slice(0, 2), support, scope, 'Shared title'), null);
    assert.equal(scopedPosition(lookup, support, { ...scope, positions: [] }, 'Shared title'), null);
});

test('workline scope matches Admin: enabled titles without department/unit placement only', () => {
    const scopes = positionScopes({
        positionTitles: [
            { id: 1, name: 'Director', worklineName: management, isWorklinePosition: true, placementCount: 0 },
            { id: 2, name: 'Placed title', worklineName: management, isWorklinePosition: true, placementCount: 1 },
            { id: 3, name: 'Catalog title', worklineName: management, isWorklinePosition: false, placementCount: 0 },
            { id: 4, name: 'Other workline', worklineName: support, isWorklinePosition: true, placementCount: 0 },
        ],
        jobFamiliesByWorkline: { [management]: { Department: ['Placed title'] } },
    }, management);
    assert.equal(scopes[0].key, WORKLINE_SCOPE);
    assert.deepEqual(scopes[0].positions, ['Director']);
    assert.deepEqual(scopes[1].positions, ['Placed title']);
});

test('a management workline with only placed titles has no workline scope', () => {
    const scopes = positionScopes({ positionTitles: [
        { name: 'Placed', worklineName: management, isWorklinePosition: true, placementCount: 1 },
    ], jobFamiliesByWorkline: { [management]: { Department: ['Placed'] } } }, management);
    assert.deepEqual(scopes.map((scope) => scope.key), ['Department']);
});

test('academic departments resolve their own position even when names repeat', () => {
    const worklineName = 'สายวิชาการ';
    const scopes = positionScopes({ jobFamiliesByWorkline: { [worklineName]: { A: ['Lecturer'], B: ['Lecturer'] } } }, worklineName);
    const lookup = [{ id: 1, worklineName, jobFamilyName: 'A', name: 'Lecturer' },
        { id: 2, worklineName, jobFamilyName: 'B', name: 'Lecturer' }];
    assert.equal(scopedPosition(lookup, worklineName, scopes[1], 'Lecturer').id, 2);
    assert.equal(scopedPosition(lookup, worklineName, scopes[0], 'Other title'), null);
});
