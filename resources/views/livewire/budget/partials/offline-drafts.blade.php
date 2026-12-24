<section
    id="budget-offline"
    class="space-y-3"
    data-offline-allow
>
    <p id="budget-snapshot-note" hidden class="rounded-2xl bg-amber-50 px-4 py-3 text-base text-amber-950 ring-1 ring-amber-100">
        {{ __('данные на :when, без сети могут быть старше', ['when' => $offlineCatalog['snapshot_label']]) }}
        {{ __('Офлайн. Остаток будет пересчитан, когда снова будет связь с сервером.') }}
        {{ __('Нужна связь') }}
    </p>

    <div id="budget-draft-panel" class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5" hidden>
        <ul id="budget-draft-list" class="space-y-2"></ul>
        <div class="mt-3 flex flex-wrap gap-2">
            <button type="button" id="budget-draft-open" class="rounded-full bg-tide px-4 py-2 text-base font-medium text-white">{{ __('Добавить расход') }}</button>
            <button type="button" id="budget-draft-send" class="rounded-full bg-sky-800 px-4 py-2 text-base font-medium text-white">{{ __('Отправить сейчас') }}</button>
        </div>
    </div>

    <form id="budget-draft-form" hidden class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5" data-offline-allow>
        <h2 class="text-lg font-semibold text-rose-800">{{ __('Новый расход') }}</h2>
        <p class="mt-1 text-base text-stone-600">{{ __('Черновик останется на телефоне, пока сервер его не примет.') }}</p>
        <label class="mt-3 block">
            <span class="text-base text-stone-500">{{ __('Сумма, €') }}</span>
            <input id="budget-draft-amount" data-money inputmode="decimal" placeholder="10,00" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-lg outline-none focus:border-sky-500">
        </label>
        <div class="mt-3">
            <span class="text-base text-stone-500">{{ __('Категория') }}</span>
            <div id="budget-draft-recent" class="mt-2 flex flex-wrap gap-2"></div>
            <select id="budget-draft-category" class="mt-2 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500"></select>
        </div>
        <label id="budget-draft-line-wrap" class="mt-3 block" hidden>
            <span class="text-base text-stone-500">{{ __('К какой строке') }}</span>
            <select id="budget-draft-line" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500"></select>
        </label>
        <label class="mt-3 block">
            <span class="text-base text-stone-500">{{ __('Счёт') }}</span>
            <select id="budget-draft-account" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500"></select>
        </label>
        <label class="mt-3 block">
            <span class="text-base text-stone-500">{{ __('Дата') }}</span>
            <input id="budget-draft-date" inputmode="numeric" placeholder="{{ __('дд/мм/гггг') }}" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500">
        </label>
        <label class="mt-3 block">
            <span class="text-base text-stone-500">{{ __('Примечание') }}</span>
            <input id="budget-draft-note" maxlength="200" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500">
        </label>
        <label class="mt-3 block">
            <span class="text-base text-stone-500">{{ __('Чек') }}</span>
            <span class="mt-1 flex flex-wrap items-center gap-2">
                <span class="inline-flex min-h-11 cursor-pointer items-center rounded-xl bg-sky-50 px-3 py-2 text-base font-medium text-sky-900 ring-1 ring-sky-100">
                    {{ __('Выбрать файл') }}
                    <input id="budget-draft-receipt" type="file" accept="image/*" capture="environment" class="sr-only">
                </span>
                <span id="budget-draft-receipt-name" class="text-base text-stone-600" data-empty="{{ __('Файл не выбран') }}">{{ __('Файл не выбран') }}</span>
            </span>
        </label>
        <p id="budget-draft-error" class="mt-2 text-base text-rose-700" hidden></p>
        <div class="mt-3 flex flex-wrap gap-2">
            <button type="submit" class="rounded-2xl bg-emerald-600 px-4 py-2.5 text-base font-medium text-white">{{ __('Записать в черновики') }}</button>
            <button type="button" id="budget-draft-cancel" class="rounded-2xl bg-rose-600 px-4 py-2.5 text-base font-medium text-white">{{ __('Отмена') }}</button>
        </div>
    </form>
</section>

<script type="application/json" id="budget-offline-catalog">@json($offlineCatalog)</script>
<script src="/site-reachable.js" defer></script>
<script src="/offline-budget.js" defer></script>
