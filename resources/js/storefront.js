import { initDelivery } from './delivery';
import { initCashAvailability } from './cash-availability';

const CART_KEY = 'masa-y-mana-storefront-cart-v1';
const PREPARATION_KEY = 'masa-y-mana-delivery-preparation-v1';
const MAX_QUANTITY = 20;

const escapeHtml = (value) => String(value)
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;');

const moneyToCents = (value) => {
    const match = String(value).trim().match(/^(\d+)(?:\.(\d{1,2}))?$/);
    if (!match) return 0n;
    const fraction = (match[2] ?? '').padEnd(2, '0');
    return (BigInt(match[1]) * 100n) + BigInt(fraction);
};

const displayCents = (cents) => {
    const whole = cents / 100n;
    const fraction = String(cents % 100n).padStart(2, '0');
    return fraction === '00' ? String(whole) : `${whole},${fraction.replace(/0$/, '')}`;
};

const readCart = () => {
    try {
        const parsed = JSON.parse(localStorage.getItem(CART_KEY) ?? '[]');
        if (!Array.isArray(parsed)) return [];
        return parsed.filter((item) => item
            && typeof item.variantUlid === 'string'
            && typeof item.productName === 'string'
            && typeof item.variantName === 'string'
            && /^\d+(?:\.\d{1,2})?$/.test(String(item.price))
            && Number.isInteger(item.quantity)
            && item.quantity >= 1
            && item.quantity <= MAX_QUANTITY);
    } catch {
        return [];
    }
};

let cart = readCart();
let checkoutDeliveryAmount = 0n;
let checkoutDeliveryPending = false;

const saveCart = ({ invalidatePreparation = true } = {}) => {
    localStorage.setItem(CART_KEY, JSON.stringify(cart));
    try {
        const pending = JSON.parse(localStorage.getItem(PREPARATION_KEY) ?? 'null');
        if (invalidatePreparation && pending?.key && !pending.paid) {
            pending.dirty = true;
            localStorage.setItem(PREPARATION_KEY, JSON.stringify(pending));
            document.querySelector('[data-checkout-form]')?.dispatchEvent(new Event('storefront:preparation-dirty'));
        }
    } catch { /* Keep the cart usable if local storage contains invalid data. */ }
    renderCart();
};

const cartQuantity = () => cart.reduce((total, item) => total + item.quantity, 0);
const cartTotal = () => cart.reduce((total, item) => total + (moneyToCents(item.price) * BigInt(item.quantity)), 0n);

const toast = (message) => {
    const element = document.querySelector('[data-toast]');
    if (!element) return;
    element.textContent = message;
    element.classList.add('show');
    window.clearTimeout(toast.timer);
    toast.timer = window.setTimeout(() => element.classList.remove('show'), 2400);
};

const cartLineId = (item) => item.lineId || item.variantUlid;

const changeQuantity = (lineId, delta) => {
    const item = cart.find((line) => cartLineId(line) === lineId);
    if (!item) return;
    const next = item.quantity + delta;
    if (item.kind === 'promotion' && next > 1) {
        toast('Agrega otra promoción para elegir sus pizzas.');
        return;
    }
    if (next < 1) {
        cart = cart.filter((line) => cartLineId(line) !== lineId);
    } else {
        item.quantity = Math.min(next, MAX_QUANTITY);
    }
    saveCart();
};

const removeItem = (lineId) => {
    cart = cart.filter((line) => cartLineId(line) !== lineId);
    saveCart();
};

const cartLineMarkup = (item) => `
    <article class="cart-line">
        <div>
            <h3>${escapeHtml(item.productName)}</h3>
            <p>${escapeHtml(item.variantName)} · ${escapeHtml(item.price)} Bs.</p>
            ${item.configuration ? `<button type="button" data-cart-edit="${escapeHtml(cartLineId(item))}">Editar configuración</button>` : ''}
            <div class="quantity-control" aria-label="Cantidad de ${escapeHtml(item.productName)}">
                <button type="button" data-cart-decrease="${escapeHtml(cartLineId(item))}" aria-label="Disminuir cantidad">−</button>
                <span>${item.quantity}</span>
                <button type="button" data-cart-increase="${escapeHtml(cartLineId(item))}" aria-label="Aumentar cantidad">+</button>
            </div>
        </div>
        <div class="cart-line-price">
            <strong>${displayCents(moneyToCents(item.price) * BigInt(item.quantity))} Bs.</strong>
            <button class="remove-line" type="button" data-cart-remove="${escapeHtml(cartLineId(item))}">Quitar</button>
        </div>
    </article>`;

const checkoutLineMarkup = (item) => `
    <article class="summary-line">
        <div><strong>${item.quantity}× ${escapeHtml(item.productName)}</strong><small>${escapeHtml(item.variantName)} · ${escapeHtml(item.price)} Bs. c/u</small></div>
        <span>${displayCents(moneyToCents(item.price) * BigInt(item.quantity))} Bs.</span>
    </article>`;

const renderCart = () => {
    const quantity = cartQuantity();
    const total = displayCents(cartTotal());
    document.querySelectorAll('.js-cart-count').forEach((element) => { element.textContent = String(quantity); });
    document.querySelectorAll('.js-cart-total').forEach((element) => { element.textContent = total; });
    const checkoutTotal = document.querySelector('[data-order-summary]');
    if (checkoutTotal) checkoutTotal.textContent = checkoutDeliveryPending ? 'Pendiente' : `Bs ${displayCents(cartTotal() + checkoutDeliveryAmount)}`;

    const lines = document.querySelector('.js-cart-lines');
    const empty = document.querySelector('.js-cart-empty');
    if (lines) lines.innerHTML = cart.map(cartLineMarkup).join('');
    if (empty) empty.hidden = cart.length > 0;

    const checkoutLines = document.querySelector('.js-checkout-lines');
    const checkoutEmpty = document.querySelector('.js-checkout-empty');
    if (checkoutLines) checkoutLines.innerHTML = cart.map(checkoutLineMarkup).join('');
    if (checkoutEmpty) checkoutEmpty.hidden = cart.length > 0;

    document.querySelectorAll('.js-checkout-link').forEach((link) => {
        link.toggleAttribute('aria-disabled', cart.length === 0);
        link.style.pointerEvents = cart.length === 0 ? 'none' : '';
        link.style.opacity = cart.length === 0 ? '.45' : '';
    });

    document.querySelectorAll('[data-submit-order]').forEach((button) => { button.disabled = cart.length === 0 || button.dataset.cashUnavailable === 'true' || button.dataset.cashBusy === 'true' || button.dataset.demo === 'true'; });
    const floating = document.querySelector('[data-floating-cart]');
    if (floating) floating.hidden = cart.length === 0;
};

const openCart = () => {
    const drawer = document.querySelector('[data-cart-drawer]');
    const backdrop = document.querySelector('.cart-backdrop');
    if (!drawer || !backdrop) return;
    backdrop.hidden = false;
    drawer.classList.add('open');
    drawer.setAttribute('aria-hidden', 'false');
    document.body.classList.add('cart-open');
    drawer.querySelector('.icon-button')?.focus();
};

const closeCart = () => {
    const drawer = document.querySelector('[data-cart-drawer]');
    const backdrop = document.querySelector('.cart-backdrop');
    if (!drawer || !backdrop) return;
    drawer.classList.remove('open');
    drawer.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('cart-open');
    window.setTimeout(() => { backdrop.hidden = true; }, 280);
};

const pizzaDialog = document.querySelector('[data-online-pizza-dialog]');
let pizzaOptions = null;
let editingPizza = null;
let pizzaTarget = null;
const optionMarkup = (value, label, selected = false) => `<option value="${escapeHtml(value)}"${selected ? ' selected' : ''}>${escapeHtml(label)}</option>`;

const openPizzaConfiguration = async (target, editing = null) => {
    if (!pizzaDialog) return;
    const error = pizzaDialog.querySelector('[data-online-pizza-error]');
    const fields = pizzaDialog.querySelector('[data-online-pizza-fields]');
    error.textContent = '';
    try {
        {
            const response = await fetch(pizzaDialog.dataset.optionsUrl, { credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) throw new Error('No se pudo cargar la configuración disponible.');
            pizzaOptions = await response.json();
        }
        editingPizza = editing;
        pizzaTarget = target;
        const promotion = pizzaOptions.promotions.find((offer) => offer.variant === target.variantUlid);
        const primary = pizzaOptions.variants.find((variant) => variant.ulid === target.variantUlid);
        if (!promotion && !primary) throw new Error('Esta pizza ya no está disponible.');
        const slots = promotion ? promotion.groups.flatMap((group) => Array.from({ length: group.quantity }, () => group))
            : [{ category: null, size: primary.size, allow_fusions: primary.size !== 'personal', allow_extras: true, allow_removals: true }];
        if (!slots.length) throw new Error('Esta promoción no tiene pizzas configurables.');
        fields.innerHTML = slots.map((group, index) => {
            const saved = editing?.configuration?.pizzas?.[index];
            const allowed = pizzaOptions.variants.filter((variant) => variant.size === group.size && (!group.category || variant.category === group.category));
            const selected = saved?.sections?.map((section) => section.variant) || (primary ? [primary.ulid] : []);
            const selects = Array.from({ length: group.allow_fusions ? 4 : 1 }, (_, n) => {
                const choices = !promotion && n === 0 ? allowed.filter((variant) => variant.ulid === primary.ulid) : allowed;
                return `<label>Sabor ${n + 1}<select data-pizza-flavor>${n ? optionMarkup('', 'Sin sabor adicional', !selected[n]) : optionMarkup('', 'Elige un sabor', !selected[n])}${choices.map((variant) => optionMarkup(variant.ulid, `${variant.product} · ${variant.name}`, selected[n] === variant.ulid)).join('')}</select></label>`;
            }).join('');
            const extras = pizzaOptions.options.filter((option) => option.purpose !== 'topping_catalog' || option.available_sizes?.includes(group.size))
                .filter((option) => option.type === 'remove' ? group.allow_removals : group.allow_extras)
                .map((option) => {
                    const count = option.purpose === 'topping_catalog' ? Number(saved?.toppings?.includes(option.ulid) || false) : (saved?.modifiers || []).filter((entry) => entry.option === option.ulid).length;
                    if (option.type === 'add' && option.purpose === 'order_modifier') {
                        return `<label>${escapeHtml(option.name)} <input type="number" min="0" max="3" step="1" value="${count}" data-pizza-option="${escapeHtml(option.ulid)}" data-purpose="${escapeHtml(option.purpose)}"></label>`;
                    }
                    return `<label><input type="checkbox" data-pizza-option="${escapeHtml(option.ulid)}" data-purpose="${escapeHtml(option.purpose)}" data-online-price="${escapeHtml(option.online_prices?.[group.size] ?? '')}"${count ? ' checked' : ''}>${escapeHtml(option.name)}</label>`;
                }).join('');
            return `<fieldset data-online-pizza-slot data-size="${escapeHtml(group.size || '')}" data-group="${escapeHtml(group.ulid || '')}"><legend>Pizza ${index + 1}</legend>${selects}${extras}</fieldset>`;
        }).join('');
        pizzaDialog.querySelector('[data-online-pizza-price]').textContent = '';
        pizzaDialog.showModal();
    } catch (exception) {
        toast(exception.message || 'No se pudo configurar la pizza.');
    }
};

pizzaDialog?.querySelector('[data-online-pizza-close]')?.addEventListener('click', () => pizzaDialog.close());
pizzaDialog?.querySelector('[data-online-pizza-form]')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = event.submitter;
    if (button?.disabled) return;
    const error = pizzaDialog.querySelector('[data-online-pizza-error]');
    const pizzas = [...pizzaDialog.querySelectorAll('[data-online-pizza-slot]')].map((slot) => {
        const sections = [...slot.querySelectorAll('[data-pizza-flavor]')].map((select) => select.value).filter(Boolean).map((variant) => ({ variant }));
        const choices = [...slot.querySelectorAll('[data-pizza-option]')];
        return { ...(slot.dataset.group ? { group: slot.dataset.group } : {}), sections,
            modifiers: choices.filter((choice) => choice.dataset.purpose === 'order_modifier').flatMap((choice) => Array.from({ length: choice.type === 'number' ? Math.max(0, Math.min(3, Number(choice.value) || 0)) : Number(choice.checked) }, () => ({ option: choice.dataset.pizzaOption }))),
            toppings: choices.filter((choice) => choice.dataset.purpose === 'topping_catalog' && choice.checked).map((choice) => choice.dataset.pizzaOption) };
    });
    const configuration = { pizzas };
    if (button) button.disabled = true;
    error.textContent = '';
    try {
        const response = await fetch(pizzaDialog.dataset.previewUrl, { method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content },
            body: JSON.stringify({ ...(pizzaTarget.kind === 'promotion' ? { promotion_variant: pizzaTarget.variantUlid } : {}), pizzas,
                quantity: pizzaTarget.kind === 'promotion' ? 1 : (Number(pizzaDialog.dataset.previewQuantity) || editingPizza?.quantity || 1),
                cart: cart.filter((item) => !editingPizza || cartLineId(item) !== cartLineId(editingPizza))
                    .map((item) => ({ variant_ulid: item.variantUlid, quantity: item.quantity,
                        ...(item.configuration ? { configuration: item.configuration } : {}) })) }) });
        const result = await response.json();
        if (!response.ok || !/^\d+(?:\.\d{1,2})?$/.test(String(result.unit_price))) {
            throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || 'No se pudo calcular la pizza.');
        }
        if (!result.checkout_supported) throw new Error('Esta configuración todavía no está disponible para compra.');
        const line = { ...pizzaTarget, lineId: editingPizza?.lineId || crypto.randomUUID(), price: result.unit_price,
            quantity: editingPizza?.quantity || 1, configuration };
        if (editingPizza) cart = cart.map((item) => cartLineId(item) === cartLineId(editingPizza) ? line : item);
        else cart.push(line);
        saveCart();
        pizzaDialog.close();
        toast('Configuración agregada al carrito.');
    } catch (exception) {
        error.textContent = exception.message || 'No se pudo calcular la pizza.';
    } finally {
        if (button) button.disabled = false;
    }
});

const addFromCard = (button) => {
    const card = button.closest('[data-product-card]');
    if (!card) return;
    const select = card.querySelector('[data-variant-select]');
    const selected = select
        ? select.options[select.selectedIndex]
        : card.querySelector('input[type="radio"]:checked');
    if (!selected) return;

    const variantUlid = selected.value;
    if (card.dataset.configurable) {
        openPizzaConfiguration({ variantUlid, productName: card.dataset.productName?.trim() || 'Producto',
            variantName: selected.dataset.name || 'Presentación', kind: card.dataset.configurable });
        return;
    }
    const existing = cart.find((line) => line.variantUlid === variantUlid && !line.configuration);
    if (existing) {
        existing.quantity = Math.min(existing.quantity + 1, MAX_QUANTITY);
    } else {
        cart.push({
            variantUlid,
            productName: card.dataset.productName?.trim() || 'Producto',
            variantName: selected.dataset.name || 'Presentación',
            price: selected.dataset.price || '0.00',
            quantity: 1,
        });
    }
    saveCart();
    toast('Producto agregado a tu comanda.');
};

const normalizeSearch = (value) => String(value).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();

const initMenuFilters = () => {
    const search = document.querySelector('[data-menu-search]');
    const tabs = [...document.querySelectorAll('[data-category]')];
    const cards = [...document.querySelectorAll('[data-product-category]')];
    const sections = [...document.querySelectorAll('[data-category-section]')];
    const empty = document.querySelector('[data-search-empty]');
    if (!cards.length) return;

    let category = 'all';
    const filter = () => {
        const term = normalizeSearch(search?.value ?? '');
        let visibleCount = 0;
        cards.forEach((card) => {
            const matchesCategory = category === 'all' || card.dataset.productCategory === category;
            const matchesSearch = !term || normalizeSearch(card.dataset.productSearch).includes(term);
            card.hidden = !(matchesCategory && matchesSearch);
            if (!card.hidden) visibleCount += 1;
        });
        sections.forEach((section) => {
            section.hidden = !section.querySelector('[data-product-category]:not([hidden])');
        });
        if (empty) empty.hidden = visibleCount !== 0;
    };

    search?.addEventListener('input', filter);
    tabs.forEach((tab) => tab.addEventListener('click', () => {
        category = tab.dataset.category || 'all';
        tabs.forEach((candidate) => candidate.classList.toggle('active', candidate === tab));
        filter();
    }));
};

const initCheckout = () => {
    const form = document.querySelector('[data-checkout-form]');
    if (!form) return;
    const submit = document.querySelector('[data-submit-order]');
    const errors = document.querySelector('[data-form-errors]');
    const confirmation = document.querySelector('[data-demo-confirmation]');
    const delivery = typeof initDelivery === 'function' ? initDelivery(form) : null;
    form.addEventListener('storefront:delivery-quote', (event) => {
        checkoutDeliveryAmount = event.detail ? moneyToCents(event.detail.amount) : 0n;
        checkoutDeliveryPending = !event.detail && form.querySelector('input[name="fulfillment"]:checked')?.value === 'delivery';
        const shipping = document.querySelector('[data-delivery-summary]');
        const total = document.querySelector('[data-order-summary]');
        if (shipping) shipping.textContent = checkoutDeliveryPending ? 'Pendiente de cotización' : `Bs ${displayCents(checkoutDeliveryAmount)}`;
        if (total) total.textContent = checkoutDeliveryPending ? 'Pendiente' : `Bs ${displayCents(cartTotal() + checkoutDeliveryAmount)}`;
    });
    const cashAvailability = typeof initCashAvailability === 'function' ? initCashAvailability(form, submit, document.querySelector('[data-cash-warning]'), () => cart.length > 0, errors) : null;
    let recoveryCount = 0;
    let submitting = false;
    let restoringSnapshot = false;
    const commercialFields = new Set(['fulfillment', 'customer_name', 'customer_phone', 'address', 'reference', 'notes']);
    const formSnapshot = () => {
        if (!form.elements?.namedItem) return null;
        const mode = form.querySelector?.('input[name="fulfillment"]:checked')?.value
            ?? form.querySelector?.('input[name="fulfillment"]')?.checked ?? '';
        const values = ['customer_name', 'customer_phone', 'address', 'reference', 'notes']
            .map((name) => form.elements.namedItem(name)?.value ?? '');
        return JSON.stringify([mode, ...values]);
    };
    let lastFormSnapshot = formSnapshot();
    const beginRecovery = () => { recoveryCount++; submit.dataset.cashBusy = 'true'; submit.disabled = true; };
    const endRecovery = () => {
        recoveryCount = Math.max(0, recoveryCount - 1);
        if (recoveryCount === 0 && !submitting) {
            submit.dataset.cashBusy = 'false';
            submit.disabled = cart.length === 0 || submit.dataset.cashUnavailable === 'true' || submit.dataset.demo === 'true';
            cashAvailability?.render();
        }
    };
    const pendingKey = 'masa-y-mana-online-request-v1';
    const fingerprint = () => JSON.stringify(cart.map((item) => item.configuration
        ? [item.variantUlid, item.quantity, item.configuration] : [item.variantUlid, item.quantity]).sort((a, b) => JSON.stringify(a).localeCompare(JSON.stringify(b))));
    const pending = () => {
        try { return JSON.parse(localStorage.getItem(pendingKey) ?? 'null'); } catch { return null; }
    };
    const showError = (message) => { if (errors) { errors.textContent = message; errors.hidden = false; } };
    const finish = (result, attempt) => {
        if (!/^WEB-\d{6,}$/.test(result.code ?? '') || !/^\d+\.\d{2}$/.test(result.subtotal ?? '')) throw new Error('No se pudo verificar la respuesta.');
        if (pending()?.key === attempt.key) {
            if (fingerprint() === attempt.fingerprint) { cart = []; saveCart(); }
            localStorage.removeItem(pendingKey);
        }
        if (confirmation) {
            confirmation.textContent = `Solicitud ${result.code} registrada. Subtotal: Bs ${result.subtotal}. Envío: Bs ${result.delivery_amount ?? '0.00'}. Total: Bs ${result.total ?? result.subtotal}. El restaurante revisará tu pedido.`;
            confirmation.hidden = false;
        }
        submit.disabled = false;
        submit.textContent = 'Realizar pedido';
    };
    const headers = { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' };
    const preparationKey = PREPARATION_KEY;
    const readPreparation = () => { try { return JSON.parse(localStorage.getItem(preparationKey) ?? 'null'); } catch { return null; } };
    let checkoutRevision = 0;
    let externalReviewRequired = false;
    let verifiedPaidKey = null;
    let reviewBlockedKey = null;
    const requireCurrentPreparation = (revision, key = null) => {
        const current = readPreparation();
        if (revision !== checkoutRevision || (key && (!current || current.key !== key || current.dirty || current.paid))) {
            throw new Error('El pedido cambió. El QR anterior puede seguir vigente; consulta su estado antes de continuar.');
        }
    };
    const preparationRequest = async (url, body) => {
        const response = await fetch(url, { method: 'POST', headers, body: JSON.stringify(body) });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) {
            if (response.status === 429 || (response.status === 503 && response.headers.get('Retry-After'))) {
                const header = response.headers.get('Retry-After');
                const seconds = Number(header);
                const delay = header && Number.isFinite(seconds) ? seconds * 1000 : Math.max(0, Date.parse(header) - Date.now()) || 60000;
                const error = new Error(response.status === 429 ? 'Demasiadas consultas. Espera antes de volver a intentarlo.' : 'No se pudo consultar al banco.');
                error.retryAfter = Math.max(delay, 1000);
                error.status = response.status;
                throw error;
            }
            const error = new Error(Object.values(result.errors ?? {}).flat()[0] ?? result.message ?? 'No fue posible preparar el pedido.');
            error.status = response.status;
            throw error;
        }
        return result;
    };
    const qrCheck = document.querySelector('[data-online-qr-check]');
    const qrPanel = document.querySelector('[data-online-qr]');
    const qrReopen = document.querySelector('[data-online-qr-reopen]');
    const qrDownload = document.querySelector('[data-online-qr-download]');
    const qrTime = document.querySelector('[data-online-qr-time]');
    const qrInstructions = document.querySelector('[data-online-qr-instructions]');
    let qrExpiryTimer = null;
    let qrPollTimer = null;
    let bankPollTimer = null;
    let bankChecking = false;
    let bankBackoff = 15000;
    let localBackoff = 5000;
    let bankEligible = false;
    let qrChecking = false;
    let qrDeadline = 0;
    const stopPolling = () => { if (qrPollTimer !== null) clearTimeout(qrPollTimer); qrPollTimer = null; if (bankPollTimer !== null) clearTimeout(bankPollTimer); bankPollTimer = null; };
    const closeQr = () => {
        const previous = restoringSnapshot;
        restoringSnapshot = true;
        try {
            if (qrPanel) qrPanel.hidden = true;
            if (qrReopen) { qrReopen.hidden = false; qrReopen.focus?.(); }
        } finally {
            restoringSnapshot = previous;
        }
    };
    const openQr = () => {
        const previous = restoringSnapshot;
        restoringSnapshot = true;
        try {
            if (qrPanel) qrPanel.hidden = false;
            if (qrReopen) qrReopen.hidden = true;
            document.querySelector('[data-online-qr-close]')?.focus?.();
        } finally {
            restoringSnapshot = previous;
        }
    };
    document.querySelector('[data-online-qr-close]')?.addEventListener('click', closeQr);
    qrReopen?.addEventListener('click', openQr);
    qrPanel?.addEventListener?.('keydown', (event) => {
        if (event.key === 'Escape') { event.preventDefault(); closeQr(); return; }
        if (event.key !== 'Tab') return;
        const controls = [...qrPanel.querySelectorAll('button:not([hidden]):not([disabled]), a[href]:not([hidden])')];
        if (!controls.length) { event.preventDefault(); return; }
        if (event.shiftKey && document.activeElement === controls[0]) { event.preventDefault(); controls.at(-1).focus(); }
        else if (!event.shiftKey && document.activeElement === controls.at(-1)) { event.preventDefault(); controls[0].focus(); }
    });
    const hideExpiredQr = () => {
        const image = document.querySelector('[data-online-qr-image]');
        const status = document.querySelector('[data-online-qr-status]');
        if (image) image.hidden = true;
        if (qrInstructions) qrInstructions.hidden = true;
        if (qrDownload) qrDownload.hidden = true;
        if (qrTime) qrTime.textContent = 'QR vencido';
        if (qrCheck) qrCheck.hidden = false;
        stopPolling();
        if (status) status.textContent = 'QR vencido. Consulta el estado del pago; el vencimiento no confirma su cancelación.';
    };
    const scheduleQrExpiry = (expiresAt) => {
        if (qrExpiryTimer !== null) clearTimeout(qrExpiryTimer);
        const deadline = Date.parse(expiresAt);
        qrDeadline = deadline;
        if (!Number.isFinite(deadline) || deadline <= Date.now()) { hideExpiredQr(); return false; }
        const schedule = () => {
            const remaining = deadline - Date.now();
            if (remaining <= 0) { hideExpiredQr(); return; }
            if (qrTime) { const seconds = Math.ceil(remaining / 1000); qrTime.textContent = `Vigente: ${Math.floor(seconds / 3600)} h ${String(Math.floor(seconds % 3600 / 60)).padStart(2, '0')} min ${String(seconds % 60).padStart(2, '0')} s`; }
            qrExpiryTimer = setTimeout(schedule, Math.min(remaining, 1000));
            qrExpiryTimer?.unref?.();
        };
        schedule();
        return true;
    };
    const scheduleBankCheck = (delay = 15000) => {
        if (!qrCheck?.dataset.verifyUrl || bankPollTimer !== null || bankChecking) return;
        bankPollTimer = setTimeout(async () => {
            bankPollTimer = null;
            const attempt = readPreparation();
            if (!attempt?.key || attempt.paid || !bankEligible || Date.now() >= qrDeadline || bankChecking) return;
            bankChecking = true;
            try {
                await preparationRequest(qrCheck.dataset.verifyUrl, { idempotency_key: attempt.key });
                bankBackoff = 15000;
                if (readPreparation()?.key === attempt.key) await checkQr();
            } catch (error) {
                bankBackoff = Math.max(error.retryAfter || 0, Math.min(bankBackoff * 2, 120000));
            } finally {
                bankChecking = false;
            }
            if (bankEligible && readPreparation()?.key === attempt.key && !readPreparation()?.paid && Date.now() < qrDeadline) scheduleBankCheck(bankBackoff);
        }, delay);
        bankPollTimer?.unref?.();
    };
    const checkQr = async () => {
        const attempt = readPreparation();
        if (!attempt?.key || !qrCheck?.dataset.statusUrl || qrChecking || Date.now() < Number(qrCheck.dataset.retryUntil || 0)) return;
        const status = document.querySelector('[data-online-qr-status]');
        verifiedPaidKey = null;
        qrChecking = true;
        qrCheck.disabled = true;
        try {
            const result = await preparationRequest(qrCheck.dataset.statusUrl, { idempotency_key: attempt.key });
            localBackoff = 5000;
            if (readPreparation()?.key !== attempt.key) return;
            verifiedPaidKey = null;
            if (result.status === 'pending' && result.qr_image && result.expires_at) {
                localStorage.setItem(preparationKey, JSON.stringify({ ...readPreparation(), paid: false, qrRequested: true }));
                const image = document.querySelector('[data-online-qr-image]');
                const amount = document.querySelector('[data-online-qr-amount]');
                const detail = document.querySelector('[data-online-qr-order]');
                if (image) { image.src = result.qr_image; image.hidden = false; }
                if (amount) amount.textContent = `Bs ${result.amount}`;
                if (detail) detail.textContent = `${result.order_number || result.code} - ${result.fulfillment === 'delivery' ? 'Delivery' : 'Recojo en local'}`;
                if (qrDownload) { qrDownload.href = result.qr_image; qrDownload.hidden = false; }
                if (qrInstructions) qrInstructions.hidden = false;
                scheduleQrExpiry(result.expires_at);
                // This is a read-only view of the server's commercial snapshot. Do not
                // replace a different cart or recalculate the authorized amount.
                const snapshot = document.querySelector('[data-online-qr-snapshot]');
                if (snapshot) {
                    snapshot.replaceChildren();
                    for (const item of result.items || []) {
                        const line = document.createElement('p');
                        line.textContent = `${item.quantity} x ${item.product_name} ${item.variant_name} - Bs ${item.subtotal}`;
                        snapshot.appendChild(line);
                    }
                    const totals = document.createElement('p');
                    totals.textContent = `Subtotal Bs ${result.subtotal} - Envio Bs ${result.delivery_amount} - Total Bs ${result.amount}`;
                    snapshot.appendChild(totals);
                    const contact = document.createElement('p');
                    contact.textContent = [result.customer_name, result.customer_phone, result.delivery_address, result.delivery_reference].filter(Boolean).join(' - ');
                    snapshot.appendChild(contact);
                }
                const previousRestoring = restoringSnapshot;
                restoringSnapshot = true;
                try {
                    for (const [name, value] of Object.entries({ customer_name: result.customer_name, customer_phone: result.customer_phone, address: result.delivery_address, reference: result.delivery_reference, notes: result.notes })) {
                        const field = form.elements?.namedItem(name);
                        if (field) {
                            field.blur?.();
                            field.value = value || '';
                        }
                    }
                    const mode = form.querySelector?.(`input[name="fulfillment"][value="${result.fulfillment}"]`);
                    if (mode) mode.checked = true;
                    lastFormSnapshot = formSnapshot();
                } finally {
                    restoringSnapshot = previousRestoring;
                }
                const deliveryFields = form.querySelector?.('[data-delivery-fields]');
                if (deliveryFields) deliveryFields.hidden = result.fulfillment !== 'delivery';
                const shipping = document.querySelector('[data-delivery-summary]');
                const total = document.querySelector('[data-order-summary]');
                const subtotal = document.querySelector('.js-cart-total');
                if (shipping) shipping.textContent = `Bs ${result.delivery_amount}`;
                if (total) total.textContent = `Bs ${result.amount}`;
                if (subtotal) subtotal.textContent = result.subtotal;
                const lines = document.querySelector('.js-checkout-lines');
                if (lines) {
                    lines.replaceChildren();
                    for (const item of result.items || []) {
                        const line = document.createElement('p');
                        line.textContent = `${item.quantity} x ${item.product_name} ${item.variant_name} - Bs ${item.subtotal}`;
                        lines.appendChild(line);
                    }
                }
                const empty = document.querySelector('.js-checkout-empty');
                if (empty) empty.hidden = true;

                submit.hidden = true;
            }
            if (result.status === 'paid') {
                if (!/^WEB-\d{6,}$/.test(result.code ?? '') || !/^\d+\.\d{2}$/.test(result.amount ?? '') || !['pickup', 'delivery'].includes(result.fulfillment)) {
                    throw new Error('No se pudo verificar la confirmación del pago.');
                }
                stopPolling();
                verifiedPaidKey = attempt.key;
                externalReviewRequired = false;
                reviewBlockedKey = null;
                const recoveredHistoricalPaid = Boolean(attempt.paid || (attempt.recoveredIdentity && form.dataset.preparationEnabled === 'true'));
                const stored = readPreparation() ?? attempt;
                delete stored.recoveredIdentity;
                localStorage.setItem(preparationKey, JSON.stringify({ ...stored, paid: true, qrRequested: true, dirty: false }));
                if (recoveredHistoricalPaid) {
                    // This checkout was already confirmed on an earlier visit. Keep
                    // the key for history, but permit a fresh commercial attempt.
                    if (qrPanel) qrPanel.hidden = true;
                    if (qrReopen) qrReopen.hidden = true;
                    if (errors) { errors.textContent = ''; errors.hidden = true; }
                    submit.hidden = false;
                    return;
                }
                {
                    if (attempt.cartFingerprint && fingerprint() === attempt.cartFingerprint) { cart = []; saveCart({ invalidatePreparation: false }); }
                    if (form.dataset.confirmationUrl && result.order_number) {
                        try {
                            sessionStorage.setItem('masa-y-mana-confirmation-key', attempt.key);
                            if (qrPanel) qrPanel.hidden = true;
                            window.location.assign(form.dataset.confirmationUrl);
                            return;
                        } catch { /* Keep the verified confirmation visible if navigation is unavailable. */ }
                    }
                    const success = document.querySelector('[data-payment-success]');
                    const grid = document.querySelector('.checkout-grid');
                    const order = document.querySelector('[data-payment-order]');
                    const amount = document.querySelector('[data-payment-amount]');
                    const mode = document.querySelector('[data-payment-fulfillment]');
                    if (order) order.textContent = `Pedido ${result.order_number || result.code}`;
                    if (amount) amount.textContent = `Importe pagado: Bs ${result.amount}`;
                    if (mode) mode.textContent = `Entrega: ${result.fulfillment === 'delivery' ? 'Delivery' : 'Recojo en local'}`;
                    if (grid) grid.hidden = true;
                    if (success) { success.hidden = false; success.focus?.(); }
                    if (qrPanel) qrPanel.hidden = true;
                }
            }
            bankEligible = result.status === 'pending';
            if (result.status !== 'pending') {
                if (qrExpiryTimer !== null) clearTimeout(qrExpiryTimer);
                const image = document.querySelector('[data-online-qr-image]');
                if (image) image.hidden = true;
                if (qrInstructions) qrInstructions.hidden = true;
                if (qrDownload) qrDownload.hidden = true;
            }
            if (status) status.textContent = result.status === 'paid' ? 'Pago confirmado' : result.status === 'pending' ? 'Esperando confirmación bancaria.' : 'El pago requiere revisión. Contacta al restaurante; no vuelvas a pagar.';
            if (result.status !== 'pending') { stopPolling(); if (qrCheck && result.status !== 'paid') qrCheck.hidden = false; }
            else if (qrCheck) { qrCheck.hidden = Date.now() < qrDeadline; scheduleBankCheck(); }
        } catch (error) {
            if (error?.status === 404 || error?.status === 409) {
                externalReviewRequired = true;
                bankEligible = false;
                if (status) status.textContent = error.status === 409
                    ? (error.message || 'El pago requiere revisión. Contacta al restaurante; no vuelvas a pagar.')
                    : 'No se pudo verificar la autorización de este pago. Contacta al restaurante; no pagues otra vez.';
                if (qrCheck) qrCheck.hidden = false;
                stopPolling();
                return;
            }
            if (error.retryAfter && qrCheck) {
                qrCheck.dataset.retryUntil = String(Date.now() + error.retryAfter);
                const enableAfterRetry = () => {
                    const remaining = Number(qrCheck.dataset.retryUntil) - Date.now();
                    if (remaining > 0) setTimeout(enableAfterRetry, Math.min(remaining, 2147483647));
                    else qrCheck.disabled = false;
                };
                setTimeout(enableAfterRetry, Math.min(error.retryAfter, 2147483647));
            }
            if (status) status.textContent = error.retryAfter ? error.message : 'No pudimos comprobar el pago. Vuelve a comprobarlo; no pagues otra vez.';
            if (qrCheck) qrCheck.hidden = false;
            stopPolling();
            localBackoff = Math.max(error.retryAfter || 0, Math.min(localBackoff * 2, 120000));
            if (readPreparation()?.key === attempt.key && !readPreparation()?.paid && Date.now() < qrDeadline) {
                qrPollTimer = setTimeout(checkQr, localBackoff); qrPollTimer?.unref?.();
            }
        } finally {
            qrChecking = false;
            qrCheck.disabled = Date.now() < Number(qrCheck.dataset.retryUntil || 0);
        }
        if (readPreparation()?.key === attempt.key && !readPreparation()?.paid && qrCheck.hidden && Date.now() < qrDeadline) {
            if (qrPollTimer !== null) clearTimeout(qrPollTimer);
            qrPollTimer = setTimeout(checkQr, 5000); qrPollTimer?.unref?.();
        }
    };
    qrCheck?.addEventListener('click', checkQr);
    // A stopped channel can still have a QR issued before the stop. Keep its
    // status check available after reload without creating another operation.
    if (form.dataset.demo !== 'true' && (form.dataset.onlineQrEnabled !== 'true' || form.dataset.preparationEnabled !== 'true')
        && readPreparation()?.key && (readPreparation()?.qrRequested || readPreparation()?.qrExpires) && qrCheck?.dataset.statusUrl) {
        const panel = document.querySelector('[data-online-qr]');
        const status = document.querySelector('[data-online-qr-status]');
        if (panel) panel.hidden = false;
        if (status) status.textContent = 'Si generaste un QR antes, consulta el estado de ese pago.';
        qrCheck.hidden = false;
        submit.hidden = true;
    }
    const showPreparation = (result) => {
        if (!confirmation) return;
        confirmation.textContent = result.ready ? `Preparación registrada. Total: ${result.total ?? result.subtotal} Bs. ${form.dataset.onlineQrEnabled === 'true' ? 'No se ha realizado ningún pago ni se ha confirmado el pedido.' : 'El pago online no está disponible. No se ha realizado ningún pago ni se ha confirmado el pedido.'}` : result.message;
        confirmation.hidden = false;
    };
    const recoverPreparation = async (attempt) => {
        const result = await preparationRequest(form.dataset.preparationResolveUrl, { idempotency_key: attempt.key });
        if (!result.created) { if (readPreparation()?.key === attempt.key) localStorage.removeItem(preparationKey); return null; }
        if (!attempt.dirty && readPreparation()?.key === attempt.key && !readPreparation()?.dirty) showPreparation(result);
        return result;
    };
    const cancelPreparation = async (attempt) => {
        try {
            const result = await preparationRequest(form.dataset.preparationCancelUrl, { idempotency_key: attempt.key });
            if (result.cancelled !== true) throw new Error('No se confirmó la cancelación.');
        } catch (error) {
            if (error?.status === 404 || error?.status === 409 || error?.status === 422 || error?.status === 429) throw error;
            // A lost response may follow a committed cancellation. Only the
            // guarded server record, without a POS order, can resolve it.
            const result = await recoverPreparation(attempt);
            if (!result?.cancelled) throw error;
        }
    };
    let invalidation = Promise.resolve();
    let invalidationPending = false;
    let recovering = false;
    let modifiedDuringRecovery = false;
    const handleCancellationFailure = (attempt, error) => {
        if (error?.status === 404 || error?.status === 409) {
            externalReviewRequired = true;
            reviewBlockedKey = attempt.key;
            showError(error.status === 409
                ? (error.message || 'El pedido anterior requiere revisión antes de continuar. Contacta al restaurante.')
                : 'No se pudo verificar la identidad de este checkout. Contacta al restaurante.');
            return;
        }
        showError(error?.retryAfter ? error.message : 'No se pudo cancelar la preparación anterior. Vuelve a comprobar tu conexión.');
    };
    const scheduleInvalidation = (attempt) => {
        if (invalidationPending || reviewBlockedKey === attempt.key) return invalidation;
        attempt.dirty = true;
        localStorage.setItem(preparationKey, JSON.stringify(attempt));
        if (confirmation) confirmation.hidden = true;
        invalidationPending = true;
        invalidation = invalidation.then(async () => {
            if (readPreparation()?.key !== attempt.key) return;
            const existing = await recoverPreparation(attempt);
            if (existing && !existing.cancelled) await cancelPreparation(attempt);
            if (readPreparation()?.key === attempt.key) localStorage.removeItem(preparationKey);
        }).catch((error) => handleCancellationFailure(attempt, error))
            .finally(() => { invalidationPending = false; });
        return invalidation;
    };
    const invalidatePreparation = (event) => {
        if (restoringSnapshot) return;
        if (event && (event.type === 'input' || event.type === 'change')) {
            if (event.target?.name && !commercialFields.has(event.target.name)) return;
            const nextSnapshot = formSnapshot();
            if (nextSnapshot !== null && nextSnapshot === lastFormSnapshot) return;
            lastFormSnapshot = nextSnapshot;
        } else if (event?.type === 'storefront:location-changed') {
            lastFormSnapshot = formSnapshot();
        }
        checkoutRevision++;
        if (recovering) {
            modifiedDuringRecovery = true;
            const pendingAttempt = readPreparation();
            if (pendingAttempt?.key && !pendingAttempt.paid && !pendingAttempt.qrRequested && !pendingAttempt.qrExpires) {
                pendingAttempt.dirty = true;
                localStorage.setItem(preparationKey, JSON.stringify(pendingAttempt));
                if (confirmation) confirmation.hidden = true;
            }
            return;
        }
        const attempt = readPreparation();
        if (!attempt?.key) return;
        if (attempt.paid) return;
        if (attempt.qrRequested || attempt.qrExpires) {
            externalReviewRequired = true;
            if (qrCheck) qrCheck.hidden = false;
            showError('Hay un QR anterior que puede seguir vigente. Consulta ese pedido antes de continuar.');
            return;
        }
        if (reviewBlockedKey === attempt.key) return;
        const image = document.querySelector('[data-online-qr-image]');
        const qrStatus = document.querySelector('[data-online-qr-status]');
        const panel = document.querySelector('[data-online-qr]');
        if (qrExpiryTimer !== null) { clearTimeout(qrExpiryTimer); qrExpiryTimer = null; }
        stopPolling();
        if (image) image.hidden = true;
        if (qrInstructions) qrInstructions.hidden = true;
        if (qrDownload) qrDownload.hidden = true;
        if (panel && !panel.hidden && qrStatus) qrStatus.textContent = 'El pedido cambió. El QR anterior puede seguir vigente; consulta su estado.';
        if (panel && !panel.hidden && qrCheck) qrCheck.hidden = false;
        if (attempt.dirty && invalidationPending) return;
        scheduleInvalidation(attempt);
    };
    if (typeof window !== 'undefined') {
        window.addEventListener('storage', (event) => {
            if (event.key !== preparationKey) return;
            let oldAttempt, newAttempt;
            try { oldAttempt = JSON.parse(event.oldValue || 'null'); newAttempt = JSON.parse(event.newValue || 'null'); } catch { return; }
            if (oldAttempt?.key && oldAttempt.key === newAttempt?.key && !newAttempt.dirty) { if (newAttempt.paid) checkQr(); return; }
            checkoutRevision++;
            externalReviewRequired = true;
            if (qrExpiryTimer !== null) { clearTimeout(qrExpiryTimer); qrExpiryTimer = null; }
            stopPolling();
            const image = document.querySelector('[data-online-qr-image]');
            const panel = document.querySelector('[data-online-qr]');
            const qrStatus = document.querySelector('[data-online-qr-status]');
            if (image) image.hidden = true;
            if (qrDownload) qrDownload.hidden = true;
            if (panel && !panel.hidden && qrStatus) qrStatus.textContent = 'El pedido cambió en otra pestaña. El QR anterior puede seguir vigente; consulta su estado.';
            if (panel && !panel.hidden && qrCheck) qrCheck.hidden = false;
            showError('El pedido cambió en otra pestaña. Contacta al restaurante antes de continuar.');
        });
    }
    if (form.dataset.preparationEnabled === 'true') {
        form.addEventListener('input', invalidatePreparation);
        form.addEventListener('change', invalidatePreparation);
        form.addEventListener('storefront:preparation-dirty', invalidatePreparation);
        form.addEventListener('storefront:location-changed', invalidatePreparation);
    }
    const cancelRecoveredAttempt = async (attempt, existing) => {
        const current = readPreparation();
        if ((!modifiedDuringRecovery && !current?.dirty) || current?.key !== attempt.key) return;
        if (confirmation) confirmation.hidden = true;
        current.dirty = true;
        localStorage.setItem(preparationKey, JSON.stringify(current));
        invalidationPending = true;
        invalidation = invalidation.then(async () => {
            if (readPreparation()?.key !== current.key) return;
            if (existing && !existing.cancelled) await cancelPreparation(current);
            if (readPreparation()?.key === current.key) localStorage.removeItem(preparationKey);
        }).catch((error) => handleCancellationFailure(current, error))
            .finally(() => { invalidationPending = false; });
        await invalidation;
    };
    if (form.dataset.preparationEnabled === 'true' && form.dataset.demo !== 'true' && readPreparation()) {
        beginRecovery();
        recovering = true;
        modifiedDuringRecovery = false;
        const previousPreparation = readPreparation();
        const isQrAttempt = Boolean(previousPreparation.paid || previousPreparation.qrExpires || previousPreparation.qrRequested);
        if (isQrAttempt) {
            qrDeadline = Date.parse(previousPreparation.qrExpires);
            openQr();
            submit.hidden = true;
            const status = document.querySelector('[data-online-qr-status]');
            if (status) status.textContent = 'Consultando el pago anterior. No realices otro pago.';
            if (qrCheck) qrCheck.hidden = false;
        }
        (async () => {
            if (isQrAttempt) {
                await checkQr();
                const current = readPreparation();
                if (modifiedDuringRecovery && current?.key && !current.paid) {
                    externalReviewRequired = true;
                }
                return;
            }
            if (previousPreparation.dirty) {
                recovering = false;
                await scheduleInvalidation(previousPreparation);
                return;
            }
            const existing = await recoverPreparation(previousPreparation);
            await cancelRecoveredAttempt(previousPreparation, existing);
        })().catch((error) => {
            if (error?.status === 404 || error?.status === 409) {
                externalReviewRequired = true;
                reviewBlockedKey = previousPreparation.key;
                showError(error.status === 409
                    ? (error.message || 'El pedido anterior requiere revisión antes de continuar. Contacta al restaurante.')
                    : 'No se pudo verificar la identidad de este checkout. Contacta al restaurante.');
                return;
            }
            showError('No se pudo comprobar la preparación anterior. Recarga para volver a intentarlo.');
        }).finally(() => {
            recovering = false;
            endRecovery();
        });
    }
    if ((form.dataset.preparationEnabled === 'true' || form.dataset.identityRecoveryAvailable === 'true') && form.dataset.demo !== 'true'
        && form.dataset.identityRecoverUrl && !readPreparation()) {
        beginRecovery();
        recovering = true;
        modifiedDuringRecovery = false;
        preparationRequest(form.dataset.identityRecoverUrl, {}).then(async (result) => {
            if (!result.found) return;
            if (!result.bank_review && form.dataset.preparationEnabled !== 'true') return;
            if (result.bank_review) {
                const attempt = { key: result.idempotency_key, dirty: false, qrRequested: true, recoveredIdentity: true };
                localStorage.setItem(preparationKey, JSON.stringify(attempt));
                externalReviewRequired = true;
                const panel = document.querySelector('[data-online-qr]');
                const status = document.querySelector('[data-online-qr-status]');
                if (panel) panel.hidden = false;
                if (status) status.textContent = 'Hay un pago anterior pendiente de revisión. Consulta su estado o contacta al restaurante.';
                if (qrCheck) qrCheck.hidden = false;
                submit.hidden = true;
                await checkQr();
                const current = readPreparation();
                if (modifiedDuringRecovery && current?.key && !current.paid) {
                    externalReviewRequired = true;
                }
                return;
            }
            const attempt = { key: result.idempotency_key, dirty: modifiedDuringRecovery };
            localStorage.setItem(preparationKey, JSON.stringify(attempt));
            const existing = await recoverPreparation(attempt);
            await cancelRecoveredAttempt(attempt, existing);
        }).catch((error) => {
            externalReviewRequired = true;
            showError(error?.status === 409
                ? (error.message || 'Este checkout requiere revisión. Contacta al restaurante.')
                : 'No se pudo verificar el checkout anterior. Contacta al restaurante.');
        }).finally(() => {
            recovering = false;
            endRecovery();
        });
    }
    const prepareDelivery = async (fulfillment, revision) => {
        await invalidation;
        requireCurrentPreparation(revision);
        const fields = new FormData(form);
        const contents = { customer_name: fields.get('customer_name'), customer_phone: fields.get('customer_phone'), ...fulfillment,
            notes: fields.get('notes') || null, items: cart.map((item) => ({ variant_ulid: item.variantUlid, quantity: item.quantity, ...(item.configuration ? { configuration: item.configuration, expected_unit_price: item.price } : {}) })).sort((a, b) => JSON.stringify(a).localeCompare(JSON.stringify(b))) };
        const bytes = new TextEncoder().encode(JSON.stringify(contents));
        const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)), (b) => b.toString(16).padStart(2, '0')).join('');
        requireCurrentPreparation(revision);
        let attempt = readPreparation();
        if (attempt) {
            const existing = await recoverPreparation(attempt);
            requireCurrentPreparation(revision, attempt.key);
            if (existing && existing.ready && !attempt.dirty && attempt.fingerprint === digest) return attempt;
            if (existing && !existing.cancelled) await cancelPreparation(attempt);
            if (readPreparation()?.key === attempt.key) localStorage.removeItem(preparationKey);
        }
        attempt = { key: crypto.randomUUID(), fingerprint: digest, cartFingerprint: fingerprint() };
        localStorage.setItem(preparationKey, JSON.stringify(attempt));
        try {
            const result = await preparationRequest(form.dataset.preparationUrl, { ...contents, idempotency_key: attempt.key });
            requireCurrentPreparation(revision, attempt.key);
            const current = readPreparation();
            if (current?.key === attempt.key && !current.dirty) showPreparation(result);
        } catch (error) {
            const existing = await recoverPreparation(attempt);
            if (!existing) throw error;
            if (!existing.ready) throw error;
        }
        return attempt;
    };
    const resolveAttempt = async (attempt) => {
        const response = await fetch(form.dataset.resolveUrl, { method: 'POST', headers, body: JSON.stringify({ idempotency_key: attempt.key }) });
        if (!response.ok) throw new Error('No fue posible resolver el pedido anterior.');
        const result = await response.json();
        if (result.created === true) {
            finish(result, attempt);
            return true;
        }
        if (result.created !== false) throw new Error('No se pudo verificar el pedido anterior.');
        if (pending()?.key === attempt.key) localStorage.removeItem(pendingKey);
        return false;
    };
    const previous = pending();
    if (previous && form.dataset.demo !== 'true') {
        beginRecovery();
        resolveAttempt(previous).then((found) => {
            if (!found) showError('El intento anterior no se registró. Puedes corregir tu pedido y enviarlo.');
        }).catch(() => showError('No se pudo resolver el pedido anterior. Recarga para volver a comprobarlo.'))
            .finally(endRecovery);
    }
    submit?.addEventListener('click', () => form.requestSubmit());

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submit.disabled || submitting || recoveryCount > 0) return;
        if (!form.reportValidity()) return;
        if (!cart.length) {
            toast('Agrega al menos un producto.');
            return;
        }
        const fulfillment = delivery ? delivery.payload() : { fulfillment: 'pickup' };
        if (!fulfillment) return;
        lastFormSnapshot = formSnapshot();
        const revision = checkoutRevision;

        submitting = true;
        submit.disabled = true;
        submit.dataset.cashBusy = 'true';
        submit.textContent = 'Validando pedido…';
        if (errors) { errors.textContent = ''; errors.hidden = true; }
        if (confirmation) confirmation.hidden = true;
        try {
            await invalidation;
            requireCurrentPreparation(revision);
            let previousPreparation = readPreparation();
            if (!externalReviewRequired && previousPreparation?.dirty && !previousPreparation.paid && !previousPreparation.qrRequested && !previousPreparation.qrExpires) {
                await scheduleInvalidation(previousPreparation);
                requireCurrentPreparation(revision);
                previousPreparation = readPreparation();
                if (previousPreparation?.dirty) {
                    throw new Error(errors?.textContent || 'No se pudo cancelar la preparación anterior. Vuelve a comprobar tu conexión.');
                }
            }
            if (!externalReviewRequired && previousPreparation?.paid && previousPreparation.key === verifiedPaidKey) {
                // The server verified this exact historical key in this page session.
                // Removing only this local attempt leaves the authorization cookie intact.
                localStorage.removeItem(preparationKey);
                verifiedPaidKey = null;
                previousPreparation = null;
            }
            if (externalReviewRequired || previousPreparation?.dirty || previousPreparation?.paid || previousPreparation?.qrRequested || previousPreparation?.qrExpires) {
                throw new Error('El pedido anterior requiere revisión antes de continuar. Contacta al restaurante.');
            }
            if (form.dataset.preparationEnabled === 'true' && ((fulfillment.fulfillment === 'delivery' && ['free', 'paid'].includes(fulfillment.quote_coverage))
                || (fulfillment.fulfillment === 'pickup' && form.dataset.onlineQrEnabled === 'true'))) {
                const attempt = await prepareDelivery(fulfillment, revision);
                requireCurrentPreparation(revision, attempt.key);
                if (form.dataset.onlineQrEnabled === 'true' && readPreparation()?.key === attempt.key && !readPreparation()?.dirty) {
                    await preparationRequest(form.dataset.onlineOrderUrl, { idempotency_key: attempt.key });
                    requireCurrentPreparation(revision, attempt.key);
                    if (form.dataset.onlineQrUrl) {
                        const status = document.querySelector('[data-online-qr-status]');
                        const qrImage = document.querySelector('[data-online-qr-image]');
                        if (confirmation) confirmation.hidden = true;
                        if (qrImage) qrImage.hidden = true;
                        if (status) status.textContent = 'Generando tu QR';
                        localStorage.setItem(preparationKey, JSON.stringify({ ...readPreparation(), qrRequested: true }));
                        openQr();
                        const qr = await preparationRequest(form.dataset.onlineQrUrl, { idempotency_key: attempt.key });
                        requireCurrentPreparation(revision, attempt.key);
                        if (qr.status === 'pending' && qr.qr_image && qrImage) {
                            openQr();
                            if (qrReopen) qrReopen.hidden = false;
                            submit.hidden = true;
                            localStorage.setItem(preparationKey, JSON.stringify({ ...readPreparation(), qrExpires: qr.expires_at }));
                            if (scheduleQrExpiry(qr.expires_at)) {
                                qrImage.src = qr.qr_image;
                                qrImage.hidden = false;
                                if (qrInstructions) qrInstructions.hidden = false;
                                if (qrDownload) { qrDownload.href = qr.qr_image; qrDownload.hidden = false; }
                                const amount = document.querySelector('[data-online-qr-amount]');
                                if (amount) amount.textContent = `Bs ${qr.amount}`;
                                if (qrCheck) qrCheck.hidden = true;
                                if (status) status.textContent = 'Esperando confirmación bancaria.';
                                stopPolling(); bankEligible = true; scheduleBankCheck(); qrPollTimer = setTimeout(checkQr, 5000); qrPollTimer?.unref?.();
                            }
                        } else if (status) {
                            openQr(); submit.hidden = true;
                            if (qrCheck) qrCheck.hidden = false;
                            status.textContent = 'El pago requiere revisión. Consulta su estado o contacta al restaurante; no vuelvas a pagar.';
                        }
                    }
                }
                submit.disabled = false;
                submit.textContent = 'Preparar pedido';
                return;
            }
            const existing = pending();
            if (existing && await resolveAttempt(existing)) return;
            const attempt = { key: crypto.randomUUID(), fingerprint: fingerprint() };
            localStorage.setItem(pendingKey, JSON.stringify(attempt));
            const fields = new FormData(form);
            const payload = {
                customer_name: fields.get('customer_name'),
                customer_phone: fields.get('customer_phone'),
                ...fulfillment,
                notes: fields.get('notes') || null,
                idempotency_key: attempt.key,
                items: cart.map((item) => ({ variant_ulid: item.variantUlid, quantity: item.quantity, ...(item.configuration ? { configuration: item.configuration, expected_unit_price: item.price } : {}) })),
            };
            const response = await fetch(form.action, {
                method: 'POST',
                headers,
                body: JSON.stringify(payload),
            });
            const result = await response.json();
            if (!response.ok) {
                const messages = Object.values(result.errors ?? {}).flat();
                if (response.status === 422 && await resolveAttempt(attempt)) return;
                throw new Error(messages[0] ?? result.message ?? 'No pudimos validar el pedido.');
            }
            finish(result, attempt);
        } catch (error) {
            if (confirmation) confirmation.hidden = true;
            const qrPanel = document.querySelector('[data-online-qr]');
            const qrStatus = document.querySelector('[data-online-qr-status]');
            if (readPreparation()?.qrRequested) {
                openQr(); submit.hidden = true;
                if (qrCheck) qrCheck.hidden = false;
                if (qrStatus) qrStatus.textContent = 'No se pudo confirmar la emisión del QR. Consulta el estado o contacta al restaurante; no pagues otra vez.';
            }
            if (qrPanel && !qrPanel.hidden && qrStatus && !readPreparation()?.qrRequested) qrStatus.textContent = 'Error temporal recuperable. Vuelve a intentarlo o consulta al restaurante.';
            if (errors) {
                errors.textContent = error instanceof Error ? error.message : 'No pudimos validar el pedido.';
                errors.hidden = false;
            }
            submit.disabled = false;
            submit.textContent = form.dataset.preparationEnabled === 'true' && (fulfillment.fulfillment === 'delivery' || form.dataset.onlineQrEnabled === 'true') ? 'Preparar pedido' : 'Realizar pedido';
        } finally {
            submitting = false;
            submit.dataset.cashBusy = String(recoveryCount > 0);
            if (recoveryCount > 0) submit.disabled = true;
            cashAvailability?.render();
            if (fulfillment.fulfillment === 'delivery' || form.dataset.onlineQrEnabled === 'true') cashAvailability?.check();
        }
    });
};

const initPaymentConfirmation = () => {
    const page = document.querySelector('[data-final-confirmation]');
    if (!page) return;
    let key;
    try { key = sessionStorage.getItem('masa-y-mana-confirmation-key'); } catch { /* no browser storage */ }
    if (!key) { page.querySelector('[data-final-status]').textContent = 'No encontramos la confirmación en este navegador. Consulta al restaurante si necesitas ayuda.'; return; }
    fetch(page.dataset.statusUrl, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' }, body: JSON.stringify({ idempotency_key: key }) })
        .then(async (response) => { if (!response.ok) throw new Error(); return response.json(); })
        .then((result) => {
            if (result.status !== 'paid' || !result.order_number || !Array.isArray(result.items)) throw new Error();
            page.querySelector('[data-final-status]').textContent = 'Pago confirmado y pedido recibido.';
            page.querySelector('[data-final-order]').textContent = `Pedido ${result.order_number}`;
            page.querySelector('[data-final-amount]').textContent = `Importe pagado: Bs ${result.amount}`;
            page.querySelector('[data-final-mode]').textContent = result.fulfillment === 'delivery' ? 'Modalidad: Delivery' : 'Modalidad: Recojo en local';
            page.querySelector('[data-final-next]').textContent = result.fulfillment === 'delivery' ? 'Prepararemos tu pedido para enviarlo a la dirección indicada.' : 'Prepararemos tu pedido para que lo recojas en el local.';
            const list = page.querySelector('[data-final-items]');
            for (const item of result.items) {
                const line = document.createElement('li');
                line.textContent = `${item.quantity} × ${item.product_name} (${item.variant_name}) · Bs ${item.subtotal}`;
                list.appendChild(line);
            }
        }).catch(() => { page.querySelector('[data-final-status]').textContent = 'No pudimos verificar la confirmación. Recarga esta página o consulta al restaurante; no vuelvas a pagar.'; });
};

document.addEventListener('click', (event) => {
    const target = event.target;
    if (!(target instanceof Element)) return;
    if (target.closest('[data-cart-open]')) openCart();
    if (target.closest('[data-cart-close]')) closeCart();
    const add = target.closest('[data-add-product]');
    if (add) addFromCard(add);
    const increase = target.closest('[data-cart-increase]');
    if (increase) changeQuantity(increase.dataset.cartIncrease, 1);
    const decrease = target.closest('[data-cart-decrease]');
    if (decrease) changeQuantity(decrease.dataset.cartDecrease, -1);
    const remove = target.closest('[data-cart-remove]');
    if (remove) removeItem(remove.dataset.cartRemove);
    const edit = target.closest('[data-cart-edit]');
    if (edit) {
        const item = cart.find((line) => cartLineId(line) === edit.dataset.cartEdit);
        if (item?.configuration) openPizzaConfiguration({ variantUlid: item.variantUlid, productName: item.productName,
            variantName: item.variantName, kind: item.kind }, item);
    }
});

document.addEventListener('change', (event) => {
    const target = event.target;
    if (target instanceof HTMLSelectElement && target.matches('[data-variant-select]')) {
        const selected = target.options[target.selectedIndex];
        const availability = target.closest('[data-product-card]')?.querySelector('[data-selected-availability]');
        if (availability) {
            availability.textContent = selected.dataset.statusLabel || 'Disponibilidad por confirmar';
            availability.className = `availability-note status-${selected.dataset.status || 'untracked'}`;
        }
        return;
    }
    if (target instanceof HTMLInputElement && target.type === 'radio' && target.closest('.variant-options')) {
        const card = target.closest('[data-product-card]');
        const price = card?.querySelector('[data-selected-price]');
        if (price) price.textContent = target.dataset.price || '0.00';
    }
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeCart();
});

document.querySelector('[data-nav-toggle]')?.addEventListener('click', (event) => {
    const button = event.currentTarget;
    const nav = document.querySelector('[data-site-nav]');
    if (!(button instanceof HTMLElement) || !nav) return;
    const open = nav.classList.toggle('open');
    button.setAttribute('aria-expanded', String(open));
});

renderCart();
initMenuFilters();
initCheckout();
initPaymentConfirmation();
