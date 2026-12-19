@props([
    'target',
    'loading' => null,
])

@php
    $loadingLabel = $loading ?? __('Сохранение…');
@endphp

<button
    type="submit"
    wire:loading.attr="disabled"
    wire:target="{{ $target }}"
    {{ $attributes->class(['inline-flex items-center justify-center gap-2 disabled:cursor-wait disabled:opacity-70']) }}
>
    <span wire:loading.remove wire:target="{{ $target }}" class="inline-flex items-center gap-2">
        {{ $slot }}
    </span>
    <span wire:loading wire:target="{{ $target }}" class="inline-flex items-center gap-2" aria-live="polite">
        <svg class="h-4 w-4 shrink-0 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
            <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v3a5 5 0 0 0-5 5H4z"></path>
        </svg>
        <span>{{ $loadingLabel }}</span>
    </span>
</button>
