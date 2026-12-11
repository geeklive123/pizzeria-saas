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
        if (dialog.dataset) dialog.dataset.previewQuantity = String(qty);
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
            : (currentQuoteState.status === 'pending' || currentQuoteState.status === 'idle' ? 'Calculando…' : 'Precio no disponible');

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
            requestLivePreviewPrice();
        }
    });

    qtyPlus?.addEventListener('click', () => {
        if (activeContext.kind === 'promotion') return;
        if (selectedQuantity < MAX_PRODUCT_QTY) {
            selectedQuantity += 1;
            renderFooterState();
            requestLivePreviewPrice();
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
            quantity: activeContext.kind === 'promotion' ? 1 : selectedQuantity,
            cart: readStoredCart().filter((item) => !activeContext.editingLineId || (item.lineId || item.variantUlid) !== activeContext.editingLineId)
                .map((item) => ({ variant_ulid: item.variantUlid, quantity: item.quantity,
                    ...(item.configuration ? { configuration: item.configuration } : {}) })),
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
        if (!previewUrl || typeof win.fetch !== 'function') {
            applyQuoteResult(signature, { status: 'invalid', unitCents: null, unitPriceStr: null,
                checkoutSupported: false, message: 'No se pudo consultar el precio. Inténtalo nuevamente.' });
            return;
        }

        const executeFetch = async () => {
            previewDebounceTimer = null;
            const seq = ++previewRequestSeq;
            const controller = typeof win.AbortController === 'function' ? new win.AbortController() : null;
            previewAbortController = controller;
            inFlightSignature = signature;
            let timeoutId = null;

            try {
                const csrf = doc.querySelector?.('meta[name="csrf-token"]')?.content || '';
                const request = win.fetch(previewUrl, {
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
                const timeout = new Promise((_, reject) => {
                    timeoutId = win.setTimeout(() => reject(new Error('preview_timeout')), 15000);
                });
                const res = await Promise.race([request, timeout]);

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
                if (err?.message === 'preview_timeout') controller?.abort();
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
                if (timeoutId !== null) win.clearTimeout(timeoutId);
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
            const sizeKey = fieldset.dataset?.size || activeContext.sizeKey;
            const hasSizePrices = modMeta.purpose === 'topping_catalog' && Object.keys(modMeta.size_prices || {}).length > 0;
            const rawPrice = hasSizePrices ? modMeta.size_prices?.[sizeKey] : modMeta.price_delta;
            if (rawPrice === null || rawPrice === undefined || rawPrice === '') return 'Precio no disponible';
            const cents = parseMoneyCents(rawPrice);
            return cents > 0n ? `+ ${formatBsFixed(cents)}` : 'Precio no disponible';
        };

        const decorateCheckboxRow = (item) => {
            const { input, label, modMeta, rawName, type } = item;
            const isUnavailable = Boolean(modMeta && modMeta.available === false && input.dataset?.purpose !== 'topping_catalog');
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
            priceTag.textContent = input.dataset?.purpose === 'topping_catalog' && input.dataset.onlinePrice
                ? `+ ${formatBsFixed(parseMoneyCents(input.dataset.onlinePrice))}` : buildModifierPriceText(modMeta, type);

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

export function initCheckoutAndCartUI(doc = document, win = window) {
    if (!doc || doc.__storefrontCheckoutCartUiReady) return;
    doc.__storefrontCheckoutCartUiReady = true;

    const checkoutMetaNode = doc.querySelector?.('[data-checkout-catalog-meta]');
    const pizzaMetaNode = doc.querySelector?.('[data-pizza-configurator-meta]');
    const hasConfiguratorDialog = Boolean(doc.querySelector?.('[data-online-pizza-dialog]'));

    let checkoutMeta = { placeholder: '/images/product-placeholder.svg', variants: {}, products: {}, promotions: {}, modifiers: {} };
    if (checkoutMetaNode?.textContent) {
        try { checkoutMeta = { ...checkoutMeta, ...JSON.parse(checkoutMetaNode.textContent) }; } catch { /* ignore */ }
    }
    if (pizzaMetaNode?.textContent) {
        try {
            const pMeta = JSON.parse(pizzaMetaNode.textContent);
            if (pMeta.placeholder && !checkoutMeta.placeholder) checkoutMeta.placeholder = pMeta.placeholder;
            if (pMeta.modifiers) {
                checkoutMeta.modifiers = { ...pMeta.modifiers, ...checkoutMeta.modifiers };
            }
            if (pMeta.products) {
                for (const [pName, pEntry] of Object.entries(pMeta.products)) {
                    if (!checkoutMeta.products[pName]) {
                        checkoutMeta.products[pName] = {
                            product_name: pName,
                            type: 'pizza',
                            is_contain: false,
                            image_url: pEntry.image_url || pEntry.modal_url || checkoutMeta.placeholder,
                            srcset: pEntry.srcset || null,
                            fallback_url: pEntry.fallback_src || checkoutMeta.placeholder,
                            description: pEntry.description || '',
                        };
                    }
                    for (const v of pEntry.variants || []) {
                        if (!checkoutMeta.variants[v.ulid]) {
                            checkoutMeta.variants[v.ulid] = {
                                ...checkoutMeta.products[pName],
                                variant_name: v.name,
                                is_promotion: false,
                            };
                        }
                    }
                }
            }
        } catch { /* ignore */ }
    }

    // Supplement lookup from any [data-product-card] elements rendered on catalog pages
    doc.querySelectorAll?.('[data-product-card]')?.forEach((card) => {
        const pName = card.dataset?.productName?.trim();
        if (!pName) return;
        const img = card.querySelector?.('img');
        const isPromo = card.dataset?.configurable === 'promotion' || card.classList?.contains('promotion-card');
        const isContain = Boolean(card.querySelector?.('.commercial-product-media.is-contain')) || card.classList?.contains('is-vertical-drink');
        const desc = card.querySelector?.('.commercial-product-desc, .promotion-banner-desc')?.textContent?.trim() || '';
        const cardMeta = {
            product_name: pName,
            type: isPromo ? 'promotion' : (isContain ? 'beverage' : 'pizza'),
            is_contain: isContain,
            is_promotion: isPromo,
            image_url: img?.getAttribute?.('src') || checkoutMeta.placeholder,
            srcset: img?.getAttribute?.('srcset') || null,
            fallback_url: img?.dataset?.fallbackSrc || checkoutMeta.placeholder,
            description: desc,
        };
        if (!checkoutMeta.products[pName]) {
            checkoutMeta.products[pName] = cardMeta;
        }
        card.querySelectorAll?.('input[type="radio"][value], select[data-variant-select] option[value]')?.forEach((opt) => {
            const vUlid = opt.value;
            if (vUlid && !checkoutMeta.variants[vUlid]) {
                checkoutMeta.variants[vUlid] = {
                    ...cardMeta,
                    variant_name: opt.dataset?.name || opt.textContent?.trim() || '',
                };
            }
        });
    });

    const readStoredCart = () => {
        try {
            const raw = win.localStorage?.getItem(CART_STORAGE_KEY);
            const parsed = JSON.parse(raw ?? '[]');
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    };

    const trashIconSvg = () => `
        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M3 6h18"/>
            <path d="M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2"/>
            <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
            <path d="M10 11v6M14 11v6"/>
        </svg>`;

    const summarizePizzaSlot = (slot, { includeSize = false, fallbackProduct = '' } = {}) => {
        const flavorNames = (slot?.sections || [])
            .map((sec) => checkoutMeta.variants?.[sec?.variant]?.product_name || '')
            .filter(Boolean);
        const firstVariant = checkoutMeta.variants?.[slot?.sections?.[0]?.variant];
        const sizeLabel = firstVariant?.variant_name || '';

        const addList = [];
        const removeList = [];

        for (const topUlid of slot?.toppings || []) {
            const mod = checkoutMeta.modifiers?.[topUlid];
            if (mod?.name) addList.push(mod.name);
        }

        const modCounts = new Map();
        for (const entry of slot?.modifiers || []) {
            const optUlid = entry?.option;
            if (!optUlid) continue;
            modCounts.set(optUlid, (modCounts.get(optUlid) || 0) + 1);
        }
        for (const [optUlid, count] of modCounts.entries()) {
            const mod = checkoutMeta.modifiers?.[optUlid];
            const label = mod?.name || '';
            if (!label) continue;
            const formatted = count > 1 ? `${label} ×${count}` : label;
            if (mod?.type === 'remove' || label.toLowerCase().startsWith('sin ')) {
                removeList.push(formatted);
            } else {
                addList.push(formatted);
            }
        }

        const lines = [];
        if (includeSize) {
            const chosenFlavor = flavorNames.length > 0 ? flavorNames.join(' / ') : fallbackProduct;
            const head = `1 Pizza${sizeLabel ? ` ${sizeLabel}` : ''}${chosenFlavor ? ` (${chosenFlavor})` : ''}`;
            const suffixParts = [];
            if (addList.length > 0) suffixParts.push(`+ ${addList.join(', ')}`);
            if (removeList.length > 0) suffixParts.push(removeList.join(', '));
            lines.push(suffixParts.length > 0 ? `${head} · ${suffixParts.join(' · ')}` : head);
        } else {
            if (flavorNames.length > 1) {
                lines.push(`Combinada: ${flavorNames.join(' / ')}`);
            }
            if (addList.length > 0) {
                lines.push(`Extras: ${addList.join(', ')}`);
            }
            if (removeList.length > 0) {
                lines.push(`Indicaciones: ${removeList.join(', ')}`);
            }
        }
        return lines;
    };

    const describeCartItem = (item) => {
        const variantInfo = checkoutMeta.variants?.[item.variantUlid]
            || checkoutMeta.products?.[item.productName]
            || null;
        const promoInfo = checkoutMeta.promotions?.[item.variantUlid]
            || (variantInfo?.is_promotion ? variantInfo : null);
        const isPromotion = item.kind === 'promotion' || Boolean(promoInfo) || Boolean(variantInfo?.is_promotion);
        const isContain = Boolean(variantInfo?.is_contain) && !isPromotion;
        const placeholder = checkoutMeta.placeholder || '/images/product-placeholder.svg';
        const imageUrl = variantInfo?.image_url || placeholder;
        const fallbackUrl = variantInfo?.fallback_url || placeholder;
        const srcset = variantInfo?.srcset || '';

        const rawVariant = String(item.variantName || '').trim();
        const hideVariantChip = !rawVariant
            || (isPromotion && (
                rawVariant.toLowerCase() === String(item.productName || '').trim().toLowerCase()
                || ['promoción', 'promocion', 'única', 'unica', 'combo'].includes(rawVariant.toLowerCase())
            ));
        const variantChip = hideVariantChip ? '' : rawVariant;

        const details = [];
        const slots = item.configuration?.pizzas || [];
        if (isPromotion) {
            if (slots.length > 0) {
                slots.forEach((slot) => {
                    details.push(...summarizePizzaSlot(slot, { includeSize: true }));
                });
                if (promoInfo?.fixed_components?.length) {
                    details.push(`+ ${promoInfo.fixed_components.join(' + ')}`);
                }
            } else if (promoInfo?.summary) {
                details.push(promoInfo.summary);
            } else if (promoInfo?.description) {
                details.push(promoInfo.description);
            }
        } else if (slots.length > 0) {
            slots.forEach((slot) => {
                details.push(...summarizePizzaSlot(slot, { includeSize: false, fallbackProduct: item.productName }));
            });
        }

        return {
            isPromotion,
            isContain,
            imageUrl,
            fallbackUrl,
            srcset,
            placeholder,
            variantChip,
            details,
        };
    };

    const buildRichItemMarkup = (item, { compact = false } = {}) => {
        const lineId = item.lineId || item.variantUlid;
        const qty = Math.max(1, Number(item.quantity) || 1);
        const unitCents = parseMoneyCents(item.price);
        const lineTotalCents = unitCents * BigInt(qty);
        const info = describeCartItem(item);
        const srcsetAttr = info.srcset ? ` srcset="${escapeText(info.srcset)}" sizes="${compact ? '64px' : '92px'}"` : '';

        return `
            <article class="${compact ? 'cart-line is-rich-cart-line' : 'summary-line checkout-item-row'}" data-enhanced-line="true">
                <div class="checkout-item-media${info.isContain ? ' is-contain' : ''}">
                    <img
                        src="${escapeText(info.imageUrl)}"${srcsetAttr}
                        data-fallback="${escapeText(info.fallbackUrl)}"
                        data-placeholder="${escapeText(info.placeholder)}"
                        alt="${escapeText(item.productName)}"
                        loading="lazy"
                        decoding="async"
                    >
                </div>

                <div class="checkout-item-body">
                    <div class="checkout-item-heading">
                        ${info.isPromotion ? '<span class="checkout-promo-pill"><span class="promo-pill-full">PROMOCIÓN</span><span class="promo-pill-short">PROMO</span></span>' : ''}
                        <h3 class="checkout-item-name">${escapeText(item.productName)}</h3>
                        ${info.variantChip ? `<span class="checkout-variant-pill">${escapeText(info.variantChip)}</span>` : ''}
                        ${info.details.map((line) => `<p class="checkout-item-meta">${escapeText(line)}</p>`).join('')}
                        ${item.configuration && hasConfiguratorDialog ? `<button type="button" class="checkout-item-edit" data-cart-edit="${escapeText(lineId)}">Editar configuración</button>` : ''}
                    </div>

                    <div class="checkout-item-actions">
                        <div class="quantity-control checkout-qty-control" aria-label="Cantidad de ${escapeText(item.productName)}">
                            <button type="button" data-cart-decrease="${escapeText(lineId)}" aria-label="Disminuir cantidad">−</button>
                            <span>${qty}</span>
                            <button type="button" data-cart-increase="${escapeText(lineId)}" aria-label="Aumentar cantidad">+</button>
                        </div>

                        <div class="checkout-item-price-block">
                            <strong class="checkout-item-line-total">${escapeText(formatBsFixed(lineTotalCents))}</strong>
                            ${qty > 1 ? `<small class="checkout-item-unit-note">(${escapeText(formatBsFixed(unitCents))} c/u)</small>` : ''}
                        </div>

                        <button
                            class="remove-line checkout-item-delete"
                            type="button"
                            data-cart-remove="${escapeText(lineId)}"
                            aria-label="Eliminar ${escapeText(item.productName)}"
                            title="Eliminar producto"
                        >${trashIconSvg()}</button>
                    </div>
                </div>
            </article>`;
    };

    const bindImageFallbacks = (container) => {
        container?.querySelectorAll?.('img[data-placeholder]')?.forEach((img) => {
            if (img.dataset.errBound === 'true') return;
            img.dataset.errBound = 'true';
            img.onerror = function onThumbError() {
                if (this.hasAttribute?.('srcset')) {
                    this.removeAttribute('srcset');
                    if (this.dataset.fallback && this.src !== this.dataset.fallback) {
                        this.src = this.dataset.fallback;
                        return;
                    }
                }
                this.onerror = null;
                if (this.dataset.placeholder) {
                    this.src = this.dataset.placeholder;
                }
            };
        });
    };

    // 1. Enhance Cart Drawer (.js-cart-lines) across all storefront pages
    const drawerLines = doc.querySelector?.('.js-cart-lines');
    const syncDrawerLines = () => {
        if (!drawerLines) return;
        const rawUnenhanced = drawerLines.querySelector?.('article.cart-line:not([data-enhanced-line="true"])');
        if (!rawUnenhanced) return;
        const storedCart = readStoredCart();
        if (!storedCart.length) return;
        drawerLines.innerHTML = storedCart.map((item) => buildRichItemMarkup(item, { compact: true })).join('');
        bindImageFallbacks(drawerLines);
    };

    if (drawerLines && typeof win.MutationObserver === 'function') {
        const drawerObs = new win.MutationObserver(syncDrawerLines);
        drawerObs.observe(drawerLines, { childList: true });
    }
    syncDrawerLines();

    // 2. Enhance Checkout Page ([data-checkout-page]) if present
    const checkoutPage = doc.querySelector?.('[data-checkout-page]');
    const form = doc.querySelector?.('[data-checkout-form]');
    if (!checkoutPage || !form) return;

    const checkoutLines = checkoutPage.querySelector?.('.js-checkout-lines');
    const countTag = checkoutPage.querySelector?.('[data-checkout-count-tag]');
    const summaryCountLabel = checkoutPage.querySelector?.('[data-summary-count-label]');
    const clearCartBtn = checkoutPage.querySelector?.('[data-checkout-clear-cart]');
    const subtotalNode = checkoutPage.querySelector?.('.js-cart-total');
    const deliverySummaryNode = checkoutPage.querySelector?.('[data-delivery-summary]');
    const orderSummaryNode = checkoutPage.querySelector?.('[data-order-summary]');
    const submitBtn = checkoutPage.querySelector?.('[data-submit-order]');
    const reopenQrBtn = checkoutPage.querySelector?.('[data-online-qr-reopen]');
    const mobileBar = checkoutPage.querySelector?.('[data-checkout-mobile-bar]');
    const mobileTotal = checkoutPage.querySelector?.('[data-checkout-mobile-total]');
    const mobileSubmit = checkoutPage.querySelector?.('[data-checkout-mobile-submit]');
    const mobileSubmitLabel = checkoutPage.querySelector?.('[data-checkout-mobile-submit-label]');
    const mobileReopen = checkoutPage.querySelector?.('[data-checkout-mobile-reopen]');
    const notesInput = form.querySelector?.('textarea[name="notes"]');
    const notesCounter = checkoutPage.querySelector?.('[data-checkout-notes-count]');
    const changeAddressBtn = checkoutPage.querySelector?.('[data-delivery-change-btn]');
    const deliveryAddressInput = checkoutPage.querySelector?.('[data-delivery-address]');
    const costWarningNode = checkoutPage.querySelector?.('[data-delivery-cost-warning]');
    const deliveryStatusNode = checkoutPage.querySelector?.('[data-delivery-status]');
    const formErrorsNode = checkoutPage.querySelector?.('[data-form-errors]');
    const qrOverlay = doc.querySelector?.('[data-online-qr]');
    const paymentSuccessNode = checkoutPage.querySelector?.('[data-payment-success]');

    const normalizeDisplayMoney = (rawText, { withPrefix = true } = {}) => {
        const trimmed = String(rawText ?? '').trim();
        const match = trimmed.match(/^(?:Bs\.?\s*)?(\d+)(?:[.,](\d{1,2}))?$/);
        if (!match) return null;
        const decimals = (match[2] ?? '').padEnd(2, '0');
        return withPrefix ? `Bs ${match[1]}.${decimals}` : `${match[1]}.${decimals}`;
    };

    const syncSummaryFormatting = () => {
        if (subtotalNode) {
            const formattedSub = normalizeDisplayMoney(subtotalNode.textContent, { withPrefix: false });
            if (formattedSub && subtotalNode.textContent !== formattedSub) {
                subtotalNode.textContent = formattedSub;
            }
        }
        if (deliverySummaryNode) {
            const formattedDel = normalizeDisplayMoney(deliverySummaryNode.textContent, { withPrefix: true });
            if (formattedDel && deliverySummaryNode.textContent !== formattedDel) {
                deliverySummaryNode.textContent = formattedDel;
            }
        }
        if (orderSummaryNode) {
            const formattedOrd = normalizeDisplayMoney(orderSummaryNode.textContent, { withPrefix: true });
            if (formattedOrd && orderSummaryNode.textContent !== formattedOrd) {
                orderSummaryNode.textContent = formattedOrd;
            }
            if (mobileTotal) {
                mobileTotal.textContent = orderSummaryNode.textContent || 'Bs 0.00';
            }
        }
    };

    const syncCheckoutLines = () => {
        if (!checkoutLines) return;

        // Case A: Editable cart lines rendered by storefront.js (.summary-line without data-enhanced-line)
        const rawSummaryLine = checkoutLines.querySelector?.('article.summary-line:not([data-enhanced-line="true"])');
        if (rawSummaryLine) {
            const storedCart = readStoredCart();
            if (storedCart.length > 0) {
                const totalUnits = storedCart.reduce((acc, item) => acc + (Number(item.quantity) || 1), 0);
                checkoutLines.innerHTML = storedCart.map((item) => buildRichItemMarkup(item, { compact: false })).join('');
                bindImageFallbacks(checkoutLines);
                const unitWord = totalUnits === 1 ? 'producto' : 'productos';
                if (countTag) countTag.textContent = `(${totalUnits} ${unitWord})`;
                if (summaryCountLabel) summaryCountLabel.textContent = `(${totalUnits} ${unitWord})`;
                if (clearCartBtn) clearCartBtn.hidden = false;
                syncSummaryFormatting();
                return;
            }
        }

        // If already enhanced as rich editable items and no new raw lines arrived, do nothing.
        if (!rawSummaryLine && checkoutLines.querySelector?.('article[data-enhanced-line="true"]')) {
            return;
        }

        // Case B: Server-locked QR snapshot lines (direct <p> children rendered by checkQr())
        const rawSnapshotParagraphs = [...(checkoutLines.children || [])]
            .filter((el) => el.tagName === 'P' && el.dataset?.enhancedLine !== 'true');
        if (rawSnapshotParagraphs.length > 0) {
            rawSnapshotParagraphs.forEach((p) => {
                p.dataset.enhancedLine = 'true';
                p.classList.add('checkout-snapshot-row');
            });
            if (clearCartBtn) clearCartBtn.hidden = true;
            if (countTag) countTag.textContent = `(${rawSnapshotParagraphs.length} ${rawSnapshotParagraphs.length === 1 ? 'línea' : 'líneas'})`;
            if (summaryCountLabel) summaryCountLabel.textContent = '';
            syncSummaryFormatting();
            return;
        }

        // Case C: Empty cart
        if ((checkoutLines.children?.length || 0) === 0) {
            if (countTag) countTag.textContent = '(0 productos)';
            if (summaryCountLabel) summaryCountLabel.textContent = '';
            if (clearCartBtn) clearCartBtn.hidden = true;
            syncSummaryFormatting();
        }
    };

    if (checkoutLines && typeof win.MutationObserver === 'function') {
        const linesObs = new win.MutationObserver(syncCheckoutLines);
        linesObs.observe(checkoutLines, { childList: true });
    }
    syncCheckoutLines();

    if (typeof win.MutationObserver === 'function') {
        [subtotalNode, deliverySummaryNode, orderSummaryNode].filter(Boolean).forEach((node) => {
            const priceObs = new win.MutationObserver(syncSummaryFormatting);
            priceObs.observe(node, { childList: true, characterData: true, subtree: true });
        });
    }
    syncSummaryFormatting();

    // «Vaciar comanda» delegates strictly through storefront.js's own [data-cart-remove] controls
    clearCartBtn?.addEventListener?.('click', () => {
        if (submitBtn?.hidden) return;
        const removeButtons = [...(checkoutLines?.querySelectorAll?.('[data-cart-remove]') || [])];
        const ids = [...new Set(removeButtons.map((b) => b.dataset?.cartRemove).filter(Boolean))];
        for (const id of ids) {
            const btn = checkoutLines?.querySelector?.(`[data-cart-remove="${id}"]`)
                || doc.querySelector?.(`[data-cart-remove="${id}"]`);
            btn?.click?.();
        }
    });

    // Synchronize desktop [data-submit-order], [data-online-qr-reopen], and mobile sticky bar
    const syncSubmitButtons = () => {
        if (!submitBtn) return;
        const rawLabel = String(submitBtn.textContent ?? '').trim();
        if (rawLabel === 'Realizar pedido' || rawLabel === 'Preparar pedido') {
            submitBtn.textContent = 'Continuar al pago';
        }

        const effectiveLabel = String(submitBtn.textContent ?? '').trim();
        const isReadyLabel = effectiveLabel === 'Continuar al pago';

        if (mobileSubmit && mobileSubmitLabel) {
            mobileSubmit.hidden = Boolean(submitBtn.hidden);
            mobileSubmit.disabled = Boolean(submitBtn.disabled);
            mobileSubmit.dataset.cashUnavailable = submitBtn.dataset?.cashUnavailable || 'false';
            mobileSubmitLabel.textContent = isReadyLabel ? 'Continuar' : (effectiveLabel || 'Continuar');
        }

        if (mobileReopen && reopenQrBtn) {
            mobileReopen.hidden = Boolean(reopenQrBtn.hidden);
        }

        if (mobileBar) {
            const hideMobileBar = Boolean(paymentSuccessNode && !paymentSuccessNode.hidden)
                || Boolean(qrOverlay && !qrOverlay.hidden)
                || Boolean(form.hidden);
            mobileBar.hidden = hideMobileBar;
        }
    };

    if (typeof win.MutationObserver === 'function') {
        if (submitBtn) {
            const submitObs = new win.MutationObserver(syncSubmitButtons);
            submitObs.observe(submitBtn, { attributes: true, childList: true, characterData: true, subtree: true });
        }
        [reopenQrBtn, qrOverlay, paymentSuccessNode, form].filter(Boolean).forEach((el) => {
            const visObs = new win.MutationObserver(syncSubmitButtons);
            visObs.observe(el, { attributes: true, attributeFilter: ['hidden'] });
        });
    }
    syncSubmitButtons();

    mobileSubmit?.addEventListener?.('click', () => {
        if (!submitBtn || submitBtn.disabled || submitBtn.hidden) return;
        submitBtn.click();
    });

    mobileReopen?.addEventListener?.('click', () => {
        if (!reopenQrBtn || reopenQrBtn.hidden) return;
        reopenQrBtn.click();
    });

    // «Cambiar» button in delivery address box focuses & selects the address search field
    changeAddressBtn?.addEventListener?.('click', () => {
        if (!deliveryAddressInput) return;
        deliveryAddressInput.focus?.();
        deliveryAddressInput.select?.();
    });

    // Live character counter on Observaciones (notes)
    const syncNotesCounter = () => {
        if (!notesInput || !notesCounter) return;
        const max = Number(notesInput.getAttribute?.('maxlength')) || 1000;
        const len = String(notesInput.value ?? '').length;
        notesCounter.textContent = `${len}/${max}`;
    };
    notesInput?.addEventListener?.('input', syncNotesCounter);
    form.addEventListener?.('change', syncNotesCounter);
    syncNotesCounter();

    // Client-side inline validation & pending delivery quote gate (capture phase before storefront.js submit)
    const setFieldError = (fieldKey, message) => {
        const errNode = checkoutPage.querySelector?.(`[data-field-error="${fieldKey}"]`);
        const groupNode = checkoutPage.querySelector?.(`[data-field-group="${fieldKey}"]`);
        const control = groupNode?.querySelector?.('input, textarea');
        if (errNode) {
            errNode.textContent = message || '';
            errNode.hidden = !message;
        }
        if (groupNode) {
            groupNode.classList.toggle('has-error', Boolean(message));
        }
        if (control) {
            if (message) control.setAttribute?.('aria-invalid', 'true');
            else control.removeAttribute?.('aria-invalid');
        }
    };

    const clearAllFieldErrors = () => {
        ['customer_name', 'customer_phone', 'address', 'reference', 'delivery_quote'].forEach((k) => setFieldError(k, ''));
    };

    const validateSingleField = (name) => {
        const isDelivery = form.querySelector?.('input[name="fulfillment"]:checked')?.value === 'delivery';
        if (name === 'customer_name') {
            const val = String(form.elements?.namedItem?.('customer_name')?.value ?? '').trim();
            const msg = val ? '' : 'Indica tu nombre completo.';
            setFieldError('customer_name', msg);
            return !msg;
        }
        if (name === 'customer_phone') {
            const raw = String(form.elements?.namedItem?.('customer_phone')?.value ?? '').trim();
            const normalized = raw.replace(/[ ()-]/g, '');
            const msg = !raw
                ? 'Indica tu número de WhatsApp.'
                : (!/^\+?[0-9]{7,15}$/.test(normalized) ? 'Ingresa un número de WhatsApp válido (7 a 15 dígitos).' : '');
            setFieldError('customer_phone', msg);
            return !msg;
        }
        if (name === 'address') {
            if (!isDelivery) {
                setFieldError('address', '');
                return true;
            }
            const val = String(form.elements?.namedItem?.('address')?.value ?? '').trim();
            const msg = val ? '' : 'Busca tu dirección o selecciona tu ubicación en el mapa.';
            setFieldError('address', msg);
            return !msg;
        }
        if (name === 'reference') {
            if (!isDelivery) {
                setFieldError('reference', '');
                return true;
            }
            const val = String(form.elements?.namedItem?.('reference')?.value ?? '').trim();
            const msg = val ? '' : 'Indica una referencia para ubicar tu domicilio.';
            setFieldError('reference', msg);
            return !msg;
        }
        return true;
    };

    form.addEventListener?.('input', (event) => {
        const fieldName = event.target?.name;
        if (fieldName && ['customer_name', 'customer_phone', 'address', 'reference'].includes(fieldName)) {
            if (checkoutPage.querySelector?.(`[data-field-group="${fieldName}"].has-error`)) {
                validateSingleField(fieldName);
            }
        }
    });

    form.addEventListener?.('change', (event) => {
        if (event.target?.name === 'fulfillment') {
            setFieldError('address', '');
            setFieldError('reference', '');
            setFieldError('delivery_quote', '');
            if (formErrorsNode && formErrorsNode.dataset?.clientValidation === 'true') {
                formErrorsNode.textContent = '';
                formErrorsNode.hidden = true;
                delete formErrorsNode.dataset.clientValidation;
            }
        }
    });

    form.addEventListener?.('storefront:delivery-quote', (event) => {
        if (event.detail && ['free', 'paid'].includes(event.detail.coverage)) {
            setFieldError('delivery_quote', '');
            if (String(form.elements?.namedItem?.('address')?.value ?? '').trim()) {
                setFieldError('address', '');
            }
            if (formErrorsNode && formErrorsNode.dataset?.clientValidation === 'true') {
                const stillHasErrors = Boolean(checkoutPage.querySelector?.('.checkout-field-group.has-error'));
                if (!stillHasErrors) {
                    formErrorsNode.textContent = '';
                    formErrorsNode.hidden = true;
                    delete formErrorsNode.dataset.clientValidation;
                }
            }
        }
    });

    form.addEventListener?.('submit', (event) => {
        if (submitBtn?.disabled) return;
        syncNotesCounter();

        const storedCart = readStoredCart();
        if (storedCart.length === 0) return;

        const issues = [];
        let firstFocus = null;

        if (!validateSingleField('customer_name')) {
            issues.push('Indica tu nombre completo.');
            firstFocus ??= form.elements?.namedItem?.('customer_name');
        }
        if (!validateSingleField('customer_phone')) {
            issues.push(checkoutPage.querySelector?.('[data-field-error="customer_phone"]')?.textContent || 'Ingresa un WhatsApp válido.');
            firstFocus ??= form.elements?.namedItem?.('customer_phone');
        }

        const isDelivery = form.querySelector?.('input[name="fulfillment"]:checked')?.value === 'delivery';
        if (isDelivery) {
            if (!validateSingleField('address')) {
                issues.push('Indica tu dirección de entrega.');
                firstFocus ??= deliveryAddressInput;
            }
            if (!validateSingleField('reference')) {
                issues.push('Indica una referencia del domicilio.');
                firstFocus ??= form.elements?.namedItem?.('reference');
            }

            const outOfCoverage = Boolean(costWarningNode && !costWarningNode.hidden);
            const coverage = String(form.dataset?.deliveryQuoteCoverage ?? '');
            const statusText = String(deliveryStatusNode?.textContent ?? '');
            const isQuoting = statusText.toLowerCase().includes('calculando');

            if (outOfCoverage) {
                const msg = 'La dirección supera la zona de cobertura automática. Elige otro punto o cambia a Recoger en tienda.';
                setFieldError('delivery_quote', msg);
                issues.push(msg);
                firstFocus ??= deliveryAddressInput;
            } else if (isQuoting || !['free', 'paid'].includes(coverage)) {
                const msg = isQuoting
                    ? 'Esperando la cotización de delivery. Intenta nuevamente en un instante.'
                    : 'Selecciona tu ubicación exacta en el mapa para cotizar el delivery.';
                setFieldError('delivery_quote', msg);
                issues.push(msg);
                firstFocus ??= deliveryAddressInput;
            } else {
                setFieldError('delivery_quote', '');
            }
        } else {
            setFieldError('address', '');
            setFieldError('reference', '');
            setFieldError('delivery_quote', '');
        }

        if (issues.length > 0) {
            event.preventDefault();
            event.stopImmediatePropagation?.();
            if (formErrorsNode) {
                formErrorsNode.textContent = issues[0];
                formErrorsNode.hidden = false;
                formErrorsNode.dataset.clientValidation = 'true';
            }
            firstFocus?.focus?.();
            firstFocus?.scrollIntoView?.({ block: 'center', behavior: 'smooth' });
            return;
        }

        clearAllFieldErrors();
        if (formErrorsNode && formErrorsNode.dataset?.clientValidation === 'true') {
            formErrorsNode.textContent = '';
            formErrorsNode.hidden = true;
            delete formErrorsNode.dataset.clientValidation;
        }
    }, true);
}

export function initQrAndConfirmationUI(doc = document, win = window) {
    if (!doc || doc.__storefrontQrUiReady) return;
    doc.__storefrontQrUiReady = true;

    const formatConfirmedMode = (raw) => {
        const cleaned = String(raw ?? '').replace(/^(?:Modalidad|Entrega)\s*:\s*/i, '').trim();
        if (!cleaned) return '—';
        if (/recojo|recoger|local|tienda/i.test(cleaned)) return 'Recoger en tienda';
        if (/delivery/i.test(cleaned)) return 'Delivery';
        return cleaned;
    };

    const formatConfirmedOrder = (raw) => {
        const cleaned = String(raw ?? '').replace(/^Pedido\s+/i, '').trim();
        if (!cleaned) return '—';
        return cleaned.replace(/^#/, '');
    };

    const formatConfirmedAmount = (raw) => {
        const cleaned = String(raw ?? '').replace(/^Importe pagado\s*:\s*/i, '').trim();
        const match = cleaned.match(/^(?:Bs\.?\s*)?(\d+)(?:[.,](\d{1,2}))?$/);
        if (!match) return cleaned || '—';
        return `Bs ${match[1]}.${(match[2] ?? '').padEnd(2, '0')}`;
    };

    const createConfirmedWhatsappLoader = (endpointUrl, whatsappBtn, readKey) => {
        let fetchedKey = null;
        return () => {
            if (!whatsappBtn || !endpointUrl || typeof win.fetch !== 'function') return;
            const key = readKey();
            if (!key || typeof key !== 'string') {
                whatsappBtn.hidden = true;
                whatsappBtn.removeAttribute?.('href');
                return;
            }
            if (fetchedKey === key) return;
            fetchedKey = key;

            const csrf = doc.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content')
                || doc.querySelector?.('meta[name="csrf-token"]')?.content
                || '';

            win.fetch(endpointUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({ idempotency_key: key }),
            })
                .then((res) => (res.ok ? res.json() : null))
                .then((payload) => {
                    const url = payload?.available === true && typeof payload.whatsapp_url === 'string'
                        ? payload.whatsapp_url
                        : '';
                    if (url.startsWith('https://wa.me/')) {
                        whatsappBtn.setAttribute?.('href', url);
                        if ('href' in whatsappBtn) whatsappBtn.href = url;
                        whatsappBtn.hidden = false;
                    } else {
                        whatsappBtn.hidden = true;
                        whatsappBtn.removeAttribute?.('href');
                    }
                })
                .catch(() => {
                    fetchedKey = null;
                    whatsappBtn.hidden = true;
                });
        };
    };

    const readActiveConfirmationKey = () => {
        try {
            const sessionKey = win.sessionStorage?.getItem?.('masa-y-mana-confirmation-key');
            if (sessionKey) return sessionKey;
        } catch { /* ignore */ }
        try {
            const rawPrep = win.localStorage?.getItem?.('masa-y-mana-delivery-preparation-v1');
            if (rawPrep) {
                const parsed = JSON.parse(rawPrep);
                if (typeof parsed?.key === 'string' && parsed.key) return parsed.key;
            }
        } catch { /* ignore */ }
        return '';
    };

    // 1. Confirmation page ([data-final-confirmation]) — Estado 03 exclusively after server verification
    const finalPage = doc.querySelector?.('[data-final-confirmation]');
    if (finalPage) {
        const finalStatus = finalPage.querySelector?.('[data-final-status]');
        const finalOrder = finalPage.querySelector?.('[data-final-order]');
        const finalAmount = finalPage.querySelector?.('[data-final-amount]');
        const finalMode = finalPage.querySelector?.('[data-final-mode]');
        const verifyingView = finalPage.querySelector?.('[data-final-verifying-view]');
        const confirmedView = finalPage.querySelector?.('[data-final-confirmed-view]');
        const errorView = finalPage.querySelector?.('[data-final-error-view]');
        const errorMsgNode = finalPage.querySelector?.('[data-final-error-message]');
        const cleanOrderNode = finalPage.querySelector?.('[data-final-order-clean]');
        const cleanAmountNode = finalPage.querySelector?.('[data-final-amount-clean]');
        const cleanModeNode = finalPage.querySelector?.('[data-final-mode-clean]');
        const finalWhatsappBtn = finalPage.querySelector?.('[data-confirmed-whatsapp-btn]');
        const loadFinalWhatsapp = createConfirmedWhatsappLoader(
            finalPage.dataset?.whatsappUrl || finalPage.getAttribute?.('data-whatsapp-url') || '',
            finalWhatsappBtn,
            readActiveConfirmationKey,
        );

        const syncFinalConfirmationState = () => {
            const statusText = String(finalStatus?.textContent ?? '').trim();
            const orderText = String(finalOrder?.textContent ?? '').trim();

            if (statusText === 'Pago confirmado y pedido recibido.' && orderText !== '') {
                if (cleanOrderNode) cleanOrderNode.textContent = formatConfirmedOrder(orderText);
                if (cleanAmountNode) cleanAmountNode.textContent = formatConfirmedAmount(finalAmount?.textContent);
                if (cleanModeNode) cleanModeNode.textContent = formatConfirmedMode(finalMode?.textContent);
                if (finalPage.dataset) finalPage.dataset.confirmationState = 'confirmed';
                if (verifyingView) verifyingView.hidden = true;
                if (errorView) errorView.hidden = true;
                if (confirmedView) confirmedView.hidden = false;
                loadFinalWhatsapp();
                return;
            }

            if (finalWhatsappBtn) finalWhatsappBtn.hidden = true;

            const isError = /no encontramos|no pudimos verificar/i.test(statusText);
            if (isError) {
                if (errorMsgNode) errorMsgNode.textContent = statusText;
                if (finalPage.dataset) finalPage.dataset.confirmationState = 'error';
                if (verifyingView) verifyingView.hidden = true;
                if (confirmedView) confirmedView.hidden = true;
                if (errorView) errorView.hidden = false;
                return;
            }

            if (finalPage.dataset) finalPage.dataset.confirmationState = 'verifying';
            if (verifyingView) verifyingView.hidden = false;
            if (confirmedView) confirmedView.hidden = true;
            if (errorView) errorView.hidden = true;
        };

        if (typeof win.MutationObserver === 'function') {
            [finalStatus, finalOrder, finalAmount, finalMode].filter(Boolean).forEach((el) => {
                const obs = new win.MutationObserver(syncFinalConfirmationState);
                obs.observe(el, { childList: true, characterData: true, subtree: true });
            });
        }
        syncFinalConfirmationState();
    }

    // 2. Inline Checkout Payment Success fallback ([data-payment-success])
    const paymentSuccess = doc.querySelector?.('[data-payment-success]');
    if (paymentSuccess) {
        const payOrder = paymentSuccess.querySelector?.('[data-payment-order]');
        const payAmount = paymentSuccess.querySelector?.('[data-payment-amount]');
        const payMode = paymentSuccess.querySelector?.('[data-payment-fulfillment]');
        const outOrder = paymentSuccess.querySelector?.('[data-confirmed-order-val]');
        const outAmount = paymentSuccess.querySelector?.('[data-confirmed-amount-val]');
        const outMode = paymentSuccess.querySelector?.('[data-confirmed-mode-val]');
        const inlineWhatsappBtn = paymentSuccess.querySelector?.('[data-confirmed-whatsapp-btn]');
        const loadInlineWhatsapp = createConfirmedWhatsappLoader(
            paymentSuccess.dataset?.whatsappUrl || paymentSuccess.getAttribute?.('data-whatsapp-url') || '',
            inlineWhatsappBtn,
            readActiveConfirmationKey,
        );

        const syncInlineSuccess = () => {
            const nextOrder = formatConfirmedOrder(payOrder?.textContent);
            const nextAmount = formatConfirmedAmount(payAmount?.textContent);
            const nextMode = formatConfirmedMode(payMode?.textContent);
            if (outOrder && outOrder.textContent !== nextOrder) outOrder.textContent = nextOrder;
            if (outAmount && outAmount.textContent !== nextAmount) outAmount.textContent = nextAmount;
            if (outMode && outMode.textContent !== nextMode) outMode.textContent = nextMode;
            if (!paymentSuccess.hidden && nextOrder !== '—') {
                loadInlineWhatsapp();
            } else if (inlineWhatsappBtn) {
                inlineWhatsappBtn.hidden = true;
            }
        };

        if (typeof win.MutationObserver === 'function') {
            [payOrder, payAmount, payMode].filter(Boolean).forEach((el) => {
                const obs = new win.MutationObserver(syncInlineSuccess);
                obs.observe(el, { childList: true, characterData: true, subtree: true });
            });
            const visObs = new win.MutationObserver(syncInlineSuccess);
            visObs.observe(paymentSuccess, { attributes: true, attributeFilter: ['hidden'] });
        }
        syncInlineSuccess();
    }

    // 3. Multi-Stage QR Payment Modal ([data-online-qr]) — Estado 01, Estado 02 & Incident States
    const qrOverlay = doc.querySelector?.('[data-online-qr]');
    if (!qrOverlay) return;

    const qrImage = qrOverlay.querySelector?.('[data-online-qr-image]');
    const qrStatus = qrOverlay.querySelector?.('[data-online-qr-status]');
    const qrTime = qrOverlay.querySelector?.('[data-online-qr-time]');
    const qrOrder = qrOverlay.querySelector?.('[data-online-qr-order]');
    const qrAmount = qrOverlay.querySelector?.('[data-online-qr-amount]');
    const qrCheck = qrOverlay.querySelector?.('[data-online-qr-check]');
    const qrClose = qrOverlay.querySelector?.('[data-online-qr-close]');
    const qrReopen = doc.querySelector?.('[data-online-qr-reopen]');

    const orderRow = qrOverlay.querySelector?.('[data-qr-order-row]');
    const orderNumNode = qrOverlay.querySelector?.('[data-qr-order-number]');
    const copyOrderBtn = qrOverlay.querySelector?.('[data-qr-copy-order]');
    const recoveredChip = qrOverlay.querySelector?.('[data-qr-recovered-chip]');
    const switchVerifyBtn = qrOverlay.querySelector?.('[data-qr-switch-verifying]');
    const secondaryCloseBtn = qrOverlay.querySelector?.('[data-qr-secondary-close]');
    const backToCodeBtn = qrOverlay.querySelector?.('[data-qr-back-to-code]');

    const verifyTitleNode = qrOverlay.querySelector?.('[data-qr-verify-title]');
    const verifyLeadNode = qrOverlay.querySelector?.('[data-qr-verify-lead]');
    const stepOrderLabel = qrOverlay.querySelector?.('[data-qr-step-order-label]');
    const stepActiveTitle = qrOverlay.querySelector?.('[data-qr-step-active-title]');
    const stepActiveDesc = qrOverlay.querySelector?.('[data-qr-step-active-desc]');

    const incidentTitleNode = qrOverlay.querySelector?.('[data-qr-incident-title]');
    const incidentLeadNode = qrOverlay.querySelector?.('[data-qr-incident-lead]');
    const incidentOrderLabel = qrOverlay.querySelector?.('[data-qr-incident-order-label]');
    const incidentStepTitle = qrOverlay.querySelector?.('[data-qr-incident-step-title]');
    const incidentStepDesc = qrOverlay.querySelector?.('[data-qr-incident-step-desc]');

    let manualVerifyView = false;
    let recoveredSessionFlag = false;

    const extractOrderNumber = () => {
        const raw = String(qrOrder?.textContent ?? '').trim();
        if (!raw) return '';
        const head = raw.split(' - ')[0].trim();
        return head.replace(/^#/, '');
    };

    const syncQrModalStage = () => {
        const statusText = String(qrStatus?.textContent ?? '').trim();
        const timeText = String(qrTime?.textContent ?? '').trim();
        const hasQrImage = Boolean(qrImage && !qrImage.hidden && qrImage.getAttribute?.('src'));
        const isCheckInFlight = Boolean(qrCheck && !qrCheck.hidden && qrCheck.disabled && !(Number(qrCheck.dataset?.retryUntil || 0) > Date.now()));
        const orderCode = extractOrderNumber();

        // Normalize Bs XX.XX display on [data-online-qr-amount] without altering numeric value
        if (qrAmount) {
            const rawAmt = String(qrAmount.textContent ?? '').trim();
            const m = rawAmt.match(/^Bs\s+(\d+)(?:[.,](\d{1,2}))?$/);
            if (m) {
                const formatted = `Bs ${m[1]}.${(m[2] ?? '').padEnd(2, '0')}`;
                if (qrAmount.textContent !== formatted) qrAmount.textContent = formatted;
            }
        }

        // Order number synchronization across stages (hidden when not yet provided by backend)
        if (orderRow) orderRow.hidden = !orderCode;
        if (orderNumNode && orderNumNode.textContent !== orderCode) orderNumNode.textContent = orderCode;
        const stepOrderText = orderCode ? `N.° ${orderCode}` : 'Registrado en el sistema';
        if (stepOrderLabel && stepOrderLabel.textContent !== stepOrderText) stepOrderLabel.textContent = stepOrderText;
        if (incidentOrderLabel && incidentOrderLabel.textContent !== stepOrderText) incidentOrderLabel.textContent = stepOrderText;

        if (/consultando el pago anterior|hay un pago anterior pendiente/i.test(statusText)) {
            recoveredSessionFlag = true;
        }
        if (statusText === 'Generando tu QR') {
            manualVerifyView = false;
            recoveredSessionFlag = false;
        }
        if (recoveredChip) {
            recoveredChip.hidden = !(recoveredSessionFlag && hasQrImage);
        }

        let stage = 'verifying';

        if (statusText === 'Generando tu QR') {
            stage = 'generating';
            if (verifyTitleNode) verifyTitleNode.textContent = 'Generando tu código QR';
            if (verifyLeadNode) verifyLeadNode.textContent = 'Estamos preparando tu código QR con la entidad bancaria.';
            if (stepActiveTitle) stepActiveTitle.textContent = 'Generando código QR';
            if (stepActiveDesc) stepActiveDesc.textContent = 'Reservando tu pedido y solicitando el QR bancario.';
        } else if (timeText === 'QR vencido' || /qr vencido/i.test(statusText)) {
            stage = 'expired';
            if (incidentTitleNode) incidentTitleNode.textContent = 'Código QR vencido';
            if (incidentLeadNode) incidentLeadNode.textContent = 'La vigencia de este código QR finalizó, pero el vencimiento no confirma su cancelación.';
            if (incidentStepTitle) incidentStepTitle.textContent = 'Verificación obligatoria';
            if (incidentStepDesc) incidentStepDesc.textContent = 'Consulta el estado del pago antes de continuar.';
        } else if (/consultando el pago anterior/i.test(statusText) || (isCheckInFlight && !hasQrImage)) {
            stage = 'verifying';
            if (verifyTitleNode) verifyTitleNode.textContent = 'Verificando tu pago';
            if (verifyLeadNode) verifyLeadNode.textContent = 'Estamos verificando tu pago con el banco.';
            if (stepActiveTitle) stepActiveTitle.textContent = 'Verificando el pago';
            if (stepActiveDesc) stepActiveDesc.textContent = 'Consultando confirmación con la entidad bancaria.';
        } else if (!hasQrImage && /no pudimos comprobar|demasiadas consultas|no se pudo consultar|error temporal recuperable|no se pudo confirmar la emisi/i.test(statusText)) {
            stage = 'comm_error';
            if (incidentTitleNode) incidentTitleNode.textContent = 'Problema temporal de comunicación';
            if (incidentLeadNode) incidentLeadNode.textContent = 'No pudimos comunicarnos temporalmente para verificar el estado. Esto no significa un pago rechazado.';
            if (incidentStepTitle) incidentStepTitle.textContent = 'Reintento de consulta disponible';
            if (incidentStepDesc) incidentStepDesc.textContent = 'Comprueba tu conexión y verifica el estado del pago.';
        } else if (!hasQrImage && /requiere revisi|pendiente de revisi|verificar la autorizaci|cambi|generaste un qr antes/i.test(statusText)) {
            stage = 'review';
            if (incidentTitleNode) incidentTitleNode.textContent = 'Pago en revisión bancaria';
            if (incidentLeadNode) incidentLeadNode.textContent = 'Esta operación requiere revisión para proteger tu pago y evitar cobros duplicados.';
            if (incidentStepTitle) incidentStepTitle.textContent = 'Pago en revisión bancaria';
            if (incidentStepDesc) incidentStepDesc.textContent = 'Consulta el estado o contacta al restaurante indicando tu pedido.';
        } else if (hasQrImage) {
            if (manualVerifyView) {
                stage = 'verifying';
                if (verifyTitleNode) verifyTitleNode.textContent = 'Verificando tu pago';
                if (verifyLeadNode) verifyLeadNode.textContent = 'Estamos verificando tu pago con el banco.';
                if (stepActiveTitle) stepActiveTitle.textContent = 'Verificando el pago';
                if (stepActiveDesc) stepActiveDesc.textContent = 'Esperando la confirmación automática del banco.';
            } else {
                stage = 'qr';
            }
        } else {
            stage = 'verifying';
            if (verifyTitleNode) verifyTitleNode.textContent = 'Verificando tu pago';
            if (verifyLeadNode) verifyLeadNode.textContent = 'Estamos verificando tu pago con el banco.';
            if (stepActiveTitle) stepActiveTitle.textContent = 'Verificando el pago';
            if (stepActiveDesc) stepActiveDesc.textContent = 'Consultando confirmación con la entidad bancaria.';
        }

        if (backToCodeBtn) {
            backToCodeBtn.hidden = !(stage === 'verifying' && hasQrImage);
        }

        const cssStage = stage === 'generating'
            ? 'verifying'
            : (['review', 'expired', 'comm_error'].includes(stage) ? 'incident' : stage);

        if (qrOverlay.dataset && qrOverlay.dataset.qrStage !== cssStage) {
            qrOverlay.dataset.qrStage = cssStage;
        }
        if (qrOverlay.dataset && qrOverlay.dataset.qrSubstage !== stage) {
            qrOverlay.dataset.qrSubstage = stage;
        }
    };

    switchVerifyBtn?.addEventListener?.('click', () => {
        manualVerifyView = true;
        syncQrModalStage();
    });

    backToCodeBtn?.addEventListener?.('click', () => {
        manualVerifyView = false;
        syncQrModalStage();
    });

    secondaryCloseBtn?.addEventListener?.('click', () => {
        qrClose?.click?.();
    });

    qrReopen?.addEventListener?.('click', () => {
        manualVerifyView = false;
        syncQrModalStage();
    });

    copyOrderBtn?.addEventListener?.('click', () => {
        const code = extractOrderNumber();
        if (!code) return;
        try {
            win.navigator?.clipboard?.writeText?.(code);
            copyOrderBtn.classList?.add('is-copied');
            win.setTimeout?.(() => copyOrderBtn.classList?.remove('is-copied'), 1400);
        } catch { /* ignore clipboard permission limitations */ }
    });

    if (typeof win.MutationObserver === 'function') {
        [qrImage, qrCheck].filter(Boolean).forEach((el) => {
            const attrObs = new win.MutationObserver(syncQrModalStage);
            attrObs.observe(el, { attributes: true, attributeFilter: ['hidden', 'src', 'disabled', 'data-retry-until'] });
        });
        [qrStatus, qrTime, qrOrder, qrAmount].filter(Boolean).forEach((el) => {
            const textObs = new win.MutationObserver(syncQrModalStage);
            textObs.observe(el, { childList: true, characterData: true, subtree: true });
        });
        const overlayObs = new win.MutationObserver(syncQrModalStage);
        overlayObs.observe(qrOverlay, { attributes: true, attributeFilter: ['hidden'] });
    }
    syncQrModalStage();
}

export function initStorefrontCatalog(doc = document, win = window) {
    initPizzaConfiguratorUI(doc, win);
    initCheckoutAndCartUI(doc, win);
    initQrAndConfirmationUI(doc, win);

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
