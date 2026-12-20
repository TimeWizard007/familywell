import assert from 'node:assert/strict';
import test from 'node:test';

const PRESET_3X8 = {
    pageWidth: 210,
    pageHeight: 297,
    marginTop: 13,
    marginRight: 7,
    marginBottom: 13,
    marginLeft: 7,
    columns: 3,
    rows: 8,
    labelWidth: 63.5,
    labelHeight: 33.8,
    gapX: 2.5,
    gapY: 0,
    startIndex: 0,
    copies: 1,
    thermal: false,
};
const PRESET_THERMAL = {
    pageWidth: 50,
    pageHeight: 30,
    marginTop: 1,
    marginRight: 1,
    marginBottom: 1,
    marginLeft: 1,
    columns: 1,
    rows: 1,
    labelWidth: 48,
    labelHeight: 28,
    gapX: 0,
    gapY: 0,
    startIndex: 0,
    copies: 1,
    thermal: true,
};

function slotsPerPage(sheet) {
    return Math.max(1, sheet.columns * sheet.rows);
}
function slotAt(sheet, slotIndex) {
    const per = slotsPerPage(sheet);
    const page = Math.floor(slotIndex / per);
    const index = slotIndex % per;
    const col = index % sheet.columns;
    const row = Math.floor(index / sheet.columns);
    return { page, index, x: sheet.marginLeft + col * (sheet.labelWidth + sheet.gapX), y: sheet.marginTop + row * (sheet.labelHeight + sheet.gapY) };
}
function paginateLabels(items, sheet) {
    const copies = [];
    for (const item of items) for (let i = 0; i < sheet.copies; i++) copies.push(item);
    const pages = new Map();
    copies.forEach((item, i) => {
        const slot = slotAt(sheet, sheet.startIndex + i);
        const list = pages.get(slot.page) ?? [];
        list.push({ item, slot });
        pages.set(slot.page, list);
    });
    return [...pages.entries()].sort((a, b) => a[0] - b[0]).map(([page, labels]) => ({ page, labels }));
}

test('A4 3x8 geometry uses millimetre slots', () => {
    const first = slotAt(PRESET_3X8, 0);
    const second = slotAt(PRESET_3X8, 1);
    assert.equal(first.x, 7);
    assert.equal(first.y, 13);
    assert.equal(second.x, 7 + 63.5 + 2.5);
    assert.equal(slotsPerPage(PRESET_3X8), 24);
});

test('partial sheets start at the chosen position and copies paginate', () => {
    const pages = paginateLabels(['A'], { ...PRESET_3X8, startIndex: 23, copies: 2 });
    assert.equal(pages.length, 2);
    assert.equal(pages[0].labels[0].slot.index, 23);
    assert.equal(pages[1].labels[0].slot.page, 1);
});

test('default A4 3x8 sheet fits on the page', () => {
    const width =
        PRESET_3X8.marginLeft + PRESET_3X8.columns * PRESET_3X8.labelWidth + (PRESET_3X8.columns - 1) * PRESET_3X8.gapX + PRESET_3X8.marginRight;
    const height =
        PRESET_3X8.marginTop + PRESET_3X8.rows * PRESET_3X8.labelHeight + (PRESET_3X8.rows - 1) * PRESET_3X8.gapY + PRESET_3X8.marginBottom;
    assert.ok(width <= PRESET_3X8.pageWidth + 0.05);
    assert.ok(height <= PRESET_3X8.pageHeight + 0.05);
});

test('thermal labels are one per page at the configured millimetre size', () => {
    const pages = paginateLabels(['Eggs', 'Milk'], { ...PRESET_THERMAL, copies: 1 });
    assert.equal(pages.length, 2);
    assert.equal(PRESET_THERMAL.pageWidth, 50);
    assert.equal(PRESET_THERMAL.labelWidth, 48);
});
