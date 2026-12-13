<div id="fm-theme-control" class="fm-theme-control">
    <button
        type="button"
        id="fm-header-theme"
        class="fm-header-theme inline-grid place-items-center rounded-full text-ink hover:bg-white/80"
        style="width: 2.5rem; height: 2.5rem"
        aria-haspopup="menu"
        aria-expanded="false"
        aria-controls="fm-theme-menu"
        title="{{ __('Цветовая тема') }}: {{ __('Системная') }}"
        aria-label="{{ __('Цветовая тема') }}: {{ __('Системная') }}"
        data-theme-label-prefix="{{ __('Цветовая тема') }}"
        data-theme-label-system="{{ __('Системная') }}"
        data-theme-label-light="{{ __('Светлая') }}"
        data-theme-label-dark="{{ __('Тёмная') }}"
    >
        <svg class="fm-theme-icon" data-theme-icon="system" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="12" r="9"></circle>
            <path d="M12 3a9 9 0 0 0 0 18z" fill="currentColor" stroke="none"></path>
        </svg>
        <svg class="fm-theme-icon" data-theme-icon="light" hidden viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="12" r="4"></circle>
            <path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"></path>
        </svg>
        <svg class="fm-theme-icon" data-theme-icon="dark" hidden viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M21 14.5A8.5 8.5 0 1 1 9.5 3 7 7 0 0 0 21 14.5z"></path>
        </svg>
    </button>
    <div id="fm-theme-menu" class="fm-theme-menu" role="menu" popover="manual" aria-label="{{ __('Цветовая тема') }}">
        <button type="button" role="menuitemradio" tabindex="-1" class="fm-theme-choice" data-theme-choice="system" aria-checked="false" aria-pressed="false">{{ __('Системная') }}</button>
        <button type="button" role="menuitemradio" tabindex="-1" class="fm-theme-choice" data-theme-choice="light" aria-checked="false" aria-pressed="false">{{ __('Светлая') }}</button>
        <button type="button" role="menuitemradio" tabindex="-1" class="fm-theme-choice" data-theme-choice="dark" aria-checked="false" aria-pressed="false">{{ __('Тёмная') }}</button>
    </div>
</div>
