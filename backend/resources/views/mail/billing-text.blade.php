{{ $title }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
@if ($code)
Your access code: {{ $code }}

@endif
@if ($action)
{{ $action['label'] }}: {{ $action['url'] }}

@endif
--
{{ $businessName }}@if ($supportEmail) · {{ $supportEmail }}@endif
