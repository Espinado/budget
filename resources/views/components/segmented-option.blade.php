@props(['active' => false])

<button
    type="button"
    {{ $attributes->class([
        'inline-flex min-h-12 items-center justify-center gap-1.5 rounded-2xl px-3 py-3 text-center text-base font-medium',
        'bg-sky-800 text-white ring-2 ring-sky-950' => $active,
        'bg-white text-stone-700 ring-1 ring-stone-300' => ! $active,
    ]) }}
    aria-pressed="{{ $active ? 'true' : 'false' }}"
    aria-selected="{{ $active ? 'true' : 'false' }}"
>
    @if ($active)
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-7.2 7.2a1 1 0 0 1-1.4 0L3.3 9.1a1 1 0 1 1 1.4-1.4l3.1 3.1 6.5-6.5a1 1 0 0 1 1.4 0Z" clip-rule="evenodd" />
        </svg>
    @endif
    <span>{{ $slot }}</span>
</button>
