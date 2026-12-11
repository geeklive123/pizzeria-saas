import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

test('configurations remain independent, editable and use server price', async () => {
    const source = await readFile(new URL('../../resources/js/storefront.js', import.meta.url), 'utf8');
    const code = source.slice(source.indexOf("const pizzaDialog ="), source.indexOf('const addFromCard ='));
    let submit;
    let ids = 0;
    let choices = ['a'];
    let addons = [];
    let supported = true;
    const error = { textContent: '' }, fields = { innerHTML: '' }, price = { textContent: '' };
    const form = { addEventListener(_event, fn) { submit = fn; } };
    const dialog = { dataset: { optionsUrl: '/options', previewUrl: '/preview' },
        querySelector(selector) { return ({ '[data-online-pizza-error]': error, '[data-online-pizza-fields]': fields,
            '[data-online-pizza-price]': price, '[data-online-pizza-form]': form, '[data-online-pizza-close]': { addEventListener() {} } })[selector]; },
        querySelectorAll() { return [{ dataset: { group: '' }, querySelectorAll(selector) {
            return selector === '[data-pizza-flavor]' ? choices.map((value) => ({ value })) : addons;
        } }]; }, showModal() {}, close() {} };
    const requests = [];
    const context = { document: { querySelector: (selector) => selector === '[data-online-pizza-dialog]' ? dialog : { content: 'fake' } },
        fetch: async (url, options) => { requests.push({ url, options }); return { ok: true, json: async () => url === '/options'
            ? { variants: [{ ulid: 'a', product: 'A', name: 'Mediana', size: 'mediana' }, { ulid: 'b', product: 'B', name: 'Mediana', size: 'mediana' }], options: [], promotions: [] }
            : { unit_price: '55.00', checkout_supported: supported } }; },
        crypto: { randomUUID: () => `line-${++ids}` }, cart: [], cartLineId: (item) => item.lineId || item.variantUlid,
        escapeHtml: (value) => String(value), saveCart() {}, toast() {}, console };
    runInNewContext(`${code}\nglobalThis.openConfigured = openPizzaConfiguration;`, context);
    const target = { variantUlid: 'a', productName: 'A', variantName: 'Mediana', kind: 'pizza' };
    await context.openConfigured(target);
    await submit({ preventDefault() {}, submitter: { disabled: false } });
    choices = ['a', 'b'];
    addons = [{ type: 'number', value: '2', dataset: { purpose: 'order_modifier', pizzaOption: 'extra' } }];
    await context.openConfigured(target);
    await submit({ preventDefault() {}, submitter: { disabled: false } });
    assert.equal(context.cart.length, 2);
    assert.notEqual(context.cart[0].lineId, context.cart[1].lineId);
    assert.equal(context.cart[1].configuration.pizzas[0].sections.length, 2);
    assert.equal(context.cart[1].configuration.pizzas[0].modifiers.length, 2);
    assert.equal(context.cart[1].price, '55.00');
    choices = ['a'];
    addons = [];
    await context.openConfigured(target, context.cart[1]);
    await submit({ preventDefault() {}, submitter: { disabled: false } });
    assert.equal(context.cart.length, 2);
    assert.equal(context.cart[1].configuration.pizzas[0].sections.length, 1);
    assert.equal(requests.filter((request) => request.url === '/preview').length, 3);
    const previews = requests.filter((request) => request.url === '/preview').map((request) => JSON.parse(request.options.body));
    assert.equal(previews[1].cart.length, 1);
    assert.equal(previews[2].cart.length, 1);
    assert.equal(previews[2].cart[0].variant_ulid, context.cart[0].variantUlid);
    assert.equal(previews[2].quantity, 1);
    supported = false;
    await context.openConfigured(target);
    await submit({ preventDefault() {}, submitter: { disabled: false } });
    assert.equal(context.cart.length, 2);
    assert.match(error.textContent, /no está disponible/);
});
