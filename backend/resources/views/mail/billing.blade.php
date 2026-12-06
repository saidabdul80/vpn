<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>{{ $title }}</title></head>
<body style="margin:0;background:#f1f5f9;font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;color:#0f172a">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:24px 12px">
<tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#fff;border-radius:12px;padding:28px">
    <tr><td style="font-size:18px;font-weight:600;padding-bottom:16px">Ashlab VPN</td></tr>
    <tr><td style="font-size:20px;font-weight:600;padding-bottom:12px">{{ $title }}</td></tr>
    @foreach ($lines as $line)
        <tr><td style="font-size:15px;line-height:1.55;padding-bottom:12px;color:#334155">{{ $line }}</td></tr>
    @endforeach
    @if ($code)
        <tr><td style="padding:8px 0 18px">
            <div style="font-family:ui-monospace,Menlo,Consolas,monospace;font-size:20px;letter-spacing:.08em;text-align:center;background:#f1f5f9;border-radius:8px;padding:14px">{{ $code }}</div>
        </td></tr>
    @endif
    @if ($action)
        <tr><td style="padding:4px 0 18px"><a href="{{ $action['url'] }}" style="display:inline-block;background:#1f57cf;color:#fff;text-decoration:none;font-weight:600;padding:11px 18px;border-radius:8px">{{ $action['label'] }}</a></td></tr>
    @endif
    <tr><td style="font-size:12px;color:#64748b;border-top:1px solid #e2e8f0;padding-top:14px">
        {{ $businessName }}@if ($supportEmail) · Questions? {{ $supportEmail }}@endif<br>
        Ashlab VPN keeps no record of the sites you visit.
    </td></tr>
</table>
</td></tr>
</table>
</body>
</html>
