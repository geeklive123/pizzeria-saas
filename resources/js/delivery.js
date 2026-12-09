import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

export function initDelivery(form) {
    const panel = document.querySelector('[data-delivery-fields]');
    if (!panel) return null;
    const address = panel.querySelector('[data-delivery-address]');
    const suggestions = panel.querySelector('[data-delivery-suggestions]');
    const status = panel.querySelector('[data-delivery-status]');
    const addressStatus = panel.querySelector('[data-delivery-address-status]');
    const costWarning = panel.querySelector('[data-delivery-cost-warning]');
    const reference = form.elements.namedItem('reference');
    const locate = panel.querySelector('[data-delivery-geolocate]');
    const origin = [Number(panel.dataset.latitude), Number(panel.dataset.longitude)];
    const headers = { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' };
    let map, marker, point, confirmed = false, distance = null, request, coverageRequest, reverseRequest, timer, quoteTimer, expiryTimer, quoteSequence = 0, addressSequence = 0, automaticAddress = null;
    const updateSummary = () => {
        form.dataset.deliveryQuoteCoverage = confirmed ? distance.coverage : '';
        const paid = confirmed && distance.coverage === 'paid';
        const note = document.querySelector('[data-preparation-note]');
        const legal = document.querySelector('[data-checkout-legal-note]');
        if (paid && note) note.hidden = true;
        if (paid && legal) legal.textContent = 'El restaurante revisará tu solicitud. No se registra un pago ni se descuenta inventario.';
        if (!paid && form.dataset.preparationEnabled === 'true' && form.querySelector('input[name="fulfillment"]:checked')?.value === 'delivery') {
            if (note) note.hidden = false;
            if (legal) legal.textContent = form.dataset.onlineQrEnabled === 'true'
                ? 'Al preparar el QR se reserva inventario. El pago requiere confirmación bancaria.'
                : 'La preparación no confirma el pedido, no registra pagos ni reserva inventario.';
        }
        form.dispatchEvent?.(new CustomEvent('storefront:delivery-quote', { detail: confirmed ? distance : null }));
    };
    const invalidate = () => { confirmed = false; clearTimeout(expiryTimer); updateSummary(); };
    const quote = async (latitude, longitude, sequence) => {
        coverageRequest = new AbortController();
        try {
            const response = await fetch(panel.dataset.coverageUrl, { method: 'POST', headers, signal: coverageRequest.signal, body: JSON.stringify({ latitude, longitude }) });
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (sequence !== quoteSequence) return;
            if (result.coverage === 'consult') {
                costWarning.hidden = false; status.textContent = 'Consultar precio: la ruta supera 14 km.'; return;
            }
            if (!result.token || !['free', 'paid'].includes(result.coverage) || result.expires_at * 1000 <= Date.now()) throw new Error();
            distance = result; confirmed = true; updateSummary();
            status.textContent = result.coverage === 'free'
                ? `${Math.round(result.distance_m)} m en línea recta · Delivery gratuito · Bs 0,00.`
                : `${Math.round(result.route_distance_m)} m por calles · Envío Bs ${result.amount}.`;
            expiryTimer = setTimeout(() => {
                if (sequence !== quoteSequence) return;
                distance = null; invalidate(); status.textContent = 'La cotización venció. Selecciona nuevamente el punto.';
            }, Math.max(0, result.expires_at * 1000 - Date.now()));
        } catch (error) {
            if (sequence === quoteSequence && error.name !== 'AbortError') status.textContent = 'No se pudo calcular el envío. Selecciona nuevamente el punto o elige recojo en local.';
        }
    };
    const select = async (lat, lon) => {
        const quoteVersion = ++quoteSequence;
        const sequence = ++addressSequence;
        form.dispatchEvent?.(new Event('storefront:location-changed'));
        point = [lat, lon]; distance = null; invalidate(); costWarning.hidden = true;
        if (automaticAddress !== null && address.value === automaticAddress) address.value = '';
        automaticAddress = null;
        status.textContent = 'Calculando envío...';
        addressStatus.textContent = 'Buscando dirección aproximada...';
        coverageRequest?.abort(); clearTimeout(quoteTimer); reverseRequest?.abort(); request?.abort(); clearTimeout(timer); suggestions.replaceChildren();
        quoteTimer = setTimeout(() => quote(lat, lon, quoteVersion), 600);
        if (marker) marker.setLatLng(point); else {
            marker = L.marker(point, { draggable: true, icon: L.divIcon({ className: 'delivery-marker', html: '<span></span>', iconSize: [28, 28], iconAnchor: [14, 28] }) }).addTo(map);
            marker.on('dragend', () => { const p = marker.getLatLng(); select(p.lat, p.lng); });
        }
        reverseRequest = new AbortController();
        try {
            const response = await fetch(panel.dataset.reverseUrl, { method: 'POST', headers, signal: reverseRequest.signal, body: JSON.stringify({ latitude: lat, longitude: lon }) });
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (sequence !== addressSequence) return;
            if (typeof result.address === 'string' && result.address.trim()) {
                address.value = result.address;
                automaticAddress = result.address;
                addressStatus.textContent = 'Dirección aproximada. Puedes corregirla.';
            } else addressStatus.textContent = 'No se encontró una dirección aproximada. Escríbela manualmente.';
        } catch (error) { if (sequence === addressSequence && error.name !== 'AbortError') addressStatus.textContent = 'No se pudo obtener la dirección. Escríbela manualmente.'; }
    };
    const open = () => {
        const active = form.querySelector('input[name="fulfillment"]:checked')?.value === 'delivery';
        panel.hidden = !active; address.required = active; reference.required = active;
        if (!active) { ++quoteSequence; clearTimeout(quoteTimer); coverageRequest?.abort(); distance = null; invalidate(); }
        else updateSummary();
        const label = document.querySelector('[data-checkout-mode-label]');
        if (label) label.textContent = active ? '2 Datos de delivery' : '2 Datos de recojo';
        const note = document.querySelector('[data-preparation-note]');
        if (note && form.dataset.preparationEnabled === 'true') note.hidden = !active && form.dataset.onlineQrEnabled !== 'true';
        const submit = document.querySelector('[data-submit-order]');
        if (submit && form.dataset.preparationEnabled === 'true') submit.textContent = active || form.dataset.onlineQrEnabled === 'true' ? 'Preparar pedido' : 'Realizar pedido';
        const legal = document.querySelector('[data-checkout-legal-note]');
        if (legal && form.dataset.preparationEnabled === 'true') legal.textContent = active || form.dataset.onlineQrEnabled === 'true'
            ? (form.dataset.onlineQrEnabled === 'true'
                ? 'Al preparar el QR se reserva inventario. El pago requiere confirmación bancaria.'
                : 'La preparación no confirma el pedido, no registra pagos ni reserva inventario.')
            : 'El restaurante revisará tu solicitud. No se registra un pago ni se descuenta inventario.';
        if (active && !map) {
            map = L.map(panel.querySelector('[data-delivery-map]')).setView(origin, 15);
            L.tileLayer(panel.dataset.tileUrl, { maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors' }).addTo(map);
            L.circle(origin, { radius: Number(panel.dataset.radius), color: '#a33a25', fillOpacity: 0.08, interactive: false }).addTo(map);
            L.circleMarker(origin, { radius: 7, color: '#70251c', fillOpacity: 1, interactive: false }).addTo(map);
            map.on('click', (event) => select(event.latlng.lat, event.latlng.lng));
        }
        if (active && point && !confirmed) select(point[0], point[1]);
        if (active) setTimeout(() => map.invalidateSize(), 0);
    };
    form.querySelectorAll('input[name="fulfillment"]').forEach((input) => input.addEventListener('change', open));
    address.addEventListener('input', () => {
        automaticAddress = null; ++addressSequence; reverseRequest?.abort(); addressStatus.textContent = '';
        request?.abort(); clearTimeout(timer); suggestions.replaceChildren();
        const query = address.value.trim(); if (query.length < 3) return;
        timer = setTimeout(async () => {
            request = new AbortController();
            try {
                const response = await fetch(panel.dataset.searchUrl, { method: 'POST', headers, signal: request.signal, body: JSON.stringify({ query }) });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (address.value.trim() !== query) return;
                for (const item of data.results) {
                    const li = document.createElement('li'), button = document.createElement('button');
                    button.type = 'button'; button.textContent = item.label;
                    button.addEventListener('click', () => { address.value = item.label; suggestions.replaceChildren(); map.setView([item.latitude, item.longitude], 17); select(item.latitude, item.longitude); });
                    li.append(button); suggestions.append(li);
                }
            } catch (error) { if (error.name !== 'AbortError') addressStatus.textContent = 'Búsqueda no disponible. Elige el punto en el mapa.'; }
        }, 450);
    });
    locate.addEventListener('click', () => {
        if (!navigator.geolocation) { status.textContent = 'Ubicación no disponible. Elige el punto en el mapa.'; return; }
        navigator.geolocation.getCurrentPosition(({ coords }) => { map.setView([coords.latitude, coords.longitude], 17); select(coords.latitude, coords.longitude); }, () => { status.textContent = 'No se pudo obtener tu ubicación. Elige el punto en el mapa.'; }, { timeout: 10000, maximumAge: 60000 });
    });
    open();
    return {
        payload() {
            if (form.querySelector('input[name="fulfillment"]:checked')?.value !== 'delivery') return { fulfillment: 'pickup' };
            if (!confirmed || !point || !address.value.trim()) { status.textContent = 'Indica la dirección y espera una cotización válida.'; return null; }
            if (!distance?.token || distance.expires_at * 1000 <= Date.now()) { invalidate(); status.textContent = 'La cotización venció. Selecciona el punto nuevamente.'; return null; }
            return { fulfillment: 'delivery', address: address.value.trim(), reference: reference.value.trim(), latitude: point[0], longitude: point[1], location_confirmed: true, quote_token: distance.token, quote_coverage: distance.coverage };
        },
    };
}
