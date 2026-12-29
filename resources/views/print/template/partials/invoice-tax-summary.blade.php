<table class="inv-summary">
    @if ($summaryRows !== [])
        @foreach ($summaryRows as $summary)
            <tr>
                <td style="{{ ! empty($summary['bold']) ? 'font-weight:700;' : '' }}">{{ $summary['label'] ?? '' }}</td>
                <td class="inv-money" style="{{ ! empty($summary['bold']) ? 'font-weight:700;' : '' }}">{{ $showMoney ? ($summary['value'] ?? '') : '—' }}</td>
            </tr>
        @endforeach
    @else
        <tr><td>Taxable Value</td><td class="inv-money">{{ $sampleMoney }}</td></tr>
        <tr><td>Total GST</td><td class="inv-money">{{ $sampleZero }}</td></tr>
        <tr><td style="font-weight:700;">Grand Total</td><td class="inv-money" style="font-weight:700;">{{ $sampleMoney }}</td></tr>
        <tr><td>Received / Customer TDS</td><td class="inv-money">{{ $sampleZero }} / {{ $sampleZero }}</td></tr>
        <tr><td style="font-weight:700;">Balance Due</td><td class="inv-money" style="font-weight:700;">{{ $sampleMoney }}</td></tr>
    @endif
</table>
