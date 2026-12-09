import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function setup(operation = 'adjustment', response = { ok: true, status: 200, json: async () => ({ redirect: 'http://localhost/inventory/item' }) }) {
    const source = readFileSync('resources/views/inventory/show.blade.php', 'utf8').split('<script>')[1].split('</script>')[0]
        .replace("@json(old('operation'))", 'null').replace('@json($errors->any())', 'false');
    const document = { body: { style: { overflow: '' } }, activeElement: null };
    function element(extra = {}) {
        const e = { events: {}, attrs: {}, dataset: {}, hidden: false, disabled: false, textContent: '', value: '',
            addEventListener(type, handler) { this.events[type] = handler; },
            setAttribute(name, value) { this.attrs[name] = String(value); }, removeAttribute(name) { delete this.attrs[name]; },
            focus() { document.activeElement = this; }, getClientRects() { return this.hidden ? [] : [1]; },
            dispatch(type, details = {}) { const event = { preventDefault() { this.defaultPrevented = true; }, ...details }; this.events[type]?.(event); return event; },
            ...extra };
        const classes = new Set();
        e.classList = { add: x => classes.add(x), remove: x => classes.delete(x), contains: x => classes.has(x) };
        return e;
    }
    const open = element(), close = element(), reset = element(), submit = element();
    const directions = [element({ value: 'adjustment_in', checked: true }), element({ value: 'adjustment_out', checked: false })];
    const tabs = ['adjustment', 'waste'].map(type => element({ dataset: { selectOperation: type } }));
    const summary = Object.fromEntries(['item', 'type', 'quantity', 'reason', 'reason-label', 'available'].map(name => [name, element()]));
    const confirm = element(), back = element();
    const dialog = element({ dataset: { itemName: 'Harina', available: '10 g' }, open: false,
        querySelector(selector) { if (selector === '[data-confirm-submit]') return confirm; if (selector === '[data-confirm-back]') return back; return summary[selector.match(/\[data-confirm-(.+)\]/)?.[1]]; },
        showModal() { this.open = true; }, close() { this.open = false; this.dispatch('close'); },
    });
    let sent = 0;
    const operationError = element();
    const types = operation === 'opening' ? ['opening'] : ['adjustment', 'waste'];
    const forms = types.map(type => element({
        querySelector(selector) {
            if (selector === '[name="operation"]') return { value: type };
            if (selector === '[name="direction"]:checked') return directions.find(x => x.checked);
            if (selector === '[name="quantity"]') return { value: '2' };
            if (selector === '[name="unit_id"]') return { selectedOptions: [{ textContent: 'g' }] };
            if (selector === '[name="reason"]') return type === 'opening' ? null : { value: 'Conteo' };
            return submit;
        },
        querySelectorAll() { return []; }, reset() { directions[0].checked = true; directions[1].checked = false; },
        action: 'http://localhost/inventory/item/operations',
    }));
    const root = element({ querySelector: () => open });
    const panel = element({ querySelector(selector) { return ({ '[data-close-inventory-panel]': close, '[data-reset-operation]': reset, '[data-adjustment-submit]': submit, '[data-operation-error]': operationError })[selector]; },
        querySelectorAll(selector) { if (selector === '[data-operation-form]') return forms; if (selector === '[data-select-operation]') return tabs; if (selector === 'input[name="direction"]') return directions; return [close, ...tabs, submit, reset]; },
    });
    const search = element(), status = element(), empty = element();
    document.getElementById = id => ({ 'inventory-panel': panel, 'inventory-detail': root, 'batch-search': search, 'batch-status': status, 'inventory-confirm-dialog': dialog })[id] || null;
    document.querySelectorAll = () => [];
    document.querySelector = () => empty;
    const mobile = { matches: true, addEventListener() {} };
    const window = { matchMedia: () => mobile, location: { href: 'http://localhost/inventory/item', origin: 'http://localhost', assign(value) { this.destination = value; } } };
    const fetch = async () => { sent++; if (response instanceof Error) throw response; return response; };
    vm.runInNewContext(source, { document, window, navigator: {}, fetch, FormData: class {}, URL });
    return { document, panel, open, close, reset, directions, submit, tabs, forms, dialog, confirm, back, summary, operationError, window, get sent() { return sent; } };
}

test('mobile panel traps focus and Escape returns focus', () => {
    const ui = setup(); ui.open.dispatch('click');
    assert.equal(ui.panel.classList.contains('is-open'), true);
    assert.equal(ui.document.activeElement, ui.close);
    ui.panel.dispatch('keydown', { key: 'Tab', shiftKey: true }); assert.equal(ui.document.activeElement, ui.reset);
    ui.panel.dispatch('keydown', { key: 'Escape' }); assert.equal(ui.document.activeElement, ui.open);
});

test('adjustment direction label and reset retain backend values', () => {
    const ui = setup(); assert.equal(ui.submit.textContent, 'Agregar al stock');
    ui.directions[0].checked = false; ui.directions[1].checked = true; ui.directions[1].dispatch('change');
    assert.equal(ui.submit.textContent, 'Descontar del stock'); ui.reset.dispatch('click');
    assert.equal(ui.submit.textContent, 'Agregar al stock');
    assert.equal(ui.directions[0].value, 'adjustment_in'); assert.equal(ui.directions[1].value, 'adjustment_out');
});

for (const [type, expected] of [['adjustment', 'Agregar stock'], ['adjustment_out', 'Descontar stock'], ['waste', 'Desperdicio'], ['opening', 'Stock inicial']]) {
    test(`confirm ${type} only submits once after explicit confirmation`, async () => {
        const ui = setup(type === 'opening' ? 'opening' : 'adjustment');
        const form = type === 'waste' ? ui.forms[1] : ui.forms[0];
        if (type === 'adjustment_out') { ui.directions[0].checked = false; ui.directions[1].checked = true; }
        const initial = form.dispatch('submit', { submitter: ui.submit });
        assert.equal(initial.defaultPrevented, true); assert.equal(ui.dialog.open, true); assert.equal(ui.sent, 0);
        assert.equal(ui.summary.type.textContent, expected); assert.equal(ui.summary.quantity.textContent, '2 g');
        assert.equal(ui.summary.available.textContent, '10 g'); assert.equal(ui.summary.item.textContent, 'Harina');
        ui.back.dispatch('click'); assert.equal(ui.dialog.open, false); assert.equal(ui.sent, 0);
        form.dispatch('submit', { submitter: ui.submit }); ui.confirm.dispatch('click'); ui.confirm.dispatch('click');
        assert.equal(ui.sent, 1); assert.equal(ui.confirm.disabled, true);
        assert.equal(ui.dialog.dispatch('cancel').defaultPrevented, true);
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(ui.window.location.destination, 'http://localhost/inventory/item');
    });
}

test('server validation error preserves the form and never redirects to success', async () => {
    const ui = setup('adjustment', { ok: false, status: 422, json: async () => ({ errors: { quantity: ['Cantidad inválida'] } }) });
    ui.forms[0].dispatch('submit', { submitter: ui.submit }); ui.confirm.dispatch('click');
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ui.operationError.textContent, 'Cantidad inválida'); assert.equal(ui.operationError.hidden, false);
    assert.equal(ui.window.location.destination, undefined); assert.equal(ui.forms[0].dataset.submitting, undefined);
});

test('permission rejection is shown without clearing entered data or showing success', async () => {
    const ui = setup('adjustment', { ok: false, status: 403, json: async () => ({ message: 'This action is unauthorized.' }) });
    ui.forms[0].dispatch('submit', { submitter: ui.submit }); ui.confirm.dispatch('click');
    await new Promise(resolve => setImmediate(resolve));
    assert.match(ui.operationError.textContent, /No tienes permiso/);
    assert.equal(ui.forms[0].querySelector('[name="quantity"]').value, '2');
    assert.equal(ui.window.location.destination, undefined);
});

test('uncertain response blocks another submission until review', async () => {
    const ui = setup('adjustment', new Error('offline'));
    ui.forms[0].dispatch('submit', { submitter: ui.submit }); ui.confirm.dispatch('click');
    await new Promise(resolve => setImmediate(resolve));
    assert.match(ui.operationError.textContent, /Revisa el historial/);
    ui.forms[0].dispatch('submit', { submitter: ui.submit });
    assert.equal(ui.sent, 1); assert.equal(ui.dialog.open, false);
});
