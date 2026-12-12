<div id="fm-quick-backdrop" class="fm-sheet-backdrop" hidden></div>
<div
    id="fm-quick-picker"
    class="fm-sheet fm-quick-picker"
    role="dialog"
    aria-modal="true"
    aria-labelledby="fm-quick-title"
    hidden
>
    <div class="fm-sheet-handle" aria-hidden="true"></div>
    <h2 id="fm-quick-title" class="fm-sheet-title">{{ __('Быстрый ввод') }}</h2>
    <div class="fm-quick-kinds">
        <button type="button" class="fm-quick-kind fm-quick-kind-expense" data-fm-quick="expense">
            {{ __('Расход') }}
        </button>
        <button type="button" class="fm-quick-kind fm-quick-kind-income" data-fm-quick="income">
            {{ __('Приход') }}
        </button>
        <button type="button" class="fm-quick-kind fm-quick-kind-transfer" data-fm-quick="transfer">
            {{ __('Перевод') }}
        </button>
    </div>
</div>
