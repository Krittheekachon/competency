import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dropdownPlacement } from '../../resources/js/Components/dropdownPlacement.js';

test('opens down when the modal has enough space below', () => {
    assert.deepEqual(dropdownPlacement({ top: 100, bottom: 140 }, { top: 60, bottom: 700 }, 20), { opensUp: false, maxHeight: 240 });
});

test('flips above an input near the bottom of the modal', () => {
    assert.deepEqual(dropdownPlacement({ top: 420, bottom: 460 }, { top: 80, bottom: 500 }, 20), { opensUp: true, maxHeight: 240 });
});

test('limits height to the larger available side in a small modal', () => {
    assert.deepEqual(dropdownPlacement({ top: 200, bottom: 240 }, { top: 100, bottom: 320 }, 20), { opensUp: true, maxHeight: 94 });
});

test('small search results stay below rather than flipping unnecessarily', () => {
    assert.deepEqual(dropdownPlacement({ top: 300, bottom: 340 }, { top: 100, bottom: 450 }, 1), { opensUp: false, maxHeight: 64 });
});

test('empty search results use the same visible boundary', () => {
    assert.deepEqual(dropdownPlacement({ top: 100, bottom: 140 }, { top: 0, bottom: 500 }, 0), { opensUp: false, maxHeight: 52 });
});

test('resizing the clipping region changes the placement and never forces a minimum height past its edge', () => {
    const anchor = { top: 300, bottom: 340 };
    assert.equal(dropdownPlacement(anchor, { top: 0, bottom: 700 }, 10).opensUp, false);
    const reduced = dropdownPlacement(anchor, { top: 250, bottom: 380 }, 10);
    assert.deepEqual(reduced, { opensUp: true, maxHeight: 44 });
    assert.ok(anchor.top - 6 - reduced.maxHeight >= 250);
});
