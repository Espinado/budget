@php
    $periodQuery = array_filter(['period' => request('period')]);
@endphp

<div id="fm-more-backdrop" class="fm-sheet-backdrop" hidden></div>
<div
    id="fm-more-sheet"
    class="fm-sheet fm-more-sheet"
    role="dialog"
    aria-modal="true"
    aria-labelledby="fm-more-title"
    hidden
>
    <div class="fm-sheet-handle" aria-hidden="true"></div>
    <h2 id="fm-more-title" class="fm-sheet-title">{{ __('Ещё') }}</h2>
    <ul class="fm-more-list">
        <li>
            <a href="{{ route('debts') }}" title="{{ __('Долги') }}" aria-label="{{ __('Долги') }}" class="fm-more-link {{ request()->routeIs('debts', 'debts.show') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="3" y="6" width="18" height="12" rx="2"></rect>
                    <path d="M3 10h18"></path>
                    <path d="M7 15h2"></path>
                </svg>
                <span>{{ __('Долги') }}</span>
            </a>
        </li>
        <li>
            <a href="{{ route('objects.index') }}" title="{{ __('Объекты') }}" aria-label="{{ __('Объекты') }}" class="fm-more-link {{ request()->routeIs('objects.*') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 10.5 12 4l8 6.5"></path>
                    <path d="M6 9.5V20h12V9.5"></path>
                    <path d="M10 20v-6h4v6"></path>
                </svg>
                <span>{{ __('Объекты') }}</span>
            </a>
        </li>
        <li>
            <a href="{{ route('shopping') }}" title="{{ __('Список покупок') }}" aria-label="{{ __('Список покупок') }}" class="fm-more-link {{ request()->routeIs('shopping') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="9" cy="20" r="1"></circle>
                    <circle cx="17" cy="20" r="1"></circle>
                    <path d="M3 4h2l2.4 11.2a2 2 0 0 0 2 1.6h7.8a2 2 0 0 0 2-1.6L21 8H7"></path>
                </svg>
                <span>{{ __('Список покупок') }}</span>
            </a>
        </li>
        <li>
            <a href="{{ route('vault') }}" title="{{ __('Хранение конфиденциальной информации') }}" aria-label="{{ __('Хранение конфиденциальной информации') }}" class="fm-more-link {{ request()->routeIs('vault') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.78 7.78 5.5 5.5 0 0 1 7.78-7.78zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"></path>
                </svg>
                <span>{{ __('Хранение конфиденциальной информации') }}</span>
            </a>
        </li>
        <li>
            <a href="{{ route('statistics') }}" class="fm-more-link {{ request()->routeIs('statistics') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 19V9"></path>
                    <path d="M10 19V5"></path>
                    <path d="M16 19v-7"></path>
                    <path d="M22 19V8"></path>
                </svg>
                <span>{{ __('Статистика') }}</span>
            </a>
        </li>
        <li>
            <a href="{{ route('categories', $periodQuery) }}" title="{{ __('Категории') }}" aria-label="{{ __('Категории') }}" class="fm-more-link {{ request()->routeIs('categories') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 7h16"></path>
                    <path d="M4 12h16"></path>
                    <path d="M4 17h10"></path>
                    <circle cx="18.5" cy="17" r="1.5"></circle>
                </svg>
                <span>{{ __('Категории') }}</span>
            </a>
        </li>
        <li>
            <a href="{{ route('accounts', $periodQuery) }}" title="{{ __('Счета') }}" aria-label="{{ __('Счета') }}" class="fm-more-link {{ request()->routeIs('accounts') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="3" y="5" width="18" height="14" rx="2"></rect>
                    <path d="M3 10h18"></path>
                    <path d="M7 15h4"></path>
                </svg>
                <span>{{ __('Счета') }}</span>
            </a>
        </li>
        <li>
            <a href="{{ route('settings', $periodQuery) }}" title="{{ __('Настройки') }}" aria-label="{{ __('Настройки') }}" class="fm-more-link {{ request()->routeIs('settings') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="3"></circle>
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                </svg>
                <span>{{ __('Настройки') }}</span>
            </a>
        </li>
        <li>
            <a href="{{ route('help') }}" title="{{ __('Помощь') }}" aria-label="{{ __('Помощь') }}" class="fm-more-link {{ request()->routeIs('help') ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="9"></circle>
                    <path d="M9.5 9a2.5 2.5 0 1 1 4.2 1.8c-.7.5-1.2 1-1.2 1.9"></path>
                    <path d="M12 17h.01"></path>
                </svg>
                <span>{{ __('Помощь') }}</span>
            </a>
        </li>
        <li>
            <form method="POST" action="{{ route('logout') }}" class="fm-more-logout">
                @csrf
                <button type="submit" title="{{ __('Выйти') }}" aria-label="{{ __('Выйти') }}" class="fm-more-link fm-more-logout-btn">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M9 6H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h3"></path>
                        <path d="M13 16l4-4-4-4"></path>
                        <path d="M17 12H9"></path>
                    </svg>
                    <span>{{ __('Выйти') }}</span>
                </button>
            </form>
        </li>
    </ul>
</div>
