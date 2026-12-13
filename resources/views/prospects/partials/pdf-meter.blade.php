@php $filled = min(100, max(0, $percent)); @endphp
<table class="meter"><tr>
    @if ($filled > 0)<td style="width: {{ $filled }}%; background: {{ $colour }};">&nbsp;</td>@endif
    @if ($filled < 100)<td style="width: {{ 100 - $filled }}%; background: #e2e8f0;">&nbsp;</td>@endif
</tr></table>
