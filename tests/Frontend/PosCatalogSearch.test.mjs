import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function setup() {
    const source = readFileSync('resources/js/app.js', 'utf8');
    const script = source.slice(source.indexOf('const filterPosProducts'), source.indexOf("document.querySelectorAll('[data-pizza-composer]').forEach((composer) => {", source.indexOf('let posSearchTimer')));
    const products = [
        { dataset: { name: 'especial queso', category: 'category:1', productKind: 'pizza' } },
        { dataset: { name: 'especial queso', category: 'category:2', productKind: 'beverage' } },
        { dataset: { name: 'jugo de casa', category: 'category:3', productKind: 'other' }, unavailable: true },
        { dataset: { name: 'combo especial', category: 'category:4', special: 'special:promotions', productKind: 'promotion' } },
        { dataset: { name: 'extra queso', special: 'special:extras', productKind: 'standalone-extra' } },
    ];
    const search = { value: '', addEventListener(_name, fn) { this.input = fn; } };
    const empty = { hidden: true };
    const buttons = ['all', 'type:pizza', 'type:beverage', 'category:1', 'category:2', 'category:3', 'category:4', 'special:promotions', 'special:extras'].map(value => {
        const button = { dataset: { posCategory: value }, attributes: {}, addEventListener(_name, fn) { this.click = fn; }, setAttribute(name, val) { this.attributes[name] = val; } };
        button.classList = { active: false, add() { this.active = true; }, remove() { this.active = false; } };
        return button;
    });
    let pending;
    const document = {
        querySelector(selector) {
            if (selector === '[data-pos-search]') return search;
            if (selector === '[data-pos-empty]') return empty;
            if (selector === '[data-pos-category].is-active') return buttons.find(button => button.classList.active);
            return null;
        },
        querySelectorAll(selector) {
            if (selector === '[data-pos-product]') return products;
            if (selector === '[data-pos-category]') return buttons;
            return [];
        },
    };
    vm.runInNewContext(script, { document, clearTimeout() { pending = null; }, setTimeout(fn, delay) { pending = { fn, delay }; return 1; } });
    return { products, search, empty, buttons, flush() { assert.equal(pending.delay, 250); pending.fn(); }, choose(value) { buttons.find(button => button.dataset.posCategory === value).click(); }, shown() { return products.map(product => !product.hidden); } };
}

test('type and category filters use their actual identifiers, not product names', () => {
    const ui = setup();
    for (const [filter, expected] of [
        ['all', [true, true, true, true, true]],
        ['type:pizza', [true, false, false, false, false]],
        ['type:beverage', [false, true, false, false, false]],
        ['category:1', [true, false, false, false, false]],
        ['category:2', [false, true, false, false, false]],
        ['category:3', [false, false, true, false, false]],
        ['category:4', [false, false, false, true, false]],
        ['special:promotions', [false, false, false, true, false]],
        ['special:extras', [false, false, false, false, true]],
    ]) {
        ui.choose(filter);
        assert.deepEqual(ui.shown(), expected);
        assert.equal(ui.empty.hidden, true);
        assert.equal(ui.buttons.find(button => button.dataset.posCategory === filter).attributes['aria-pressed'], 'true');
    }
});

test('search combines with categories, updates from the first letter and restores results', () => {
    const ui = setup();
    ui.choose('type:pizza');
    ui.search.value = 'e'; ui.search.input(); ui.flush();
    assert.deepEqual(ui.shown(), [true, false, false, false, false]);
    ui.choose('type:beverage');
    assert.deepEqual(ui.shown(), [false, true, false, false, false]);
    ui.search.value = 'ninguno'; ui.search.input(); ui.flush();
    assert.deepEqual(ui.shown(), [false, false, false, false, false]);
    assert.equal(ui.empty.hidden, false);
    ui.search.value = ''; ui.search.input(); ui.flush();
    assert.deepEqual(ui.shown(), [false, true, false, false, false]);
    assert.equal(ui.empty.hidden, true);
});

test('promotion and extras filters remain distinct from commercial categories', () => {
    const ui = setup();
    ui.products.push({ dataset: { name: 'combo ordinario', category: 'category:4', productKind: 'other' } });
    ui.products.push({ dataset: { name: 'combo otra categoría', category: 'category:3', special: 'special:promotions', productKind: 'promotion' } });
    ui.choose('special:promotions');
    assert.deepEqual(ui.shown(), [false, false, false, true, false, false, true]);
    ui.search.value = 'otra'; ui.search.input(); ui.flush();
    assert.deepEqual(ui.shown(), [false, false, false, false, false, false, true]);
    ui.choose('category:4');
    assert.deepEqual(ui.shown(), [false, false, false, false, false, false, false]);
    ui.search.value = ''; ui.search.input(); ui.flush();
    assert.deepEqual(ui.shown(), [false, false, false, true, false, true, false]);
    ui.choose('special:extras');
    assert.deepEqual(ui.shown(), [false, false, false, false, true, false, false]);
});
