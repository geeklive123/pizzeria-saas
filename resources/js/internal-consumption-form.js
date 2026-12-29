const DRAFT_STORAGE_KEY = 'pizzeria-internal-consumption-draft-v1';

const parseMilliunits = (raw) => {
    const normalized = String(raw ?? '0').trim().replace(',', '.');
    const match = /^(-?\d+)(?:\.(\d+))?$/.exec(normalized);
    if (!match) return 0n;
    const sign = match[1].startsWith('-') ? -1n : 1n;
    const whole = BigInt(match[1].replace('-', ''));
    const frac = BigInt((match[2] || '').padEnd(3, '0').slice(0, 3));
    return sign * (whole * 1000n + frac);
};

const formatQuantityDisplay = (raw) => {
    const milli = parseMilliunits(raw);
    const negative = milli < 0n;
    const abs = negative ? -milli : milli;
    const whole = (abs / 1000n).toString();
    const frac = (abs % 1000n).toString().padStart(3, '0').replace(/0+$/, '');
    const prefix = negative ? '-' : '';
    return frac ? `${prefix}${whole},${frac}` : `${prefix}${whole}`;
};

const escapeSelectorValue = (val, win) => {
    if (win?.CSS && typeof win.CSS.escape === 'function') {
        return win.CSS.escape(val);
    }
    return String(val).replace(/["\\]/g, '\\$&');
};

export function initInternalConsumptionForm(doc = document, win = window) {
    doc.querySelectorAll?.('[data-internal-confirm-submit-form]')?.forEach((confirmForm) => {
        confirmForm.addEventListener('submit', () => {
            try {
                win.sessionStorage?.removeItem?.(DRAFT_STORAGE_KEY);
            } catch {
                // Storage unavailable.
            }
        });
    });

    doc.querySelectorAll?.('[data-internal-consumption-form]')?.forEach((form) => {
        if (form.dataset?.internalInitialized === 'true') return;
        if (form.dataset) form.dataset.internalInitialized = 'true';

        const list = form.querySelector('[data-internal-items-list]') || form.querySelector('[data-internal-pizza-list]');
        const pizzaTemplate = doc.querySelector('[data-internal-pizza-template]');
        const productTemplate = doc.querySelector('[data-internal-product-template]');
        const addPizzaBtn = form.querySelector('[data-add-internal-pizza]');
        const addProductBtn = form.querySelector('[data-add-internal-product]');
        const warningBanner = form.querySelector('[data-internal-form-warning]');

        if (!list) return;

        const productsJsonNode = form.querySelector('[data-internal-products-json]');
        const oldItemsJsonNode = form.querySelector('[data-internal-old-items-json]');

        let catalogProducts = [];
        try {
            const parsed = JSON.parse(productsJsonNode?.textContent || '[]');
            if (Array.isArray(parsed)) {
                catalogProducts = parsed.map((product) => ({
                    ulid: String(product.ulid || ''),
                    name: String(product.name || ''),
                    category: typeof product.category === 'string' && product.category.trim() !== ''
                        ? product.category.trim()
                        : 'Sin categoría',
                    variants: Array.isArray(product.variants)
                        ? product.variants.map((variant) => ({
                            ulid: String(variant.ulid || ''),
                            name: String(variant.name || ''),
                            availability: String(variant.availability ?? '0.000'),
                            availability_status: String(variant.availability_status ?? 'unknown'),
                        }))
                        : [],
                }));
            }
        } catch {
            catalogProducts = [];
        }

        let oldItems = null;
        try {
            const parsedOld = JSON.parse(oldItemsJsonNode?.textContent || 'null');
            if (Array.isArray(parsedOld) && parsedOld.length > 0) {
                oldItems = parsedOld;
            }
        } catch {
            oldItems = null;
        }

        const variantToProduct = new Map();
        catalogProducts.forEach((product) => {
            product.variants.forEach((variant) => {
                variantToProduct.set(variant.ulid, { product, variant });
            });
        });

        const pizzaVariantToSize = new Map();
        if (pizzaTemplate) {
            const tempWrap = doc.createElement('div');
            tempWrap.innerHTML = pizzaTemplate.innerHTML;
            tempWrap.querySelectorAll('template[data-internal-options]').forEach((optTpl) => {
                const sizeKey = optTpl.dataset.internalOptions;
                const inner = doc.createElement('select');
                inner.innerHTML = optTpl.innerHTML;
                [...inner.querySelectorAll('option')].forEach((opt) => {
                    if (opt.value) pizzaVariantToSize.set(opt.value, sizeKey);
                });
            });
        }

        let nextTempSeed = 0;

        const reindexLines = () => {
            const lines = [...list.querySelectorAll('[data-internal-line]')];
            let pizzaCount = 0;
            let productCount = 0;

            lines.forEach((card, lineIndex) => {
                const lineType = card.dataset.lineType || 'pizza';
                if (lineType === 'pizza') {
                    pizzaCount += 1;
                    const numNode = card.querySelector('[data-pizza-number]');
                    if (numNode) numNode.textContent = String(pizzaCount);
                } else {
                    productCount += 1;
                    const numNode = card.querySelector('[data-product-number]');
                    if (numNode) numNode.textContent = String(productCount);
                }

                card.querySelectorAll('[name]').forEach((field) => {
                    const currentName = field.getAttribute('name') || '';
                    if (currentName.startsWith('items[')) {
                        const updated = currentName.replace(/^items\[[^\]]+\]/, `items[${lineIndex}]`);
                        if (updated !== currentName) field.setAttribute('name', updated);
                    }
                });

                const removeBtn = card.querySelector('[data-remove-internal-line]') || card.querySelector('[data-remove-internal-pizza]');
                if (removeBtn) {
                    removeBtn.hidden = lines.length <= 1;
                }
            });
        };

        const initializePizzaCard = (card, initialData = null) => {
            const size = card.querySelector('[data-internal-size]');
            const count = card.querySelector('[data-internal-section-count]');
            const rows = [...card.querySelectorAll('[data-internal-section]')];
            const modifierChecks = [...card.querySelectorAll('[data-pizza-modifier-check]')];

            const syncModifiersState = () => {
                modifierChecks.forEach((checkbox) => {
                    const posSelect = checkbox.closest('[data-pizza-modifier-box]')?.querySelector('[data-pizza-modifier-pos]');
                    if (posSelect) {
                        posSelect.disabled = !checkbox.checked;
                    }
                });
            };

            const refresh = () => {
                if (size.value === 'personal' && Number(count.value) > 1) {
                    count.value = '1';
                }
                [...count.options].forEach((option) => {
                    option.disabled = size.value === 'personal' && Number(option.value) > 1;
                });

                const escapedSize = escapeSelectorValue(size.value, win);
                const source = card.querySelector(`template[data-internal-options="${escapedSize}"]`);
                rows.forEach((row, index) => {
                    const select = row.querySelector('[data-internal-variant]');
                    const active = index < Number(count.value);
                    row.hidden = !active;
                    select.disabled = !active;
                    select.required = active;
                    if (active && select.dataset.loadedSize !== size.value) {
                        const previousVal = select.value;
                        select.innerHTML = source?.innerHTML ?? '<option value="">Sin sabores disponibles</option>';
                        select.dataset.loadedSize = size.value;
                        if (previousVal && [...select.options].some((o) => o.value === previousVal)) {
                            select.value = previousVal;
                        }
                    }
                });
                syncModifiersState();
            };

            size.addEventListener('change', refresh);
            count.addEventListener('change', refresh);
            modifierChecks.forEach((checkbox) => checkbox.addEventListener('change', syncModifiersState));

            const removeBtn = card.querySelector('[data-remove-internal-line]') || card.querySelector('[data-remove-internal-pizza]');
            removeBtn?.addEventListener('click', () => {
                if (list.querySelectorAll('[data-internal-line]').length > 1) {
                    card.remove();
                    reindexLines();
                }
            });

            if (initialData) {
                const rawSections = Array.isArray(initialData.sections)
                    ? initialData.sections
                    : (initialData.sections && typeof initialData.sections === 'object' ? Object.values(initialData.sections) : []);
                const firstVariantUlid = rawSections[0]?.variant || '';
                const inferredSize = pizzaVariantToSize.get(firstVariantUlid);
                if (inferredSize && [...size.options].some((o) => o.value === inferredSize)) {
                    size.value = inferredSize;
                }
                if (rawSections.length >= 1 && rawSections.length <= 4) {
                    count.value = String(rawSections.length);
                }
                refresh();

                rawSections.forEach((sec, idx) => {
                    const select = rows[idx]?.querySelector('[data-internal-variant]');
                    if (select && sec?.variant) {
                        select.value = String(sec.variant);
                    }
                });

                const qtyInput = card.querySelector('[data-line-quantity]');
                if (qtyInput && initialData.quantity !== undefined && initialData.quantity !== null) {
                    qtyInput.value = String(initialData.quantity);
                }
                const fulfillmentSelect = card.querySelector('[data-line-fulfillment]');
                if (fulfillmentSelect && initialData.fulfillment_type) {
                    fulfillmentSelect.value = String(initialData.fulfillment_type);
                }
                const notesInput = card.querySelector('[data-line-notes]');
                if (notesInput && initialData.notes !== undefined && initialData.notes !== null) {
                    notesInput.value = String(initialData.notes);
                }

                const selectedToppings = new Set(Array.isArray(initialData.toppings) ? initialData.toppings.map(String) : []);
                card.querySelectorAll('[data-pizza-topping-check]').forEach((chk) => {
                    chk.checked = selectedToppings.has(chk.value);
                });

                const rawModifiers = Array.isArray(initialData.modifiers)
                    ? initialData.modifiers
                    : (initialData.modifiers && typeof initialData.modifiers === 'object' ? Object.values(initialData.modifiers) : []);
                const modByOption = new Map();
                rawModifiers.forEach((mod) => {
                    if (mod && mod.option) {
                        modByOption.set(String(mod.option), mod.section_position ? String(mod.section_position) : '');
                    }
                });
                modifierChecks.forEach((chk) => {
                    const activeMod = modByOption.has(chk.value);
                    chk.checked = activeMod;
                    const posSelect = chk.closest('[data-pizza-modifier-box]')?.querySelector('[data-pizza-modifier-pos]');
                    if (posSelect && activeMod) {
                        posSelect.value = modByOption.get(chk.value) || '';
                    }
                });
                syncModifiersState();
            } else {
                refresh();
            }
        };

        const formatVariantStatusText = (variant) => {
            const availMilli = parseMilliunits(variant.availability);
            const qtyText = formatQuantityDisplay(variant.availability);
            if (variant.availability_status === 'untracked') {
                return 'Sin inventario configurado';
            }
            if (availMilli <= 0n) {
                return 'Sin stock (0)';
            }
            const modeLabel = variant.availability_status === 'recipe' ? 'por receta' : 'en stock';
            return `Disponible: ${qtyText} (${modeLabel})`;
        };

        const initializeProductCard = (card, initialData = null) => {
            const categoryFilter = card.querySelector('[data-product-category-filter]');
            const searchInput = card.querySelector('[data-product-search-input]');
            const resultsBox = card.querySelector('[data-product-results]');
            const emptyMsg = card.querySelector('[data-product-results-empty]');
            const variantSelect = card.querySelector('[data-product-variant-select]');
            const availabilityHint = card.querySelector('[data-product-availability-hint]');
            const quantityInput = card.querySelector('[data-line-quantity]');
            const fulfillmentSelect = card.querySelector('[data-line-fulfillment]');
            const notesInput = card.querySelector('[data-line-notes]');

            let selectedProductUlid = '';

            const updateAvailabilityFeedback = () => {
                variantSelect.setCustomValidity('');
                const currentVariantUlid = variantSelect.value;
                const entry = variantToProduct.get(currentVariantUlid);
                if (!entry) {
                    if (availabilityHint) {
                        availabilityHint.textContent = 'Selecciona un producto y una variante activa.';
                        availabilityHint.className = 'mt-1.5 text-xs font-medium text-stone-500';
                    }
                    return;
                }

                const { variant } = entry;
                const availMilli = parseMilliunits(variant.availability);
                const reqQty = /^\d+$/.test(String(quantityInput.value).trim())
                    ? BigInt(String(quantityInput.value).trim()) * 1000n
                    : 0n;

                if (variant.availability_status === 'untracked') {
                    if (availabilityHint) {
                        availabilityHint.textContent = 'Sin inventario configurado: este producto no puede descontarse.';
                        availabilityHint.className = 'mt-1.5 text-xs font-semibold text-amber-700';
                    }
                    return;
                }

                if (availMilli <= 0n) {
                    if (availabilityHint) {
                        availabilityHint.textContent = 'Sin stock disponible (0) en esta sucursal.';
                        availabilityHint.className = 'mt-1.5 text-xs font-semibold text-red-600';
                    }
                    return;
                }

                const formattedAvail = formatQuantityDisplay(variant.availability);
                const modeLabel = variant.availability_status === 'recipe' ? 'disponible por receta' : 'disponible en inventario';
                if (reqQty > availMilli) {
                    if (availabilityHint) {
                        availabilityHint.textContent = `Cantidad superior al disponible actual (${formattedAvail} ${modeLabel}).`;
                        availabilityHint.className = 'mt-1.5 text-xs font-semibold text-amber-700';
                    }
                    return;
                }

                if (availabilityHint) {
                    availabilityHint.textContent = `Disponible: ${formattedAvail} (${modeLabel}).`;
                    availabilityHint.className = 'mt-1.5 text-xs font-semibold text-emerald-700';
                }
            };

            const selectProduct = (product, preferredVariantUlid = '') => {
                selectedProductUlid = product ? product.ulid : '';
                variantSelect.innerHTML = '';

                if (!product || product.variants.length === 0) {
                    const placeholder = doc.createElement('option');
                    placeholder.value = '';
                    placeholder.textContent = 'Selecciona un producto primero';
                    variantSelect.appendChild(placeholder);
                    updateAvailabilityFeedback();
                    renderProductResults();
                    return;
                }

                product.variants.forEach((variant) => {
                    const opt = doc.createElement('option');
                    opt.value = variant.ulid;
                    opt.textContent = `${product.name} · ${variant.name} (${formatVariantStatusText(variant)})`;
                    variantSelect.appendChild(opt);
                });

                if (preferredVariantUlid && product.variants.some((v) => v.ulid === preferredVariantUlid)) {
                    variantSelect.value = preferredVariantUlid;
                } else {
                    const firstWithStock = product.variants.find(
                        (v) => v.availability_status !== 'untracked' && parseMilliunits(v.availability) > 0n,
                    );
                    variantSelect.value = (firstWithStock || product.variants[0]).ulid;
                }

                updateAvailabilityFeedback();
                renderProductResults();
            };

            function renderProductResults() {
                if (!resultsBox) return;
                const categoryVal = (categoryFilter?.value || '').trim();
                const searchTerm = (searchInput?.value || '').trim().toLocaleLowerCase();

                const filtered = catalogProducts.filter((product) => {
                    const matchesCategory = categoryVal === '' || product.category === categoryVal;
                    if (!matchesCategory) return false;
                    if (searchTerm === '') return true;
                    const inName = product.name.toLocaleLowerCase().includes(searchTerm);
                    const inCategory = product.category.toLocaleLowerCase().includes(searchTerm);
                    const inVariant = product.variants.some((v) => v.name.toLocaleLowerCase().includes(searchTerm));
                    return inName || inCategory || inVariant;
                });

                resultsBox.innerHTML = '';
                if (emptyMsg) emptyMsg.hidden = filtered.length > 0;
                resultsBox.hidden = filtered.length === 0;

                filtered.forEach((product) => {
                    const rowBtn = doc.createElement('button');
                    rowBtn.type = 'button';
                    const isSelected = product.ulid === selectedProductUlid;
                    rowBtn.setAttribute('role', 'option');
                    rowBtn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                    rowBtn.dataset.productOptionUlid = product.ulid;
                    rowBtn.className = isSelected
                        ? 'flex w-full items-center justify-between gap-3 bg-orange-50/90 px-3.5 py-2.5 text-left text-sm transition ring-1 ring-inset ring-orange-300'
                        : 'flex w-full items-center justify-between gap-3 px-3.5 py-2.5 text-left text-sm transition hover:bg-stone-50';

                    const leftDiv = doc.createElement('div');
                    leftDiv.className = 'min-w-0';
                    const titleEl = doc.createElement('p');
                    titleEl.className = 'truncate font-semibold text-stone-900';
                    titleEl.textContent = product.name;
                    const subEl = doc.createElement('p');
                    subEl.className = 'truncate text-xs text-stone-500';
                    const variantSummary = product.variants.map((v) => v.name).join(', ');
                    subEl.textContent = `${product.category} · ${variantSummary}`;
                    leftDiv.appendChild(titleEl);
                    leftDiv.appendChild(subEl);

                    const badgeSpan = doc.createElement('span');
                    const totalAvail = product.variants.reduce((acc, v) => {
                        if (v.availability_status === 'untracked') return acc;
                        const m = parseMilliunits(v.availability);
                        return m > 0n ? acc + m : acc;
                    }, 0n);
                    const allUntracked = product.variants.every((v) => v.availability_status === 'untracked');

                    if (allUntracked) {
                        badgeSpan.className = 'shrink-0 rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800';
                        badgeSpan.textContent = 'Sin inventario';
                    } else if (totalAvail <= 0n) {
                        badgeSpan.className = 'shrink-0 rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-semibold text-red-700';
                        badgeSpan.textContent = 'Agotado';
                    } else {
                        badgeSpan.className = 'shrink-0 rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-semibold text-emerald-800';
                        badgeSpan.textContent = product.variants.length === 1
                            ? `Stock: ${formatQuantityDisplay(product.variants[0].availability)}`
                            : `${product.variants.length} variantes`;
                    }

                    rowBtn.appendChild(leftDiv);
                    rowBtn.appendChild(badgeSpan);
                    rowBtn.addEventListener('click', () => selectProduct(product));
                    resultsBox.appendChild(rowBtn);
                });
            }

            categoryFilter?.addEventListener('change', renderProductResults);
            searchInput?.addEventListener('input', renderProductResults);
            variantSelect?.addEventListener('change', updateAvailabilityFeedback);
            quantityInput?.addEventListener('input', updateAvailabilityFeedback);

            card.querySelector('[data-remove-internal-line]')?.addEventListener('click', () => {
                if (list.querySelectorAll('[data-internal-line]').length > 1) {
                    card.remove();
                    reindexLines();
                }
            });

            if (initialData) {
                if (quantityInput && initialData.quantity !== undefined && initialData.quantity !== null) {
                    quantityInput.value = String(initialData.quantity);
                }
                if (fulfillmentSelect && initialData.fulfillment_type) {
                    fulfillmentSelect.value = String(initialData.fulfillment_type);
                }
                if (notesInput && initialData.notes !== undefined && initialData.notes !== null) {
                    notesInput.value = String(initialData.notes);
                }
                const restoredEntry = initialData.variant ? variantToProduct.get(String(initialData.variant)) : null;
                if (restoredEntry) {
                    selectProduct(restoredEntry.product, restoredEntry.variant.ulid);
                } else {
                    renderProductResults();
                    updateAvailabilityFeedback();
                }
            } else {
                const defaultProduct = catalogProducts.find((p) =>
                    p.variants.some((v) => v.availability_status !== 'untracked' && parseMilliunits(v.availability) > 0n),
                ) || catalogProducts[0] || null;

                if (defaultProduct) {
                    selectProduct(defaultProduct);
                } else {
                    renderProductResults();
                    updateAvailabilityFeedback();
                }
            }
        };

        const addPizzaLine = (initialData = null) => {
            if (!pizzaTemplate) return null;
            const wrapper = doc.createElement('div');
            wrapper.innerHTML = pizzaTemplate.innerHTML.replaceAll('__INDEX__', String(nextTempSeed++));
            const card = wrapper.firstElementChild;
            list.appendChild(card);
            initializePizzaCard(card, initialData);
            reindexLines();
            return card;
        };

        const addProductLine = (initialData = null) => {
            if (!productTemplate) return null;
            const wrapper = doc.createElement('div');
            wrapper.innerHTML = productTemplate.innerHTML.replaceAll('__INDEX__', String(nextTempSeed++));
            const card = wrapper.firstElementChild;
            list.appendChild(card);
            initializeProductCard(card, initialData);
            reindexLines();
            return card;
        };

        const serializeDraft = () => {
            const reason = form.querySelector('[data-internal-reason]')?.value || '';
            const notes = form.querySelector('[data-internal-general-notes]')?.value || '';
            const idempotencyKey = form.querySelector('[data-internal-idempotency]')?.value || '';
            const items = [...list.querySelectorAll('[data-internal-line]')].map((card) => {
                const type = card.dataset.lineType || 'pizza';
                const quantity = card.querySelector('[data-line-quantity]')?.value || '1';
                const fulfillment_type = card.querySelector('[data-line-fulfillment]')?.value || 'dine_in';
                const lineNotes = card.querySelector('[data-line-notes]')?.value || '';

                if (type === 'product') {
                    return {
                        type: 'product',
                        variant: card.querySelector('[data-product-variant-select]')?.value || '',
                        quantity,
                        fulfillment_type,
                        notes: lineNotes,
                    };
                }

                const sections = [...card.querySelectorAll('[data-internal-variant]:not(:disabled)')].map((sel) => ({
                    variant: sel.value,
                }));
                const toppings = [...card.querySelectorAll('[data-pizza-topping-check]:checked')].map((chk) => chk.value);
                const modifiers = [...card.querySelectorAll('[data-pizza-modifier-check]:checked')].map((chk) => ({
                    option: chk.value,
                    section_position: chk.closest('[data-pizza-modifier-box]')?.querySelector('[data-pizza-modifier-pos]')?.value || '',
                }));

                return {
                    type: 'pizza',
                    quantity,
                    fulfillment_type,
                    sections,
                    toppings,
                    modifiers,
                    notes: lineNotes,
                };
            });

            return { idempotency_key: idempotencyKey, reason, notes, items };
        };

        addPizzaBtn?.addEventListener('click', () => addPizzaLine());
        addProductBtn?.addEventListener('click', () => addProductLine());

        form.addEventListener('submit', (event) => {
            if (warningBanner) {
                warningBanner.hidden = true;
                warningBanner.textContent = '';
            }

            reindexLines();
            const lines = [...list.querySelectorAll('[data-internal-line]')];
            if (lines.length === 0) {
                event.preventDefault();
                if (warningBanner) {
                    warningBanner.textContent = 'Agrega al menos una pizza o un producto antes de revisar el consumo.';
                    warningBanner.hidden = false;
                }
                return;
            }

            let valid = true;
            lines.forEach((card) => {
                const lineType = card.dataset.lineType || 'pizza';
                if (lineType === 'pizza') {
                    const selects = [...card.querySelectorAll('[data-internal-variant]:not(:disabled)')];
                    selects.forEach((select) => select.setCustomValidity(''));
                    const values = selects.map((select) => select.value).filter(Boolean);
                    if (new Set(values).size !== values.length) {
                        valid = false;
                        selects[0]?.setCustomValidity('No repitas el mismo sabor en una pizza.');
                        selects[0]?.reportValidity?.();
                    }
                } else {
                    const variantSelect = card.querySelector('[data-product-variant-select]');
                    if (variantSelect) {
                        variantSelect.setCustomValidity('');
                        if (!variantSelect.value) {
                            valid = false;
                            variantSelect.setCustomValidity('Selecciona un producto y variante.');
                            variantSelect.reportValidity?.();
                        }
                    }
                }
            });

            if (!valid) {
                event.preventDefault();
                return;
            }

            try {
                win.sessionStorage?.setItem?.(DRAFT_STORAGE_KEY, JSON.stringify(serializeDraft()));
            } catch {
                // Continue submission even if storage is blocked.
            }
        });

        // Restore items from server validation old('items') OR ?restore=1 draft from Confirm -> Editar
        let itemsToRestore = oldItems;
        if (!itemsToRestore) {
            const searchParams = new URLSearchParams(win.location?.search || '');
            if (searchParams.get('restore') === '1') {
                try {
                    const rawDraft = win.sessionStorage?.getItem?.(DRAFT_STORAGE_KEY);
                    if (rawDraft) {
                        const draft = JSON.parse(rawDraft);
                        if (Array.isArray(draft?.items) && draft.items.length > 0) {
                            itemsToRestore = draft.items;
                            const reasonEl = form.querySelector('[data-internal-reason]');
                            if (reasonEl && draft.reason) reasonEl.value = draft.reason;
                            const notesEl = form.querySelector('[data-internal-general-notes]');
                            if (notesEl && draft.notes !== undefined) notesEl.value = draft.notes;
                        }
                    }
                } catch {
                    itemsToRestore = null;
                }
            }
        }

        if (Array.isArray(itemsToRestore) && itemsToRestore.length > 0) {
            itemsToRestore.forEach((item) => {
                if (item?.type === 'product') {
                    addProductLine(item);
                } else {
                    addPizzaLine(item);
                }
            });
        } else if (pizzaTemplate && !addPizzaBtn?.disabled) {
            addPizzaLine();
        } else if (productTemplate && !addProductBtn?.disabled) {
            addProductLine();
        }
    });
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initInternalConsumptionForm(document, window);
}
