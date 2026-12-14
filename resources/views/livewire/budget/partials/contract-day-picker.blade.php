<label for="contract-part-date-{{ $index }}" class="block">
    <span class="text-base text-stone-600">{{ __('Дата') }}</span>
    <x-date-input id="contract-part-date-{{ $index }}" wire:model="contractParts.{{ $index }}.date" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide" />
</label>
