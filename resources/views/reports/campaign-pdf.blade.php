<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Rapport de Performance - {{ $campaignName }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm 14mm;
        }

        body {
            margin: 0;
            padding: 0;
            font-family: "DejaVu Sans", Arial, Helvetica, sans-serif;
            color: #333333;
            font-size: 11px;
            line-height: 1.35;
            background-color: #ffffff;
        }

        table {
            border-collapse: collapse;
            width: 100%;
        }

        .header-logos td {
            vertical-align: middle;
            padding-bottom: 12px;
        }

        .banner {
            background-color: #ffee00;
            color: #9c0006;
            font-size: 13.5px;
            font-weight: bold;
            text-align: center;
            padding: 9px 10px;
            letter-spacing: 0.2px;
        }

        .section-spacer {
            height: 14px;
        }

        .section-header {
            background-color: #2d2d2d;
            color: #ffffff;
            font-size: 12.5px;
            font-weight: bold;
            padding: 7px 10px;
        }

        .info-table td {
            padding: 4px 3px;
            font-size: 11.5px;
            vertical-align: top;
        }

        .info-table tr:first-child td {
            padding-top: 10px;
        }

        .info-table tr:last-child td {
            padding-bottom: 10px;
        }

        .info-label {
            width: 175px;
            font-weight: bold;
            color: #222222;
        }

        .kpi-table {
            border: 1px solid #dadce0;
        }

        .kpi-table td {
            border: 1px solid #dadce0;
            background-color: #fbf1f1;
            text-align: center;
            width: 25%;
        }

        .kpi-label {
            padding: 6px 4px;
            font-size: 11px;
            font-weight: bold;
            color: #666666;
        }

        .kpi-value {
            padding: 7px 4px;
            font-size: 14.5px;
            font-weight: bold;
            color: #d0232b;
        }

        .details-table {
            border: 1px solid #dadce0;
            font-size: 10.5px;
        }

        .details-table th,
        .details-table td {
            border: 1px solid #dadce0;
            padding: 6px 5px;
        }

        .details-table th {
            background-color: #ffee00;
            color: #9c0006;
            font-weight: bold;
            text-align: center;
        }

        .details-table td.num {
            text-align: right;
        }

        .details-table td.note {
            background-color: #f8f9fa;
        }

        .details-table tr.row-bold td {
            font-weight: bold;
            color: #222222;
        }

        .details-table tr.row-bold td.note {
            font-weight: normal;
            color: #333333;
        }

        .charts-box {
            border: 1px solid #a6a6a6;
            width: 100%;
        }

        .charts-box td {
            width: 50%;
            vertical-align: top;
            padding: 6px;
        }

        .charts-box td.left-chart {
            border-right: 1px solid #a6a6a6;
        }

        .chart-img {
            width: 100%;
            height: auto;
            display: block;
        }

        .charts-box td.full-chart {
            width: 100%;
        }

        .info-compact td {
            font-size: 10.5px;
            padding: 3px 3px;
        }

        .info-compact tr:first-child td {
            padding-top: 0;
        }

        .info-compact td.info-label {
            width: 105px;
        }

        .info-compact td.info-value {
            width: 165px;
        }

        .info-compact a {
            color: #1f4e9c;
        }

        .page-break {
            page-break-before: always;
        }

        .keep-together {
            page-break-inside: avoid;
        }

        .kpi-table + .kpi-table {
            border-top: 0;
        }

        .kpi-delta {
            display: block;
            font-size: 9px;
            font-weight: normal;
            color: #666666;
            padding-top: 2px;
        }

        .note {
            font-size: 9.5px;
            color: #666666;
            padding: 6px 2px;
        }

        .table-caption {
            font-size: 11px;
            font-weight: bold;
            color: #222222;
            padding: 8px 2px 4px;
        }

        .details-table thead {
            display: table-header-group;
        }

        .details-table tr {
            page-break-inside: avoid;
        }

        .details-table td.wrap {
            word-wrap: break-word;
        }
    </style>
</head>
<body>
    <table class="header-logos">
        <tr>
            <td style="width: 50%; text-align: left;">
                @if($pagesJaunesLogo)
                    <img src="{{ $pagesJaunesLogo }}" alt="Pages Jaunes" style="width: 135px; height: auto;">
                @endif
            </td>
            <td style="width: 50%; text-align: left;">
                @if($emailerLogo)
                    <img src="{{ $emailerLogo }}" alt="eMailer" style="width: 125px; height: auto;">
                @endif
            </td>
        </tr>
    </table>

    <div class="banner">RAPPORT DE PERFORMANCE - CAMPAGNE EMAILING</div>

    <div class="section-spacer"></div>

    <div class="section-header">INFORMATIONS GÉNÉRALES</div>
    <table class="info-table">
        <tr>
            <td class="info-label">Entreprise / Organisme :</td>
            <td>{{ $organization }}</td>
        </tr>
        <tr>
            <td class="info-label">Titre de la Campagne :</td>
            <td>{{ $campaignName }}</td>
        </tr>
        <tr>
            <td class="info-label">Sujet de l'Email :</td>
            <td>{{ $subject }}</td>
        </tr>
        <tr>
            <td class="info-label">Date et Heure d'Envoi :</td>
            <td>{{ $sentAt }}</td>
        </tr>
    </table>
    @if(! empty($extraInfo))
        <table class="info-table info-compact">
            @foreach(array_chunk($extraInfo, 2) as $pair)
                <tr>
                    @foreach($pair as $info)
                        <td class="info-label">{{ $info['label'] }}</td>
                        <td class="info-value">
                            @if(! empty($info['href']))
                                <a href="{{ $info['href'] }}">{{ $info['value'] }}</a>
                            @else
                                {{ $info['value'] }}
                            @endif
                        </td>
                    @endforeach
                    @if(count($pair) === 1)
                        <td class="info-label"></td>
                        <td class="info-value"></td>
                    @endif
                </tr>
            @endforeach
        </table>
    @endif

    <div class="section-spacer" style="height: 6px;"></div>

    <div class="section-header">INDICATEURS CLÉS DE PERFORMANCE (KPI)</div>
    <table class="kpi-table">
        <tr>
            @foreach($kpis as $kpi)
                <td class="kpi-label">{{ $kpi['label'] }}</td>
            @endforeach
        </tr>
        <tr>
            @foreach($kpis as $kpi)
                <td class="kpi-value">{{ $kpi['value'] }}</td>
            @endforeach
        </tr>
    </table>

    <div class="section-spacer" style="height: 18px;"></div>

    <div class="section-header">STATISTIQUES DÉTAILLÉES</div>
    <table class="details-table">
        <thead>
            <tr>
                <th style="width: 27%;">Statut / Métrique</th>
                <th style="width: 15%;">Volume (Emails)</th>
                <th style="width: 14%;">Proportion (%)</th>
                <th style="width: 44%;">Analyse / Remarques</th>
            </tr>
        </thead>
        <tbody>
            @foreach($rows as $row)
                <tr class="{{ $row['bold'] ? 'row-bold' : '' }}">
                    <td>{{ $row['metric'] }}</td>
                    <td class="num">{{ $row['volume'] }}</td>
                    <td class="num">{{ $row['proportion'] }}</td>
                    <td class="note">{{ $row['note'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="section-spacer" style="height: 20px;"></div>

    <table class="charts-box">
        <tr>
            <td class="left-chart">
                <img class="chart-img" src="{{ $barChartSvg }}" alt="Volume d'Emails par Statut">
            </td>
            <td>
                <img class="chart-img" src="{{ $pieChartSvg }}" alt="Répartition des Statuts">
            </td>
        </tr>
    </table>

    @foreach($sections ?? [] as $section)
        @include('reports.pdf._section', ['section' => $section])
    @endforeach
</body>
</html>
