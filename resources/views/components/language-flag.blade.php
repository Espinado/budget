@props(['locale'])

@if ($locale === 'lv')
    <svg {{ $attributes->class('fm-flag') }} viewBox="0 0 24 16" width="24" height="16" aria-hidden="true" data-flag="lv" focusable="false">
        <rect width="24" height="16" fill="#9E3039"></rect>
        <rect y="6.4" width="24" height="3.2" fill="#FFFFFF"></rect>
    </svg>
@elseif ($locale === 'ru')
    <svg {{ $attributes->class('fm-flag') }} viewBox="0 0 24 16" width="24" height="16" aria-hidden="true" data-flag="ru" focusable="false">
        <rect width="24" height="16" fill="#FFFFFF"></rect>
        <rect y="5.333" width="24" height="5.333" fill="#0039A6"></rect>
        <rect y="10.667" width="24" height="5.333" fill="#D52B1E"></rect>
    </svg>
@endif
