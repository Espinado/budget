import Swal from 'sweetalert2';
import 'sweetalert2/dist/sweetalert2.min.css';
import { installDateFields } from './date-fields.js';

document.addEventListener('input', (event) => {
    const field = event.target;

    if (!(field instanceof HTMLInputElement) || !field.hasAttribute('data-money') || field.dataset.moneyNormalizing === '1') {
        return;
    }

    const current = field.value;

    if (!current.includes('.') && !current.startsWith(',')) {
        return;
    }

    const next = current.replaceAll('.', ',').replace(/^,/, '0,');

    if (next === current) {
        return;
    }

    const start = field.selectionStart ?? next.length;
    const end = field.selectionEnd ?? next.length;
    const shift = next.length - current.length;

    field.dataset.moneyNormalizing = '1';
    field.value = next;
    field.setSelectionRange(start + shift, end + shift);
    field.dispatchEvent(new InputEvent('input', { bubbles: true }));
    delete field.dataset.moneyNormalizing;
}, true);

const themeMedia = window.matchMedia('(prefers-color-scheme: dark)');

function themePreference() {
    try {
        const stored = localStorage.getItem('fm-theme');

        if (stored === 'light' || stored === 'dark' || stored === 'system') {
            return stored;
        }
    } catch (error) {
        return 'system';
    }

    return 'system';
}

function applyTheme(pref = themePreference()) {
    const dark = pref === 'dark' || (pref === 'system' && themeMedia.matches);
    const root = document.documentElement;

    root.classList.toggle('dark', dark);
    root.dataset.themePref = pref;
    root.style.colorScheme = dark ? 'dark' : 'light';

    const meta = document.querySelector('meta[name="theme-color"]');

    if (meta) {
        meta.setAttribute('content', dark ? '#1c1917' : '#0f6e6b');
    }

    document.querySelectorAll('[data-theme-choice]').forEach((button) => {
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }

        const active = button.dataset.themeChoice === pref;
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
        button.setAttribute('aria-checked', active ? 'true' : 'false');
    });

    const themeButton = document.getElementById('fm-header-theme');

    if (themeButton instanceof HTMLButtonElement) {
        const label = themeButton.dataset[`themeLabel${pref[0].toUpperCase()}${pref.slice(1)}`] || pref;
        const text = `${themeButton.dataset.themeLabelPrefix}: ${label}`;
        themeButton.title = text;
        themeButton.setAttribute('aria-label', text);
        themeButton.querySelectorAll('[data-theme-icon]').forEach((icon) => {
            if (icon instanceof SVGElement) {
                icon.toggleAttribute('hidden', icon.dataset.themeIcon !== pref);
            }
        });
    }
}

function themeMenuItems() {
    return [...document.querySelectorAll('#fm-theme-menu [role="menuitemradio"]')].filter((item) => item instanceof HTMLButtonElement);
}

function focusThemeMenuItem(item) {
    const items = themeMenuItems();

    items.forEach((entry) => {
        entry.tabIndex = entry === item ? 0 : -1;
    });

    if (item instanceof HTMLButtonElement) {
        item.focus();
    }
}

function themeMenuOpen() {
    const menu = document.getElementById('fm-theme-menu');

    if (!(menu instanceof HTMLElement)) {
        return false;
    }

    if (typeof menu.showPopover === 'function' && CSS.supports('selector(:popover-open)')) {
        return menu.matches(':popover-open');
    }

    return menu.dataset.themeMenuOpen === '1';
}

function placeThemeMenu() {
    const button = document.getElementById('fm-header-theme');
    const menu = document.getElementById('fm-theme-menu');

    if (!(button instanceof HTMLButtonElement) || !(menu instanceof HTMLElement)) {
        return;
    }

    const rect = button.getBoundingClientRect();
    const inset = 8;
    const menuWidth = menu.offsetWidth;
    const desiredRight = Math.round(window.innerWidth - rect.right);
    const maxRight = Math.max(inset, window.innerWidth - menuWidth - inset);
    const right = Math.min(Math.max(desiredRight, inset), maxRight);

    menu.style.top = `${Math.round(rect.bottom + 6)}px`;
    menu.style.right = `${right}px`;
    menu.style.left = 'auto';
}

function openThemeMenu() {
    const button = document.getElementById('fm-header-theme');
    const menu = document.getElementById('fm-theme-menu');

    if (!(button instanceof HTMLButtonElement) || !(menu instanceof HTMLElement)) {
        return;
    }

    if (typeof menu.showPopover === 'function' && CSS.supports('selector(:popover-open)')) {
        menu.showPopover();
    } else {
        menu.hidden = false;
        menu.style.display = 'grid';
        menu.dataset.themeMenuOpen = '1';
    }

    placeThemeMenu();
    button.setAttribute('aria-expanded', 'true');

    const items = themeMenuItems();
    const checked = items.find((item) => item.getAttribute('aria-checked') === 'true') || items[0];
    focusThemeMenuItem(checked);
}

function closeThemeMenu(restoreFocus = false) {
    const button = document.getElementById('fm-header-theme');
    const menu = document.getElementById('fm-theme-menu');

    if (menu instanceof HTMLElement) {
        if (typeof menu.hidePopover === 'function' && CSS.supports('selector(:popover-open)') && menu.matches(':popover-open')) {
            menu.hidePopover();
        }

        menu.hidden = false;
        menu.style.display = '';
        delete menu.dataset.themeMenuOpen;
    }

    if (button instanceof HTMLButtonElement) {
        button.setAttribute('aria-expanded', 'false');

        if (restoreFocus) {
            button.focus();
        }
    }
}

function moveThemeMenuFocus(step) {
    const items = themeMenuItems();

    if (items.length === 0) {
        return;
    }

    const current = items.findIndex((item) => item === document.activeElement);
    const next = current === -1 ? 0 : (current + step + items.length) % items.length;
    focusThemeMenuItem(items[next]);
}

function setThemePreference(pref) {
    try {
        localStorage.setItem('fm-theme', pref);
    } catch (error) {
        // Preference stays for this page even if storage is blocked.
    }

    applyTheme(pref);
}

document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-theme-choice]') : null;

    if (!(button instanceof HTMLButtonElement)) {
        return;
    }

    const pref = button.dataset.themeChoice;

    if (pref === 'system' || pref === 'light' || pref === 'dark') {
        setThemePreference(pref);
        closeThemeMenu(true);
    }
});

document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('#fm-header-theme') : null;
    const menu = document.getElementById('fm-theme-menu');

    if (button instanceof HTMLButtonElement && menu instanceof HTMLElement) {
        if (themeMenuOpen()) {
            closeThemeMenu(true);
        } else {
            closeAllLanguageLists();
            openThemeMenu();
        }

        return;
    }

    if (themeMenuOpen() && event.target instanceof Element && !event.target.closest('#fm-theme-control') && !event.target.closest('#fm-theme-menu')) {
        closeThemeMenu();
    }
});

document.addEventListener('keydown', (event) => {
    const menu = document.getElementById('fm-theme-menu');
    const button = document.getElementById('fm-header-theme');
    const open = themeMenuOpen();
    const onTrigger = event.target === button;
    const inMenu = event.target instanceof Element && event.target.closest('#fm-theme-menu');

    if (!open && onTrigger && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
        event.preventDefault();
        openThemeMenu();
        return;
    }

    if (!open) {
        return;
    }

    if (event.key === 'Escape') {
        event.preventDefault();
        closeThemeMenu(true);
        return;
    }

    if (!inMenu && !onTrigger) {
        return;
    }

    if (event.key === 'ArrowDown') {
        event.preventDefault();
        moveThemeMenuFocus(1);
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        moveThemeMenuFocus(-1);
    } else if (event.key === 'Home') {
        event.preventDefault();
        focusThemeMenuItem(themeMenuItems()[0]);
    } else if (event.key === 'End') {
        event.preventDefault();
        const items = themeMenuItems();
        focusThemeMenuItem(items[items.length - 1]);
    } else if (event.key === 'Tab') {
        closeThemeMenu();
    }
});

themeMedia.addEventListener('change', () => {
    if (themePreference() === 'system') {
        applyTheme('system');
    }
});

window.addEventListener('resize', () => {
    if (themeMenuOpen()) {
        placeThemeMenu();
    }
});

window.addEventListener('scroll', () => {
    if (themeMenuOpen()) {
        placeThemeMenu();
    }
}, true);

applyTheme();

const accordionIdleMs = 60_000;
let accordionIdleTimer = 0;

function closeOpenDetails() {
    document.querySelectorAll('details[open]').forEach((node) => {
        node.open = false;
    });
}

function closeLivewireAccordions() {
    if (!window.Livewire) {
        return;
    }

    Livewire.all().forEach((component) => {
        if (component.name === 'budget.dashboard' || component.name === 'budget.settings' || component.name === 'budget.statistics') {
            component.$wire.closeAccordions();
        }
    });
}

function settleAccordions() {
    const expanded = document.querySelector('[aria-expanded="true"]');
    const repeating = document.querySelector('details.repeating-row[open]');

    closeOpenDetails();

    if (expanded || repeating) {
        closeLivewireAccordions();
    }
}

function armAccordionIdle() {
    window.clearTimeout(accordionIdleTimer);
    accordionIdleTimer = window.setTimeout(settleAccordions, accordionIdleMs);
}

['pointerdown', 'keydown', 'input', 'scroll', 'touchstart'].forEach((eventName) => {
    document.addEventListener(eventName, armAccordionIdle, { capture: true, passive: true });
});

document.addEventListener('toggle', (event) => {
    const details = event.target;

    if (!(details instanceof HTMLDetailsElement) || !details.open) {
        return;
    }

    const multiOpenGroup = details.closest('[data-multi-open]');

    document.querySelectorAll('details[open]').forEach((node) => {
        if (node === details) {
            return;
        }

        if (multiOpenGroup && multiOpenGroup.contains(node)) {
            return;
        }

        if (details.classList.contains('forecast-tip') && !node.classList.contains('forecast-tip')) {
            return;
        }

        node.open = false;
    });
}, true);

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element) || event.target.closest('details')) {
        return;
    }

    const keepServerOpen = document.querySelector('[aria-expanded="true"], details.repeating-row[open]');
    const link = event.target.closest('a[href]');

    closeOpenDetails();

    if (!link || !keepServerOpen) {
        return;
    }

    const url = new URL(link.href, window.location.href);

    if (url.origin === window.location.origin && url.pathname !== window.location.pathname) {
        closeLivewireAccordions();
    }
}, true);

window.addEventListener('pagehide', closeOpenDetails);
window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
        settleAccordions();
    }
});

armAccordionIdle();

function confirmCopy(name, fallback) {
    return document.querySelector('meta[name="' + name + '"]')?.content || fallback;
}

function askWithSweetAlert(message) {
    const text = String(message || confirmCopy('confirm-copy-prompt', 'Подтвердите действие.'));
    const destructive = /удал|убрать|delete|remove/i.test(text);

    return Swal.fire({
        title: destructive ? confirmCopy('confirm-copy-delete-title', 'Удалить?') : confirmCopy('confirm-copy-title', 'Подтвердите'),
        text,
        icon: 'warning',
        showCancelButton: true,
        focusCancel: true,
        heightAuto: false,
        buttonsStyling: true,
        confirmButtonText: destructive ? confirmCopy('confirm-copy-delete', 'Удалить') : confirmCopy('confirm-copy-yes', 'Да'),
        cancelButtonText: confirmCopy('confirm-copy-cancel', 'Отмена'),
        confirmButtonColor: destructive ? '#e11d48' : '#0f6e6b',
        cancelButtonColor: '#78716c',
        reverseButtons: true,
    });
}

function bindSweetConfirm(el) {
    if (!(el instanceof HTMLElement) || !el.hasAttribute('wire:confirm')) {
        return;
    }

    const message = el.getAttribute('wire:confirm').replaceAll('\\n', '\n');

    el.__livewire_confirm = (action, instead) => {
        askWithSweetAlert(message).then((result) => {
            if (result.isConfirmed) {
                action();

                return;
            }

            instead();
        });
    };
}

function bindSweetConfirms(root) {
    const scope = root instanceof HTMLElement ? root : document;

    if (scope instanceof HTMLElement) {
        bindSweetConfirm(scope);
    }

    scope.querySelectorAll('[wire\\:confirm]').forEach((el) => bindSweetConfirm(el));
}

window.alert = (message) => {
    Swal.fire({
        text: String(message ?? ''),
        confirmButtonText: confirmCopy('confirm-copy-ok', 'Хорошо'),
        confirmButtonColor: '#0f6e6b',
        heightAuto: false,
    });
};

function installSweetConfirms() {
    bindSweetConfirms(document);

    if (!window.Livewire || window.__familyMoneySweetConfirm) {
        return;
    }

    window.__familyMoneySweetConfirm = true;

    const rebind = (root) => queueMicrotask(() => bindSweetConfirms(root || document));

    Livewire.hook('morphed', () => {
        rebind(document);
    });
    Livewire.hook('morph.added', ({ el }) => rebind(el));
    Livewire.hook('directive.init', ({ el, directive }) => {
        if (directive?.value === 'confirm') {
            rebind(el);
        }
    });
}

if (window.Livewire) {
    installSweetConfirms();
} else {
    document.addEventListener('livewire:initialized', installSweetConfirms);
}

let budgetDayTimer = 0;
let budgetDaySkew = 0;
let budgetDayStamp = '';
let budgetDayMissedMidnight = '';
let budgetDayMisses = 0;
let budgetDayWake = false;
let budgetDayRefreshAt = 0;

function budgetDayRoot() {
    return document.querySelector('[data-budget-day][data-budget-midnight][data-budget-now]');
}

function budgetDayEditing() {
    const active = document.activeElement;

    return Boolean(document.querySelector('dialog[open], .swal2-container'))
        || (active instanceof HTMLElement && Boolean(active.closest('input, textarea, select')));
}

function syncBudgetDayClock(root) {
    if (root.dataset.budgetNow === budgetDayStamp) {
        return;
    }

    budgetDayStamp = root.dataset.budgetNow;
    budgetDaySkew = Number(budgetDayStamp) * 1000 - Date.now();
}

function refreshBudgetDashboard() {
    const root = budgetDayRoot();

    if (!root) {
        return;
    }

    if (!window.Livewire) {
        window.location.reload();

        return;
    }

    if (budgetDayEditing()) {
        window.clearTimeout(budgetDayTimer);
        budgetDayTimer = window.setTimeout(refreshBudgetDashboard, 60_000);

        return;
    }

    const components = Livewire.all().filter((component) => component.name === 'budget.dashboard');

    if (components.length === 0) {
        return;
    }

    if (Date.now() - budgetDayRefreshAt < 60_000) {
        window.clearTimeout(budgetDayTimer);
        budgetDayTimer = window.setTimeout(armBudgetDay, 60_000);

        return;
    }

    budgetDayRefreshAt = Date.now();
    components.forEach((component) => component.$wire.$refresh());
}

function armBudgetDay() {
    window.clearTimeout(budgetDayTimer);

    const root = budgetDayRoot();

    if (!root) {
        return;
    }

    syncBudgetDayClock(root);

    const midnight = Number(root.dataset.budgetMidnight) * 1000;
    const wait = midnight - (Date.now() + budgetDaySkew) + 1500;

    if (!Number.isFinite(wait)) {
        return;
    }

    if (wait <= 0) {
        if (budgetDayMissedMidnight !== root.dataset.budgetMidnight) {
            budgetDayMissedMidnight = root.dataset.budgetMidnight;
            budgetDayMisses = 0;
        }

        if (budgetDayMisses >= 3 && !budgetDayWake) {
            return;
        }

        budgetDayWake = false;
        budgetDayMisses += 1;
        budgetDayTimer = window.setTimeout(refreshBudgetDashboard, budgetDayMisses === 1 ? 0 : 60_000);

        return;
    }

    budgetDayMisses = 0;
    budgetDayMissedMidnight = '';
    budgetDayTimer = window.setTimeout(refreshBudgetDashboard, Math.min(wait, 2_147_483_647));
}

function installBudgetDayRefresh() {
    if (!window.Livewire || window.__familyMoneyBudgetDay) {
        return;
    }

    window.__familyMoneyBudgetDay = true;
    armBudgetDay();
    Livewire.hook('morphed', () => armBudgetDay());
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            return;
        }

        budgetDayWake = true;
        armBudgetDay();
    });
    window.addEventListener('pageshow', () => armBudgetDay());
}

if (window.Livewire) {
    installBudgetDayRefresh();
} else {
    document.addEventListener('livewire:initialized', installBudgetDayRefresh);
}

const receiptViews = new WeakMap();
const receiptPointerStage = new Map();
const receiptPointerPoint = new Map();

function receiptView(stage) {
    let view = receiptViews.get(stage);

    if (!view) {
        view = { scale: 1, x: 0, y: 0, pinch: null, pan: null };
        receiptViews.set(stage, view);
    }

    return view;
}

function paintReceipt(stage) {
    const image = stage.querySelector('img');
    const view = receiptView(stage);

    if (!(image instanceof HTMLImageElement)) {
        return;
    }

    image.style.transform = `translate(${view.x}px, ${view.y}px) scale(${view.scale})`;
}

function clampReceipt(stage) {
    const view = receiptView(stage);
    const image = stage.querySelector('img');

    view.scale = Math.min(4, Math.max(1, view.scale));

    if (!(image instanceof HTMLImageElement) || view.scale === 1) {
        view.scale = 1;
        view.x = 0;
        view.y = 0;

        return;
    }

    const maxX = Math.max(0, (image.offsetWidth * view.scale - stage.clientWidth) / 2);
    const maxY = Math.max(0, (image.offsetHeight * view.scale - stage.clientHeight) / 2);

    view.x = Math.min(maxX, Math.max(-maxX, view.x));
    view.y = Math.min(maxY, Math.max(-maxY, view.y));
}

function pointsOnReceipt(stage) {
    const points = [];

    receiptPointerStage.forEach((owner, id) => {
        if (owner !== stage) {
            return;
        }

        const point = receiptPointerPoint.get(id);

        if (point) {
            points.push(point);
        }
    });

    return points;
}

function moveReceipt(stage) {
    const view = receiptView(stage);
    const points = pointsOnReceipt(stage);

    if (points.length >= 2) {
        const distance = Math.hypot(points[0].x - points[1].x, points[0].y - points[1].y);

        if (!view.pinch) {
            view.pinch = { dist: Math.max(distance, 1), scale: view.scale };
        } else if (view.pinch.dist > 0) {
            view.scale = view.pinch.scale * (distance / view.pinch.dist);
        }

        view.pan = null;
    } else {
        view.pinch = null;

        if (points.length === 1 && view.scale > 1) {
            if (!view.pan) {
                view.pan = { x: view.x, y: view.y, px: points[0].x, py: points[0].y };
            }

            view.x = view.pan.x + (points[0].x - view.pan.px);
            view.y = view.pan.y + (points[0].y - view.pan.py);
        } else {
            view.pan = null;
        }
    }

    clampReceipt(stage);
    paintReceipt(stage);
}

function releaseReceiptPointer(pointerId) {
    const stage = receiptPointerStage.get(pointerId);

    receiptPointerStage.delete(pointerId);
    receiptPointerPoint.delete(pointerId);

    if (!(stage instanceof HTMLElement)) {
        return;
    }

    const view = receiptView(stage);

    view.pinch = null;
    view.pan = null;
    stage.classList.remove('is-panning');
    clampReceipt(stage);
    paintReceipt(stage);
}

function resetReceipt(dialog) {
    const stage = dialog.querySelector('.receipt-stage');

    if (!(stage instanceof HTMLElement)) {
        return;
    }

    const view = receiptView(stage);

    view.scale = 1;
    view.x = 0;
    view.y = 0;
    view.pinch = null;
    view.pan = null;
    stage.classList.remove('is-panning');
    paintReceipt(stage);
}

document.addEventListener('pointerdown', (event) => {
    const stage = event.target instanceof Element ? event.target.closest('.receipt-stage') : null;

    if (!(stage instanceof HTMLElement) || !stage.closest('dialog[open]')) {
        return;
    }

    if (typeof stage.setPointerCapture === 'function') {
        try {
            stage.setPointerCapture(event.pointerId);
        } catch (error) {
            // The pointer can end before the browser accepts capture.
        }
    }

    receiptPointerStage.set(event.pointerId, stage);
    receiptPointerPoint.set(event.pointerId, { x: event.clientX, y: event.clientY });
    stage.classList.add('is-panning');
    moveReceipt(stage);
    event.preventDefault();
}, { capture: true, passive: false });

document.addEventListener('pointermove', (event) => {
    const stage = receiptPointerStage.get(event.pointerId);

    if (!(stage instanceof HTMLElement)) {
        return;
    }

    receiptPointerPoint.set(event.pointerId, { x: event.clientX, y: event.clientY });
    moveReceipt(stage);
    event.preventDefault();
}, { capture: true, passive: false });

document.addEventListener('pointerup', (event) => releaseReceiptPointer(event.pointerId), true);
document.addEventListener('pointercancel', (event) => releaseReceiptPointer(event.pointerId), true);

document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-receipt-zoom]') : null;

    if (!(button instanceof HTMLButtonElement)) {
        return;
    }

    const stage = button.closest('.receipt-dialog')?.querySelector('.receipt-stage');

    if (!(stage instanceof HTMLElement)) {
        return;
    }

    event.preventDefault();
    const view = receiptView(stage);

    view.scale *= button.dataset.receiptZoom === 'in' ? 1.5 : 1 / 1.5;
    view.pinch = null;
    view.pan = null;
    clampReceipt(stage);
    paintReceipt(stage);
});

document.addEventListener('wheel', (event) => {
    const stage = event.target instanceof Element ? event.target.closest('.receipt-stage') : null;

    if (!(stage instanceof HTMLElement) || !stage.closest('dialog[open]')) {
        return;
    }

    event.preventDefault();
    const view = receiptView(stage);

    view.scale *= event.deltaY < 0 ? 1.15 : 1 / 1.15;
    clampReceipt(stage);
    paintReceipt(stage);
}, { passive: false });

document.addEventListener('close', (event) => {
    if (event.target instanceof HTMLDialogElement && event.target.classList.contains('receipt-dialog')) {
        resetReceipt(event.target);
    }
}, true);

const tipMargin = 8;

function tabBarTop() {
    const bar = document.getElementById('fm-tab-bar');

    if (!(bar instanceof HTMLElement)) {
        return window.innerHeight;
    }

    const style = getComputedStyle(bar);

    if (style.display === 'none' || style.visibility === 'hidden') {
        return window.innerHeight;
    }

    return bar.getBoundingClientRect().top;
}

function tipIsShown(tip) {
    return tip.open || tip.matches(':hover') || tip.matches(':focus-within');
}

function clearTipPlacement(bubble) {
    bubble.classList.remove('is-placed');
    bubble.style.left = '';
    bubble.style.top = '';
    bubble.style.width = '';
    bubble.style.maxWidth = '';
    bubble.style.maxHeight = '';
    bubble.style.overflowY = '';
}

function placeTip(tip) {
    const summary = tip.querySelector('summary');
    const bubble = tip.querySelector('.forecast-bubble');

    if (!(summary instanceof HTMLElement) || !(bubble instanceof HTMLElement)) {
        return;
    }

    if (!tipIsShown(tip)) {
        clearTipPlacement(bubble);

        return;
    }

    bubble.classList.add('is-placed');
    bubble.style.maxHeight = '';
    bubble.style.overflowY = '';

    const maxWidth = Math.max(12 * 16, window.innerWidth - tipMargin * 2);
    bubble.style.width = `${Math.min(18 * 16, maxWidth)}px`;
    bubble.style.maxWidth = `${maxWidth}px`;

    const limitBottom = Math.min(window.innerHeight, tabBarTop()) - tipMargin;
    const available = Math.max(5 * 16, limitBottom - tipMargin);

    if (bubble.scrollHeight > available) {
        bubble.style.maxHeight = `${available}px`;
        bubble.style.overflowY = 'auto';
    }

    const icon = summary.getBoundingClientRect();
    const box = bubble.getBoundingClientRect();
    const gap = 6;
    const below = icon.bottom + gap;
    const above = icon.top - gap - box.height;
    let top = below;

    if (below + box.height > limitBottom && above >= tipMargin) {
        top = above;
    }

    top = Math.min(Math.max(tipMargin, top), Math.max(tipMargin, limitBottom - box.height));

    let left = icon.left;
    left = Math.min(Math.max(tipMargin, left), window.innerWidth - tipMargin - box.width);

    bubble.style.left = `${Math.round(left)}px`;
    bubble.style.top = `${Math.round(top)}px`;
}

function placeVisibleTips() {
    document.querySelectorAll('details.forecast-tip').forEach((tip) => {
        if (tip instanceof HTMLDetailsElement) {
            placeTip(tip);
        }
    });
}

function closeOpenTips(except) {
    document.querySelectorAll('details.forecast-tip[open]').forEach((tip) => {
        if (tip instanceof HTMLDetailsElement && tip !== except) {
            tip.open = false;
            delete tip.dataset.tipPinned;
            delete tip.dataset.tipHover;
            delete tip.dataset.tipFocus;
        }
    });
}

document.addEventListener('toggle', (event) => {
    if (!(event.target instanceof HTMLDetailsElement) || !event.target.classList.contains('forecast-tip')) {
        return;
    }

    if (event.target.open) {
        closeOpenTips(event.target);
    } else {
        delete event.target.dataset.tipPinned;
        delete event.target.dataset.tipHover;
        delete event.target.dataset.tipFocus;
    }

    requestAnimationFrame(() => placeTip(event.target));
}, true);

document.addEventListener('pointerdown', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const tip = target?.closest('details.forecast-tip');

    closeOpenTips(tip instanceof HTMLDetailsElement ? tip : null);
}, true);

document.addEventListener('pointerenter', (event) => {
    if (event.pointerType !== 'mouse') {
        return;
    }

    const tip = event.target instanceof Element ? event.target.closest('details.forecast-tip') : null;

    if (!(tip instanceof HTMLDetailsElement)) {
        return;
    }

    if (!tip.open) {
        tip.dataset.tipHover = '1';
        tip.open = true;
    }

    requestAnimationFrame(() => placeTip(tip));
}, true);

document.addEventListener('pointerleave', (event) => {
    if (event.pointerType !== 'mouse') {
        return;
    }

    const tip = event.target instanceof Element ? event.target.closest('details.forecast-tip') : null;

    if (!(tip instanceof HTMLDetailsElement) || tip.dataset.tipHover !== '1') {
        return;
    }

    if (event.relatedTarget instanceof Node && tip.contains(event.relatedTarget)) {
        return;
    }

    if (tip.matches(':focus-within')) {
        return;
    }

    delete tip.dataset.tipHover;
    if (tip.dataset.tipPinned !== '1') {
        tip.open = false;
    }
}, true);

document.addEventListener('focusin', (event) => {
    const tip = event.target instanceof Element ? event.target.closest('details.forecast-tip') : null;

    if (!(tip instanceof HTMLDetailsElement)) {
        return;
    }

    if (!tip.open) {
        tip.dataset.tipFocus = '1';
        tip.open = true;
    }

    requestAnimationFrame(() => placeTip(tip));
});

document.addEventListener('focusout', (event) => {
    const tip = event.target instanceof Element ? event.target.closest('details.forecast-tip') : null;

    if (!(tip instanceof HTMLDetailsElement) || tip.dataset.tipFocus !== '1') {
        return;
    }

    requestAnimationFrame(() => {
        if (tip.matches(':focus-within') || tip.dataset.tipHover === '1') {
            return;
        }

        delete tip.dataset.tipFocus;
        if (tip.dataset.tipPinned !== '1') {
            tip.open = false;
        }
    });
});

document.addEventListener('click', (event) => {
    const summary = event.target instanceof Element ? event.target.closest('details.forecast-tip > summary') : null;

    if (!(summary instanceof HTMLElement)) {
        return;
    }

    const tip = summary.parentElement;

    if (!(tip instanceof HTMLDetailsElement)) {
        return;
    }

    if (tip.dataset.tipPinned === '1') {
        event.preventDefault();
        tip.open = false;
        delete tip.dataset.tipPinned;
        delete tip.dataset.tipHover;
        delete tip.dataset.tipFocus;

        return;
    }

    if (tip.dataset.tipHover === '1' || tip.dataset.tipFocus === '1') {
        event.preventDefault();
        tip.open = true;
    }

    if (tip.open) {
        tip.dataset.tipPinned = '1';
    }

    delete tip.dataset.tipHover;
    delete tip.dataset.tipFocus;
}, true);

window.addEventListener('resize', placeVisibleTips);
window.addEventListener('scroll', placeVisibleTips, true);

let structureJumpTimer = 0;
let structureJumpToken = 0;

function structureReducedMotion() {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

function structureJumpId(hash) {
    const match = String(hash || '').match(/^#plan-expense-(\d+)$/);

    return match ? match[1] : '';
}

function structureTarget(categoryId) {
    const target = document.getElementById(`plan-expense-${categoryId}`);

    if (target instanceof HTMLElement) {
        return target;
    }

    const fallback = document.getElementById('plan-expenses');

    return fallback instanceof HTMLElement ? fallback : null;
}

function structureTopInset() {
    const header = document.querySelector('.fm-app-chrome');

    if (!(header instanceof HTMLElement)) {
        return 16;
    }

    const position = getComputedStyle(header).position;

    if (position !== 'sticky' && position !== 'fixed') {
        return 16;
    }

    return Math.max(8, header.getBoundingClientRect().bottom + 8);
}

function structureBottomInset() {
    return Math.max(16, window.innerHeight - tabBarTop() + 8);
}

function scrollStructureTarget(target) {
    const rect = target.getBoundingClientRect();
    const topInset = structureTopInset();
    const visibleBottom = window.innerHeight - structureBottomInset();
    const fullyVisible = rect.top >= topInset && rect.bottom <= visibleBottom;

    if (fullyVisible) {
        return;
    }

    window.scrollTo({
        top: Math.max(0, window.scrollY + rect.top - topInset),
        behavior: structureReducedMotion() ? 'auto' : 'smooth',
    });
}

function highlightStructureTarget(target) {
    window.clearTimeout(structureJumpTimer);
    document.querySelectorAll('.is-structure-target').forEach((node) => {
        node.classList.remove('is-structure-target');
    });
    target.classList.add('is-structure-target');
    structureJumpTimer = window.setTimeout(() => {
        target.classList.remove('is-structure-target');
    }, structureReducedMotion() ? 1400 : 1800);
}

function focusStructureTarget(target) {
    const control = target.querySelector('button, a[href]');

    if (control instanceof HTMLElement) {
        control.focus({ preventScroll: true });

        return;
    }

    if (!target.hasAttribute('tabindex')) {
        target.setAttribute('tabindex', '-1');
    }

    target.focus({ preventScroll: true });
}

function waitForStructureMorph() {
    return new Promise((resolve) => {
        if (!window.Livewire) {
            resolve();

            return;
        }

        let settled = false;
        let stop = null;
        const finish = () => {
            if (settled) {
                return;
            }

            settled = true;
            if (typeof stop === 'function') {
                stop();
            }
            resolve();
        };

        const hooked = Livewire.hook('morphed', finish);
        if (typeof hooked === 'function') {
            stop = hooked;
        }
        window.setTimeout(finish, 1200);
    });
}

async function revealStructureCategory(categoryId) {
    const token = ++structureJumpToken;
    let target = structureTarget(categoryId);

    if (!(target instanceof HTMLElement)) {
        return;
    }

    const toggle = target.querySelector('button[wire\\:click^="toggleCategory"][aria-expanded="false"]');

    if (toggle instanceof HTMLButtonElement) {
        const pending = waitForStructureMorph();
        toggle.click();
        await pending;

        if (token !== structureJumpToken) {
            return;
        }

        target = structureTarget(categoryId) || target;
    }

    if (!(target instanceof HTMLElement)) {
        return;
    }

    requestAnimationFrame(() => {
        if (token !== structureJumpToken || !(target instanceof HTMLElement)) {
            return;
        }

        scrollStructureTarget(target);
        highlightStructureTarget(target);
        focusStructureTarget(target);
    });
}

function jumpToStructureCategory(categoryId, updateHash) {
    if (!categoryId) {
        return;
    }

    if (updateHash) {
        const next = `#plan-expense-${categoryId}`;

        if (window.location.hash !== next) {
            history.replaceState(null, '', `${window.location.pathname}${window.location.search}${next}`);
        }
    }

    revealStructureCategory(categoryId);
}

document.addEventListener('click', (event) => {
    const jump = event.target instanceof Element ? event.target.closest('[data-structure-jump]') : null;

    if (!(jump instanceof HTMLAnchorElement)) {
        return;
    }

    const categoryId = jump.dataset.structureJump || structureJumpId(jump.hash);

    if (!categoryId) {
        return;
    }

    event.preventDefault();
    jumpToStructureCategory(categoryId, true);
});

window.addEventListener('hashchange', () => {
    const categoryId = structureJumpId(window.location.hash);

    if (categoryId) {
        jumpToStructureCategory(categoryId, false);
    }
});

function jumpToStructureHash() {
    const categoryId = structureJumpId(window.location.hash);

    if (categoryId) {
        jumpToStructureCategory(categoryId, false);
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', jumpToStructureHash);
} else {
    jumpToStructureHash();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', installDateFields);
} else {
    installDateFields();
}

function languageSelectRoot(from) {
    return from instanceof Element ? from.closest('[data-fm-language-select]') : null;
}

function languageSelectParts(root) {
    if (!(root instanceof HTMLElement)) {
        return null;
    }

    const native = root.querySelector('select.fm-language-native');
    const trigger = root.querySelector('.fm-language-trigger');
    const list = root.querySelector('.fm-language-list');

    if (!(native instanceof HTMLSelectElement) || !(trigger instanceof HTMLButtonElement) || !(list instanceof HTMLElement)) {
        return null;
    }

    return { native, trigger, list };
}

function languageSelectOptions(list) {
    return [...list.querySelectorAll('[role="option"]')].filter((item) => item instanceof HTMLElement);
}

function languageListOpen(list) {
    if (typeof list.showPopover === 'function' && CSS.supports('selector(:popover-open)')) {
        return list.matches(':popover-open');
    }

    return list.dataset.open === '1';
}

function placeLanguageList(trigger, list, compact) {
    const rect = trigger.getBoundingClientRect();
    const inset = 8;
    const width = compact ? Math.max(rect.width, 176) : rect.width;
    const maxWidth = Math.max(inset * 2, window.innerWidth - inset * 2);
    const usedWidth = Math.min(width, maxWidth);
    let left = compact ? rect.right - usedWidth : rect.left;
    left = Math.min(Math.max(left, inset), window.innerWidth - usedWidth - inset);

    list.style.top = `${Math.round(rect.bottom + 6)}px`;
    list.style.left = `${Math.round(left)}px`;
    list.style.right = 'auto';
    list.style.width = `${Math.round(usedWidth)}px`;
}

function closeLanguageList(root, restoreFocus = false) {
    const parts = languageSelectParts(root);

    if (!parts) {
        return;
    }

    if (typeof parts.list.hidePopover === 'function' && CSS.supports('selector(:popover-open)') && parts.list.matches(':popover-open')) {
        parts.list.hidePopover();
    }

    parts.list.hidden = true;
    delete parts.list.dataset.open;
    parts.trigger.setAttribute('aria-expanded', 'false');
    root.classList.remove('is-open');

    if (restoreFocus) {
        parts.trigger.focus();
    }
}

function closeAllLanguageLists(except = null) {
    document.querySelectorAll('[data-fm-language-select]').forEach((root) => {
        if (root !== except) {
            closeLanguageList(root);
        }
    });
}

function openLanguageList(root) {
    const parts = languageSelectParts(root);

    if (!parts) {
        return;
    }

    closeAllLanguageLists(root);

    if (themeMenuOpen()) {
        closeThemeMenu();
    }

    parts.list.hidden = false;

    if (typeof parts.list.showPopover === 'function' && CSS.supports('selector(:popover-open)')) {
        parts.list.showPopover();
    } else {
        parts.list.dataset.open = '1';
    }

    placeLanguageList(parts.trigger, parts.list, root.classList.contains('is-compact'));
    parts.trigger.setAttribute('aria-expanded', 'true');
    root.classList.add('is-open');

    const options = languageSelectOptions(parts.list);
    const selected = options.find((item) => item.getAttribute('aria-selected') === 'true') || options[0];

    if (selected instanceof HTMLElement) {
        selected.tabIndex = 0;
        selected.focus();
        selected.scrollIntoView({ block: 'nearest' });
    }
}

function submitLocaleChoice(root, locale) {
    const parts = languageSelectParts(root);

    if (!parts || locale === root.dataset.current) {
        closeLanguageList(root, true);
        return;
    }

    parts.native.value = locale;
    closeLanguageList(root);

    const headerForm = root.closest('#fm-header-language');

    if (headerForm instanceof HTMLFormElement) {
        headerForm.submit();
        return;
    }

    const token = document.querySelector('meta[name="csrf-token"]');
    const action = root.dataset.localeUrl;

    if (!(token instanceof HTMLMetaElement) || !action) {
        return;
    }

    const form = document.createElement('form');
    form.method = 'POST';
    form.action = action;

    const csrf = document.createElement('input');
    csrf.type = 'hidden';
    csrf.name = '_token';
    csrf.value = token.content;

    const field = document.createElement('input');
    field.type = 'hidden';
    field.name = 'locale';
    field.value = locale;

    form.append(csrf, field);
    document.body.append(form);
    form.submit();
}

function enhanceLanguageSelects() {
    document.querySelectorAll('[data-fm-language-select]').forEach((root) => {
        if (!(root instanceof HTMLElement) || root.classList.contains('is-enhanced')) {
            return;
        }

        const parts = languageSelectParts(root);

        if (!parts) {
            return;
        }

        root.classList.add('is-enhanced');
        parts.native.hidden = true;
        parts.native.tabIndex = -1;
        parts.native.setAttribute('aria-hidden', 'true');
        languageSelectOptions(parts.list).forEach((item) => {
            item.tabIndex = -1;
        });
    });
}

document.addEventListener('click', (event) => {
    const trigger = event.target instanceof Element ? event.target.closest('.fm-language-trigger') : null;
    const option = event.target instanceof Element ? event.target.closest('.fm-language-option') : null;
    const root = languageSelectRoot(trigger || option || event.target);

    if (trigger instanceof HTMLButtonElement && root instanceof HTMLElement) {
        const parts = languageSelectParts(root);

        if (parts && languageListOpen(parts.list)) {
            closeLanguageList(root, true);
        } else {
            openLanguageList(root);
        }

        return;
    }

    if (option instanceof HTMLElement && root instanceof HTMLElement) {
        submitLocaleChoice(root, option.dataset.locale || '');
        return;
    }

    if (!(event.target instanceof Element) || (!event.target.closest('[data-fm-language-select]') && !event.target.closest('.fm-language-list'))) {
        closeAllLanguageLists();
    }
});

document.addEventListener('change', (event) => {
    const native = event.target;

    if (!(native instanceof HTMLSelectElement) || !native.classList.contains('fm-language-native')) {
        return;
    }

    const root = languageSelectRoot(native);

    if (root instanceof HTMLElement && !root.closest('#fm-header-language')) {
        submitLocaleChoice(root, native.value);
    }
});

document.addEventListener('keydown', (event) => {
    const openRoot = [...document.querySelectorAll('[data-fm-language-select].is-open')].find((root) => root instanceof HTMLElement);

    if (!(openRoot instanceof HTMLElement)) {
        const trigger = event.target instanceof Element ? event.target.closest('.fm-language-trigger') : null;

        if (trigger instanceof HTMLButtonElement && (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Enter' || event.key === ' ')) {
            const root = languageSelectRoot(trigger);

            if (root instanceof HTMLElement) {
                event.preventDefault();
                openLanguageList(root);
            }
        }

        return;
    }

    const parts = languageSelectParts(openRoot);

    if (!parts) {
        return;
    }

    const options = languageSelectOptions(parts.list);
    const current = options.findIndex((item) => item === document.activeElement);

    if (event.key === 'Escape') {
        event.preventDefault();
        closeLanguageList(openRoot, true);
        return;
    }

    if (event.key === 'Tab') {
        closeLanguageList(openRoot);
        parts.trigger.focus();
        return;
    }

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const step = event.key === 'ArrowDown' ? 1 : -1;
        const next = options[(current === -1 ? 0 : current + step + options.length) % options.length];

        if (next instanceof HTMLElement) {
            next.tabIndex = 0;
            next.focus();
            next.scrollIntoView({ block: 'nearest' });
        }

        return;
    }

    if (event.key === 'Home' || event.key === 'End') {
        event.preventDefault();
        const next = event.key === 'Home' ? options[0] : options[options.length - 1];

        if (next instanceof HTMLElement) {
            next.tabIndex = 0;
            next.focus();
        }

        return;
    }

    if ((event.key === 'Enter' || event.key === ' ') && document.activeElement instanceof HTMLElement && document.activeElement.getAttribute('role') === 'option') {
        event.preventDefault();
        submitLocaleChoice(openRoot, document.activeElement.dataset.locale || '');
    }
});

window.addEventListener('resize', () => {
    closeAllLanguageLists();
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', enhanceLanguageSelects);
} else {
    enhanceLanguageSelects();
}

function syncExpenseRecordButton() {
    const field = document.querySelector('input[data-quick-expense-amount]');

    if (!(field instanceof HTMLInputElement)) {
        return;
    }

    const button = field.closest('form')?.querySelector('.quick-sheet-save');

    if (!(button instanceof HTMLButtonElement) || button.hasAttribute('data-loading')) {
        return;
    }

    button.disabled = field.value.trim() === '';
}

document.addEventListener('input', (event) => {
    if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-quick-expense-amount')) {
        syncExpenseRecordButton();
    }
});

document.addEventListener('livewire:init', () => {
    Livewire.hook('morph.updated', () => syncExpenseRecordButton());
    Livewire.hook('morphed', () => syncExpenseRecordButton());
});
