{{-- Data table with the summary page's yellow header row; `numeric` lists the right-aligned columns. --}}
@if(! empty($table['caption']))
    <div class="table-caption">{{ $table['caption'] }}</div>
@endif
<table class="details-table">
    <thead>
        <tr>
            @foreach($table['headers'] as $i => $header)
                <th @if(! empty($table['widths'][$i])) style="width: {{ $table['widths'][$i] }}%;" @endif>{{ $header }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach($table['rows'] as $row)
            <tr>
                @foreach($row as $i => $cell)
                    <td class="{{ in_array($i, $table['numeric'], true) ? 'num' : 'wrap' }}">{{ $cell }}</td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
@if(! empty($table['footnote']))
    <div class="note">{{ $table['footnote'] }}</div>
@endif
