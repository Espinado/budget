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
    const WAKE_ATTEMPTS = 3;
    const WAKE_RETRY_MS = 400;
    let programOnline = false;
    let reachabilitySeq = 0;
    let reachabilityReady = false;
    let wakeRetrying = false;

    function browserOffline() {
        if (reachability) {
            return reachability.browserOffline();
        }

        return navigator.onLine === false;
    }

    function offline() {
        if (browserOffline() && !wakeRetrying) {
            return true;
        }

        if (!reachabilityReady) {
            return false;
        }

        return !programOnline;
    }

    function mutationsBlocked() {
        return (browserOffline() && !wakeRetrying) || !reachabilityReady || !programOnline;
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

    function delay(ms) {
        return new Promise((resolve) => {
            window.setTimeout(resolve, ms);
        });
    }

    async function confirmProgramOnline(retryWake) {
        const seq = ++reachabilitySeq;
        const attempts = retryWake ? WAKE_ATTEMPTS : 1;

        wakeRetrying = Boolean(retryWake);

        try {
            for (let attempt = 1; attempt <= attempts; attempt += 1) {
                if (browserOffline()) {
                    if (attempt < attempts) {
                        await delay(WAKE_RETRY_MS);

                        if (seq !== reachabilitySeq) {
                            return programOnline;
                        }

                        continue;
                    }

                    if (seq !== reachabilitySeq) {
                        return programOnline;
                    }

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

                if (online) {
                    programOnline = true;

                    return true;
                }

                if (attempt < attempts) {
                    await delay(WAKE_RETRY_MS);

                    if (seq !== reachabilitySeq) {
                        return programOnline;
                    }
                }
            }

            if (seq !== reachabilitySeq) {
                return programOnline;
            }

            programOnline = false;

            return false;
        } finally {
            if (seq === reachabilitySeq) {
                wakeRetrying = false;
            }
        }
    }

    function snapshotLocked() {
        if (reachabilityReady && programOnline && !browserOffline()) {
            return false;
        }

        return servedFromCache();
    }

    function viewingSnapshot() {
        return offline() || snapshotLocked();
    }

    function catalogLine(lineId) {
        const id = Number(lineId);
        const expense = (catalog.lines || []).find((line) => line.id === id);

        if (expense) {
            return { ...expense, kind: 'expense' };
        }

        const income = (catalog.income_lines || []).find((line) => line.id === id);

        return income ? { ...income, kind: 'income' } : null;
    }

    function snapshotToggleId(action) {
        const click = action.getAttribute('wire:click') || '';
        const match = /^toggleCategory\((\d+)\)$/.exec(click);

        return match ? Number(match[1]) : null;
    }

    function draftKindFromAction(action) {
        const click = action.getAttribute('wire:click') || '';

        if (click === "openQuick('expense')") {
            return 'expense';
        }

        if (click === "openQuick('income')") {
            return 'income';
        }

        if (click === 'openTransfer') {
            return 'transfer';
        }

        return action.getAttribute('data-offline-draft-kind') || (action.getAttribute('data-offline-draft-line') ? 'expense' : null);
    }

    function allowsSnapshotAction(action) {
        if (!viewingSnapshot()) {
            return false;
        }

        if (snapshotToggleId(action) !== null) {
            return true;
        }

        if (action.getAttribute('data-offline-draft-line')) {
            return true;
        }

        return draftKindFromAction(action) !== null;
    }

    function keepsCategoryLook(control) {
        const click = control.getAttribute('wire:click') || '';

        if (snapshotToggleId(control) !== null) {
            return true;
        }

        if (control.getAttribute('data-offline-draft-line')) {
            return true;
        }

        return /^toggleDeals\(\d+\)$/.test(click) || /^editLine\(\d+\)$/.test(click);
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

    function connectionReasonText() {
        return labels.need_connection || 'Нужна связь';
    }

    function lockServerControl(control) {
        if (!(control instanceof Element) || control.closest('[data-offline-allow]')) {
            return;
        }

        if (keepsCategoryLook(control) || draftKindFromAction(control) !== null) {
            unlockServerControl(control);

            return;
        }

        if (!control.hasAttribute('data-offline-locked')) {
            control.setAttribute('data-offline-locked', '1');
            control.setAttribute('data-offline-was-disabled', control.disabled ? '1' : '0');
        }

        if ('disabled' in control) {
            control.disabled = true;
        }

        control.setAttribute('aria-disabled', 'true');
        control.setAttribute('title', connectionReasonText());
    }

    function unlockServerControl(control) {
        if (!(control instanceof Element) || !control.hasAttribute('data-offline-locked')) {
            return;
        }

        if ('disabled' in control) {
            control.disabled = control.getAttribute('data-offline-was-disabled') === '1';
        }

        control.removeAttribute('data-offline-locked');
        control.removeAttribute('data-offline-was-disabled');
        control.removeAttribute('aria-disabled');
        control.removeAttribute('title');
    }

    function navNeedsServer(control) {
        if (!(control instanceof Element)) {
            return false;
        }

        if (control.id === 'fm-more-tab' || control.closest('#fm-more-tab')) {
            return false;
        }

        if (control.closest('#fm-tab-bar') && control.getAttribute('href') && /\/budget(?:\?|$)/.test(control.getAttribute('href'))) {
            return false;
        }

        return Boolean(
            control.closest('#fm-tab-bar')
            || control.closest('#fm-more-sheet')
            || control.id === 'fm-header-help'
            || control.closest('#fm-header-language')
            || control.closest('.fm-debts-link')
            || (control.matches && control.matches('a[href*="/statistics"], a[href*="/shopping"], a[href*="/debts"], a[href*="/categories"], a[href*="/accounts"], a[href*="/settings"], a[href*="/help"], a[href*="/objects"], a[href*="/vault"]')),
        );
    }

    function applyNavLocks() {
        if (typeof document.querySelectorAll !== 'function') {
            return;
        }

        const locked = viewingSnapshot();
        const controls = document.querySelectorAll('#fm-tab-bar a, #fm-tab-bar button, #fm-more-sheet a, #fm-more-sheet button, #fm-header-help, #fm-header-language select, #fm-header-language button, a.fm-debts-link, a[href*="/statistics"], a[href*="/shopping"]');

        controls.forEach((control) => {
            if (locked && navNeedsServer(control)) {
                lockServerControl(control);
            } else {
                unlockServerControl(control);
            }
        });
    }

    function applySnapshotLocks() {
        if (typeof document.querySelectorAll !== 'function') {
            applyNavLocks();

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

        applyNavLocks();
    }

    function applyReachability() {
        showNote();
        renderDrafts();
        applySnapshotLocks();
    }

    let pendingReachability = null;
    let replayMutationClick = false;

    async function refreshReachability(sendWaitingDrafts, retryWake) {
        const run = (async () => {
            const ready = reachabilityReady;
            const wasOnline = ready && programOnline && !browserOffline();
            const online = await confirmProgramOnline(Boolean(retryWake));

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
        const offlineNow = offline() || snapshotLocked();

        if (note) {
            note.hidden = !offlineNow;
            note.textContent = labels.offline || 'Офлайн. Остаток будет пересчитан, когда снова будет связь с сервером.';
        }
    }

    function moneyLabel(amount) {
        return amount + ' €';
    }

    function draftTitle(item) {
        const kind = item.kind || 'expense';

        if (kind === 'transfer') {
            return moneyLabel(item.amount) + ', ' + item.from_account_name + ' → ' + item.to_account_name + ', ' + item.occurred_on;
        }

        return moneyLabel(item.amount) + ', ' + item.category_name + ', ' + item.account_name + ', ' + item.occurred_on;
    }

    function renderDrafts() {
        const items = drafts();
        const panel = document.getElementById('budget-draft-panel');
        const list = document.getElementById('budget-draft-list');

        if (panel) {
            panel.hidden = items.length === 0;
        }

        if (!list) {
            return;
        }

        list.replaceChildren();

        items.forEach((item) => {
            const row = document.createElement('li');
            row.className = 'rounded-2xl bg-stone-50 px-3 py-2 text-base';
            const title = document.createElement('p');
            title.textContent = draftTitle(item);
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

    function fillSelect(select, items, placeholder, selectedId) {
        if (!select) {
            return;
        }

        if (select.options.length === 0) {
            const empty = document.createElement('option');
            empty.value = '';
            empty.textContent = placeholder || '';
            select.appendChild(empty);

            (items || []).forEach((item) => {
                const option = document.createElement('option');
                option.value = String(item.id);
                option.textContent = item.name;
                select.appendChild(option);
            });
        }

        if (selectedId) {
            select.value = String(selectedId);
        }
    }

    function fillRecent(recent, categoryIds, categories, select, showLineFn) {
        if (!recent || recent.childElementCount !== 0) {
            return;
        }

        (categoryIds || []).forEach((id) => {
            const item = (categories || []).find((categoryItem) => categoryItem.id === id);

            if (!item) {
                return;
            }

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'rounded-full bg-sky-50 px-3 py-2 text-base text-sky-900 ring-1 ring-sky-100';
            button.textContent = item.name;
            button.addEventListener('click', () => {
                select.value = String(item.id);
                showLineFn();
            });
            recent.appendChild(button);
        });
    }

    function showKindLines(kind) {
        const category = document.getElementById(kind === 'income' ? 'budget-income-draft-category' : 'budget-draft-category');
        const wrap = document.getElementById(kind === 'income' ? 'budget-income-draft-line-wrap' : 'budget-draft-line-wrap');
        const select = document.getElementById(kind === 'income' ? 'budget-income-draft-line' : 'budget-draft-line');
        const categoryId = Number(category?.value || 0);
        const source = kind === 'income' ? (catalog.income_lines || []) : (catalog.lines || []);
        const lines = source.filter((line) => line.category_id === categoryId);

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

    function hideDraftForms() {
        ['budget-draft-form', 'budget-income-draft-form', 'budget-transfer-draft-form'].forEach((id) => {
            const form = document.getElementById(id);

            if (form) {
                form.hidden = true;
            }
        });
    }

    function fillExpenseForm() {
        refreshCatalog();
        fillSelect(
            document.getElementById('budget-draft-category'),
            catalog.categories,
            labels.choose_category,
        );
        fillSelect(
            document.getElementById('budget-draft-account'),
            catalog.accounts,
            labels.choose_account,
            catalog.default_account_id,
        );
        fillRecent(
            document.getElementById('budget-draft-recent'),
            catalog.recent_category_ids,
            catalog.categories,
            document.getElementById('budget-draft-category'),
            () => showKindLines('expense'),
        );

        const date = document.getElementById('budget-draft-date');

        if (date && date.value === '') {
            date.value = catalog.today || '';
        }
    }

    function fillIncomeForm() {
        refreshCatalog();
        fillSelect(
            document.getElementById('budget-income-draft-category'),
            catalog.income_categories,
            labels.choose_category,
        );
        fillSelect(
            document.getElementById('budget-income-draft-account'),
            catalog.income_accounts,
            labels.choose_account,
            catalog.default_income_account_id,
        );
        fillRecent(
            document.getElementById('budget-income-draft-recent'),
            catalog.recent_income_category_ids,
            catalog.income_categories,
            document.getElementById('budget-income-draft-category'),
            () => showKindLines('income'),
        );

        const date = document.getElementById('budget-income-draft-date');

        if (date && date.value === '') {
            date.value = catalog.today || '';
        }
    }

    function fillTransferForm() {
        refreshCatalog();
        fillSelect(
            document.getElementById('budget-transfer-draft-from'),
            catalog.transfer_accounts,
            labels.choose_account,
            catalog.transfer_from_id,
        );
        fillSelect(
            document.getElementById('budget-transfer-draft-to'),
            catalog.transfer_accounts,
            labels.choose_account,
            catalog.transfer_to_id,
        );

        const date = document.getElementById('budget-transfer-draft-date');

        if (date && date.value === '') {
            date.value = catalog.today || '';
        }
    }

    function openForm(prefill) {
        hideDraftForms();
        fillExpenseForm();
        showKindLines('expense');

        const category = document.getElementById('budget-draft-category');
        const lineSelect = document.getElementById('budget-draft-line');
        const amount = document.getElementById('budget-draft-amount');

        if (prefill && category) {
            category.value = String(prefill.category_id);
            showKindLines('expense');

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

    function openIncomeForm(prefill) {
        hideDraftForms();
        fillIncomeForm();
        showKindLines('income');

        const category = document.getElementById('budget-income-draft-category');
        const lineSelect = document.getElementById('budget-income-draft-line');
        const amount = document.getElementById('budget-income-draft-amount');

        if (prefill && category) {
            category.value = String(prefill.category_id);
            showKindLines('income');

            if (lineSelect && prefill.plan_line_id) {
                lineSelect.value = String(prefill.plan_line_id);
            }

            if (amount && prefill.amount) {
                amount.value = prefill.amount;
            }
        }

        const form = document.getElementById('budget-income-draft-form');

        if (form) {
            form.hidden = false;
        }

        document.getElementById('budget-income-draft-amount')?.focus();
    }

    function openTransferForm() {
        hideDraftForms();
        fillTransferForm();

        const form = document.getElementById('budget-transfer-draft-form');

        if (form) {
            form.hidden = false;
        }

        document.getElementById('budget-transfer-draft-amount')?.focus();
    }

    function openDraft(kind, prefill) {
        if (kind === 'income') {
            openIncomeForm(prefill);

            return;
        }

        if (kind === 'transfer') {
            openTransferForm();

            return;
        }

        openForm(prefill);
    }

    function openLineDraft(lineId, kind) {
        const line = catalogLine(lineId);

        if (!line) {
            return;
        }

        openDraft(kind || line.kind, {
            category_id: line.category_id,
            plan_line_id: line.id,
            amount: line.remaining && line.remaining !== '0,00' ? line.remaining : '',
        });
    }

    function showError(id, message) {
        const errorBox = document.getElementById(id);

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

    function draftUrl(item) {
        const kind = item.kind || 'expense';

        if (kind === 'income') {
            return catalog.income_accept_url;
        }

        if (kind === 'transfer') {
            return catalog.transfer_accept_url;
        }

        return catalog.accept_url;
    }

    async function sendDrafts() {
        if (!(await confirmProgramOnline())) {
            applyReachability();

            return;
        }

        const items = drafts();

        for (const item of items) {
            const kind = item.kind || 'expense';
            const body = new FormData();
            body.append('client_key', item.client_key);
            body.append('amount', item.amount);
            body.append('occurred_on', item.occurred_on);

            if (kind === 'transfer') {
                body.append('from_account_id', String(item.from_account_id));
                body.append('to_account_id', String(item.to_account_id));
            } else {
                body.append('category_id', String(item.category_id));
                body.append('account_id', String(item.account_id));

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
            }

            try {
                const response = await fetch(draftUrl(item), {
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

    function validAmount(amount) {
        return /^\d+(,\d{1,2})?$/.test(amount) && amount !== '0' && amount !== '0,0' && amount !== '0,00';
    }

    async function saveFactDraft(kind) {
        refreshCatalog();
        const prefix = kind === 'income' ? 'budget-income-draft-' : 'budget-draft-';
        showError(prefix + 'error', '');

        const amount = (document.getElementById(prefix + 'amount')?.value || '').trim().replace('.', ',');
        const categoryId = Number(document.getElementById(prefix + 'category')?.value || 0);
        const accountId = Number(document.getElementById(prefix + 'account')?.value || 0);
        const occurredOn = (document.getElementById(prefix + 'date')?.value || '').trim();
        const noteText = (document.getElementById(prefix + 'note')?.value || '').trim();
        const lineId = Number(document.getElementById(prefix + 'line')?.value || 0);
        const categories = kind === 'income' ? (catalog.income_categories || []) : (catalog.categories || []);
        const accounts = kind === 'income' ? (catalog.income_accounts || []) : (catalog.accounts || []);
        const sourceLines = kind === 'income' ? (catalog.income_lines || []) : (catalog.lines || []);
        const category = categories.find((item) => item.id === categoryId);
        const account = accounts.find((item) => item.id === accountId);
        const lines = sourceLines.filter((line) => line.category_id === categoryId);
        const receipt = document.getElementById(prefix + 'receipt')?.files?.[0] || null;
        const form = document.getElementById(kind === 'income' ? 'budget-income-draft-form' : 'budget-draft-form');

        if (!validAmount(amount)) {
            showError(prefix + 'error', labels.need_amount || '');

            return;
        }

        if (!category) {
            showError(prefix + 'error', labels.choose_category || '');

            return;
        }

        if (!account) {
            showError(prefix + 'error', labels.choose_account || '');

            return;
        }

        if (lines.length > 1 && !lineId) {
            showError(prefix + 'error', labels.choose_line || '');

            return;
        }

        const key = newKey();
        const next = drafts();
        next.push({
            kind,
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

        if (form) {
            form.reset();
            form.hidden = true;
        }

        showReceiptName(kind);
        renderDrafts();
        await sendDrafts();
    }

    async function saveTransferDraft() {
        refreshCatalog();
        showError('budget-transfer-draft-error', '');

        const amount = (document.getElementById('budget-transfer-draft-amount')?.value || '').trim().replace('.', ',');
        const fromId = Number(document.getElementById('budget-transfer-draft-from')?.value || 0);
        const toId = Number(document.getElementById('budget-transfer-draft-to')?.value || 0);
        const occurredOn = (document.getElementById('budget-transfer-draft-date')?.value || '').trim();
        const accounts = catalog.transfer_accounts || [];
        const from = accounts.find((item) => item.id === fromId);
        const to = accounts.find((item) => item.id === toId);
        const form = document.getElementById('budget-transfer-draft-form');

        if (!validAmount(amount)) {
            showError('budget-transfer-draft-error', labels.need_transfer_amount || labels.need_amount || '');

            return;
        }

        if (!from) {
            showError('budget-transfer-draft-error', labels.choose_from || labels.choose_account || '');

            return;
        }

        if (!to) {
            showError('budget-transfer-draft-error', labels.choose_to || labels.choose_account || '');

            return;
        }

        if (from.id === to.id) {
            showError('budget-transfer-draft-error', labels.choose_different || '');

            return;
        }

        const next = drafts();
        next.push({
            kind: 'transfer',
            client_key: newKey(),
            amount,
            from_account_id: from.id,
            from_account_name: from.name,
            to_account_id: to.id,
            to_account_name: to.name,
            occurred_on: occurredOn,
            error: null,
        });
        saveDrafts(next);

        if (form) {
            form.reset();
            form.hidden = true;
        }

        renderDrafts();
        await sendDrafts();
    }

    document.addEventListener('submit', async (event) => {
        const form = event.target;

        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        if (form.id === 'budget-draft-form') {
            event.preventDefault();
            await saveFactDraft('expense');
        }

        if (form.id === 'budget-income-draft-form') {
            event.preventDefault();
            await saveFactDraft('income');
        }

        if (form.id === 'budget-transfer-draft-form') {
            event.preventDefault();
            await saveTransferDraft();
        }
    });

    document.addEventListener('click', (event) => {
        const target = event.target;

        if (!(target instanceof Element)) {
            return;
        }

        if (target.closest('#budget-draft-cancel')) {
            hideDraftForms();
        }

        if (target.closest('#budget-income-draft-cancel') || target.closest('#budget-transfer-draft-cancel')) {
            hideDraftForms();
        }
    });

    function showReceiptName(kind) {
        const prefix = kind === 'income' ? 'budget-income-draft-' : 'budget-draft-';
        const input = document.getElementById(prefix + 'receipt');
        const name = document.getElementById(prefix + 'receipt-name');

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
            showKindLines('expense');
        }

        if (event.target.id === 'budget-income-draft-category') {
            showKindLines('income');
        }

        if (event.target.id === 'budget-draft-receipt') {
            showReceiptName('expense');
        }

        if (event.target.id === 'budget-income-draft-receipt') {
            showReceiptName('income');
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

        const lockedNav = target.closest('[data-offline-locked]');

        if (lockedNav && navNeedsServer(lockedNav)) {
            event.preventDefault();
            event.stopPropagation();

            return;
        }

        const action = target.closest('[wire\\:click], [wire\\:submit], button[type="submit"]');

        if (!action) {
            return;
        }

        if (allowsSnapshotAction(action)) {
            event.preventDefault();
            event.stopPropagation();

            const categoryId = snapshotToggleId(action);
            const draftLine = action.getAttribute('data-offline-draft-line');
            const kind = draftKindFromAction(action);

            if (categoryId !== null) {
                toggleSnapshotCategory(categoryId);
            } else if (draftLine) {
                openLineDraft(draftLine, action.getAttribute('data-offline-draft-kind'));
            } else if (kind) {
                openDraft(kind);
            }

            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const pendingKind = draftKindFromAction(action);

        if (wakeRetrying || (!reachabilityReady && !browserOffline())) {
            waitForReachability().then((online) => {
                if (online) {
                    replayMutationClick = true;
                    action.click();
                    replayMutationClick = false;

                    return;
                }

                if (pendingKind) {
                    openDraft(pendingKind);
                }
            });

            return;
        }

        if (pendingKind) {
            openDraft(pendingKind);
        }
    }, true);

    document.addEventListener('livewire:init', watchLivewireRequests);
    watchLivewireRequests();

    window.addEventListener('online', () => {
        refreshReachability(true, true);
    });
    window.addEventListener('offline', () => {
        reachabilitySeq += 1;
        wakeRetrying = false;
        programOnline = false;
        applyReachability();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible') {
            return;
        }

        refreshReachability(true, true);
    });
    window.addEventListener('pageshow', () => {
        refreshReachability(true, true);
    });
    window.setInterval(() => {
        if (document.hidden) {
            return;
        }

        refreshReachability(true);
    }, 10000);

    refreshReachability(true, true);

    window.FamilyMoneyOfflineDrafts = {
        send: sendDrafts,
    };
})();
