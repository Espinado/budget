<form id="fm-header-language" class="fm-language-switcher" method="POST" action="{{ route('locale.update') }}">
    @csrf
    <x-language-select select-id="header-locale" compact :selected="app()->getLocale()" />
</form>
