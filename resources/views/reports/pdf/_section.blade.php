{{-- One part of the full report (a tab of the web report), on a new page. --}}
<div class="page-break"></div>
<div class="banner">{{ $section['title'] }}</div>

@php $pendingHeader = null; @endphp
@foreach($section['blocks'] as $block)
    @if($block['type'] === 'header')
        @php $pendingHeader = $block; @endphp
        @continue
    @endif

    {{-- A title stays on the page of its first block. Tables may span pages: their header row repeats instead. --}}
    <div class="{{ $block['type'] === 'table' ? '' : 'keep-together' }}">
        @if($pendingHeader)
            <div class="section-spacer"></div>
            <div class="section-header">{{ $pendingHeader['text'] }}</div>
            @php $pendingHeader = null; @endphp
        @endif

        @switch($block['type'])
            @case('kpis')
                @include('reports.pdf._kpi-rows', ['rows' => $block['rows']])
                @break
            @case('table')
                @include('reports.pdf._table', ['table' => $block])
                @break
            @case('charts')
                @include('reports.pdf._charts', ['charts' => $block])
                @break
            @case('info')
                <table class="info-table">
                    @foreach($block['rows'] as $info)
                        <tr>
                            <td class="info-label">{{ $info['label'] }}</td>
                            <td>{{ $info['value'] }}</td>
                        </tr>
                    @endforeach
                </table>
                @break
            @case('note')
                <div class="note">{{ $block['text'] }}</div>
                @break
        @endswitch
    </div>
@endforeach
