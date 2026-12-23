{{ __('Почта') }}: {{ $senderEmail }}
@if ($topic !== '')
{{ __('Тема') }}: {{ $topic }}
@endif

{{ $text }}
