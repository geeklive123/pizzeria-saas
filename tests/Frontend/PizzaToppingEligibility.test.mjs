import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

test('promotion slots use component sizes and exclude the tenant-classified bottle', async () => {
    const source = await readFile(new URL('../../resources/js/storefront.js', import.meta.url), 'utf8');
    const code = source.slice(source.indexOf('const pizzaDialog ='), source.indexOf('const addFromCard ='));
    const fields = { innerHTML: '' };
    const meta = { textContent: JSON.stringify({ modifiers: { bottle: { is_pizza_extra: false }, topping: { is_pizza_extra: true } } }) };
    const dialog = { dataset: { optionsUrl: '/options' }, showModal() {}, querySelector(selector) {
        return ({ '[data-online-pizza-error]': { textContent: '' }, '[data-online-pizza-fields]': fields,
            '[data-online-pizza-price]': { textContent: '' }, '[data-pizza-configurator-meta]': meta,
            '[data-online-pizza-form]': { addEventListener() {} }, '[data-online-pizza-close]': { addEventListener() {} } })[selector];
    } };
    const context = { document: { querySelector: () => dialog }, escapeHtml: String, toast(message) { throw Error(message); },
        fetch: async () => ({ ok: true, json: async () => ({
            variants: [{ ulid: 'pizza', size: 'mediana', category: 'cat', product: 'Pizza', name: 'Mediana' }],
            options: [{ ulid: 'bottle', name: 'Botella Plastico 1 L', type: 'add', purpose: 'topping_catalog', available_sizes: [] },
                { ulid: 'topping', name: 'Tocino', type: 'add', purpose: 'topping_catalog', available_sizes: ['mediana'] }],
            promotions: [{ variant: 'promo', groups: [{ ulid: 'group', category: 'cat', size: 'mediana', quantity: 2, allow_fusions: false, allow_extras: true }] }],
        }) }) };
    runInNewContext(`${code}\nglobalThis.openConfigured = openPizzaConfiguration;`, context);
    await context.openConfigured({ variantUlid: 'promo', kind: 'promotion' });
    assert.equal((fields.innerHTML.match(/data-size="mediana"/g) || []).length, 2);
    assert.doesNotMatch(fields.innerHTML, /Botella Plastico/);
    assert.equal((fields.innerHTML.match(/Tocino/g) || []).length, 2);
});

test('the cart retains the server prices for one and two promotion extras', async () => {
    const source = await readFile(new URL('../../resources/js/storefront.js', import.meta.url), 'utf8');
    const code = source.slice(source.indexOf('const pizzaDialog ='), source.indexOf('const addFromCard ='));
    const fields = { innerHTML: '' };
    let submit;
    let both = false;
    let sequence = 0;
    const slot = (index) => ({ dataset: { group: 'group' }, querySelectorAll(selector) {
        if (selector === '[data-pizza-flavor]') return [{ value: `pizza${index}` }];
        return [{ checked: index === 0 || both, dataset: { purpose: 'topping_catalog', pizzaOption: index === 0 ? 'tocino' : 'mozzarella' } }];
    } });
    const dialog = { dataset: { optionsUrl: '/options', previewUrl: '/preview' }, showModal() {}, close() {},
        querySelectorAll: () => [slot(0), slot(1)], querySelector(selector) {
            return ({ '[data-online-pizza-error]': { textContent: '' }, '[data-online-pizza-fields]': fields,
                '[data-online-pizza-price]': { textContent: '' }, '[data-pizza-configurator-meta]': { textContent: '{}' },
                '[data-online-pizza-form]': { addEventListener(_type, handler) { submit = handler; } },
                '[data-online-pizza-close]': { addEventListener() {} } })[selector];
        } };
    const context = { document: { querySelector: () => dialog }, escapeHtml: String, toast() {}, saveCart() {},
        crypto: { randomUUID: () => `line-${++sequence}` }, cart: [], cartLineId: (item) => item.lineId,
        fetch: async (url) => ({ ok: true, json: async () => url === '/options' ? {
            variants: [{ ulid: 'pizza0', size: 'mediana', category: 'cat', product: 'Pizza', name: 'Mediana' }],
            options: [], promotions: [{ variant: 'promo', groups: [{ ulid: 'group', category: 'cat', size: 'mediana', quantity: 2, allow_extras: true }] }],
        } : { unit_price: both ? '121.00' : '109.00', checkout_supported: true } }) };
    runInNewContext(`${code}\nglobalThis.openConfigured = openPizzaConfiguration;`, context);
    const target = { variantUlid: 'promo', kind: 'promotion' };
    await context.openConfigured(target);
    await submit({ preventDefault() {}, submitter: { disabled: false } });
    both = true;
    await context.openConfigured(target);
    await submit({ preventDefault() {}, submitter: { disabled: false } });
    assert.equal(context.cart[0].price, '109.00');
    assert.equal(context.cart[1].price, '121.00');
    assert.deepEqual(Array.from(context.cart[1].configuration.pizzas, (pizza) => Array.from(pizza.toppings)), [['tocino'], ['mozzarella']]);
});
