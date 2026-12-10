/* Dukani POS marketing site - checkout, reviews, small UI interactions. */
(() => {
    'use strict';

    const CFG = window.DUKANI_SITE || {};
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const fmtKES = (minor) => 'Ksh ' + new Intl.NumberFormat('en-KE').format(Math.round(minor / 100));
    const fmtUSD = (major) => '$' + new Intl.NumberFormat('en-US').format(major);
    let currency = 'KES';

    const planById = (id) => CFG.plans.find((p) => p.id === id) || CFG.plans[0];

    /* ---------------------------------------------------------------- utils */
    function toast(message) {
        const el = $('#toast');
        if (!el) return;
        el.textContent = message;
        el.hidden = false;
        requestAnimationFrame(() => el.classList.add('show'));
        clearTimeout(toast._t);
        toast._t = setTimeout(() => {
            el.classList.remove('show');
            setTimeout(() => { el.hidden = true; }, 260);
        }, 4200);
    }

    async function api(action, { method = 'GET', body = null, params = {} } = {}) {
        const url = new URL(CFG.api, window.location.href);
        url.searchParams.set('action', action);
        Object.entries(params).forEach(([k, v]) => url.searchParams.set(k, v));

        const options = { method, headers: {}, credentials: 'same-origin' };
        if (body) {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(body);
        }

        const response = await fetch(url.toString(), options);
        let data = null;
        try { data = await response.json(); } catch (e) { data = null; }
        if (!data) throw new Error('The server did not respond properly. Please try again.');
        if (!response.ok || !data.ok) throw new Error(data.error || 'Something went wrong. Please try again.');
        return data;
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        }[ch]));
    }

    function stars(rating) {
        let out = '';
        for (let i = 1; i <= 5; i++) {
            out += `<span class="star${i <= rating ? ' on' : ''}"><svg class="ico sm" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="m12 3 2.7 5.6 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1L3.2 9.5l6.1-.9L12 3Z"/></svg></span>`;
        }
        return out;
    }

    /* ------------------------------------------------------------- navigation */
    const navToggle = $('#navToggle');
    const siteNav = $('#siteNav');
    if (navToggle && siteNav) {
        navToggle.addEventListener('click', () => {
            const open = navToggle.getAttribute('aria-expanded') !== 'true';
            navToggle.setAttribute('aria-expanded', String(open));
            siteNav.classList.toggle('open', open);
        });
        siteNav.addEventListener('click', (event) => {
            if (event.target.closest('a')) {
                navToggle.setAttribute('aria-expanded', 'false');
                siteNav.classList.remove('open');
            }
        });
    }

    /* ----------------------------------------------------------------- tour */
    const tourCaptions = {
        sales: 'Scan or search, build the cart, then take cash, M-Pesa, card or credit.',
        dashboard: 'Your day at a glance: revenue, top products, payment mix and low stock.',
        reports: 'Pick a period, compare branches and export any report to CSV.',
    };
    $$('.tour-tab').forEach((tab) => {
        tab.addEventListener('click', () => {
            const shot = tab.dataset.shot;
            $$('.tour-tab').forEach((t) => {
                const active = t === tab;
                t.classList.toggle('is-active', active);
                t.setAttribute('aria-selected', String(active));
            });
            const image = $('#tourImage');
            if (image) {
                image.src = `assets/img/shot-${shot}.png`;
                image.alt = tab.textContent.trim();
            }
            const caption = $('#tourCaption');
            if (caption) caption.textContent = tourCaptions[shot] || '';
        });
    });

    /* ------------------------------------------------------------- currency */
    function paintPrices() {
        $$('.price-amount').forEach((el) => {
            const kes = Number(el.dataset.kes || 0);
            const usd = Number(el.dataset.usd || 0);
            el.textContent = currency === 'USD' ? fmtUSD(usd) : fmtKES(kes);
        });
        const plan = planById($('#planInput')?.value || 'business');
        const amount = $('#summaryPrice');
        if (amount) amount.textContent = currency === 'USD' ? fmtUSD(plan.usd) : fmtKES(plan.kes);
        const pay = $('#payAmount');
        if (pay) pay.textContent = currency === 'USD' ? fmtUSD(plan.usd) : fmtKES(plan.kes);
        const fx = $('#fxNote');
        if (fx) fx.hidden = currency !== 'USD';
    }

    $$('.currency-toggle button').forEach((button) => {
        button.addEventListener('click', () => {
            currency = button.dataset.currency === 'USD' ? 'USD' : 'KES';
            $$('.currency-toggle button').forEach((b) => b.classList.toggle('is-active', b === button));
            paintPrices();
        });
    });

    /* ---------------------------------------------------------------- modals */
    let lastFocus = null;

    function openModal(modal) {
        if (!modal) return;
        lastFocus = document.activeElement;
        modal.hidden = false;
        document.body.style.overflow = 'hidden';
        const focusable = modal.querySelector('input, button, a[href], select, textarea');
        setTimeout(() => (focusable || modal.querySelector('.modal-close'))?.focus(), 60);
    }

    function closeModal(modal) {
        if (!modal) return;
        modal.hidden = true;
        document.body.style.overflow = '';
        if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
        if (modal.id === 'buyModal') resetCheckoutView();
    }

    $$('.modal').forEach((modal) => {
        modal.addEventListener('click', (event) => {
            if (event.target.closest('[data-close]')) closeModal(modal);
        });
        modal.addEventListener('keydown', (event) => {
            if (event.key !== 'Tab') return;
            const items = $$('button, [href], input, select, textarea', modal)
                .filter((el) => !el.disabled && el.offsetParent !== null);
            if (!items.length) return;
            const first = items[0];
            const last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault(); last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault(); first.focus();
            }
        });
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        const open = $$('.modal').find((modal) => !modal.hidden);
        if (open) closeModal(open);
    });

    /* --------------------------------------------------------------- checkout */
    const buyModal = $('#buyModal');
    const orderForm = $('#orderForm');
    const checkoutForm = $('#checkoutForm');
    const manualView = $('#checkoutManual');
    const pendingView = $('#checkoutPending');
    const successView = $('#checkoutSuccess');
    let pollTimer = null;
    let currentOrder = null;

    function showView(view) {
        [checkoutForm, manualView, pendingView, successView].forEach((el) => {
            if (el) el.hidden = el !== view;
        });
        if (buyModal) buyModal.querySelector('.modal-panel')?.scrollTo({ top: 0 });
    }

    function resetCheckoutView() {
        showView(checkoutForm);
        const error = $('#orderError');
        if (error) error.hidden = true;
        const submit = $('#orderSubmit');
        if (submit) submit.disabled = false;
        clearInterval(pollTimer);
    }

    function fillPlan(planId) {
        const plan = planById(planId);
        $('#planInput').value = plan.id;
        $('#summaryPlan').textContent = plan.name;
        $('#summaryMeta').textContent = `${plan.tills} · ${plan.support}`;
        $('#termsPlan').textContent = plan.name;
        paintPrices();
        const list = $('#summaryIncludes');
        if (list) list.innerHTML = plan.features.slice(0, 5).map((f) => `<li><svg class="ico xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4 12.5 5 5L20 6.5"/></svg>${escapeHtml(f)}</li>`).join('');
    }

    $$('[data-buy]').forEach((button) => {
        button.addEventListener('click', () => {
            fillPlan(button.dataset.buy);
            openModal(buyModal);
        });
    });

    function showManual(instructions) {
        const list = $('#manualLines');
        if (list && instructions.lines) {
            list.innerHTML = instructions.lines.map(([label, value]) =>
                `<div><span>${escapeHtml(label)}</span><strong>${escapeHtml(value)}</strong></div>`
            ).join('');
        }
        const note = $('#manualNote');
        if (note) note.textContent = instructions.note || '';
        const wa = $('#manualWhatsapp');
        if (wa) {
            const text = `Hi, I have paid for Dukani POS. Reference ${currentOrder.reference}, amount ${fmtKES(currentOrder.amount)}. M-Pesa code: `;
            wa.href = `https://wa.me/${instructions.whatsapp}?text=${encodeURIComponent(text)}`;
        }
        showView(manualView);
    }

    function showPending(reference) {
        const ref = $('#pendingRef');
        if (ref) ref.textContent = reference;
        showView(pendingView);
        startPolling(reference);
    }

    function showSuccess(order) {
        clearInterval(pollTimer);
        currentOrder = order;
        const copy = $('#successCopy');
        if (copy) {
            copy.textContent = CFG.mailEnabled
                ? `A copy has been sent to ${order.email}. Keep this key safe.`
                : `Keep this key safe — it is tied to your order ${order.reference}.`;
        }
        const key = $('#licenseKey');
        if (key) key.textContent = order.license_key || '—';

        const download = $('#downloadBtn');
        const note = $('#downloadNote');
        if (download) {
            if (order.download_url && CFG.downloads) {
                download.href = order.download_url;
                download.hidden = false;
                if (note) note.textContent = 'Windows installer · Keep your licence key safe.';
            } else {
                download.hidden = true;
                if (note) note.textContent = 'We will send your installer link by email and WhatsApp shortly.';
            }
        }
        showView(successView);
    }

    function startPolling(reference) {
        clearInterval(pollTimer);
        const token = currentOrder?.token || sessionStorage.getItem('dukaniOrderToken') || '';
        let attempts = 0;

        pollTimer = setInterval(async () => {
            attempts += 1;
            if (attempts > 30) {
                clearInterval(pollTimer);
                const text = $('#pendingText');
                if (text) {
                    text.innerHTML = 'Still waiting for confirmation. If you have paid, send the M-Pesa code on WhatsApp and we will activate your licence manually.';
                }
                return;
            }
            try {
                const data = await api('status', { params: { ref: reference, token } });
                if (data.order.status === 'paid') {
                    showSuccess({ ...data.order, token });
                } else if (['failed', 'cancelled'].includes(data.order.status)) {
                    clearInterval(pollTimer);
                    const title = $('#pendingTitle');
                    const text = $('#pendingText');
                    if (title) title.textContent = 'Payment not completed';
                    if (text) text.textContent = 'The payment was cancelled or did not go through. You can try again from the pricing section.';
                }
            } catch (e) {
                /* transient network error — keep polling */
            }
        }, 4000);
    }

    if (orderForm) {
        orderForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const error = $('#orderError');
            const submit = $('#orderSubmit');
            if (error) error.hidden = true;

            const form = new FormData(orderForm);
            if (!form.get('terms')) {
                if (error) { error.textContent = 'Please accept the licence terms to continue.'; error.hidden = false; }
                return;
            }

            submit.disabled = true;
            const original = submit.innerHTML;
            submit.textContent = 'Starting secure checkout…';

            try {
                const payload = {
                    csrf: CFG.csrf,
                    plan: $('#planInput').value,
                    name: (form.get('name') || '').toString().trim(),
                    business: (form.get('business') || '').toString().trim(),
                    email: (form.get('email') || '').toString().trim(),
                    phone: (form.get('phone') || '').toString().trim(),
                    location: (form.get('location') || '').toString().trim(),
                };
                const data = await api('checkout', { method: 'POST', body: payload });
                currentOrder = { ...data.order, token: data.token };
                sessionStorage.setItem('dukaniOrderToken', data.token);

                if (data.type === 'redirect' && data.url) {
                    window.location.href = data.url;
                    return;
                }
                if (data.type === 'manual') {
                    showManual(data.instructions);
                    return;
                }
                if (data.type === 'paid') {
                    showSuccess(currentOrder);
                    return;
                }
                showPending(data.reference);
            } catch (e) {
                if (error) { error.textContent = e.message; error.hidden = false; }
                submit.disabled = false;
                submit.innerHTML = original;
            }
        });
    }

    const manualCheck = $('#manualCheck');
    if (manualCheck) {
        manualCheck.addEventListener('click', () => {
            if (currentOrder?.reference) showPending(currentOrder.reference);
        });
    }

    const copyButton = $('#copyLicense');
    if (copyButton) {        copyButton.addEventListener('click', async () => {
            const text = $('#licenseKey')?.textContent?.trim() || '';
            try {
                await navigator.clipboard.writeText(text);
                toast('Licence key copied');
            } catch (e) {
                toast('Select the key and copy it manually');
            }
        });
    }

    /* --------------------------------------------------------------- reviews */
    const reviewModal = $('#reviewModal');
    const reviewForm = $('#reviewForm');
    const reviewThanks = $('#reviewThanks');
    const ratingInput = $('#reviewRating');

    function openReview() {
        if (reviewThanks) reviewThanks.hidden = true;
        if (reviewForm) reviewForm.hidden = false;
        openModal(reviewModal);
    }
    $$('#reviewOpen, [data-review-open]').forEach((button) => {
        button.addEventListener('click', openReview);
    });

    $$('.star-pick').forEach((star) => {
        star.addEventListener('click', () => {
            const value = Number(star.dataset.rating);
            ratingInput.value = String(value);
            $$('.star-pick').forEach((s) => {
                const on = Number(s.dataset.rating) <= value;
                s.classList.toggle('on', on);
                s.setAttribute('aria-checked', String(Number(s.dataset.rating) === value));
            });
        });
    });

    if (reviewForm) {
        reviewForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const error = $('#reviewError');
            const submit = $('#reviewSubmit');
            if (error) error.hidden = true;

            const form = new FormData(reviewForm);
            submit.disabled = true;
            const original = submit.textContent;
            submit.textContent = 'Sending…';

            try {
                const data = await api('review', {
                    method: 'POST',
                    body: {
                        csrf: CFG.csrf,
                        name: (form.get('name') || '').toString().trim(),
                        business: (form.get('business') || '').toString().trim(),
                        role: (form.get('role') || '').toString().trim(),
                        rating: Number(ratingInput.value || 5),
                        message: (form.get('message') || '').toString().trim(),
                    },
                });
                reviewForm.hidden = true;
                if (reviewThanks) reviewThanks.hidden = false;
                if (data.approved) {
                    loadReviews();
                }
            } catch (e) {
                if (error) { error.textContent = e.message; error.hidden = false; }
                submit.disabled = false;
                submit.textContent = original;
            }
        });
    }

    async function loadReviews() {
        try {
            const data = await api('reviews');
            renderSummary(data.summary);
            renderReviews(data.reviews);
        } catch (e) { /* leave server-rendered content in place */ }
    }

    function renderSummary(summary) {
        const avg = $('#ratingAverage');
        if (avg) {
            avg.textContent = summary.count ? Number(summary.average).toFixed(1) : 'New';
            avg.classList.toggle('is-new', !summary.count);
        }
        const count = $('#ratingCount');
        if (count) count.textContent = `${summary.count} review${summary.count === 1 ? '' : 's'}`;
        const wrapper = $('#ratingStars');
        if (wrapper) {
            wrapper.innerHTML = stars(Math.round(Number(summary.average)));
            wrapper.setAttribute('aria-label', `${summary.average} out of 5`);
        }
        const bars = $('#ratingBars');
        if (bars) {
            bars.innerHTML = [5, 4, 3, 2, 1].map((star) => {
                const n = summary.dist[star] || 0;
                const pct = summary.count ? Math.round((n / summary.count) * 100) : 0;
                return `<div class="rating-bar"><span>${star}</span><div><i style="width:${pct}%"></i></div><em>${n}</em></div>`;
            }).join('');
        }
    }

    function renderReviews(reviews) {
        const list = $('#reviewsList');
        if (!list) return;
        if (!reviews.length) {
            list.innerHTML = `<div class="review-empty"><span class="empty-icon">${$('.empty-icon')?.innerHTML || ''}</span>
                <h3>No reviews yet — be the first.</h3>
                <p>Using Dukani POS in your shop? Tell other shopkeepers what changed. Reviews are published after a quick check.</p>
                <button class="btn btn-primary btn-sm" type="button" data-review-open>Write the first review</button></div>`;
            $$('[data-review-open]', list).forEach((button) => button.addEventListener('click', openReview));
            return;
        }
        list.innerHTML = reviews.map((review) => {
            const meta = [review.role, review.business].filter(Boolean).join(' · ');
            const date = new Date(review.created_at);
            const label = isNaN(date) ? '' : date.toLocaleDateString('en-GB', { month: 'short', year: 'numeric' });
            return `<article class="review-card">
                <header>
                    <span class="avatar" aria-hidden="true">${escapeHtml((review.name || '?').charAt(0).toUpperCase())}</span>
                    <div><strong>${escapeHtml(review.name)}</strong><span>${escapeHtml(meta || 'Customer')}</span></div>
                    <div class="stars" role="img" aria-label="${review.rating} out of 5">${stars(review.rating)}</div>
                </header>
                <p>${escapeHtml(review.message).replace(/\n/g, '<br>')}</p>
                <time datetime="${escapeHtml(review.created_at)}">${label}</time>
            </article>`;
        }).join('');
    }

    /* ------------------------------------------------------- return from pay */
    function initialiseFromQuery() {
        const params = new URLSearchParams(window.location.search);
        const paid = params.get('paid');
        const token = params.get('t') || sessionStorage.getItem('dukaniOrderToken') || '';
        const reference = params.get('ref');

        if (paid && token) {
            currentOrder = { reference: paid, token };
            openModal(buyModal);
            showPending(paid);
            return;
        }

        if (params.get('payment') === 'pending' && reference) {
            currentOrder = { reference, token };
            openModal(buyModal);
            showPending(reference);
            return;
        }

        if (params.get('payment') === 'unknown') {
            toast('We could not match that payment. Please contact us.');
        }
    }

    paintPrices();
    initialiseFromQuery();
})();
