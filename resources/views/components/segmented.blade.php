@props(['label', 'columns' => 2, 'wrap' => false])

<div {{ $attributes->class('space-y-1') }}>
    <p class="text-sm font-medium text-stone-600">{{ $label }}</p>
    <div
        role="group"
        aria-label="{{ $label }}"
        @class([
            'flex flex-wrap gap-2' => $wrap,
            'grid grid-cols-2 gap-2' => ! $wrap && (int) $columns === 2,
            'grid grid-cols-3 gap-2' => ! $wrap && (int) $columns === 3,
        ])
    >
        {{ $slot }}
    </div>
</div>
