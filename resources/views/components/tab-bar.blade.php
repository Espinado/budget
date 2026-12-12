@php
    $periodQuery = array_filter(['period' => request('period')]);
    $planTab = request()->routeIs('dashboard');
    $categoriesTab = request()->routeIs('categories', 'categories.*');
    $accountsTab = request()->routeIs('accounts', 'accounts.*');
    $moreTab = request()->routeIs(
        'debts',
        'debts.show',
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
        class="fm-tab {{ $planTab ? 'is-active' : '' }}"
        @if ($planTab) aria-current="page" @endif
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M4 10.5 12 4l8 6.5"></path>
            <path d="M6 9.5V20h12V9.5"></path>
            <path d="M10 20v-6h4v6"></path>
        </svg>
        <span>{{ __('План') }}</span>
    </a>

    <a
        href="{{ route('categories', $periodQuery) }}"
        class="fm-tab {{ $categoriesTab ? 'is-active' : '' }}"
        aria-label="{{ __('Категории') }}"
        @if ($categoriesTab) aria-current="page" @endif
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M4 7h16"></path>
            <path d="M4 12h16"></path>
            <path d="M4 17h10"></path>
            <circle cx="18.5" cy="17" r="1.5"></circle>
        </svg>
        <span>{{ __('Категории') }}</span>
    </a>

    <a
        href="{{ route('accounts', $periodQuery) }}"
        class="fm-tab {{ $accountsTab ? 'is-active' : '' }}"
        aria-label="{{ __('Счета') }}"
        @if ($accountsTab) aria-current="page" @endif
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <rect x="3" y="5" width="18" height="14" rx="2"></rect>
            <path d="M3 10h18"></path>
            <path d="M7 15h4"></path>
        </svg>
        <span>{{ __('Счета') }}</span>
    </a>

    <button
        type="button"
        id="fm-more-tab"
        class="fm-tab {{ $moreTab ? 'is-active' : '' }}"
        aria-label="{{ __('Ещё') }}"
        aria-haspopup="dialog"
        aria-controls="fm-more-sheet"
        aria-expanded="false"
        @if ($moreTab) aria-current="page" @endif
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="5" cy="12" r="1.5"></circle>
            <circle cx="12" cy="12" r="1.5"></circle>
            <circle cx="19" cy="12" r="1.5"></circle>
        </svg>
        <span>{{ __('Ещё') }}</span>
    </button>
</nav>
