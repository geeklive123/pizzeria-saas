export function initStorefrontCatalog(doc = document, win = window) {
    const root = doc.querySelector('[data-storefront-catalog-root]');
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

    // Keep exact price, availability badge, and "Desde" state in sync when selecting a specific variant.
    doc.addEventListener('change', (event) => syncSelectedVariantCard(event.target));
    doc.addEventListener('click', (event) => {
        const pill = event.target?.closest?.('.commercial-variant-pill');
        if (!pill) return;
        const radio = pill.querySelector?.('input[type="radio"]');
        if (radio && !radio.disabled) {
            syncSelectedVariantCard(radio);
        }
    });

    // Hero carousel controller with image/video support, deferred inactive video loading, and pause rules.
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

    // Hash-based category navigation on /tienda without page reloads or extra Laravel routes.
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
