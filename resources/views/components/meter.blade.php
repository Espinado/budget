@props(['percent' => 0, 'done' => false])

<div {{ $attributes->class(['budget-meter', 'budget-meter-done' => $done]) }} aria-hidden="true">
    <span style="width: {{ $percent }}%"></span>
</div>
