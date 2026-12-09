import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function setup() {
    const source = readFileSync('resources/views/inventory/index.blade.php', 'utf8').match(/<script>\s*([\s\S]*?)<\/script>/)[1];
    const handlers = {};
    const requests = [];
    const timers = new Map();
    let timerId = 0;
    let current = { setAttribute() {}, removeAttribute() {}, replaceWith(value) { current = value; } };
    const search = { value: '', focus() { this.focused = true; }, addEventListener(name, fn) { handlers[`search:${name}`] = fn; } };
    const clear = { hidden: false, addEventListener(name, fn) { handlers[`clear:${name}`] = fn; } };
    const status = { textContent: '' };
    const more = { open: true };
    const form = { action: 'http://localhost/inventory', addEventListener(name, fn) { handlers[`form:${name}`] = fn; }, querySelector() { return current; }, querySelectorAll() { return []; } };
    const location = { href: 'http://localhost/inventory' };
    const history = { replaceState(_a, _b, url) { location.href = url.toString(); }, pushState(_a, _b, url) { location.href = url.toString(); } };
    const document = { getElementById(id) { return id === 'inventory-filters' ? form : search; }, querySelector(selector) { return ({ '.inv-clear': clear, '.inv-loading': status, '.inv-more': more })[selector]; } };
    const window = { location, history, matchMedia() { return { matches: true, addEventListener() {} }; }, addEventListener(name, fn) { handlers[`window:${name}`] = fn; } };
    const context = { document, window, URL, URLSearchParams, AbortController, FormData: class { constructor() { return [['search', search.value], ['filter', 'all'], ['sort', 'name_asc'], ['per_page', '10']]; } }, DOMParser: class { parseFromString(html) { return { querySelector() { return { html, setAttribute() {}, removeAttribute() {} }; } }; } }, setTimeout(fn, ms) { const id = ++timerId; timers.set(id, { fn, ms }); return id; }, clearTimeout(id) { timers.delete(id); }, fetch(url, options) { return new Promise(resolve => requests.push({ url, options, resolve })); } };
    vm.runInNewContext(source, context);
    return { search, clear, status, handlers, requests, timers, location, current: () => current, runTimer() { const [id, item] = timers.entries().next().value; timers.delete(id); item.fn(); return item.ms; } };
}

test('first character is debounced, keeps focus and clearing restores the query', async () => {
    const ui = setup();
    ui.search.focus();
    ui.search.value = 'a';
    ui.handlers['search:input']();
    assert.equal(ui.requests.length, 0);
    assert.equal(ui.runTimer(), 300);
    assert.equal(ui.requests[0].url.searchParams.get('search'), 'a');
    assert.equal(ui.search.focused, true);
    assert.equal(ui.clear.hidden, false);
    ui.handlers['clear:click']();
    ui.runTimer();
    assert.equal(ui.requests[1].url.searchParams.get('search'), '');
    assert.equal(ui.requests[0].options.signal.aborted, true);
    assert.equal(new URL(ui.location.href).searchParams.has('page'), false);
    assert.equal(ui.clear.hidden, true);
});

test('out-of-order responses cannot replace results for the newer query', async () => {
    const ui = setup();
    ui.search.value = 'a'; ui.handlers['search:input'](); ui.runTimer();
    ui.search.value = 'agua'; ui.handlers['search:input'](); ui.runTimer();
    ui.requests[1].resolve({ ok: true, text: async () => 'agua' });
    await new Promise(resolve => setImmediate(resolve));
    ui.requests[0].resolve({ ok: true, text: async () => 'viejo' });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ui.current().html, 'agua');
    assert.equal(ui.status.textContent, '');
});
