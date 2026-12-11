const isValidHttpUrl = (value) => {
    const trimmed = String(value || '').trim();
    if (!trimmed) return false;
    try {
        const parsed = new URL(trimmed);
        return (parsed.protocol === 'http:' || parsed.protocol === 'https:') && Boolean(parsed.hostname);
    } catch {
        return false;
    }
};

const extractDigits = (value) => String(value || '').replace(/\D+/g, '');

document.querySelectorAll('[data-storefront-settings-root]').forEach((root) => {
    const descriptionInput = root.querySelector('[data-sf-input="commercial_description"]');
    const phoneInput = root.querySelector('[data-sf-input="contact_phone"]');
    const emailInput = root.querySelector('[data-sf-input="contact_email"]');
    const whatsappInput = root.querySelector('[data-sf-input="whatsapp_number"]');
    const whatsappToggle = root.querySelector('[data-sf-toggle="whatsapp"]');

    const descPreview = root.querySelector('[data-sf-preview="description"]');
    const contactCard = root.querySelector('[data-sf-preview="contact-card"]');
    const phoneRow = root.querySelector('[data-sf-preview="phone-row"]');
    const phoneText = root.querySelector('[data-sf-preview="phone-text"]');
    const whatsappRow = root.querySelector('[data-sf-preview="whatsapp-row"]');
    const whatsappText = root.querySelector('[data-sf-preview="whatsapp-text"]');
    const emailRow = root.querySelector('[data-sf-preview="email-row"]');
    const emailText = root.querySelector('[data-sf-preview="email-text"]');
    const contactEmpty = root.querySelector('[data-sf-preview="contact-empty"]');
    const socialCard = root.querySelector('[data-sf-preview="social-card"]');
    const socialEmpty = root.querySelector('[data-sf-preview="social-empty"]');

    const socialNetworks = ['instagram', 'facebook', 'tiktok'];

    const refreshPreview = () => {
        const description = (descriptionInput?.value || '').trim();
        if (descPreview) {
            descPreview.textContent = description;
            descPreview.hidden = description.length === 0;
        }

        const phone = (phoneInput?.value || '').trim();
        const phoneVisible = phone.length > 0 && extractDigits(phone).length >= 6;
        if (phoneRow && phoneText) {
            phoneText.textContent = phone;
            phoneRow.hidden = !phoneVisible;
        }

        const whatsappRaw = (whatsappInput?.value || '').trim();
        const whatsappDigits = extractDigits(whatsappRaw);
        const whatsappActive = Boolean(whatsappToggle?.checked) && whatsappDigits.length >= 8 && whatsappDigits.length <= 15;
        if (whatsappRow && whatsappText) {
            whatsappText.textContent = whatsappRaw;
            whatsappRow.hidden = !whatsappActive;
        }

        const email = (emailInput?.value || '').trim();
        const emailVisible = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
        if (emailRow && emailText) {
            emailText.textContent = email;
            emailRow.hidden = !emailVisible;
        }

        const anyContact = phoneVisible || whatsappActive || emailVisible;
        if (contactCard) contactCard.classList.toggle('opacity-60', !anyContact);
        if (contactEmpty) contactEmpty.hidden = anyContact;

        let activeSocialCount = 0;
        socialNetworks.forEach((key) => {
            const toggle = root.querySelector(`[data-sf-toggle="${key}"]`);
            const input = root.querySelector(`[data-sf-input="${key}_url"]`);
            const pill = root.querySelector(`[data-sf-preview-pill="${key}"]`);
            const statusBadge = root.querySelector(`[data-sf-status="${key}"]`);
            const active = Boolean(toggle?.checked) && isValidHttpUrl(input?.value);

            if (pill) pill.hidden = !active;
            if (statusBadge) {
                statusBadge.textContent = toggle?.checked ? (active ? 'Visible' : 'Falta URL válida') : 'Oculto';
            }
            if (active) activeSocialCount += 1;
        });

        const whatsappPill = root.querySelector('[data-sf-preview-pill="whatsapp"]');
        const whatsappStatus = root.querySelector('[data-sf-status="whatsapp"]');
        if (whatsappPill) whatsappPill.hidden = !whatsappActive;
        if (whatsappStatus) {
            whatsappStatus.textContent = whatsappToggle?.checked
                ? (whatsappActive ? 'Visible' : 'Falta número válido')
                : 'Oculto';
        }
        if (whatsappActive) activeSocialCount += 1;

        if (socialCard) socialCard.classList.toggle('opacity-60', activeSocialCount === 0);
        if (socialEmpty) socialEmpty.hidden = activeSocialCount > 0;
    };

    root.querySelectorAll('[data-sf-input], [data-sf-toggle]').forEach((element) => {
        element.addEventListener('input', refreshPreview);
        element.addEventListener('change', refreshPreview);
    });

    refreshPreview();
});
