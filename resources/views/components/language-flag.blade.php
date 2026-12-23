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
@elseif ($locale === 'en')
    <svg {{ $attributes->class('fm-flag') }} viewBox="0 0 60 40" width="24" height="16" aria-hidden="true" data-flag="en" focusable="false">
        <rect width="60" height="40" fill="#012169"></rect>
        <path d="M0 0 L60 40 M60 0 L0 40" stroke="#FFFFFF" stroke-width="8"></path>
        <path d="M0 0 L60 40 M60 0 L0 40" stroke="#C8102E" stroke-width="3.2"></path>
        <path d="M30 0 V40 M0 20 H60" stroke="#FFFFFF" stroke-width="13.2"></path>
        <path d="M30 0 V40 M0 20 H60" stroke="#C8102E" stroke-width="8"></path>
    </svg>
@endif
