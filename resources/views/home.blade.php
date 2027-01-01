@extends('layouts.app')

@section('content')
    <div class="home-page mx-auto max-w-3xl space-y-8 pt-4 pb-24 sm:pt-8">
        <div class="flex flex-wrap items-center gap-6">
            <div class="min-w-0 flex-1" style="flex: 1 1 16rem">
                <p class="text-base font-medium text-tide">{{ __('Семейный бюджет в евро') }}</p>
                <h1 class="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">{{ __('Видно, на что хватит денег до конца месяца.') }}</h1>
                <p class="mt-4 text-lg text-stone-700">{{ __('Без таблиц и без спора «куда всё ушло». План, счета и долги семьи в одном приложении.') }}</p>
                <div class="mt-6 flex flex-wrap items-center gap-3">
                    <a href="#start" class="inline-flex rounded-2xl bg-tide px-4 py-3 font-medium text-white hover:bg-tide/90">{{ __('Помощь и контакты') }}</a>
                    @guest
                        <a href="{{ route('login') }}" class="inline-flex rounded-2xl bg-white px-4 py-3 font-medium text-ink ring-1 ring-stone-900/10 hover:bg-stone-50">{{ __('Уже есть аккаунт') }}</a>
                    @endguest
                </div>
            </div>
            <img loading="lazy" src="{{ asset('images/help/month.jpg') }}" alt="{{ __('Месяц: какая часть уже прошла и сколько дней осталось.') }}" class="rounded-2xl shadow-sm ring-1 ring-stone-900/10" style="width: 12.5rem; max-height: 11rem; object-fit: cover; object-position: top">
        </div>

        <div class="space-y-3">
            <article class="flex flex-wrap items-center gap-4 rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5">
                <img loading="lazy" src="{{ asset('images/help/food.jpg') }}" alt="{{ __('Питание: уже потрачено и план на одной строке.') }}" class="rounded-2xl ring-1 ring-stone-900/10" style="width: 12.5rem; max-height: 11rem; object-fit: cover; object-position: top">
                <div class="min-w-0 flex-1" style="flex: 1 1 16rem">
                    <h2 class="text-lg font-medium">{{ __('Просто') }}</h2>
                    <p class="mt-2 text-lg text-stone-700">{{ __('План и то, что уже потратили, стоят рядом. Сразу видно, сколько можно тратить в день и не остаться без денег к концу месяца.') }}</p>
                </div>
            </article>
            <article class="flex flex-wrap items-center gap-4 rounded-3xl bg-tide-soft p-4 ring-1 ring-stone-900/5 sm:p-5">
                <img loading="lazy" src="{{ asset('images/help/family.jpg') }}" alt="{{ __('Семья: приглашение второго человека в тот же бюджет.') }}" class="rounded-2xl bg-white ring-1 ring-stone-900/10" style="width: 12.5rem; max-height: 11rem; object-fit: cover; object-position: top">
                <div class="min-w-0 flex-1" style="flex: 1 1 16rem">
                    <h2 class="text-lg font-medium">{{ __('Вместе') }}</h2>
                    <p class="mt-2 text-lg text-stone-700">{{ __('Муж и жена ведут один бюджет. Когда один записал покупку, второй видит те же суммы, без пересылки скриншотов.') }}</p>
                </div>
            </article>
            <article class="flex flex-wrap items-center gap-4 rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5">
                <img loading="lazy" src="{{ asset('images/help/wallets.jpg') }}" alt="{{ __('Счета: наличные, карты и копилка отдельно от накоплений.') }}" class="rounded-2xl ring-1 ring-stone-900/10" style="width: 12.5rem; max-height: 11rem; object-fit: cover; object-position: top">
                <div class="min-w-0 flex-1" style="flex: 1 1 16rem">
                    <h2 class="text-lg font-medium">{{ __('Где лежат деньги') }}</h2>
                    <p class="mt-2 text-lg text-stone-700">{{ __('Наличные, карты и копилка на одном экране. Перекладка между своими счетами не выглядит как расход. Запас легко не потратить случайно.') }}</p>
                </div>
            </article>
            <article class="flex flex-wrap items-center gap-4 rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5">
                <img loading="lazy" src="{{ asset('images/help/expenses.jpg') }}" alt="{{ __('Расходы: видно, где план уже закрыт и где потратили больше.') }}" class="rounded-2xl ring-1 ring-stone-900/10" style="width: 12.5rem; max-height: 11rem; object-fit: cover; object-position: top">
                <div class="min-w-0 flex-1" style="flex: 1 1 16rem">
                    <h2 class="text-lg font-medium">{{ __('Перерасход виден сразу') }}</h2>
                    <p class="mt-2 text-lg text-stone-700">{{ __('Карточка краснеет, только когда потратили больше плана. Пока укладываетесь, она остаётся спокойной.') }}</p>
                </div>
            </article>
            <article class="flex flex-wrap items-center gap-4 rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5">
                <img loading="lazy" src="{{ asset('images/help/balance.jpg') }}" alt="{{ __('Сколько останется и структура расходов полосками.') }}" class="rounded-2xl ring-1 ring-stone-900/10" style="width: 12.5rem; max-height: 11rem; object-fit: cover; object-position: top">
                <div class="min-w-0 flex-1" style="flex: 1 1 16rem">
                    <h2 class="text-lg font-medium">{{ __('Куда ушли деньги') }}</h2>
                    <p class="mt-2 text-lg text-stone-700">{{ __('В конце месяца видно, сколько останется. Круг показывает, какие траты заняли большую часть.') }}</p>
                </div>
            </article>
        </div>

        <div class="rounded-3xl bg-tide px-5 py-6 text-white">
            <h2 class="text-2xl font-semibold tracking-tight">{{ __('Один спокойный экран вместо нескольких таблиц.') }}</h2>
            <p class="mt-2 text-lg">{{ __('Внутри сразу есть «Зарплата», счета и категории, их потом можно поменять.') }}</p>
            <a href="#start" class="mt-5 inline-flex rounded-2xl bg-white px-4 py-3 font-medium text-tide hover:bg-tide-soft">{{ __('Помощь и контакты') }}</a>
        </div>

        <form method="POST" action="{{ route('locale.update') }}">
            @csrf
            <p class="text-base text-stone-600">{{ __('Язык интерфейса') }}</p>
            <x-language-select class="mt-2" select-id="home-locale" :selected="app()->getLocale()" />
        </form>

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

        <p class="flex flex-wrap gap-x-4 gap-y-2 text-base">
            <a href="{{ route('contacts') }}" class="font-medium text-sky-800 underline-offset-2 hover:underline">{{ __('Контакты') }}</a>
            <a href="{{ route('privacy') }}" class="font-medium text-sky-800 underline-offset-2 hover:underline">{{ __('Политика конфиденциальности') }}</a>
        </p>
    </div>

    <button
        type="button"
        onclick="window.scrollTo({ top: 0, behavior: 'smooth' })"
        class="fm-scroll-top inline-grid place-items-center rounded-full bg-sky-800 text-white shadow-sm"
        style="position: fixed; right: 1rem; bottom: 1rem; z-index: 40; width: 3rem; height: 3rem; touch-action: manipulation"
        title="{{ __('Наверх') }}"
        aria-label="{{ __('Наверх') }}"
    >
        <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M6 15l6-6 6 6" />
        </svg>
    </button>
@endsection
