<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ __('Greplio HQ Report') }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #111827; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        th, td { border: 1px solid #d1d5db; padding: 7px; }
        th { background: #f3f4f6; }
        caption { text-align: left; font-weight: bold; margin-bottom: 6px; }
    </style>
</head>
<body>
    <h1>{{ __('Greplio HQ Report') }}</h1>
    <p>{{ __('Workspace') }}: {{ $report->tenant?->name ?? __('Workspace') }}</p>
    <p>{{ __('Generated At') }}: {{ now()->toDateTimeString() }}</p>

    @include('greplio.hq-reports.report-tables', ['report' => $report])
</body>
</html>
