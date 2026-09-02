<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;color:#111827;line-height:1.5">
    <h2 style="margin:0 0 12px">{{ $title }}</h2>
    <p style="margin:0 0 16px">{{ $message }}</p>

    @if ($actionUrl)
        <p style="margin:0 0 16px">
            <a href="{{ $actionUrl }}" style="display:inline-block;background:#0284c7;color:#ffffff;padding:10px 18px;border-radius:6px;text-decoration:none">Open Greplio</a>
        </p>
    @endif
    <p style="margin:0;color:#6b7280;font-size:13px">— Greplio</p>
</div>
