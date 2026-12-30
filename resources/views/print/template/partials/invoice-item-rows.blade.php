@forelse ($lines as $row)
    <tr>
        <td class="inv-center">{{ $row['sr'] ?? '' }}</td>
        <td>
            {{ $row['lr_number'] ?? ($row['gr_memo'] ?? '—') }}
            @if (! empty($row['client_reference_number']))
                <span class="inv-sub">Reference Number: {{ $row['client_reference_number'] }}</span>
            @endif
            @if (! empty($row['memo_number']))
                <span class="inv-sub">Memo: {{ $row['memo_number'] }}</span>
            @endif
            @if (! empty($row['lc_number']))
                <span class="inv-sub">LC No: {{ $row['lc_number'] }}</span>
            @endif
            @if (! empty($row['lc_date']))
                <span class="inv-sub">LC Date: {{ $row['lc_date'] }}</span>
            @endif
        </td>
        <td class="inv-nowrap">{{ $row['date'] ?? '—' }}</td>
        <td class="inv-nowrap">{{ $row['truck_no'] ?? '—' }}</td>
        <td class="inv-wrap">{{ $row['destination'] ?? '—' }}</td>
        <td class="inv-wrap">{{ $row['party_inv'] ?? '—' }}</td>
        <td class="inv-money">{{ $row['wt_pkgs'] ?? '—' }}</td>
        <td class="inv-money">{{ $showMoney ? ($row['freight'] ?? '—') : '—' }}</td>
        <td class="inv-money">{{ $showMoney ? ($row['charges'] ?? '—') : '—' }}</td>
        <td class="inv-money">{{ $showMoney ? ($row['shrt_dmg'] ?? '—') : '—' }}</td>
        <td class="inv-money inv-strong">{{ $showMoney ? ($row['amount'] ?? '—') : '—' }}</td>
    </tr>
@empty
    <tr>
        <td class="inv-center">1</td>
        <td>LR-2026-0042</td>
        <td class="inv-nowrap">09-12-2026</td>
        <td class="inv-nowrap">MH12AB4567</td>
        <td>Pune</td>
        <td>—</td>
        <td class="inv-money">10 MT</td>
        <td class="inv-money">{{ $sampleMoney }}</td>
        <td class="inv-money">{{ $sampleZero }}</td>
        <td class="inv-money">{{ $sampleZero }}</td>
        <td class="inv-money inv-strong">{{ $sampleMoney }}</td>
    </tr>
@endforelse
