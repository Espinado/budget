(function () {
    const catalogNode = document.getElementById('budget-offline-catalog');
    const root = document.getElementById('budget-offline');

    if (!catalogNode || !root) {
        return;
    }

    let catalog = JSON.parse(catalogNode.textContent || '{}');
    let labels = catalog.labels || {};
    const storeKey = 'fm-expense-drafts:' + catalog.user_id;

    function refreshCatalog() {
        const node = document.getElementById('budget-offline-catalog');

        if (!node) {
            return;
        }

        catalog = JSON.parse(node.textContent || '{}');
        labels = catalog.labels || {};
    }

    function drafts() {
        try {
            const raw = localStorage.getItem(storeKey);
            const parsed = raw ? JSON.parse(raw) : [];

            return Array.isArray(parsed) ? parsed : [];
        } catch (error) {
            return [];
        }
    }

    function saveDrafts(items) {
        localStorage.setItem(storeKey, JSON.stringify(items));
    }

    const reachability = window.FamilyMoneySiteReachable;
    let programOnline = false;
    let reachabilitySeq = 0;
    let reachabilityReady = false;

    function browserOffline() {
        if (reachability) {
            return reachability.browserOffline();
        }

        return navigator.onLine === false;
    }

    function offline() {
        if (browserOffline()) {
            return true;
        }

        if (!reachabilityReady) {
            return false;
        }

        return !programOnline;
    }

    function mutationsBlocked() {
        return browserOffline() || !reachabilityReady || !programOnline;
    }

    function gatewayUnavailable(status) {
        if (reachability && typeof reachability.gatewayUnavailable === 'function') {
            return reachability.gatewayUnavailable(status);
        }

        return status === 502 || status === 503 || status === 504;
    }

    function markServerUnreachable() {
        reachabilitySeq += 1;
        programOnline = false;
        reachabilityReady = true;
        applyReachability();
    }

    function watchLivewireRequests() {
        const livewire = window.Livewire;

        if (!livewire || typeof livewire.interceptRequest !== 'function' || livewire.__familyMoneyReachability) {
            return;
        }

        livewire.__familyMoneyReachability = true;
        livewire.interceptRequest(({ onError, onFailure }) => {
            if (typeof onFailure === 'function') {
                onFailure(() => {
                    markServerUnreachable();
                });
            }

            if (typeof onError === 'function') {
                onError((detail) => {
                    const status = detail && detail.response ? detail.response.status : 0;

                    if (gatewayUnavailable(status)) {
                        markServerUnreachable();
                    }
                });
            }
        });
    }

    async function confirmProgramOnline() {
        const seq = ++reachabilitySeq;

        if (browserOffline()) {
            programOnline = false;

            return false;
        }

        if (!reachability) {
            programOnline = navigator.onLine !== false;

            return programOnline;
        }

        const online = await reachability.programOnline();

        if (seq !== reachabilitySeq) {
            return programOnline;
        }

        programOnline = online;

        return programOnline;
    }

    function viewingSnapshot() {
        return offline() || servedFromCache();
    }

    function catalogLine(lineId) {
        return (catalog.lines || []).find((line) => line.id === Number(lineId)) || null;
    }

    function snapshotToggleId(action) {
        const click = action.getAttribute('wire:click') || '';
        const match = /^toggleCategory\((\d+)\)$/.exec(click);

        return match ? Number(match[1]) : null;
    }

    function allowsSnapshotAction(action) {
        if (!viewingSnapshot()) {
            return false;
        }

        if (snapshotToggleId(action) !== null) {
            return true;
        }

        return Boolean(action.getAttribute('data-offline-draft-line'));
    }

    function categoryHasToggle(categoryId) {
        return Boolean(document.querySelector('[wire\\:click="toggleCategory(' + categoryId + ')"]'));
    }

    function setCategoryPaint(categoryId, open) {
        if (typeof document.querySelectorAll !== 'function') {
            return;
        }

        document.querySelectorAll('[wire\\:click="toggleCategory(' + categoryId + ')"]').forEach((button) => {
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
            const path = button.querySelector('svg path');

            if (path) {
                path.setAttribute('d', open ? 'M6 9l6 6 6-6' : 'M9 6l6 6-6 6');
            }
        });
    }

    function hideUnder(categoryId) {
        if (typeof document.querySelectorAll !== 'function') {
            return;
        }

        document.querySelectorAll('[data-offline-under="' + categoryId + '"]').forEach((row) => {
            row.hidden = true;
            const childId = row.getAttribute('data-offline-category');

            if (childId) {
                setCategoryPaint(Number(childId), false);
                hideUnder(Number(childId));
            }
        });
    }

    function revealUnder(categoryId) {
        if (typeof document.querySelectorAll !== 'function') {
            return;
        }

        document.querySelectorAll('[data-offline-under="' + categoryId + '"]').forEach((row) => {
            row.hidden = false;
            const childId = row.getAttribute('data-offline-category');

            if (childId && !categoryHasToggle(childId)) {
                revealUnder(Number(childId));
            }
        });
    }

    function toggleSnapshotCategory(categoryId) {
        const button = document.querySelector('[wire\\:click="toggleCategory(' + categoryId + ')"]');
        const open = !(button && button.getAttribute('aria-expanded') === 'true');

        setCategoryPaint(categoryId, open);

        if (open) {
            revealUnder(categoryId);
        } else {
            hideUnder(categoryId);
        }
    }

    function lockServerControl(control) {
        if (!(control instanceof Element) || control.closest('[data-offline-allow]')) {
            return;
        }

        if (control.closest('form[action$="/logout"]')) {
            return;
        }

        if (snapshotToggleId(control) !== null || control.getAttribute('data-offline-draft-line')) {
            return;
        }

        if (control.getAttribute('wire:click') === "openQuick('expense')") {
            return;
        }

        if (!control.hasAttribute('data-offline-locked')) {
            control.setAttribute('data-offline-locked', '1');
            control.setAttribute('data-offline-was-disabled', control.disabled ? '1' : '0');
        }

        control.disabled = true;
        control.setAttribute('aria-disabled', 'true');
        control.setAttribute('title', labels.need_connection || 'Нужна связь');
    }

    function connectionReasonText() {
        return labels.need_connection || 'Нужна связь';
    }

    function attachActionReason(control) {
        const click = control.getAttribute('wire:click') || '';

        if (!/^payLine\(\d+\)$/.test(click) && !/^toggleDetail\(\d+\)$/.test(click)) {
            return;
        }

        if (control.getAttribute('data-offline-draft-line')) {
            return;
        }

        const group = typeof control.closest === 'function' ? control.closest('.budget-line-actions') : null;
        const row = group && (group.parentElement || group.parent) ? (group.parentElement || group.parent) : control;
        const next = row.nextElementSibling;

        if (next && next.classList && next.classList.contains('offline-need-connection')) {
            return;
        }

        const reason = document.createElement('span');
        reason.className = 'offline-need-connection';
        reason.textContent = connectionReasonText();

        if (typeof row.insertAdjacentElement === 'function') {
            row.insertAdjacentElement('afterend', reason);
        }
    }

    function clearConnectionReasons() {
        if (typeof document.querySelectorAll !== 'function') {
            return;
        }

        document.querySelectorAll('.offline-need-connection').forEach((reason) => {
            reason.remove();
        });
    }

    function unlockServerControl(control) {
        if (!(control instanceof Element) || !control.hasAttribute('data-offline-locked')) {
            return;
        }

        control.disabled = control.getAttribute('data-offline-was-disabled') === '1';
        control.removeAttribute('data-offline-locked');
        control.removeAttribute('data-offline-was-disabled');
        control.removeAttribute('aria-disabled');
        control.removeAttribute('title');
    }

    function applySnapshotLocks() {
        if (typeof document.querySelectorAll !== 'function') {
            return;
        }

        const locked = viewingSnapshot();
        const controls = document.querySelectorAll('[wire\\:click], [wire\\:submit], button[type="submit"]');

        controls.forEach((control) => {
            if (locked) {
                lockServerControl(control);
            } else {
                unlockServerControl(control);
            }
        });

        if (locked) {
            controls.forEach((control) => {
                attachActionReason(control);
            });
        } else {
            clearConnectionReasons();
        }
    }

    function applyReachability() {
        showNote();
        renderDrafts();
        applySnapshotLocks();
    }

    let pendingReachability = null;
    let replayMutationClick = false;

    async function refreshReachability(sendWaitingDrafts) {
        const run = (async () => {
            const ready = reachabilityReady;
            const wasOnline = ready && programOnline && !browserOffline();
            const online = await confirmProgramOnline();

            reachabilityReady = true;
            applyReachability();

            if (sendWaitingDrafts && online && drafts().length > 0 && (!ready || !wasOnline)) {
                await sendDrafts();
            }

            return online;
        })();

        pendingReachability = run;

        try {
            return await run;
        } finally {
            if (pendingReachability === run) {
                pendingReachability = null;
            }
        }
    }

    async function waitForReachability() {
        if (pendingReachability) {
            await pendingReachability;
        } else if (!reachabilityReady) {
            await refreshReachability(false);
        }

        return programOnline && !browserOffline();
    }

    function servedFromCache() {
        const entry = performance.getEntriesByType('navigation')[0];

        return Boolean(entry && entry.transferSize === 0);
    }

    function showNote() {
        const note = document.getElementById('budget-snapshot-note');
        const offlineNow = offline() || servedFromCache();

        if (note) {
            const snapshot = labels.snapshot || '';
            const offlineText = labels.offline || 'Офлайн. Остаток будет пересчитан, когда снова будет связь с сервером.';
            const reason = connectionReasonText();

            note.hidden = !offlineNow;
            note.textContent = (snapshot === '' ? offlineText : snapshot + ' ' + offlineText) + ' ' + reason;
        }
    }

    function moneyLabel(amount) {
        return amount + ' €';
    }

    function renderDrafts() {
        const items = drafts();
        const show = items.length > 0 || offline();
        const panel = document.getElementById('budget-draft-panel');
        const list = document.getElementById('budget-draft-list');

        if (panel) {
            panel.hidden = !show;
        }

        if (!list) {
            return;
        }

        list.replaceChildren();

        items.forEach((item) => {
            const row = document.createElement('li');
            row.className = 'rounded-2xl bg-stone-50 px-3 py-2 text-base';
            const title = document.createElement('p');
            title.textContent = moneyLabel(item.amount) + ', ' + item.category_name + ', ' + item.account_name + ', ' + item.occurred_on;
            row.appendChild(title);

            if (item.error) {
                const error = document.createElement('p');
                error.className = 'mt-1 text-rose-700';
                error.textContent = item.error;
                row.appendChild(error);
            }

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'mt-2 text-rose-700 underline';
            remove.textContent = labels.delete || 'Удалить';
            remove.addEventListener('click', () => {
                saveDrafts(drafts().filter((draft) => draft.client_key !== item.client_key));
                forgetReceipt(item.client_key);
                renderDrafts();
            });
            row.appendChild(remove);
            list.appendChild(row);
        });
    }

    function fillForm() {
        refreshCatalog();
        const category = document.getElementById('budget-draft-category');
        const account = document.getElementById('budget-draft-account');
        const recent = document.getElementById('budget-draft-recent');
        const date = document.getElementById('budget-draft-date');

        if (category && category.options.length === 0) {
            const emptyCategory = document.createElement('option');
            emptyCategory.value = '';
            emptyCategory.textContent = labels.choose_category || '';
            category.appendChild(emptyCategory);

            (catalog.categories || []).forEach((item) => {
                const option = document.createElement('option');
                option.value = String(item.id);
                option.textContent = item.name;
                category.appendChild(option);
            });
        }

        if (account && account.options.length === 0) {
            const emptyAccount = document.createElement('option');
            emptyAccount.value = '';
            emptyAccount.textContent = labels.choose_account || '';
            account.appendChild(emptyAccount);

            (catalog.accounts || []).forEach((item) => {
                const option = document.createElement('option');
                option.value = String(item.id);
                option.textContent = item.name;
                account.appendChild(option);
            });
        }

        if (recent && recent.childElementCount === 0) {
            (catalog.recent_category_ids || []).forEach((id) => {
                const item = (catalog.categories || []).find((categoryItem) => categoryItem.id === id);

                if (!item) {
                    return;
                }

                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'rounded-full bg-sky-50 px-3 py-2 text-base text-sky-900 ring-1 ring-sky-100';
                button.textContent = item.name;
                button.addEventListener('click', () => {
                    category.value = String(item.id);
                    showLines();
                });
                recent.appendChild(button);
            });
        }

        if (date && date.value === '') {
            date.value = catalog.today || '';
        }

        if (account && catalog.default_account_id) {
            account.value = String(catalog.default_account_id);
        }
    }

    function showLines() {
        const category = document.getElementById('budget-draft-category');
        const wrap = document.getElementById('budget-draft-line-wrap');
        const select = document.getElementById('budget-draft-line');
        const categoryId = Number(category?.value || 0);
        const lines = (catalog.lines || []).filter((line) => line.category_id === categoryId);

        if (!wrap || !select) {
            return;
        }

        select.replaceChildren();

        if (lines.length <= 1) {
            wrap.hidden = true;

            return;
        }

        const empty = document.createElement('option');
        empty.value = '';
        empty.textContent = labels.choose_line || '';
        select.appendChild(empty);

        lines.forEach((line) => {
            const option = document.createElement('option');
            option.value = String(line.id);
            option.textContent = line.title;
            select.appendChild(option);
        });

        wrap.hidden = false;
    }

    function openForm(prefill) {
        fillForm();
        showLines();

        const category = document.getElementById('budget-draft-category');
        const lineSelect = document.getElementById('budget-draft-line');
        const amount = document.getElementById('budget-draft-amount');

        if (prefill && category) {
            category.value = String(prefill.category_id);
            showLines();

            if (lineSelect && prefill.plan_line_id) {
                lineSelect.value = String(prefill.plan_line_id);
            }

            if (amount && prefill.amount) {
                amount.value = prefill.amount;
            }
        }

        const form = document.getElementById('budget-draft-form');

        if (form) {
            form.hidden = false;
        }

        document.getElementById('budget-draft-amount')?.focus();
    }

    function openLineDraft(lineId) {
        const line = catalogLine(lineId);

        if (!line) {
            return;
        }

        openForm({
            category_id: line.category_id,
            plan_line_id: line.id,
            amount: line.remaining && line.remaining !== '0,00' ? line.remaining : '',
        });
    }

    function showError(message) {
        const errorBox = document.getElementById('budget-draft-error');

        if (!errorBox) {
            return;
        }

        errorBox.hidden = message === '';
        errorBox.textContent = message;
    }

    function newKey() {
        if (window.crypto && crypto.randomUUID) {
            return crypto.randomUUID();
        }

        return 'draft-' + Date.now() + '-' + Math.random().toString(16).slice(2);
    }

    function openReceipts() {
        return new Promise((resolve, reject) => {
            const request = indexedDB.open('fm-expense-drafts', 1);
            request.onupgradeneeded = () => request.result.createObjectStore('receipts');
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
    }

    async function keepReceipt(key, file) {
        if (!file) {
            return;
        }

        const db = await openReceipts();
        await new Promise((resolve, reject) => {
            const tx = db.transaction('receipts', 'readwrite');
            tx.objectStore('receipts').put(file, key);
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    }

    async function readReceipt(key) {
        try {
            const db = await openReceipts();

            return await new Promise((resolve, reject) => {
                const tx = db.transaction('receipts', 'readonly');
                const request = tx.objectStore('receipts').get(key);
                request.onsuccess = () => resolve(request.result || null);
                request.onerror = () => reject(request.error);
            });
        } catch (error) {
            return null;
        }
    }

    async function forgetReceipt(key) {
        try {
            const db = await openReceipts();
            const tx = db.transaction('receipts', 'readwrite');
            tx.objectStore('receipts').delete(key);
        } catch (error) {
            // The draft itself is already removed.
        }
    }

    function csrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');

        if (meta?.content) {
            return meta.content;
        }

        const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);

        return match ? decodeURIComponent(match[1]) : '';
    }

    async function sendDrafts() {
        if (!(await confirmProgramOnline())) {
            applyReachability();

            return;
        }

        const items = drafts();

        for (const item of items) {
            const body = new FormData();
            body.append('client_key', item.client_key);
            body.append('amount', item.amount);
            body.append('category_id', String(item.category_id));
            body.append('account_id', String(item.account_id));
            body.append('occurred_on', item.occurred_on);

            if (item.note) {
                body.append('note', item.note);
            }

            if (item.plan_line_id) {
                body.append('plan_line_id', String(item.plan_line_id));
            }

            const receipt = await readReceipt(item.client_key);

            if (receipt) {
                body.append('receipt', receipt, receipt.name || 'receipt.jpg');
            }

            try {
                const response = await fetch(catalog.accept_url, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body,
                    credentials: 'same-origin',
                });

                if (response.ok) {
                    saveDrafts(drafts().filter((draft) => draft.client_key !== item.client_key));
                    await forgetReceipt(item.client_key);
                    continue;
                }

                if (gatewayUnavailable(response.status)) {
                    markServerUnreachable();
                    break;
                }

                const payload = await response.json().catch(() => ({}));
                const first = payload.errors ? Object.values(payload.errors)[0] : null;
                const message = Array.isArray(first) ? first[0] : (payload.message || '');
                saveDrafts(drafts().map((draft) => draft.client_key === item.client_key ? { ...draft, error: message } : draft));
            } catch (error) {
                markServerUnreachable();
                break;
            }
        }

        renderDrafts();

        if (drafts().length === 0 && items.length > 0) {
            window.location.reload();
        }
    }

    document.addEventListener('submit', async (event) => {
        const form = event.target;

        if (!(form instanceof HTMLFormElement) || form.id !== 'budget-draft-form') {
            return;
        }

        event.preventDefault();
        refreshCatalog();
        showError('');

        const amount = (document.getElementById('budget-draft-amount')?.value || '').trim().replace('.', ',');
        const categoryId = Number(document.getElementById('budget-draft-category')?.value || 0);
        const accountId = Number(document.getElementById('budget-draft-account')?.value || 0);
        const occurredOn = (document.getElementById('budget-draft-date')?.value || '').trim();
        const noteText = (document.getElementById('budget-draft-note')?.value || '').trim();
        const lineId = Number(document.getElementById('budget-draft-line')?.value || 0);
        const category = (catalog.categories || []).find((item) => item.id === categoryId);
        const account = (catalog.accounts || []).find((item) => item.id === accountId);
        const lines = (catalog.lines || []).filter((line) => line.category_id === categoryId);
        const receipt = document.getElementById('budget-draft-receipt')?.files?.[0] || null;

        if (!/^\d+(,\d{1,2})?$/.test(amount) || amount === '0' || amount === '0,0' || amount === '0,00') {
            showError(labels.need_amount || '');

            return;
        }

        if (!category) {
            showError(labels.choose_category || '');

            return;
        }

        if (!account) {
            showError(labels.choose_account || '');

            return;
        }

        if (lines.length > 1 && !lineId) {
            showError(labels.choose_line || '');

            return;
        }

        const key = newKey();
        const next = drafts();
        next.push({
            client_key: key,
            amount,
            category_id: category.id,
            category_name: category.name,
            account_id: account.id,
            account_name: account.name,
            occurred_on: occurredOn,
            note: noteText,
            plan_line_id: lines.length > 1 ? lineId : (lines[0]?.id || null),
            error: null,
        });
        saveDrafts(next);

        try {
            await keepReceipt(key, receipt);
        } catch (error) {
            // The amount is already stored. The receipt can be added again later.
        }

        form.reset();
        showReceiptName();
        form.hidden = true;
        renderDrafts();

        await sendDrafts();
    });

    document.addEventListener('click', (event) => {
        const target = event.target;

        if (!(target instanceof Element)) {
            return;
        }

        if (target.closest('#budget-draft-open')) {
            openForm();
        }

        if (target.closest('#budget-draft-send')) {
            sendDrafts();
        }

        if (target.closest('#budget-draft-cancel')) {
            const form = document.getElementById('budget-draft-form');

            if (form) {
                form.hidden = true;
            }
        }
    });
    function showReceiptName() {
        const input = document.getElementById('budget-draft-receipt');
        const name = document.getElementById('budget-draft-receipt-name');

        if (!name) {
            return;
        }

        const file = input && input.files && input.files[0] ? input.files[0].name : '';
        name.textContent = file === '' ? (name.getAttribute('data-empty') || '') : file;
    }

    document.addEventListener('change', (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }

        if (event.target.id === 'budget-draft-category') {
            showLines();
        }

        if (event.target.id === 'budget-draft-receipt') {
            showReceiptName();
        }
    });

    document.addEventListener('click', (event) => {
        if (replayMutationClick || !mutationsBlocked()) {
            return;
        }

        const target = event.target;

        if (!(target instanceof Element) || target.closest('[data-offline-allow]')) {
            return;
        }

        const action = target.closest('[wire\\:click], [wire\\:submit], button[type="submit"]');

        if (!action) {
            return;
        }

        if (action.closest('form[action$="/logout"]')) {
            return;
        }

        if (allowsSnapshotAction(action)) {
            event.preventDefault();
            event.stopPropagation();

            const categoryId = snapshotToggleId(action);
            const draftLine = action.getAttribute('data-offline-draft-line');

            if (categoryId !== null) {
                toggleSnapshotCategory(categoryId);
            } else if (draftLine) {
                openLineDraft(draftLine);
            }

            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const expense = action.getAttribute('wire:click') === "openQuick('expense')";

        if (!reachabilityReady && !browserOffline()) {
            waitForReachability().then((online) => {
                if (online) {
                    replayMutationClick = true;
                    action.click();
                    replayMutationClick = false;

                    return;
                }

                if (expense) {
                    openForm();
                }
            });

            return;
        }

        if (expense) {
            openForm();
        }
    }, true);

    document.addEventListener('livewire:init', watchLivewireRequests);
    watchLivewireRequests();

    window.addEventListener('online', () => {
        refreshReachability(true);
    });
    window.addEventListener('offline', () => {
        reachabilitySeq += 1;
        programOnline = false;
        applyReachability();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible') {
            return;
        }

        refreshReachability(true);
    });
    window.setInterval(() => {
        if (document.hidden) {
            return;
        }

        refreshReachability(true);
    }, 10000);

    if (browserOffline()) {
        programOnline = false;
        reachabilityReady = true;
        applyReachability();
    }

    refreshReachability(true);
})();
