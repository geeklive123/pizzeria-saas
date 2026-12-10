import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

export function initOnlineOrderDetail(doc = document, win = window) {
    const root = doc.querySelector?.('[data-online-order-detail]');
    if (!root || root.dataset?.detailReady === 'true') return;
    if (root.dataset) root.dataset.detailReady = 'true';

    const feedbackNode = root.querySelector?.('[data-location-feedback]');
    let feedbackTimer = null;

    const showFeedback = (message) => {
        if (!feedbackNode || !message) return;
        feedbackNode.textContent = message;
        feedbackNode.hidden = false;
        if (feedbackTimer) win.clearTimeout?.(feedbackTimer);
        feedbackTimer = win.setTimeout?.(() => {
            feedbackNode.hidden = true;
        }, 4200);
    };

    const copyToClipboard = async (text) => {
        const value = String(text ?? '').trim();
        if (!value) return false;
        if (win.navigator?.clipboard?.writeText) {
            try {
                await win.navigator.clipboard.writeText(value);
                return true;
            } catch {
                // Fallback to execCommand in restricted contexts.
            }
        }
        try {
            const area = doc.createElement('textarea');
            area.value = value;
            area.setAttribute('readonly', 'readonly');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            doc.body.appendChild(area);
            area.select();
            const ok = Boolean(doc.execCommand?.('copy'));
            area.remove();
            return ok;
        } catch {
            return false;
        }
    };

    // 1. Copy buttons (location summary & bank reference)
    root.querySelectorAll?.('[data-copy-text]')?.forEach((button) => {
        button.addEventListener('click', async () => {
            const text = button.dataset?.copyText ?? '';
            const labelNode = button.querySelector?.('[data-copy-label]');
            const originalLabel = labelNode?.textContent;
            const copied = await copyToClipboard(text);

            if (copied) {
                button.classList.add('is-copied');
                if (labelNode && button.dataset?.copiedLabel) {
                    labelNode.textContent = button.dataset.copiedLabel;
                }
                if (button.hasAttribute('data-copy-location')) {
                    showFeedback('Ubicación copiada al portapapeles.');
                }
                win.setTimeout?.(() => {
                    button.classList.remove('is-copied');
                    if (labelNode && originalLabel) {
                        labelNode.textContent = originalLabel;
                    }
                }, 1800);
            } else if (button.hasAttribute('data-copy-location')) {
                showFeedback('No se pudo copiar automáticamente. Usa el enlace de Google Maps.');
            }
        });
    });

    // 2. Native Share Location action (falls back to clipboard copy; never claims delivery happened prematurely)
    const shareBtn = root.querySelector?.('[data-share-location]');
    shareBtn?.addEventListener('click', async () => {
        const shareUrl = shareBtn.dataset?.shareUrl ?? '';
        const shareTitle = shareBtn.dataset?.shareTitle ?? 'Ubicación de entrega';
        const shareText = shareBtn.dataset?.shareText ?? '';

        if (typeof win.navigator?.share === 'function' && shareUrl) {
            try {
                await win.navigator.share({
                    title: shareTitle,
                    text: shareText,
                    url: shareUrl,
                });
                showFeedback('Selector del dispositivo completado.');
                return;
            } catch (error) {
                if (error?.name === 'AbortError') return;
            }
        }

        const fallbackPayload = [shareText, shareUrl].filter(Boolean).join('\n');
        const copied = await copyToClipboard(fallbackPayload);
        showFeedback(copied
            ? 'Tu navegador no admite compartir directo: se copió el enlace de ubicación.'
            : 'Abre Google Maps para compartir el enlace manualmente.');
    });

    // 3. Courier WhatsApp button notice — truthful state: never claims location was sent merely by opening WhatsApp
    const courierWaLink = root.querySelector?.('[data-courier-whatsapp]');
    courierWaLink?.addEventListener('click', () => {
        showFeedback('WhatsApp abierto: selecciona manualmente al repartidor y confirma el envío del mensaje.');
    });

    // 4. Interactive customer destination map (Leaflet + OpenStreetMap, no fictional polyline routes)
    const mapContainer = root.querySelector?.('[data-online-order-map]');
    if (!mapContainer) return;

    const lat = Number(mapContainer.dataset?.latitude);
    const lng = Number(mapContainer.dataset?.longitude);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) return;

    const tileUrl = mapContainer.dataset?.tileUrl || 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    const customerLabel = mapContainer.dataset?.customerLabel || 'Destino de entrega';

    const map = L.map(mapContainer, {
        scrollWheelZoom: false,
        zoomControl: true,
    }).setView([lat, lng], 16);

    L.tileLayer(tileUrl, {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
    }).addTo(map);

    const destinationIcon = L.divIcon({
        className: 'oo-map-pin',
        html: '<span class="oo-map-pin-halo"></span><span class="oo-map-pin-core"><svg viewBox="0 0 24 24" width="22" height="22" fill="#B5121B" stroke="#FFFFFF" stroke-width="1.8"><path d="M12 21s-7-5.8-7-11a7 7 0 1 1 14 0c0 5.2-7 11-7 11Z"/><circle cx="12" cy="10" r="2.6" fill="#FFFFFF"/></svg></span>',
        iconSize: [38, 38],
        iconAnchor: [19, 34],
    });

    const marker = L.marker([lat, lng], { icon: destinationIcon, title: customerLabel }).addTo(map);
    marker.bindPopup(customerLabel);

    win.setTimeout?.(() => map.invalidateSize(), 60);
    win.addEventListener?.('resize', () => map.invalidateSize());
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => initOnlineOrderDetail(document, window), { once: true });
    } else {
        initOnlineOrderDetail(document, window);
    }
}
