// shopping_get_list (a list + items) and shopping_search (a flat `items` page across lists).
// Open items are grouped by aisle like the store walk in the app; bought ones sink to the bottom.
// Compact unit labels keyed by the host locale. Canonical MCP quantity fields stay unchanged.
const UNIT_SHORT = {
    en: {
        pcs: 'pcs',
        pkg: 'pkg',
        multipack: 'multipack',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'btl',
        can: 'can',
        jar: 'jar',
        carton: 'ctn',
        bunch: 'bunch',
        roll: 'roll',
        pair: 'pair',
        bag: 'bag',
        sachet: 'sachet',
        tray: 'tray',
        tube: 'tube',
        set: 'set',
        portion: 'portion',
    },
    pl: {
        pcs: 'szt.',
        pkg: 'opak.',
        multipack: 'zgrzewka',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'butelka',
        can: 'puszka',
        jar: 'słoik',
        carton: 'karton',
        bunch: 'pęczek',
        roll: 'rolka',
        pair: 'para',
        bag: 'torebka',
        sachet: 'saszetka',
        tray: 'tacka',
        tube: 'tubka',
        set: 'komplet',
        portion: 'porcja',
    },
    ro: {
        pcs: 'buc',
        pkg: 'pach.',
        multipack: 'bax',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'sticlă',
        can: 'doză',
        jar: 'borcan',
        carton: 'cutie',
        bunch: 'leg.',
        roll: 'rolă',
        pair: 'per.',
        bag: 'pungă',
        sachet: 'plic',
        tray: 'tavă',
        tube: 'tub',
        set: 'set',
        portion: 'porție',
    },
    de: {
        pcs: 'Stk.',
        pkg: 'Pkg.',
        multipack: 'Gebinde',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'Fl.',
        can: 'Dose',
        jar: 'Glas',
        carton: 'Karton',
        bunch: 'Bund',
        roll: 'Rolle',
        pair: 'Paar',
        bag: 'Tüte',
        sachet: 'Btl.',
        tray: 'Schale',
        tube: 'Tube',
        set: 'Set',
        portion: 'Port.',
    },
    fr: {
        pcs: 'pce',
        pkg: 'paq.',
        multipack: 'lot',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'bout.',
        can: 'can.',
        jar: 'bocal',
        carton: 'brique',
        bunch: 'botte',
        roll: 'roul.',
        pair: 'paire',
        bag: 'sac',
        sachet: 'sachet',
        tray: 'barq.',
        tube: 'tube',
        set: 'ens.',
        portion: 'portion',
    },
    nl: {
        pcs: 'st.',
        pkg: 'pak',
        multipack: 'multipack',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'fles',
        can: 'blik',
        jar: 'pot',
        carton: 'pak',
        bunch: 'bos',
        roll: 'rol',
        pair: 'paar',
        bag: 'zak',
        sachet: 'zakje',
        tray: 'bak',
        tube: 'tube',
        set: 'set',
        portion: 'portie',
    },
    sv: {
        pcs: 'st',
        pkg: 'förp.',
        multipack: 'multipack',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'fl.',
        can: 'burk',
        jar: 'burk',
        carton: 'kartong',
        bunch: 'knippe',
        roll: 'rulle',
        pair: 'par',
        bag: 'påse',
        sachet: 'påse',
        tray: 'bricka',
        tube: 'tub',
        set: 'set',
        portion: 'portion',
    },
    nb: {
        pcs: 'stk',
        pkg: 'pk.',
        multipack: 'multipack',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'fl.',
        can: 'boks',
        jar: 'glass',
        carton: 'kartong',
        bunch: 'bunt',
        roll: 'rull',
        pair: 'par',
        bag: 'pose',
        sachet: 'pose',
        tray: 'brett',
        tube: 'tube',
        set: 'sett',
        portion: 'porsjon',
    },
    pt: {
        pcs: 'un.',
        pkg: 'emb.',
        multipack: 'multipack',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'gar.',
        can: 'lata',
        jar: 'frasco',
        carton: 'caixa',
        bunch: 'molho',
        roll: 'rolo',
        pair: 'par',
        bag: 'saco',
        sachet: 'saq.',
        tray: 'band.',
        tube: 'tubo',
        set: 'conj.',
        portion: 'porção',
    },
    es: {
        pcs: 'uds.',
        pkg: 'paq.',
        multipack: 'pack',
        kg: 'kg',
        g: 'g',
        l: 'l',
        ml: 'ml',
        bottle: 'bot.',
        can: 'lata',
        jar: 'tarro',
        carton: 'caja',
        bunch: 'manojo',
        roll: 'rollo',
        pair: 'par',
        bag: 'bolsa',
        sachet: 'sobre',
        tray: 'band.',
        tube: 'tubo',
        set: 'set',
        portion: 'ración',
    },
};

const PL_UNIT_PLURAL = {
    multipack: { one: 'zgrzewka', few: 'zgrzewki', many: 'zgrzewek', other: 'zgrzewki' },
    bottle: { one: 'butelka', few: 'butelki', many: 'butelek', other: 'butelki' },
    can: { one: 'puszka', few: 'puszki', many: 'puszek', other: 'puszki' },
    jar: { one: 'słoik', few: 'słoiki', many: 'słoików', other: 'słoika' },
    carton: { one: 'karton', few: 'kartony', many: 'kartonów', other: 'kartonu' },
    bunch: { one: 'pęczek', few: 'pęczki', many: 'pęczków', other: 'pęczka' },
    roll: { one: 'rolka', few: 'rolki', many: 'rolek', other: 'rolki' },
    pair: { one: 'para', few: 'pary', many: 'par', other: 'pary' },
    bag: { one: 'torebka', few: 'torebki', many: 'torebek', other: 'torebki' },
    sachet: { one: 'saszetka', few: 'saszetki', many: 'saszetek', other: 'saszetki' },
    tray: { one: 'tacka', few: 'tacki', many: 'tacek', other: 'tacki' },
    tube: { one: 'tubka', few: 'tubki', many: 'tubek', other: 'tubki' },
    set: { one: 'komplet', few: 'komplety', many: 'kompletów', other: 'kompletu' },
    portion: { one: 'porcja', few: 'porcje', many: 'porcji', other: 'porcji' },
};

function unitLabel(lang, unit, amount) {
    const shorts = UNIT_SHORT[lang];
    const short = shorts?.[unit];
    if (lang !== 'pl' || !PL_UNIT_PLURAL[unit]) return short;
    const n = Number(String(amount).replace(',', '.'));
    if (!Number.isFinite(n)) return short;
    const form = new Intl.PluralRules('pl').select(n);
    return PL_UNIT_PLURAL[unit][form] || PL_UNIT_PLURAL[unit].other;
}

function displayQuantity(item) {
    const locale = FW.locale;
    if (!locale || item.quantity_mode !== 'structured' || !item.quantity_amount) return item.quantity;
    const lang = String(locale).split('-')[0].toLowerCase();
    const shorts = UNIT_SHORT[lang];
    if (!shorts) return item.quantity;
    if (!item.quantity_unit) return item.quantity_amount;
    const short = unitLabel(lang, item.quantity_unit, item.quantity_amount);
    return short ? `${item.quantity_amount} ${short}` : item.quantity;
}

FW.start(
    (data) => {
        const { h } = FW;
        const isList = data.id !== undefined;
        const items = data.items || [];

        const toggle = (i) => {
            const bought = !i.bought;
            return FW.act({
                apply: () => {
                    i.bought = bought;
                },
                revert: () => {
                    i.bought = !bought;
                },
                tool: 'shopping_update_item',
                args: { item_id: i.id, bought },
                tell: `${bought ? 'ticked off as bought' : 'put back on the list'} "${i.name}"`,
            });
        };

        const row = (i) =>
            h(
                'li',
                null,
                h('input', { type: 'checkbox', checked: i.bought, 'aria-label': i.name, onchange: () => toggle(i) }),
                h(
                    'div',
                    { class: 'grow' },
                    h('div', { class: i.bought ? 'strike' : null }, i.name),
                    i.note || (!isList && i.list_name) || i.due_date
                        ? h(
                              'div',
                              { class: 'meta' },
                              [i.due_date ? FW.day(i.due_date) : null, i.note, !isList ? i.list_name : null].filter(Boolean).join(' · '),
                          )
                        : null,
                ),
                displayQuantity(i) ? h('span', { class: 'end meta' }, displayQuantity(i)) : null,
            );

        const open = items.filter((i) => !i.bought);
        const bought = items.filter((i) => i.bought);
        const aisles = new Map();
        for (const i of open) {
            const k = i.aisle || 'Other';
            if (!aisles.has(k)) aisles.set(k, []);
            aisles.get(k).push(i);
        }
        const group = (title, rows) =>
            h(
                'div',
                { class: 'section' },
                h('h2', null, title, ' · ', rows.length),
                h('div', { class: 'card' }, h('ul', { class: 'rows' }, rows.map(row))),
            );

        return h(
            'div',
            { class: 'stack' },
            FW.head(
                isList ? data.name : 'Shopping',
                isList ? [data.store, `${open.length} to get`].filter(Boolean).join(' · ') : `${items.length} found`,
                data.url,
            ),
            isList && !data.archived
                ? FW.addForm('Add an item', async (name) => {
                      const out = await FW.act({ tool: 'shopping_add_item', args: { list_id: data.id, name }, tell: `added "${name}" to the list` });
                      if (out?.warning) FW.toast(out.warning);
                      if (out) await FW.reload('shopping_get_list');
                  })
                : null,
            items.length ? null : h('div', { class: 'card empty' }, 'Nothing on this list.'),
            [...aisles].map(([aisle, rows]) => group(aisle, rows)),
            bought.length ? group('Bought', bought) : null,
        );
    },
    { fullscreen: true },
);
