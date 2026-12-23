@props([
    'selectId',
    'selected' => null,
    'compact' => false,
])

@php
    use App\Support\AppLocale;

    $selected = AppLocale::isSupported($selected) ? $selected : app()->getLocale();
    $listId = $selectId.'-list';
@endphp

<div
    {{ $attributes->class(['fm-language-select', $compact ? 'is-compact' : 'is-field']) }}
    data-fm-language-select
    data-current="{{ $selected }}"
    data-locale-url="{{ route('locale.update') }}"
>
    <select
        id="{{ $selectId }}"
        name="locale"
        class="fm-language-native"
        aria-label="{{ __('Язык интерфейса') }}"
        @required(! $compact)
        @if ($compact) onchange="this.form.submit()" @endif
    >
        @foreach (AppLocale::supported() as $locale)
            <option value="{{ $locale }}" @selected($selected === $locale)>{{ AppLocale::nativeName($locale) }}</option>
        @endforeach
    </select>
    <button
        type="button"
        class="fm-language-trigger"
        aria-haspopup="listbox"
        aria-expanded="false"
        aria-controls="{{ $listId }}"
        title="{{ __('Язык интерфейса') }}: {{ AppLocale::nativeName($selected) }}"
        aria-label="{{ __('Язык интерфейса') }}: {{ AppLocale::nativeName($selected) }}"
    >
        <x-language-flag :locale="$selected" />
        <span class="fm-language-trigger-name">{{ $compact ? $selected : AppLocale::nativeName($selected) }}</span>
        <svg class="fm-language-chevron" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false">
            <path d="M4 6.2 8 10l4-3.8" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
    </button>
    <ul
        id="{{ $listId }}"
        class="fm-language-list"
        role="listbox"
        popover="manual"
        hidden
        aria-label="{{ __('Язык интерфейса') }}"
    >
        @foreach (AppLocale::supported() as $locale)
            <li
                id="{{ $selectId }}-{{ $locale }}"
                role="option"
                class="fm-language-option {{ $selected === $locale ? 'is-selected' : '' }}"
                data-locale="{{ $locale }}"
                aria-selected="{{ $selected === $locale ? 'true' : 'false' }}"
            >
                <x-language-flag :locale="$locale" />
                <span>{{ AppLocale::nativeName($locale) }}</span>
            </li>
        @endforeach
    </ul>
</div>
