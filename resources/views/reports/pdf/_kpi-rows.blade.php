{{-- Rows of 4 KPI cells, same look as the summary page; `sub` is the small grey line (gap to average, share). --}}
@foreach($rows as $row)
    <table class="kpi-table">
        <tr>
            @foreach($row as $kpi)
                <td class="kpi-label">{{ $kpi['label'] }}</td>
            @endforeach
        </tr>
        <tr>
            @foreach($row as $kpi)
                <td class="kpi-value">
                    {{ $kpi['value'] }}
                    @if(! empty($kpi['sub']))
                        <span class="kpi-delta">{{ $kpi['sub'] }}</span>
                    @endif
                </td>
            @endforeach
        </tr>
    </table>
@endforeach
