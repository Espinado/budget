@php
    use App\Support\AppLocale;

    $selected = old('locale', app()->getLocale());
@endphp

<fieldset class="fm-language-choice">
    <legend class="text-base text-stone-600">{{ __('Язык интерфейса') }}</legend>
    <div class="mt-2 grid grid-cols-2 gap-2" role="radiogroup" aria-label="{{ __('Язык интерфейса') }}">
        @foreach (AppLocale::supported() as $locale)
            <label class="fm-language-option">
                <input
                    id="register-locale-{{ $locale }}"
                    type="radio"
                    name="locale"
                    value="{{ $locale }}"
                    @checked($selected === $locale)
                    required
                >
                <x-language-flag :locale="$locale" />
                <span>{{ AppLocale::nativeName($locale) }}</span>
            </label>
        @endforeach
    </div>
</fieldset>
<script>
    document.querySelectorAll('.fm-language-choice input[name="locale"]').forEach((input) => {
        input.addEventListener('change', () => {
            if (!(input instanceof HTMLInputElement) || input.value === @json($selected)) {
                return;
            }

            const token = document.querySelector('form input[name="_token"]');

            if (!(token instanceof HTMLInputElement)) {
                return;
            }

            const form = document.createElement('form');
            form.method = 'POST';
            form.action = @json(route('locale.update'));

            const csrf = document.createElement('input');
            csrf.type = 'hidden';
            csrf.name = '_token';
            csrf.value = token.value;

            const locale = document.createElement('input');
            locale.type = 'hidden';
            locale.name = 'locale';
            locale.value = input.value;

            form.append(csrf, locale);
            document.body.append(form);
            form.submit();
        });
    });
</script>
