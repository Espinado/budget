@extends('layouts.app')

@section('content')
    <div class="contacts-page mx-auto max-w-3xl space-y-6 pt-4 pb-24 sm:pt-8">
        <header>
            <x-back-link :href="route('home')">{{ __('← На главную') }}</x-back-link>
            <h1 class="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">{{ __('Помощь и контакты') }}</h1>
            <form method="POST" action="{{ route('locale.update') }}" class="mt-4">
                @csrf
                <p class="text-base text-stone-600">{{ __('Язык интерфейса') }}</p>
                <x-language-select class="mt-2" select-id="contacts-locale" :selected="app()->getLocale()" />
            </form>
        </header>

        <section id="contacts" class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5">
            <h2 class="text-lg font-medium">{{ __('Контакты') }}</h2>
            <div class="mt-3 space-y-3 text-lg text-stone-700">
                <p>{{ __('Почта поддержки') }}:
                    <a href="mailto:{{ config('mail.support_address') }}" class="font-medium text-sky-800 underline-offset-2 hover:underline">{{ config('mail.support_address') }}</a>
                </p>
                <p>{{ __('Family Money — это семейный бюджет на этом сайте. По вопросам данных и по просьбе удалить аккаунт пишите на :email.', ['email' => config('mail.support_address')]) }}</p>
                <p>{{ __('Письмо в поддержку уходит на :email. В нём те почта, тема и текст, которые вы написали. В базу бюджета это письмо не кладётся.', ['email' => config('mail.support_address')]) }}</p>
                <p>{{ __('Если войти уже нельзя, напишите с почты этого аккаунта на :email.', ['email' => config('mail.support_address')]) }}</p>
            </div>
        </section>

        @include('partials.help-manual')
    </div>

    <button
        type="button"
        onclick="window.scrollTo({ top: 0, behavior: 'smooth' })"
        class="inline-grid place-items-center rounded-full bg-sky-800 text-white shadow-sm"
        style="position: fixed; right: 1rem; bottom: 1rem; z-index: 40; width: 3rem; height: 3rem; touch-action: manipulation"
        title="{{ __('Наверх') }}"
        aria-label="{{ __('Наверх') }}"
    >
        <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M6 15l6-6 6 6" />
        </svg>
    </button>
@endsection
