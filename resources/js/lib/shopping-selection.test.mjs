import assert from 'node:assert/strict';
import { test } from 'node:test';

import { groupCheck, pruneSelection, setIds, toggleId, uniqueIds } from './shopping-selection.ts';

test('selection is by unique item id, not by rendered occurrence', () => {
    assert.deepEqual(uniqueIds([4, 4, 7]), [4, 7]);
    const selected = toggleId(new Set(), 4);
    assert.equal(selected.has(4), true);
    assert.equal(groupCheck([4, 4], selected), 'checked');
});

test('group selection reports checked, unchecked and partial', () => {
    const selected = new Set([1, 2]);
    assert.equal(groupCheck([1, 2], selected), 'checked');
    assert.equal(groupCheck([3, 4], selected), 'unchecked');
    assert.equal(groupCheck([2, 3], selected), 'partial');
});

test('selecting a shop or department group uses unique ids', () => {
    const next = setIds(new Set([9]), [1, 1, 2], true);
    assert.deepEqual([...next].sort((a, b) => a - b), [1, 2, 9]);
    const cleared = setIds(next, [1, 2], false);
    assert.deepEqual([...cleared], [9]);
});

test('prune drops deleted or no-longer-visible ids', () => {
    const next = pruneSelection(new Set([1, 2, 3]), [2, 4]);
    assert.deepEqual([...next], [2]);
});

test('selecting one occurrence selects every rendered copy of that item', () => {
    const selected = toggleId(new Set(), 11);
    assert.equal(groupCheck([11], selected), 'checked');
    assert.equal(groupCheck([11, 12], selected), 'partial');
    const both = setIds(selected, [11, 12], true);
    assert.equal(groupCheck([11], both), 'checked');
    assert.equal(groupCheck([12], both), 'checked');
});
