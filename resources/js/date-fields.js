import flatpickr from 'flatpickr';
import { Latvian } from 'flatpickr/dist/esm/l10n/lv.js';
import { Russian } from 'flatpickr/dist/esm/l10n/ru.js';
import 'flatpickr/dist/flatpickr.min.css';

const boundFields = new Set();

function pageLocale() {
    const lang = (document.documentElement.lang || 'ru').toLowerCase();

    if (lang.startsWith('lv')) {
        return Latvian;
    }

    if (lang.startsWith('en')) {
        return undefined;
    }

    return Russian;
}

function isoFromTyped(raw) {
    const text = String(raw ?? '').trim();

    if (text === '') {
        return '';
    }

    const dayFirst = text.match(/^(\d{1,2})[/.](\d{1,2})[/.](\d{4})$/);

    if (dayFirst) {
        return realIso(Number(dayFirst[3]), Number(dayFirst[2]), Number(dayFirst[1]));
    }

    const iso = text.match(/^(\d{4})-(\d{2})-(\d{2})$/);

    if (!iso) {
        return null;
    }

    return realIso(Number(iso[1]), Number(iso[2]), Number(iso[3]));
}

function realIso(year, month, day) {
    const date = new Date(year, month - 1, day);

    if (date.getFullYear() !== year || date.getMonth() !== month - 1 || date.getDate() !== day) {
        return null;
    }

    return `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function displayFromIso(iso) {
    const match = String(iso ?? '').match(/^(\d{4})-(\d{2})-(\d{2})$/);

    return match ? `${match[3]}/${match[2]}/${match[1]}` : '';
}

function publishIso(input, iso) {
    if (input.value === iso) {
        return;
    }

    input.value = iso;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

function decorateAlt(input, picker) {
    const alt = picker.altInput;

    if (!(alt instanceof HTMLInputElement)) {
        return;
    }

    alt.classList.add('date-field');
    alt.placeholder = input.placeholder || alt.placeholder;
    alt.disabled = input.disabled;
    alt.readOnly = false;

    if (input.id) {
        alt.id = `${input.id}-display`;
        document.querySelectorAll(`label[for="${CSS.escape(input.id)}"]`).forEach((label) => {
            label.setAttribute('for', alt.id);
        });
    }

    ['aria-label', 'aria-labelledby', 'aria-describedby', 'aria-invalid', 'aria-required'].forEach((name) => {
        const value = input.getAttribute(name);

        if (value !== null) {
            alt.setAttribute(name, value);
        }
    });

    if (input.classList.contains('field-invalid')) {
        alt.classList.add('field-invalid');
    } else {
        alt.classList.remove('field-invalid');
    }
}

function modelName(input) {
    for (const name of input.getAttributeNames()) {
        if (name === 'wire:model' || name.startsWith('wire:model.')) {
            return input.getAttribute(name) || '';
        }
    }

    return '';
}

function componentDate(input) {
    const name = modelName(input);
    const root = input.closest('[wire\\:id]');
    const id = root?.getAttribute('wire:id');

    if (!name || !id || typeof window.Livewire?.find !== 'function') {
        return null;
    }

    const value = window.Livewire.find(id)?.get?.(name);

    return typeof value === 'string' ? value : null;
}

function sourceDate(input) {
    if (String(input.value ?? '').trim() !== '') {
        return input.value;
    }

    return componentDate(input) ?? input.value;
}

function pickerNeedsRebuild(input) {
    const picker = input._flatpickr;

    if (!picker) {
        return false;
    }

    const alt = picker.altInput;

    return !(alt instanceof HTMLInputElement) || !alt.isConnected || input.type !== 'hidden';
}

function bindDateField(input) {
    if (!(input instanceof HTMLInputElement)) {
        return;
    }

    if (input._flatpickr && pickerNeedsRebuild(input)) {
        input._flatpickr.destroy();
        input._flatpickr = undefined;
    }

    if (input._flatpickr) {
        syncDateField(input);

        return;
    }

    const restored = isoFromTyped(sourceDate(input));

    if (restored) {
        input.value = restored;
    }

    const picker = flatpickr(input, {
        dateFormat: 'Y-m-d',
        altInput: true,
        altFormat: 'd/m/Y',
        allowInput: true,
        disableMobile: true,
        clickOpens: true,
        locale: pageLocale(),
        parseDate: (datestr) => {
            const iso = isoFromTyped(datestr);

            if (!iso) {
                return undefined;
            }

            const [year, month, day] = iso.split('-').map(Number);

            return new Date(year, month - 1, day);
        },
        formatDate: (date, format) => {
            if (format === 'd/m/Y') {
                const day = String(date.getDate()).padStart(2, '0');
                const month = String(date.getMonth() + 1).padStart(2, '0');

                return `${day}/${month}/${date.getFullYear()}`;
            }

            return flatpickr.formatDate(date, format);
        },
        onChange: (_dates, dateStr) => {
            publishIso(input, dateStr);
        },
        onClose: () => {
            const typed = picker.altInput instanceof HTMLInputElement ? picker.altInput.value : '';
            const iso = isoFromTyped(typed);

            if (iso === null) {
                if (picker.altInput instanceof HTMLInputElement) {
                    picker.altInput.value = displayFromIso(input.value);
                }

                return;
            }

            if (iso === '') {
                picker.clear(false);
                publishIso(input, '');

                return;
            }

            picker.setDate(iso, false);
            publishIso(input, iso);
        },
        onReady: (_dates, _str, instance) => {
            decorateAlt(input, instance);
            input.dataset.dateReady = '1';
        },
    });

    boundFields.add(input);
    syncDateField(input);
}

function syncDateField(input) {
    if (!(input instanceof HTMLInputElement) || !input._flatpickr) {
        return;
    }

    const picker = input._flatpickr;
    const iso = isoFromTyped(sourceDate(input));

    if (iso && input.value !== iso) {
        input.value = iso;
    }

    decorateAlt(input, picker);

    if (iso === null) {
        return;
    }

    if (iso === '') {
        if (picker.selectedDates.length > 0 || (picker.altInput && picker.altInput.value !== '')) {
            picker.clear(false);
        }

        return;
    }

    if (picker.input.value !== iso || (picker.altInput && picker.altInput.value !== displayFromIso(iso))) {
        picker.setDate(iso, false);
    }
}

function destroyDetachedFields() {
    [...boundFields].forEach((input) => {
        if (input.isConnected) {
            return;
        }

        if (input._flatpickr) {
            input._flatpickr.destroy();
            input._flatpickr = undefined;
        }

        boundFields.delete(input);
    });
}

export function syncDateFields(root = document) {
    destroyDetachedFields();

    const scope = root instanceof Element || root instanceof Document ? root : document;

    if (scope instanceof HTMLInputElement && scope.hasAttribute('data-date-field')) {
        bindDateField(scope);
    }

    scope.querySelectorAll?.('[data-date-field]').forEach((node) => {
        if (node instanceof HTMLInputElement) {
            bindDateField(node);
        }
    });
}

export function installDateFields() {
    if (window.__familyMoneyDateFields) {
        syncDateFields(document);

        return;
    }

    window.__familyMoneyDateFields = true;
    syncDateFields(document);

    const rebind = (root) => {
        const run = () => syncDateFields(root || document);

        queueMicrotask(run);
        requestAnimationFrame(() => {
            run();
            requestAnimationFrame(run);
        });
    };

    const watchLivewire = () => {
        Livewire.hook('morphed', () => rebind(document));
        Livewire.hook('morph.updated', ({ el }) => {
            if (el instanceof HTMLInputElement && el.hasAttribute('data-date-field')) {
                rebind(el);
            }
        });
        Livewire.hook('morph.added', ({ el }) => rebind(el));
    };

    if (window.Livewire) {
        watchLivewire();
    } else {
        document.addEventListener('livewire:initialized', () => {
            watchLivewire();
            rebind(document);
        });
    }

    document.addEventListener('livewire:navigated', () => rebind(document));
}
