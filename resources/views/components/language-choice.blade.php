@php
    $selected = old('locale', app()->getLocale());
@endphp

<div class="fm-language-choice">
    <label class="text-base text-stone-600" for="register-locale">{{ __('Язык интерфейса') }}</label>
    <x-language-select class="mt-2" select-id="register-locale" :selected="$selected" />
</div>
