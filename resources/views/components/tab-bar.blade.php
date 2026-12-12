@php
    $periodQuery = array_filter(['period' => request('period')]);
    $onBudget = request()->routeIs('dashboard');
    $planTab = $onBudget && request('tab') === 'plan';
    $homeTab = $onBudget && ! $planTab;
    $debtsTab = request()->routeIs('debts', 'debts.show');
    $moreTab = request()->routeIs(
        'shopping',
        'vault',
        'vault.documents.*',
        'objects.*',
        'settings',
        'help',
        'statistics',
    );
@endphp

<nav id="fm-tab-bar" class="fm-tab-bar" aria-label="{{ __('Основная навигация') }}">
    <a
        href="{{ route('dashboard', $periodQuery) }}"
        class="fm-tab {{ $homeTab ? 'is-active' : '' }}"
        @if ($homeTab) aria-current="page" @endif
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M4 10.5 12 4l8 6.5"></path>
            <path d="M6 9.5V20h12V9.5"></path>
            <path d="M10 20v-6h4v6"></path>
        </svg>
        <span>{{ __('Домой') }}</span>
    </a>

    <a
        href="{{ route('dashboard', $periodQuery + ['tab' => 'plan']) }}#budget-plan"
        class="fm-tab {{ $planTab ? 'is-active' : '' }}"
        @if ($planTab) aria-current="page" @endif
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M8 6h13"></path>
            <path d="M8 12h13"></path>
            <path d="M8 18h13"></path>
            <path d="M3 6h.01"></path>
            <path d="M3 12h.01"></path>
            <path d="M3 18h.01"></path>
        </svg>
        <span>{{ __('План') }}</span>
    </a>

    <button
        type="button"
        id="fm-fab"
        class="fm-tab fm-tab-fab"
        aria-label="{{ __('Быстрый ввод') }}"
        aria-haspopup="dialog"
        aria-controls="fm-quick-picker"
        aria-expanded="false"
    >
        <span class="fm-fab-plus" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 5v14"></path>
                <path d="M5 12h14"></path>
            </svg>
        </span>
        <span class="sr-only">{{ __('Быстрый ввод') }}</span>
    </button>

    <a
        href="{{ route('debts') }}"
        class="fm-tab {{ $debtsTab ? 'is-active' : '' }}"
        @if ($debtsTab) aria-current="page" @endif
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <rect x="3" y="6" width="18" height="12" rx="2"></rect>
            <path d="M3 10h18"></path>
            <path d="M7 15h2"></path>
        </svg>
        <span>{{ __('Долги') }}</span>
    </a>

    <button
        type="button"
        id="fm-more-tab"
        class="fm-tab {{ $moreTab ? 'is-active' : '' }}"
        aria-label="{{ __('Ещё') }}"
        aria-haspopup="dialog"
        aria-controls="fm-more-sheet"
        aria-expanded="false"
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="5" cy="12" r="1.5"></circle>
            <circle cx="12" cy="12" r="1.5"></circle>
            <circle cx="19" cy="12" r="1.5"></circle>
        </svg>
        <span>{{ __('Ещё') }}</span>
    </button>
</nav>
