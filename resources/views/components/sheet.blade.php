@props(['labelledby' => null])

<div
    {{ $attributes->class('fm-sheet') }}
    role="dialog"
    aria-modal="true"
    @if ($labelledby) aria-labelledby="{{ $labelledby }}" @endif
>
    <div class="fm-sheet-handle" aria-hidden="true"></div>
    {{ $slot }}
</div>
