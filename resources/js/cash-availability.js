const closedMessage = 'Estamos fuera de horario. Por el momento no podemos recibir pedidos online. Vuelve a intentarlo cuando el restaurante esté atendiendo.';

export function initCashAvailability(form, submit, warning, cartHasItems, errors) {
    if (form.dataset.preparationEnabled !== 'true' || !form.dataset.cashAvailabilityUrl || !submit || !warning) return null;
    let open = null;
    let requestNumber = 0;
    let retryUntil = 0;
    const isDelivery = () => form.querySelector('input[name="fulfillment"]:checked')?.value === 'delivery';
    const render = () => {
        const delivery = isDelivery();
        const needsCash = delivery || form.dataset.onlineQrEnabled === 'true';
        const unavailable = needsCash && open !== true;
        submit.dataset.cashUnavailable = String(unavailable);
        warning.hidden = !unavailable;
        if (unavailable) warning.textContent = open === false ? closedMessage : 'No se pudo verificar la disponibilidad. Vuelve a intentarlo en unos momentos.';
        if ((!needsCash || open === true) && errors?.textContent === closedMessage) errors.hidden = true;
        if (submit.dataset.cashBusy === 'true') return;
        submit.disabled = unavailable || form.dataset.demo === 'true' || !cartHasItems();
        submit.textContent = unavailable ? 'Pedidos no disponibles' : needsCash ? 'Preparar pedido' : 'Realizar pedido';
    };
    const check = async () => {
        if (Date.now() < retryUntil) return;
        const current = ++requestNumber;
        try {
            const response = await fetch(form.dataset.cashAvailabilityUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (response.status === 429) {
                const header = response.headers.get('Retry-After');
                const seconds = Number(header);
                const delay = header && Number.isFinite(seconds) ? seconds * 1000 : Math.max(0, Date.parse(header) - Date.now()) || 60000;
                retryUntil = Math.max(retryUntil, Date.now() + Math.max(delay, 1000));
                throw new Error('unavailable');
            }
            if (!response.ok) throw new Error('unavailable');
            const data = await response.json();
            if (typeof data.open !== 'boolean') throw new Error('invalid');
            if (current === requestNumber) open = data.open;
        } catch {
            if (current === requestNumber) open = null;
        }
        if (current === requestNumber) render();
    };
    form.addEventListener('change', (event) => {
        if (event.target?.name !== 'fulfillment') return;
        render();
        if (isDelivery() || form.dataset.onlineQrEnabled === 'true') check();
    });
    form.addEventListener('storefront:delivery-quote', render);
    window.addEventListener('focus', check);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
    window.setInterval(() => { if (!document.hidden) check(); }, 15000);
    render();
    check();
    return { check, render };
}
