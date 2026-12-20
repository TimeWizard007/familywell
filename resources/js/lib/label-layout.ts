export type LabelSheet = {
    pageWidth: number;
    pageHeight: number;
    marginTop: number;
    marginRight: number;
    marginBottom: number;
    marginLeft: number;
    columns: number;
    rows: number;
    labelWidth: number;
    labelHeight: number;
    gapX: number;
    gapY: number;
    startIndex: number;
    copies: number;
    thermal: boolean;
};

export type LabelSlot = { page: number; index: number; x: number; y: number };

export const PRESET_3X8: LabelSheet = {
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

export const PRESET_4X10: LabelSheet = {
    pageWidth: 210,
    pageHeight: 297,
    marginTop: 12.5,
    marginRight: 8,
    marginBottom: 12.5,
    marginLeft: 8,
    columns: 4,
    rows: 10,
    labelWidth: 48.5,
    labelHeight: 25.4,
    gapX: 0,
    gapY: 0,
    startIndex: 0,
    copies: 1,
    thermal: false,
};

export const PRESET_THERMAL: LabelSheet = {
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

export function slotsPerPage(sheet: LabelSheet): number {
    return Math.max(1, sheet.columns * sheet.rows);
}

export function slotAt(sheet: LabelSheet, slotIndex: number): LabelSlot {
    const per = slotsPerPage(sheet);
    const page = Math.floor(slotIndex / per);
    const index = slotIndex % per;
    const col = index % sheet.columns;
    const row = Math.floor(index / sheet.columns);
    return {
        page,
        index,
        x: sheet.marginLeft + col * (sheet.labelWidth + sheet.gapX),
        y: sheet.marginTop + row * (sheet.labelHeight + sheet.gapY),
    };
}

export function expandCopies<T>(items: T[], copies: number): T[] {
    const n = Math.max(1, Math.floor(copies) || 1);
    const out: T[] = [];
    for (const item of items) {
        for (let i = 0; i < n; i++) out.push(item);
    }
    return out;
}

export function paginateLabels<T>(items: T[], sheet: LabelSheet): { page: number; labels: { item: T; slot: LabelSlot }[] }[] {
    const copies = expandCopies(items, sheet.copies);
    const start = Math.max(0, Math.floor(sheet.startIndex) || 0);
    const pages = new Map<number, { item: T; slot: LabelSlot }[]>();
    copies.forEach((item, i) => {
        const slot = slotAt(sheet, start + i);
        const list = pages.get(slot.page) ?? [];
        list.push({ item, slot });
        pages.set(slot.page, list);
    });
    return [...pages.entries()].sort((a, b) => a[0] - b[0]).map(([page, labels]) => ({ page, labels }));
}

export function sheetFits(sheet: LabelSheet): boolean {
    const width = sheet.marginLeft + sheet.columns * sheet.labelWidth + (sheet.columns - 1) * sheet.gapX + sheet.marginRight;
    const height = sheet.marginTop + sheet.rows * sheet.labelHeight + (sheet.rows - 1) * sheet.gapY + sheet.marginBottom;
    return width <= sheet.pageWidth + 0.05 && height <= sheet.pageHeight + 0.05 && sheet.labelWidth > 0 && sheet.labelHeight > 0;
}
