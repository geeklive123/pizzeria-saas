const CART_STORAGE_KEY = 'masa-y-mana-storefront-cart-v1';
const MAX_PRODUCT_QTY = 20;

const parseMoneyCents = (value) => {
    const match = String(value ?? '').trim().match(/^(\d+)(?:\.(\d{1,2}))?$/);
    if (!match) return 0n;
    const fraction = (match[2] ?? '').padEnd(2, '0');
    return (BigInt(match[1]) * 100n) + BigInt(fraction);
};

const formatBsFixed = (cents) => {
    const safe = cents < 0n ? 0n : cents;
    const whole = safe / 100n;
    const fraction = String(safe % 100n).padStart(2, '0');
    return `Bs ${whole}.${fraction}`;
};

const escapeText = (value) => String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;');

export function initPizzaConfiguratorUI(doc = document, win = window) {
    const dialog = doc.querySelector?.('[data-online-pizza-dialog]');
    if (!dialog || dialog.dataset?.configuratorUiReady === 'true') return;
    if (dialog.dataset) {
        dialog.dataset.configuratorUiReady = 'true';
    }

    const formEl = dialog.querySelector?.('[data-online-pizza-form]');
    const fieldsContainer = dialog.querySelector?.('[data-online-pizza-fields]');
    const titleEl = dialog.querySelector?.('[data-pizza-config-title]');
    const descEl = dialog.querySelector?.('[data-pizza-config-desc]');
    const photoEl = dialog.querySelector?.('[data-pizza-config-photo]');
    const sizesSection = dialog.querySelector?.('[data-pizza-sizes-section]');
    const sizeCardsContainer = dialog.querySelector?.('[data-pizza-size-cards]');
    const scrollArea = dialog.querySelector?.('[data-pizza-config-scroll]');
    const errorEl = dialog.querySelector?.('[data-online-pizza-error]');
    const qtyBlock = dialog.querySelector?.('[data-pizza-qty-block]');
    const qtyMinus = dialog.querySelector?.('[data-pizza-qty-minus]');
    const qtyPlus = dialog.querySelector?.('[data-pizza-qty-plus]');
    const qtyValue = dialog.querySelector?.('[data-pizza-qty-value]');
    const totalDisplay = dialog.querySelector?.('[data-pizza-total-display]');
    const submitBtn = dialog.querySelector?.('[data-pizza-submit-btn]');
    const submitPrice = dialog.querySelector?.('[data-pizza-submit-price]');
    const submitLabel = dialog.querySelector?.('[data-pizza-submit-label]');
    const metaNode = dialog.querySelector?.('[data-pizza-configurator-meta]');

    let meta = { modifiers: {}, products: {}, placeholder: '' };
    if (metaNode?.textContent) {
        try { meta = JSON.parse(metaNode.textContent); } catch { /* ignore malformed JSON */ }
    }

    let activeContext = {
        card: null,
        kind: 'pizza',
        productName: '',
        description: '',
        imageUrl: '',
        srcset: '',
        fallbackSrc: meta.placeholder || '',
        variantUlid: '',
        variantName: '',
        baseUnitPrice: '0.00',
        sizeKey: '',
        variants: [],
        editingLineId: null,
        editingInitialQty: 1,
    };

    let selectedQuantity = 1;
    let isSwitchingSize = false;
    let savedScrollTop = 0;
    let preservedAddons = null;

    // Preview quote state: backend /tienda/pizza/cotizar is the sole commercial source of truth.
    const previewCache = new Map();
    let previewRequestSeq = 0;
    let previewDebounceTimer = null;
    let previewAbortController = null;
    let inFlightSignature = null;
    let currentQuoteState = {
        status: 'idle', // 'idle' | 'pending' | 'ready' | 'unsupported' | 'invalid'
        signature: '',
        unitCents: null,
        unitPriceStr: null,
        checkoutSupported: false,
        message: '',
    };

    const cancelPendingPreview = () => {
        if (previewDebounceTimer !== null) {
            win.clearTimeout?.(previewDebounceTimer);
            previewDebounceTimer = null;
        }
        if (previewAbortController) {
            try { previewAbortController.abort(); } catch { /* ignore */ }
            previewAbortController = null;
        }
        inFlightSignature = null;
        previewRequestSeq += 1;
    };

    const readStoredCart = () => {
        try {
            const parsed = JSON.parse(win.localStorage?.getItem(CART_STORAGE_KEY) ?? '[]');
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    };

    const extractContextFromCard = (card) => {
        const productName = card.dataset?.productName?.trim() || 'Pizza artesanal';
        const productMeta = meta.products?.[productName] || null;
        const img = card.querySelector?.('.catalog-product-photo');
        const desc = card.querySelector?.('.commercial-product-desc')?.textContent?.trim()
            || card.querySelector?.('.promotion-banner-desc')?.textContent?.trim()
            || productMeta?.description
            || '';
        const select = card.querySelector?.('[data-variant-select]');
        const radios = [...(card.querySelectorAll?.('.variant-options input[type="radio"]') || [])];
        const selectedOption = select
            ? select.options?.[select.selectedIndex]
            : radios.find((r) => r.checked) || radios[0];

        const variants = radios.length
            ? radios.map((radio) => {
                const matchedMeta = productMeta?.variants?.find((v) => v.ulid === radio.value);
                return {
                    ulid: radio.value,
                    name: radio.dataset?.name || matchedMeta?.name || 'Tamaño',
                    price: radio.dataset?.price || matchedMeta?.price || '0.00',
                    status: radio.dataset?.status || matchedMeta?.status || 'untracked',
                    status_label: radio.dataset?.statusLabel || matchedMeta?.status_label || 'Disponible',
                    unavailable: Boolean(radio.disabled || matchedMeta?.unavailable),
                    size: matchedMeta?.size || '',
                };
            })
            : (productMeta?.variants || []);

        const currentVariantUlid = selectedOption?.value || variants[0]?.ulid || '';
        const currentVarMeta = variants.find((v) => v.ulid === currentVariantUlid);

        return {
            card,
            kind: card.dataset?.configurable || 'pizza',
            productName,
            description: desc,
            imageUrl: productMeta?.image_url || img?.dataset?.originalSrc || img?.getAttribute?.('src') || productMeta?.modal_url || meta.placeholder || '',
            srcset: productMeta?.srcset || img?.getAttribute?.('srcset') || '',
            fallbackSrc: img?.dataset?.fallbackSrc || productMeta?.fallback_src || meta.placeholder || '',
            variantUlid: currentVariantUlid,
            variantName: selectedOption?.dataset?.name || currentVarMeta?.name || 'Presentación',
            baseUnitPrice: selectedOption?.dataset?.price || currentVarMeta?.price || '0.00',
            sizeKey: currentVarMeta?.size || '',
            variants,
            editingLineId: null,
            editingInitialQty: 1,
        };
    };

    const extractContextFromCartLine = (lineId) => {
        const stored = readStoredCart();
        const item = stored.find((entry) => (entry.lineId || entry.variantUlid) === lineId);
        if (!item) return null;
        const productMeta = meta.products?.[item.productName] || null;
        const matchingCard = [...(doc.querySelectorAll?.('[data-product-card]') || [])]
            .find((c) => c.dataset?.productName?.trim() === item.productName);
        const cardCtx = matchingCard ? extractContextFromCard(matchingCard) : null;
        const variants = cardCtx?.variants?.length ? cardCtx.variants : (productMeta?.variants || []);
        const currentVar = variants.find((v) => v.ulid === item.variantUlid);

        return {
            card: matchingCard || null,
            kind: item.kind || 'pizza',
            productName: item.productName,
            description: cardCtx?.description || productMeta?.description || '',
            imageUrl: productMeta?.image_url || cardCtx?.imageUrl || productMeta?.modal_url || meta.placeholder || '',
            srcset: cardCtx?.srcset || productMeta?.srcset || '',
            fallbackSrc: cardCtx?.fallbackSrc || meta.placeholder || '',
            variantUlid: item.variantUlid,
            variantName: item.variantName,
            baseUnitPrice: currentVar?.price || item.price || '0.00',
            sizeKey: currentVar?.size || '',
            variants,
            editingLineId: lineId,
            editingInitialQty: Math.max(1, Math.min(MAX_PRODUCT_QTY, Number(item.quantity) || 1)),
        };
    };

    // Capture trigger context BEFORE storefront.js click handler opens the dialog.
    doc.addEventListener('click', (event) => {
        const addBtn = event.target?.closest?.('[data-add-product]');
        if (addBtn) {
            const card = addBtn.closest?.('[data-product-card]');
            if (card?.dataset?.configurable) {
                if (!isSwitchingSize) {
                    activeContext = extractContextFromCard(card);
                    selectedQuantity = 1;
                    preservedAddons = null;
                }
            }
            return;
        }
        const editBtn = event.target?.closest?.('[data-cart-edit]');
        if (editBtn?.dataset?.cartEdit) {
            const editCtx = extractContextFromCartLine(editBtn.dataset.cartEdit);
            if (editCtx) {
                activeContext = editCtx;
                selectedQuantity = editCtx.editingInitialQty;
                preservedAddons = null;
            }
        }
    }, true);

    const renderFooterState = () => {
        const isPromo = activeContext.kind === 'promotion';
        const qty = isPromo ? 1 : selectedQuantity;
        if (qtyBlock) qtyBlock.hidden = isPromo;
        if (qtyValue) qtyValue.textContent = String(selectedQuantity);
        if (qtyMinus) qtyMinus.disabled = isPromo || selectedQuantity <= 1;
        if (qtyPlus) qtyPlus.disabled = isPromo || selectedQuantity >= MAX_PRODUCT_QTY;
        if (submitLabel) {
            submitLabel.textContent = activeContext.editingLineId ? 'Guardar cambios' : 'Agregar al pedido';
        }

        const hasVerifiedPrice = typeof currentQuoteState.unitCents === 'bigint';
        const displayPrice = hasVerifiedPrice
            ? formatBsFixed(currentQuoteState.unitCents * BigInt(qty))
            : 'Calculando…';

        if (totalDisplay) totalDisplay.textContent = displayPrice;
        if (submitPrice) submitPrice.textContent = displayPrice;

        const canSubmit = currentQuoteState.status === 'ready' && currentQuoteState.checkoutSupported === true;
        if (submitBtn) {
            submitBtn.disabled = !canSubmit;
            submitBtn.setAttribute?.('aria-disabled', canSubmit ? 'false' : 'true');
        }
    };

    qtyMinus?.addEventListener('click', () => {
        if (selectedQuantity > 1) {
            selectedQuantity -= 1;
            renderFooterState();
        }
    });

    qtyPlus?.addEventListener('click', () => {
        if (activeContext.kind === 'promotion') return;
        if (selectedQuantity < MAX_PRODUCT_QTY) {
            selectedQuantity += 1;
            renderFooterState();
        }
    });

    // Prevent submitting unsupported or unquoted configurations so storefront.js never adds an invalid line.
    formEl?.addEventListener?.('submit', (event) => {
        if (currentQuoteState.status !== 'ready' || !currentQuoteState.checkoutSupported) {
            event.preventDefault();
            event.stopImmediatePropagation?.();
            if (errorEl) {
                errorEl.textContent = currentQuoteState.message
                    || (currentQuoteState.status === 'pending'
                        ? 'Verificando precio con el servidor. Espera un instante.'
                        : 'Esta configuración no está disponible para compra online.');
            }
        }
    }, true);

    // Synchronize desired quantity strictly via storefront.js's own [data-cart-increase]/[data-cart-decrease] controls
    // so both newly added and edited items stay 100% consistent between in-memory `cart` and localStorage.
    let preSubmitSnapshot = null;
    dialog.addEventListener('submit', (event) => {
        if (event.defaultPrevented || activeContext.kind === 'promotion') {
            preSubmitSnapshot = null;
            return;
        }
        preSubmitSnapshot = {
            editingLineId: activeContext.editingLineId,
            desiredQty: selectedQuantity,
            beforeIds: new Set(readStoredCart().map((item) => item.lineId || item.variantUlid)),
        };
    }, true);

    dialog.addEventListener('close', () => {
        if (isSwitchingSize || dialog.open) return;
        cancelPendingPreview();

        if (!preSubmitSnapshot) return;
        const { editingLineId, desiredQty, beforeIds } = preSubmitSnapshot;
        preSubmitSnapshot = null;

        const currentCart = readStoredCart();
        const targetItem = editingLineId
            ? currentCart.find((item) => (item.lineId || item.variantUlid) === editingLineId)
            : [...currentCart].reverse().find((item) => !beforeIds.has(item.lineId || item.variantUlid));

        if (!targetItem) return;
        const currentQty = Number(targetItem.quantity) || 1;
        if (currentQty === desiredQty) return;

        const lineId = targetItem.lineId || targetItem.variantUlid;
        const delta = desiredQty - currentQty;
        const controlSelector = delta > 0
            ? `[data-cart-increase="${lineId}"]`
            : `[data-cart-decrease="${lineId}"]`;
        const stepBtn = doc.querySelector?.(controlSelector);
        if (stepBtn && typeof stepBtn.click === 'function') {
            const steps = Math.abs(delta);
            for (let i = 0; i < steps; i += 1) {
                stepBtn.click();
            }
        }
    });

    // Close modal when clicking outside the modal card on backdrop.
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close?.();
        }
    });

    const snapshotAddonValues = () => {
        if (!fieldsContainer) return null;
        const values = new Map();
        fieldsContainer.querySelectorAll?.('[data-pizza-option]')?.forEach((input) => {
            const key = `${input.dataset?.purpose || ''}:${input.dataset?.pizzaOption || ''}`;
            values.set(key, input.type === 'number' ? input.value : input.checked);
        });
        return values;
    };

    const restoreAddonValues = (snapshot) => {
        if (!snapshot || !fieldsContainer) return;
        fieldsContainer.querySelectorAll?.('[data-pizza-option]')?.forEach((input) => {
            if (input.disabled) return;
            const key = `${input.dataset?.purpose || ''}:${input.dataset?.pizzaOption || ''}`;
            if (!snapshot.has(key)) return;
            const val = snapshot.get(key);
            if (input.type === 'number') {
                input.value = String(val);
            } else {
                input.checked = Boolean(val);
            }
        });
    };

    const collectPayloadPizzas = () => {
        if (!fieldsContainer) return [];
        return [...(fieldsContainer.querySelectorAll?.('[data-online-pizza-slot]') || [])].map((slot) => {
            const sections = [...(slot.querySelectorAll?.('[data-pizza-flavor]') || [])]
                .map((select) => select.value)
                .filter(Boolean)
                .map((variant) => ({ variant }));
            const choices = [...(slot.querySelectorAll?.('[data-pizza-option]') || [])];
            return {
                ...(slot.dataset?.group ? { group: slot.dataset.group } : {}),
                sections,
                modifiers: choices
                    .filter((choice) => choice.dataset?.purpose === 'order_modifier')
                    .flatMap((choice) => Array.from(
                        { length: choice.type === 'number' ? Math.max(0, Math.min(3, Number(choice.value) || 0)) : Number(Boolean(choice.checked)) },
                        () => ({ option: choice.dataset.pizzaOption })
                    )),
                toppings: choices
                    .filter((choice) => choice.dataset?.purpose === 'topping_catalog' && choice.checked)
                    .map((choice) => choice.dataset.pizzaOption),
            };
        });
    };

    const buildPreviewPayload = () => {
        const pizzas = collectPayloadPizzas();
        if (!pizzas.length || pizzas.some((p) => !p.sections.length)) {
            return null;
        }
        return {
            ...(activeContext.kind === 'promotion' ? { promotion_variant: activeContext.variantUlid } : {}),
            pizzas,
        };
    };

    const applyQuoteResult = (signature, entry) => {
        currentQuoteState = {
            status: entry.status,
            signature,
            unitCents: entry.unitCents,
            unitPriceStr: entry.unitPriceStr,
            checkoutSupported: entry.checkoutSupported,
            message: entry.message || '',
        };
        if (errorEl) {
            errorEl.textContent = entry.message || '';
        }
        renderFooterState();
    };

    const requestLivePreviewPrice = ({ immediate = false } = {}) => {
        const payload = buildPreviewPayload();
        if (!payload) {
            cancelPendingPreview();
            currentQuoteState = {
                status: 'invalid',
                signature: '',
                unitCents: null,
                unitPriceStr: null,
                checkoutSupported: false,
                message: 'Selecciona el sabor principal para cotizar tu pizza.',
            };
            if (errorEl) errorEl.textContent = currentQuoteState.message;
            renderFooterState();
            return;
        }

        const signature = JSON.stringify(payload);

        // 1. Reuse verified server quote from session cache if identical payload was already quoted (zero duplicate POSTs).
        if (previewCache.has(signature)) {
            if (previewDebounceTimer !== null) {
                win.clearTimeout?.(previewDebounceTimer);
                previewDebounceTimer = null;
            }
            if (previewAbortController) {
                try { previewAbortController.abort(); } catch { /* ignore */ }
                previewAbortController = null;
                inFlightSignature = null;
            }
            previewRequestSeq += 1;
            applyQuoteResult(signature, previewCache.get(signature));
            return;
        }

        // 2. If the exact same payload is already in flight, do not send a duplicate request.
        if (inFlightSignature === signature) {
            return;
        }

        // 3. Cancel any pending debounce or stale in-flight request for an older payload.
        if (previewDebounceTimer !== null) {
            win.clearTimeout?.(previewDebounceTimer);
            previewDebounceTimer = null;
        }
        if (previewAbortController) {
            try { previewAbortController.abort(); } catch { /* ignore */ }
            previewAbortController = null;
            inFlightSignature = null;
        }

        // For an unmodified single-flavor base pizza without extras, show its catalog variant price while server verifies,
        // or show pending state until server responds; submit remains gated until backend confirms checkout_supported.
        const isPlainBasePizza = activeContext.kind === 'pizza'
            && payload.pizzas.length === 1
            && payload.pizzas[0].sections.length === 1
            && payload.pizzas[0].sections[0].variant === activeContext.variantUlid
            && payload.pizzas[0].modifiers.length === 0
            && payload.pizzas[0].toppings.length === 0;

        currentQuoteState = {
            status: 'pending',
            signature,
            unitCents: isPlainBasePizza ? parseMoneyCents(activeContext.baseUnitPrice) : currentQuoteState.unitCents,
            unitPriceStr: isPlainBasePizza ? activeContext.baseUnitPrice : currentQuoteState.unitPriceStr,
            checkoutSupported: false,
            message: '',
        };
        if (errorEl) errorEl.textContent = '';
        renderFooterState();

        const previewUrl = dialog.dataset?.previewUrl;
        if (!previewUrl || typeof win.fetch !== 'function') return;

        const executeFetch = async () => {
            previewDebounceTimer = null;
            const seq = ++previewRequestSeq;
            const controller = typeof win.AbortController === 'function' ? new win.AbortController() : null;
            previewAbortController = controller;
            inFlightSignature = signature;

            try {
                const csrf = doc.querySelector?.('meta[name="csrf-token"]')?.content || '';
                const res = await win.fetch(previewUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                    },
                    body: signature,
                    ...(controller ? { signal: controller.signal } : {}),
                });

                const data = await res.json().catch(() => ({}));
                // Guarantee an older response never overwrites a newer quote or a changed form state.
                if (seq !== previewRequestSeq) return;
                const latestPayload = buildPreviewPayload();
                if (!latestPayload || JSON.stringify(latestPayload) !== signature) return;

                if (!res.ok || !/^\d+(?:\.\d{1,2})?$/.test(String(data?.unit_price))) {
                    const errMsg = Object.values(data?.errors || {}).flat()[0]
                        || data?.message
                        || 'No se pudo calcular esta combinación.';
                    const invalidEntry = {
                        status: 'invalid',
                        unitCents: null,
                        unitPriceStr: null,
                        checkoutSupported: false,
                        message: errMsg,
                    };
                    applyQuoteResult(signature, invalidEntry);
                    return;
                }

                const unitCents = parseMoneyCents(data.unit_price);
                const supported = Boolean(data.checkout_supported);
                const entry = {
                    status: supported ? 'ready' : 'unsupported',
                    unitCents,
                    unitPriceStr: String(data.unit_price),
                    checkoutSupported: supported,
                    message: supported ? '' : 'Esta combinación excede el límite permitido para pedidos online.',
                };
                previewCache.set(signature, entry);
                applyQuoteResult(signature, entry);
            } catch (err) {
                if (err?.name === 'AbortError' || seq !== previewRequestSeq) return;
                currentQuoteState = {
                    status: 'invalid',
                    signature,
                    unitCents: null,
                    unitPriceStr: null,
                    checkoutSupported: false,
                    message: 'No se pudo verificar el precio con el servidor. Comprueba tu conexión.',
                };
                if (errorEl) errorEl.textContent = currentQuoteState.message;
                renderFooterState();
            } finally {
                if (inFlightSignature === signature) {
                    inFlightSignature = null;
                }
                if (previewAbortController === controller) {
                    previewAbortController = null;
                }
            }
        };

        if (immediate) {
            executeFetch();
        } else {
            previewDebounceTimer = win.setTimeout?.(executeFetch, 140);
        }
    };

    const sizePizzaIconSvg = (tier = 1) => {
        const rings = tier >= 3
            ? '<circle cx="16" cy="16" r="12.5" stroke="currentColor" stroke-width="1.8"/><circle cx="16" cy="16" r="9.2" stroke="currentColor" stroke-width="1.1" stroke-dasharray="2 2"/>'
            : tier === 2
                ? '<circle cx="16" cy="16" r="11" stroke="currentColor" stroke-width="1.8"/>'
                : '<path d="M16 4.5c4.6 0 8.7 1.8 11 4.6L16 27.5 5 9.1C7.3 6.3 11.4 4.5 16 4.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>';
        return `<svg class="pizza-size-icon" viewBox="0 0 32 32" width="26" height="26" fill="none" aria-hidden="true">${rings}<circle cx="14" cy="14" r="1.4" fill="currentColor"/><circle cx="18.5" cy="17" r="1.3" fill="currentColor"/><circle cx="15" cy="19.5" r="1.2" fill="currentColor"/></svg>`;
    };

    const renderSizeCards = () => {
        if (!sizesSection || !sizeCardsContainer) return;
        const canSwitchSize = activeContext.kind === 'pizza'
            && !activeContext.editingLineId
            && activeContext.variants.length > 0
            && Boolean(activeContext.card);

        if (!canSwitchSize) {
            sizesSection.hidden = true;
            sizeCardsContainer.innerHTML = '';
            return;
        }

        sizesSection.hidden = false;
        sizeCardsContainer.innerHTML = activeContext.variants.map((variant, idx) => {
            const isSelected = variant.ulid === activeContext.variantUlid;
            const priceFormatted = formatBsFixed(parseMoneyCents(variant.price));
            const statusClass = `status-${variant.status || 'untracked'}`;
            const statusText = variant.unavailable
                ? 'Sin stock'
                : (variant.status === 'limited' ? variant.status_label : 'Disponible');
            const tier = variant.size === 'familiar' ? 3 : (variant.size === 'mediana' ? 2 : (idx + 1));

            return `
                <button
                    type="button"
                    class="pizza-size-card${isSelected ? ' is-selected' : ''}${variant.unavailable ? ' is-unavailable' : ''}"
                    role="radio"
                    aria-checked="${isSelected ? 'true' : 'false'}"
                    data-config-size-ulid="${escapeText(variant.ulid)}"
                    ${variant.unavailable ? 'disabled' : ''}
                >
                    <span class="pizza-size-check" aria-hidden="true">✓</span>
                    <span class="pizza-size-card-lead">
                        ${sizePizzaIconSvg(tier)}
                        <span class="pizza-size-card-titles">
                            <strong class="pizza-size-name">${escapeText(variant.name)}</strong>
                            <small class="pizza-size-avail ${escapeText(statusClass)}">${escapeText(statusText)}</small>
                        </span>
                    </span>
                    <strong class="pizza-size-price">${escapeText(priceFormatted)}</strong>
                </button>
            `;
        }).join('');
    };

    // Single delegated listener on fieldsContainer: zero per-open duplicate listeners on dynamically rebuilt DOM.
    fieldsContainer?.addEventListener?.('change', (event) => {
        const target = event.target;
        if (!target) return;

        if (target.matches?.('input[type="checkbox"][data-pizza-option]')) {
            const row = target.closest?.('.pizza-mod-row');
            if (row) row.classList.toggle('is-active', Boolean(target.checked));
            requestLivePreviewPrice();
            return;
        }

        if (target.matches?.('input[type="number"][data-pizza-option]')) {
            const row = target.closest?.('.pizza-mod-row');
            const min = Number(target.min || 0);
            const max = Number(target.max || 3);
            const clamped = Math.max(min, Math.min(max, Number(target.value) || 0));
            target.value = String(clamped);
            if (row) {
                const out = row.querySelector?.('[data-inline-step-val]');
                const minus = row.querySelector?.('[data-inline-step="-1"]');
                const plus = row.querySelector?.('[data-inline-step="1"]');
                if (out) out.textContent = String(clamped);
                if (minus) minus.disabled = Boolean(target.disabled) || clamped <= min;
                if (plus) plus.disabled = Boolean(target.disabled) || clamped >= max;
                row.classList.toggle('is-active', clamped > 0);
            }
            requestLivePreviewPrice();
            return;
        }

        if (target.matches?.('select[data-pizza-flavor]')) {
            requestLivePreviewPrice();
        }
    });

    fieldsContainer?.addEventListener?.('click', (event) => {
        const stepBtn = event.target?.closest?.('[data-inline-step]');
        if (!stepBtn || stepBtn.disabled) return;
        const row = stepBtn.closest?.('.pizza-mod-row');
        const input = row?.querySelector?.('input[type="number"][data-pizza-option]');
        if (!input || input.disabled) return;

        const delta = Number(stepBtn.dataset.inlineStep) || 0;
        const min = Number(input.min || 0);
        const max = Number(input.max || 3);
        const current = Number(input.value) || 0;
        const next = Math.max(min, Math.min(max, current + delta));
        if (next === current) return;

        input.value = String(next);
        const out = row.querySelector?.('[data-inline-step-val]');
        const minus = row.querySelector?.('[data-inline-step="-1"]');
        const plus = row.querySelector?.('[data-inline-step="1"]');
        if (out) out.textContent = String(next);
        if (minus) minus.disabled = next <= min;
        if (plus) plus.disabled = next >= max;
        row.classList.toggle('is-active', next > 0);

        requestLivePreviewPrice();
    });

    sizeCardsContainer?.addEventListener('click', (event) => {
        const btn = event.target?.closest?.('[data-config-size-ulid]');
        if (!btn || btn.disabled) return;
        const nextUlid = btn.dataset.configSizeUlid;
        if (!nextUlid || nextUlid === activeContext.variantUlid || !activeContext.card) return;

        const targetRadio = activeContext.card.querySelector?.(`.variant-options input[type="radio"][value="${nextUlid}"]`);
        const addBtn = activeContext.card.querySelector?.('[data-add-product]');
        if (!targetRadio || targetRadio.disabled || !addBtn) return;

        preservedAddons = snapshotAddonValues();
        savedScrollTop = scrollArea?.scrollTop || 0;
        const keepQty = selectedQuantity;

        targetRadio.checked = true;
        targetRadio.dispatchEvent?.(new win.Event('change', { bubbles: true }));

        activeContext = extractContextFromCard(activeContext.card);
        selectedQuantity = keepQty;
        isSwitchingSize = true;

        // Close dialog briefly before triggering storefront.js's openPizzaConfiguration(), because storefront.js calls
        // dialog.showModal() unconditionally (which throws InvalidStateError if dialog.open is already true).
        // `isSwitchingSize` suppresses our own `close` handler so state and scroll position are preserved cleanly.
        cancelPendingPreview();
        if (dialog.open) {
            try { dialog.close(); } catch { /* ignore */ }
        }
        addBtn.click();
    });

    const enhanceSlotDom = (fieldset, slotIndex, totalSlots) => {
        if (!fieldset || fieldset.dataset.enhanced === 'true') return;
        fieldset.dataset.enhanced = 'true';
        fieldset.classList.add('pizza-slot-fieldset');

        const legend = fieldset.querySelector?.('legend');
        if (legend) {
            if (totalSlots <= 1) {
                legend.classList.add('sr-only');
            } else {
                legend.classList.add('pizza-slot-legend');
            }
        }

        const flavorSelects = [...(fieldset.querySelectorAll?.('select[data-pizza-flavor]') || [])];
        const flavorLabels = flavorSelects.map((sel) => sel.closest?.('label')).filter(Boolean);
        const optionInputs = [...(fieldset.querySelectorAll?.('input[data-pizza-option]') || [])];

        if (flavorLabels.length > 0) {
            const flavorsWrap = doc.createElement('div');
            flavorsWrap.className = 'pizza-flavors-block';

            const secondarySelects = flavorSelects.slice(1);
            const hasActiveFusion = secondarySelects.some((sel) => Boolean(sel.value));

            if (activeContext.kind === 'pizza' && flavorLabels.length === 1) {
                flavorsWrap.classList.add('sr-only');
                flavorLabels.forEach((lbl) => flavorsWrap.appendChild(lbl));
            } else if (activeContext.kind === 'pizza' && flavorLabels.length > 1) {
                flavorLabels[0].classList.add('sr-only');
                flavorsWrap.appendChild(flavorLabels[0]);

                const details = doc.createElement('details');
                details.className = 'pizza-fusion-details';
                if (hasActiveFusion) details.open = true;

                const summary = doc.createElement('summary');
                summary.className = 'pizza-fusion-summary';
                summary.innerHTML = '<span>Combinar con otros sabores <small>(mitad o cuartos, opcional)</small></span>';
                details.appendChild(summary);

                const grid = doc.createElement('div');
                grid.className = 'pizza-fusion-grid';
                flavorLabels.slice(1).forEach((lbl, idx) => {
                    lbl.classList.add('pizza-flavor-field');
                    const sel = lbl.querySelector('select');
                    const titleSpan = doc.createElement('span');
                    titleSpan.className = 'pizza-flavor-label';
                    titleSpan.textContent = `Sabor adicional ${idx + 2}`;
                    lbl.textContent = '';
                    lbl.appendChild(titleSpan);
                    if (sel) lbl.appendChild(sel);
                    grid.appendChild(lbl);
                });
                details.appendChild(grid);
                flavorsWrap.appendChild(details);
            } else {
                const head = doc.createElement('div');
                head.className = 'pizza-config-section-head';
                head.innerHTML = `<h3>Elige el sabor${totalSlots > 1 ? ` · Pizza ${slotIndex + 1}` : ''}</h3>`;
                flavorsWrap.appendChild(head);

                const primaryLbl = flavorLabels[0];
                primaryLbl.classList.add('pizza-flavor-field', 'is-primary');
                const primarySel = primaryLbl.querySelector('select');
                primaryLbl.textContent = '';
                const pSpan = doc.createElement('span');
                pSpan.className = 'pizza-flavor-label';
                pSpan.textContent = 'Sabor principal';
                primaryLbl.appendChild(pSpan);
                if (primarySel) primaryLbl.appendChild(primarySel);
                flavorsWrap.appendChild(primaryLbl);

                if (flavorLabels.length > 1) {
                    const details = doc.createElement('details');
                    details.className = 'pizza-fusion-details';
                    if (hasActiveFusion) details.open = true;
                    const summary = doc.createElement('summary');
                    summary.className = 'pizza-fusion-summary';
                    summary.innerHTML = '<span>Combinar sabores en esta pizza <small>(opcional)</small></span>';
                    details.appendChild(summary);
                    const grid = doc.createElement('div');
                    grid.className = 'pizza-fusion-grid';
                    flavorLabels.slice(1).forEach((lbl, idx) => {
                        lbl.classList.add('pizza-flavor-field');
                        const sel = lbl.querySelector('select');
                        lbl.textContent = '';
                        const sSpan = doc.createElement('span');
                        sSpan.className = 'pizza-flavor-label';
                        sSpan.textContent = `Sabor ${idx + 2}`;
                        lbl.appendChild(sSpan);
                        if (sel) lbl.appendChild(sel);
                        grid.appendChild(lbl);
                    });
                    details.appendChild(grid);
                    flavorsWrap.appendChild(details);
                }
            }

            fieldset.appendChild(flavorsWrap);
        }

        const simpleAdds = [];
        const quantityAdds = [];
        const removals = [];

        optionInputs.forEach((input) => {
            const label = input.closest?.('label');
            if (!label) return;
            const ulid = input.dataset?.pizzaOption || '';
            const modMeta = meta.modifiers?.[ulid] || null;
            const rawName = modMeta?.name || label.textContent?.trim() || 'Opción';
            const type = modMeta?.type || (input.type === 'number' ? 'add' : (rawName.toLowerCase().startsWith('sin ') ? 'remove' : 'add'));

            const item = { input, label, ulid, modMeta, rawName, type };
            if (type === 'remove') {
                removals.push(item);
            } else if (input.type === 'number') {
                quantityAdds.push(item);
            } else {
                simpleAdds.push(item);
            }
        });

        const buildModifierPriceText = (modMeta, type) => {
            if (type === 'remove') return 'Sin cargo';
            if (!modMeta) return '';
            const rawPrice = (modMeta.purpose === 'topping_catalog' && activeContext.sizeKey && modMeta.size_prices?.[activeContext.sizeKey])
                ? modMeta.size_prices[activeContext.sizeKey]
                : modMeta.price_delta;
            const cents = parseMoneyCents(rawPrice);
            return cents > 0n ? `+ ${formatBsFixed(cents)}` : 'Incluido';
        };

        const decorateCheckboxRow = (item) => {
            const { input, label, modMeta, rawName, type } = item;
            const isUnavailable = Boolean(modMeta && modMeta.available === false);
            const currentCount = input.checked ? 1 : 0;
            if (isUnavailable && currentCount === 0) {
                input.disabled = true;
            }

            label.className = `pizza-mod-row is-checkbox${input.checked ? ' is-active' : ''}${input.disabled ? ' is-disabled' : ''}`;
            label.textContent = '';

            const left = doc.createElement('span');
            left.className = 'pizza-mod-lead';
            input.classList.add('pizza-mod-checkbox-input');
            left.appendChild(input);

            const box = doc.createElement('span');
            box.className = 'pizza-mod-check-ui';
            box.setAttribute('aria-hidden', 'true');
            box.textContent = '✓';
            left.appendChild(box);

            const textWrap = doc.createElement('span');
            textWrap.className = 'pizza-mod-texts';
            const nameEl = doc.createElement('span');
            nameEl.className = 'pizza-mod-name';
            nameEl.textContent = rawName;
            textWrap.appendChild(nameEl);

            if (modMeta && modMeta.status && modMeta.status !== 'available') {
                const badge = doc.createElement('small');
                badge.className = `pizza-mod-avail status-${modMeta.status}`;
                badge.textContent = modMeta.status_label;
                textWrap.appendChild(badge);
            }
            left.appendChild(textWrap);

            const priceTag = doc.createElement('span');
            priceTag.className = 'pizza-mod-price';
            priceTag.textContent = buildModifierPriceText(modMeta, type);

            label.appendChild(left);
            label.appendChild(priceTag);

            return label;
        };

        const decorateNumberRow = (item) => {
            const { input, label, modMeta, rawName } = item;
            const isUnavailable = Boolean(modMeta && modMeta.available === false);
            const min = Number(input.min || 0);
            const max = Number(input.max || 3);
            const current = Math.max(min, Math.min(max, Number(input.value) || 0));
            input.value = String(current);
            if (isUnavailable && current === 0) {
                input.disabled = true;
            }

            const row = doc.createElement('div');
            row.className = `pizza-mod-row is-stepper${current > 0 ? ' is-active' : ''}${input.disabled ? ' is-disabled' : ''}`;

            const info = doc.createElement('div');
            info.className = 'pizza-mod-texts';
            const nameEl = doc.createElement('span');
            nameEl.className = 'pizza-mod-name';
            nameEl.textContent = rawName;
            info.appendChild(nameEl);

            const statusText = modMeta?.status_label || 'Disponible';
            const statusCode = modMeta?.status || 'available';
            if (statusCode !== 'available') {
                const badge = doc.createElement('small');
                badge.className = `pizza-mod-avail status-${statusCode}`;
                badge.textContent = statusText;
                info.appendChild(badge);
            }

            const controls = doc.createElement('div');
            controls.className = 'pizza-mod-right';

            const priceTag = doc.createElement('span');
            priceTag.className = 'pizza-mod-price';
            priceTag.textContent = buildModifierPriceText(modMeta, 'add');

            const stepper = doc.createElement('div');
            stepper.className = 'pizza-inline-stepper';

            const minusBtn = doc.createElement('button');
            minusBtn.type = 'button';
            minusBtn.className = 'pizza-inline-step-btn';
            minusBtn.dataset.inlineStep = '-1';
            minusBtn.disabled = Boolean(input.disabled) || current <= min;
            minusBtn.setAttribute('aria-label', `Quitar ${rawName}`);
            minusBtn.textContent = '−';

            const countOut = doc.createElement('span');
            countOut.className = 'pizza-inline-step-val';
            countOut.dataset.inlineStepVal = '';
            countOut.textContent = String(current);

            const plusBtn = doc.createElement('button');
            plusBtn.type = 'button';
            plusBtn.className = 'pizza-inline-step-btn';
            plusBtn.dataset.inlineStep = '1';
            plusBtn.disabled = Boolean(input.disabled) || current >= max;
            plusBtn.setAttribute('aria-label', `Agregar ${rawName}`);
            plusBtn.textContent = '+';

            label.className = 'sr-only';
            label.textContent = rawName;
            label.appendChild(input);

            stepper.appendChild(minusBtn);
            stepper.appendChild(countOut);
            stepper.appendChild(plusBtn);

            controls.appendChild(stepper);
            controls.appendChild(priceTag);

            row.appendChild(info);
            row.appendChild(controls);
            row.appendChild(label);

            return row;
        };

        if (simpleAdds.length > 0 || quantityAdds.length > 0) {
            const modifiersGrid = doc.createElement('div');
            modifiersGrid.className = `pizza-modifiers-columns${simpleAdds.length > 0 && quantityAdds.length > 0 ? ' has-two-cols' : ''}`;

            if (simpleAdds.length > 0) {
                const col = doc.createElement('section');
                col.className = 'pizza-mod-group';
                col.innerHTML = '<div class="pizza-config-section-head"><h3>Ingredientes adicionales</h3></div>';
                const list = doc.createElement('div');
                list.className = 'pizza-mod-list';
                simpleAdds.forEach((item) => list.appendChild(decorateCheckboxRow(item)));
                col.appendChild(list);
                modifiersGrid.appendChild(col);
            }

            if (quantityAdds.length > 0) {
                const col = doc.createElement('section');
                col.className = 'pizza-mod-group';
                col.innerHTML = '<div class="pizza-config-section-head"><h3>Extras <small>(opcionales)</small></h3></div>';
                const list = doc.createElement('div');
                list.className = 'pizza-mod-list';
                quantityAdds.forEach((item) => list.appendChild(decorateNumberRow(item)));
                col.appendChild(list);
                modifiersGrid.appendChild(col);
            }

            fieldset.appendChild(modifiersGrid);
        }

        if (removals.length > 0) {
            const remSection = doc.createElement('section');
            remSection.className = 'pizza-mod-group pizza-removals-group';
            remSection.innerHTML = '<div class="pizza-config-section-head"><h3>Quitar ingredientes <small>(opcional)</small></h3></div>';
            const list = doc.createElement('div');
            list.className = 'pizza-mod-list is-compact-grid';
            removals.forEach((item) => list.appendChild(decorateCheckboxRow(item)));
            remSection.appendChild(list);
            fieldset.appendChild(remSection);
        }
    };

    const hydrateConfiguratorModal = () => {
        if (titleEl) {
            titleEl.textContent = activeContext.productName || 'Configurar pedido';
        }
        if (descEl) {
            descEl.textContent = activeContext.description || '';
            descEl.hidden = !activeContext.description;
        }
        if (photoEl) {
            photoEl.onerror = function onPhotoErr() {
                if (this.hasAttribute?.('srcset')) {
                    this.removeAttribute('srcset');
                    this.src = activeContext.imageUrl || activeContext.fallbackSrc;
                } else {
                    this.onerror = null;
                    this.src = activeContext.fallbackSrc;
                }
            };
            if (activeContext.srcset) {
                photoEl.setAttribute('srcset', activeContext.srcset);
                photoEl.setAttribute('sizes', '(max-width: 767px) 100vw, 440px');
            } else {
                photoEl.removeAttribute?.('srcset');
                photoEl.removeAttribute?.('sizes');
            }
            photoEl.src = activeContext.imageUrl || activeContext.fallbackSrc;
            photoEl.alt = activeContext.productName || 'Pizza artesanal';
        }

        renderSizeCards();

        if (preservedAddons) {
            restoreAddonValues(preservedAddons);
            preservedAddons = null;
        }

        const slots = [...(fieldsContainer?.querySelectorAll?.('[data-online-pizza-slot]') || [])];
        slots.forEach((slot, idx) => enhanceSlotDom(slot, idx, slots.length));

        requestLivePreviewPrice({ immediate: true });

        if (isSwitchingSize) {
            isSwitchingSize = false;
            if (scrollArea) scrollArea.scrollTop = savedScrollTop;
        } else if (scrollArea) {
            scrollArea.scrollTop = 0;
        }
    };

    if (fieldsContainer && typeof win.MutationObserver === 'function') {
        const observer = new win.MutationObserver(() => {
            const unenhanced = fieldsContainer.querySelector?.('[data-online-pizza-slot]:not([data-enhanced="true"])');
            if (unenhanced) {
                hydrateConfiguratorModal();
            }
        });
        observer.observe(fieldsContainer, { childList: true });
    }

    if (errorEl && typeof win.MutationObserver === 'function') {
        const errObserver = new win.MutationObserver(() => {
            if (errorEl.textContent?.trim() && scrollArea) {
                errorEl.scrollIntoView?.({ block: 'nearest', behavior: 'smooth' });
            }
        });
        errObserver.observe(errorEl, { childList: true, characterData: true, subtree: true });
    }
}

export function initStorefrontCatalog(doc = document, win = window) {
    initPizzaConfiguratorUI(doc, win);

    const root = doc.querySelector('[data-storefront-catalog-root]');
    if (root?.dataset?.catalogUiReady === 'true') return;
    if (root?.dataset) {
        root.dataset.catalogUiReady = 'true';
    }

    const categoryBar = doc.querySelector('[data-category-bar]');

    const pauseAllVideos = (scope = doc) => {
        scope.querySelectorAll?.('video[data-carousel-video]')?.forEach((video) => {
            try { video.pause?.(); } catch { /* ignore media state errors */ }
        });
    };

    const syncSelectedVariantCard = (target) => {
        if (!target || target.type !== 'radio' || target.disabled || !target.closest?.('.commercial-variants')) return;
        const card = target.closest('[data-product-card]');
        if (!card) return;

        card.dataset.variantPicked = 'true';

        const priceNode = card.querySelector('[data-selected-price]');
        if (priceNode && target.dataset.price) {
            priceNode.textContent = target.dataset.price;
        }

        const availability = card.querySelector('[data-selected-availability]');
        if (availability) {
            availability.textContent = target.dataset.statusLabel || 'Disponibilidad por confirmar';
            availability.className = `availability-note status-${target.dataset.status || 'untracked'}`;
        }

        const fromBadge = card.querySelector('[data-price-from]');
        if (fromBadge) {
            fromBadge.hidden = true;
        }
    };

    if (!doc.__storefrontVariantListenersBound) {
        doc.__storefrontVariantListenersBound = true;
        doc.addEventListener('change', (event) => syncSelectedVariantCard(event.target));
        doc.addEventListener('click', (event) => {
            const pill = event.target?.closest?.('.commercial-variant-pill');
            if (!pill) return;
            const radio = pill.querySelector?.('input[type="radio"]');
            if (radio && !radio.disabled) {
                syncSelectedVariantCard(radio);
            }
        });
    }

    const carousel = doc.querySelector('[data-hero-carousel]');
    let setCarouselHomeVisible = () => {};

    if (carousel) {
        const slides = [...carousel.querySelectorAll('[data-carousel-slide]')];
        const dots = [...carousel.querySelectorAll('[data-carousel-dot]')];
        const prevBtn = carousel.querySelector('[data-carousel-prev]');
        const nextBtn = carousel.querySelector('[data-carousel-next]');
        const autoplayMs = Math.max(3000, Number(carousel.dataset.autoplayMs) || 6000);
        const reducedMotionQuery = win.matchMedia?.('(prefers-reduced-motion: reduce)');

        let activeIndex = 0;
        let timer = null;
        let pointerPaused = false;
        let focusPaused = false;
        let inViewport = true;
        let homeVisible = true;
        let touchStartX = null;

        const shouldPause = () => Boolean(
            slides.length <= 1
            || pointerPaused
            || focusPaused
            || !inViewport
            || !homeVisible
            || doc.hidden
            || reducedMotionQuery?.matches
        );

        const ensureActiveVideoLoaded = (video) => {
            if (!video) return;
            const deferredSrc = video.dataset?.videoSrc;
            if (deferredSrc && !video.getAttribute?.('src') && !video.src) {
                if (typeof video.setAttribute === 'function') {
                    video.setAttribute('src', deferredSrc);
                } else {
                    video.src = deferredSrc;
                }
                delete video.dataset.videoSrc;
                try { video.load?.(); } catch { /* ignore */ }
            }
        };

        const syncActiveMedia = () => {
            slides.forEach((slide, index) => {
                const video = slide.querySelector?.('video[data-carousel-video]');
                if (!video) return;
                if (index === activeIndex && !doc.hidden && inViewport && homeVisible && !reducedMotionQuery?.matches) {
                    ensureActiveVideoLoaded(video);
                    try { video.play?.()?.catch?.(() => {}); } catch { /* autoplay blocked */ }
                } else {
                    try { video.pause?.(); } catch { /* ignore */ }
                }
            });
        };

        const stopAutoplay = () => {
            if (timer !== null) {
                win.clearInterval(timer);
                timer = null;
            }
        };

        const syncPlayback = () => {
            stopAutoplay();
            syncActiveMedia();
            if (!shouldPause()) {
                timer = win.setInterval(() => goTo(activeIndex + 1), autoplayMs);
            }
        };

        const goTo = (nextIndex) => {
            if (!slides.length) return;
            activeIndex = ((nextIndex % slides.length) + slides.length) % slides.length;
            slides.forEach((slide, index) => {
                const active = index === activeIndex;
                slide.classList.toggle('is-active', active);
                if (active) slide.removeAttribute('aria-hidden');
                else slide.setAttribute('aria-hidden', 'true');
            });
            dots.forEach((dot, index) => {
                const active = index === activeIndex;
                dot.classList.toggle('is-active', active);
                dot.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            syncActiveMedia();
        };

        prevBtn?.addEventListener('click', () => { goTo(activeIndex - 1); syncPlayback(); });
        nextBtn?.addEventListener('click', () => { goTo(activeIndex + 1); syncPlayback(); });
        dots.forEach((dot, index) => {
            dot.addEventListener('click', () => { goTo(index); syncPlayback(); });
        });

        carousel.addEventListener('mouseenter', () => { pointerPaused = true; stopAutoplay(); });
        carousel.addEventListener('mouseleave', () => { pointerPaused = false; syncPlayback(); });
        carousel.addEventListener('focusin', () => { focusPaused = true; stopAutoplay(); });
        carousel.addEventListener('focusout', () => { focusPaused = false; syncPlayback(); });
        carousel.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowLeft') { event.preventDefault(); goTo(activeIndex - 1); syncPlayback(); }
            if (event.key === 'ArrowRight') { event.preventDefault(); goTo(activeIndex + 1); syncPlayback(); }
        });
        carousel.addEventListener('touchstart', (event) => {
            touchStartX = event.changedTouches?.[0]?.clientX ?? null;
        }, { passive: true });
        carousel.addEventListener('touchend', (event) => {
            if (touchStartX === null) return;
            const endX = event.changedTouches?.[0]?.clientX ?? touchStartX;
            const delta = endX - touchStartX;
            touchStartX = null;
            if (Math.abs(delta) >= 40) {
                goTo(delta > 0 ? activeIndex - 1 : activeIndex + 1);
                syncPlayback();
            }
        }, { passive: true });

        doc.addEventListener('visibilitychange', syncPlayback);
        reducedMotionQuery?.addEventListener?.('change', syncPlayback);

        if (typeof win.IntersectionObserver === 'function') {
            const observer = new win.IntersectionObserver((entries) => {
                inViewport = entries.some((entry) => entry.isIntersecting);
                syncPlayback();
            }, { threshold: 0.2 });
            observer.observe(carousel);
        }

        setCarouselHomeVisible = (visible) => {
            homeVisible = visible;
            if (!visible) pauseAllVideos(carousel);
            syncPlayback();
        };

        syncPlayback();
    }

    if (!root) return;

    const panels = new Map(
        [...root.querySelectorAll('[data-catalog-panel]')].map((panel) => [panel.dataset.catalogPanel, panel])
    );

    const resolveSlug = (rawHash) => {
        const cleaned = decodeURIComponent(String(rawHash ?? '').replace(/^#/, '').trim().toLowerCase());
        return panels.has(cleaned) ? cleaned : 'inicio';
    };

    const centerActiveNavPill = (activePill) => {
        if (!categoryBar || !activePill || typeof categoryBar.scrollTo !== 'function') return;
        const barRect = categoryBar.getBoundingClientRect?.();
        const pillRect = activePill.getBoundingClientRect?.();
        if (!barRect || !pillRect || !barRect.width) return;
        const offset = (pillRect.left - barRect.left) + categoryBar.scrollLeft - (barRect.width / 2) + (pillRect.width / 2);
        categoryBar.scrollTo({ left: Math.max(0, offset), behavior: 'smooth' });
    };

    const activateCategory = (slug, { scroll = false } = {}) => {
        const targetSlug = panels.has(slug) ? slug : 'inicio';
        panels.forEach((panel, panelSlug) => {
            panel.hidden = panelSlug !== targetSlug;
        });

        let activeNavPill = null;
        if (categoryBar) {
            categoryBar.querySelectorAll('[data-category-link]').forEach((link) => {
                const isMatch = link.dataset.categoryLink === targetSlug;
                link.classList.toggle('active', isMatch);
                if (isMatch) {
                    link.setAttribute('aria-current', 'location');
                    activeNavPill = link;
                } else {
                    link.removeAttribute('aria-current');
                }
            });
        }

        centerActiveNavPill(activeNavPill);
        setCarouselHomeVisible(targetSlug === 'inicio');

        if (scroll) {
            win.scrollTo?.({ top: 0, behavior: 'smooth' });
        }
    };

    doc.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target?.closest?.('[data-category-link]');
        if (!link) return;
        const slug = link.dataset.categoryLink;
        if (!slug || !panels.has(slug)) return;

        event.preventDefault();
        const nextHash = `#${slug}`;
        if (win.location.hash !== nextHash) {
            win.history?.pushState?.({ category: slug }, '', nextHash);
        }
        activateCategory(slug, { scroll: true });
    });

    const onUrlChange = () => activateCategory(resolveSlug(win.location.hash), { scroll: false });
    win.addEventListener('hashchange', onUrlChange);
    win.addEventListener('popstate', onUrlChange);

    activateCategory(resolveSlug(win.location.hash), { scroll: false });
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => initStorefrontCatalog(document, window), { once: true });
    } else {
        initStorefrontCatalog(document, window);
    }
}
