/* Dukani POS — static marketing site (GitHub Pages).
 *
 * Static sibling of site/assets/site.js. GitHub Pages cannot run PHP, so there
 * is no checkout API and no review API here. Instead, the order and review
 * forms compose a WhatsApp message the visitor sends to the shop; payment links
 * and review publishing are handled by a human on the other side.
 *
 * Everything else (nav, tour tabs, currency toggle, modals) matches the PHP
 * site, so the two versions look and behave the same.
 */
(() => {
    'use strict';

    const CFG = window.DUKANI_SITE || {};
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const fmtKES = (minor) => 'Ksh ' + new Intl.NumberFormat('en-KE').format(Math.round(minor / 100));
    const fmtUSD = (major) => '$' + new Intl.NumberFormat('en-US').format(major);
    let currency = 'KES';

    const planById = (id) => CFG.plans.find((p) => p.id === id) || CFG.plans[0];
    const whatsappUrl = (text) => `https://wa.me/${CFG.whatsapp}?text=${encodeURIComponent(text)}`;
    const mailUrl = (subject, body) => `mailto:${CFG.email}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`;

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

    function openExternal(url) {
        const win = window.open(url, '_blank');
        if (win) {
            try { win.opener = null; } catch (e) { /* cross-origin, fine */ }
        } else {
            toast('Your browser blocked the pop-up — use the button in the dialog.');
        }
        return win;
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        }[ch]));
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
    const handoffView = $('#checkoutHandoff');

    function showView(view) {
        [checkoutForm, handoffView].forEach((el) => {
            if (el) el.hidden = el !== view;
        });
        if (buyModal) buyModal.querySelector('.modal-panel')?.scrollTo({ top: 0 });
    }

    function resetCheckoutView() {
        showView(checkoutForm);
        const error = $('#orderError');
        if (error) error.hidden = true;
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

    function showHandoff(order) {
        const lines = [
            ['Plan', order.plan.name],
            ['Amount', `${fmtKES(order.plan.kes)} (charged in KES)`],
            ['Name', order.name],
            ['Phone', order.phone],
        ];

        const list = $('#manualLines');
        if (list) {
            list.innerHTML = lines.map(([label, value]) =>
                `<div><span>${escapeHtml(label)}</span><strong>${escapeHtml(value)}</strong></div>`
            ).join('');
        }

        const message = [
            'New Dukani POS order',
            `Plan: ${order.plan.name} (${fmtKES(order.plan.kes)})`,
            `Name: ${order.name}`,
            order.business ? `Shop: ${order.business}` : '',
            `Email: ${order.email}`,
            `Phone: ${order.phone}`,
            order.location ? `Town / county: ${order.location}` : '',
            '',
            'Please send me a secure payment link.',
        ].filter((line) => line !== '').join('\n');

        const url = whatsappUrl(message);
        const wa = $('#manualWhatsapp');
        if (wa) wa.href = url;
        const email = $('#manualEmail');
        if (email) email.href = mailUrl(`Dukani POS order — ${order.plan.name}`, message);
        const note = $('#manualNote');
        if (note) note.textContent = 'Nothing is charged until you receive and pay the secure link.';

        showView(handoffView);
        openExternal(url);
    }

    if (orderForm) {
        orderForm.addEventListener('submit', (event) => {
            event.preventDefault();
            const error = $('#orderError');
            if (error) error.hidden = true;

            const form = new FormData(orderForm);
            const value = (key) => (form.get(key) || '').toString().trim();

            if (!form.get('terms')) {
                if (error) { error.textContent = 'Please accept the licence terms to continue.'; error.hidden = false; }
                return;
            }

            const order = {
                plan: planById($('#planInput').value),
                name: value('name'),
                business: value('business'),
                email: value('email'),
                phone: value('phone'),
                location: value('location'),
            };

            let problem = '';
            if (!order.name) problem = 'Please enter your full name.';
            else if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(order.email)) problem = 'Please enter a valid email address.';
            else if (!order.phone) problem = 'Please enter the phone number we should use for M-Pesa.';
            if (problem) {
                if (error) { error.textContent = problem; error.hidden = false; }
                return;
            }

            showHandoff(order);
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
        reviewForm.addEventListener('submit', (event) => {
            event.preventDefault();
            const error = $('#reviewError');
            if (error) error.hidden = true;

            const form = new FormData(reviewForm);
            const value = (key) => (form.get(key) || '').toString().trim();
            const name = value('name');
            const message = value('message');

            let problem = '';
            if (!name) problem = 'Please add your name.';
            else if (message.length < 20) problem = 'Please write at least 20 characters about your shop.';
            if (problem) {
                if (error) { error.textContent = problem; error.hidden = false; }
                return;
            }

            const rating = Number(ratingInput.value || 5);
            const text = [
                'Dukani POS review',
                `Rating: ${rating}/5`,
                `Name: ${name}`,
                value('business') ? `Shop: ${value('business')}` : '',
                value('role') ? `Role: ${value('role')}` : '',
                '',
                message,
            ].filter((line) => line !== '').join('\n');

            const url = whatsappUrl(text);
            const link = $('#reviewWhatsapp');
            if (link) link.href = url;

            reviewForm.hidden = true;
            if (reviewThanks) reviewThanks.hidden = false;
            openExternal(url);
        });
    }

    paintPrices();
})();
