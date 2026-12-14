{{-- One full-width chart, or two side by side, in the summary page's grey frame. --}}
<table class="charts-box">
    <tr>
        @if($charts['full'])
            <td class="full-chart">
                <img class="chart-img" src="{{ $charts['left'] }}" alt="">
            </td>
        @else
            <td class="{{ $charts['right'] ? 'left-chart' : '' }}">
                <img class="chart-img" src="{{ $charts['left'] }}" alt="">
            </td>
            <td>
                @if($charts['right'])
                    <img class="chart-img" src="{{ $charts['right'] }}" alt="">
                @endif
            </td>
        @endif
    </tr>
</table>
