@php
    use App\Support\AppLocale;

    $current = app()->getLocale();
@endphp

<details id="fm-header-language" class="fm-language-switcher">
    <summary
        class="fm-header-language"
        title="{{ __('Язык интерфейса') }}: {{ AppLocale::nativeName($current) }}"
        aria-label="{{ __('Язык интерфейса') }}: {{ AppLocale::nativeName($current) }}"
    >
        <x-language-flag :locale="$current" />
        <span class="fm-header-language-name">{{ AppLocale::nativeName($current) }}</span>
    </summary>
    <div class="fm-language-menu" role="menu" aria-label="{{ __('Язык интерфейса') }}">
        @foreach (AppLocale::supported() as $locale)
            <form method="POST" action="{{ route('locale.update') }}">
                @csrf
                <input type="hidden" name="locale" value="{{ $locale }}">
                <button
                    type="submit"
                    role="menuitemradio"
                    class="fm-language-option {{ $current === $locale ? 'is-selected' : '' }}"
                    aria-checked="{{ $current === $locale ? 'true' : 'false' }}"
                >
                    <x-language-flag :locale="$locale" />
                    <span>{{ AppLocale::nativeName($locale) }}</span>
                </button>
            </form>
        @endforeach
    </div>
</details>
