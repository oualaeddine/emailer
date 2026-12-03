<?php

namespace App\Modules\Reporting\Services;

use App\Domain\Enums\BrandingSettingKey;
use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Campaigns\Support\ExternalReferences;
use App\Modules\Settings\Services\SettingsService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Generates the branded PDF performance report for a sent campaign,
 * matching the "Rapport Statistique mailing" email layout.
 */
class CampaignPdfReportService
{
    public function __construct(
        private readonly ReportQueryService $reports,
        private readonly SettingsService $settings,
    ) {}

    public function filename(Campaign $campaign): string
    {
        $slug = Str::slug($campaign->name ?: $campaign->uuid);

        return 'rapport-'.($slug !== '' ? $slug : $campaign->uuid).'.pdf';
    }

    public function render(Campaign $campaign, ?string $organization = null): string
    {
        $data = $this->buildViewData($campaign, $organization);
        $html = view('reports.campaign-pdf', $data)->render();

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * @return array<string, mixed>
     */
    public function buildViewData(Campaign $campaign, ?string $organization = null): array
    {
        $stats = $this->reports->globalStats($campaign);

        $sent = (int) ($stats['sent'] ?? 0);
        $delivered = (int) ($stats['delivered'] ?? 0);
        $opened = (int) ($stats['uniqueViews'] ?? 0);
        $invalid = (int) ($stats['hardBounces'] ?? 0) + (int) ($stats['softBounces'] ?? 0);

        $pct = static fn (int $value, int $total): float => $total > 0 ? round(($value / $total) * 100, 1) : 0.0;
        $fmtInt = static fn (int $value): string => number_format($value, 0, ',', ' ');
        $fmtPct = static fn (float $value): string => number_format($value, 1, ',', ' ').'%';

        $sentPct = $sent > 0 ? 100.0 : 0.0;
        $deliveryPct = $pct($delivered, $sent);
        $openPct = $pct($opened, $sent);
        $invalidPct = $pct($invalid, $sent);

        $tz = $campaign->timezone ?: ReportQueryService::DEFAULT_TIMEZONE;
        $sentAt = $campaign->sent_at !== null
            ? Carbon::instance($campaign->sent_at)->setTimezone($tz)->format('d/m/Y H:i')
            : '—';

        return [
            'pagesJaunesLogo' => $this->logoDataUri('pages-jaunes.png'),
            'emailerLogo' => $this->logoDataUri('emailer.png'),
            'organization' => $this->resolveOrganization($campaign, $organization),
            'campaignName' => $campaign->name ?: '—',
            'subject' => $campaign->subject ?: '—',
            'sentAt' => $sentAt,
            'kpis' => [
                ['label' => 'Total Envoyés', 'value' => $fmtInt($sent)],
                ['label' => 'Taux de Livraison', 'value' => $fmtPct($deliveryPct)],
                ['label' => "Taux d'Ouverture", 'value' => $fmtPct($openPct)],
                ['label' => "Taux d'Invalides / NPAI", 'value' => $fmtPct($invalidPct)],
            ],
            'rows' => [
                [
                    'metric' => 'Total Emails Envoyés',
                    'volume' => $fmtInt($sent),
                    'proportion' => $fmtPct($sentPct),
                    'note' => "Volume total d'emails transmis lors de la campagne",
                    'bold' => true,
                ],
                [
                    'metric' => 'Emails Livrés avec Succès',
                    'volume' => $fmtInt($delivered),
                    'proportion' => $fmtPct($deliveryPct),
                    'note' => 'Emails ayant atteint la boîte de réception des destinataires',
                    'bold' => false,
                ],
                [
                    'metric' => 'Emails Ouverts',
                    'volume' => $fmtInt($opened),
                    'proportion' => $fmtPct($openPct),
                    'note' => "Destinataires ayant ouvert l'email",
                    'bold' => false,
                ],
                [
                    'metric' => 'Emails Invalides / NPAI',
                    'volume' => $fmtInt($invalid),
                    'proportion' => $fmtPct($invalidPct),
                    'note' => 'Adresses erronées, inexistantes ou rebondies',
                    'bold' => false,
                ],
            ],
            'barChartSvg' => $this->svgDataUri($this->buildBarChartSvg($sent, $delivered, $opened, $invalid)),
            'pieChartSvg' => $this->svgDataUri($this->buildPieChartSvg($delivered, $opened, $invalid)),
        ];
    }

    private function resolveOrganization(Campaign $campaign, ?string $override): string
    {
        $trimmed = $override !== null ? trim($override) : '';
        if ($trimmed !== '') {
            return $trimmed;
        }

        $setting = $this->settings->get(BrandingSettingKey::OrganizationName->value);
        if (is_string($setting) && trim($setting) !== '') {
            return trim($setting);
        }

        $sender = app(ExternalReferences::class)->sender($campaign->sender_id);
        if (is_array($sender) && ! empty($sender['name'])) {
            return (string) $sender['name'];
        }

        return 'Pages Jaunes Algérie';
    }

    private function logoDataUri(string $filename): ?string
    {
        $path = resource_path('assets/report/'.$filename);
        if (! is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return $contents === false ? null : 'data:image/png;base64,'.base64_encode($contents);
    }

    private function svgDataUri(string $svg): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    private function buildBarChartSvg(int $sent, int $delivered, int $opened, int $invalid): string
    {
        $values = [$sent, $delivered, $opened, $invalid];
        $maxVal = max($values);
        [$niceMax, $step] = $this->niceScale($maxVal);

        $plotLeft = 62;
        $plotRight = 310;
        $plotTop = 34;
        $plotBottom = 192;
        $plotWidth = $plotRight - $plotLeft;
        $plotHeight = $plotBottom - $plotTop;

        $gridlines = '';
        for ($tick = 0; $tick <= $niceMax; $tick += $step) {
            $y = $plotBottom - ($niceMax > 0 ? ($tick / $niceMax) * $plotHeight : 0);
            $label = htmlspecialchars(number_format($tick, 0, ',', ' '), ENT_XML1, 'UTF-8');
            $yStr = number_format($y, 2, '.', '');
            $yText = number_format($y + 3, 2, '.', '');
            $gridlines .= "<line x1=\"{$plotLeft}\" y1=\"{$yStr}\" x2=\"{$plotRight}\" y2=\"{$yStr}\" stroke=\"#868686\" stroke-width=\"0.7\" />";
            $gridlines .= "<text x=\"".($plotLeft - 6)."\" y=\"{$yText}\" text-anchor=\"end\" font-family=\"DejaVu Sans, Arial, sans-serif\" font-size=\"8.5\" fill=\"#222222\">{$label}</text>";
        }

        $barsMeta = [
            ['value' => $sent, 'lines' => ['Total Emails', 'Envoyés']],
            ['value' => $delivered, 'lines' => ['Emails Livrés', 'avec Succès']],
            ['value' => $opened, 'lines' => ['Emails Ouverts']],
            ['value' => $invalid, 'lines' => ['Emails Invalides', '/ NPAI']],
        ];

        $slotWidth = $plotWidth / 4;
        $barWidth = 30;
        $barsSvg = '';

        foreach ($barsMeta as $i => $meta) {
            $cx = $plotLeft + ($i + 0.5) * $slotWidth;
            $x = $cx - ($barWidth / 2);
            $h = $niceMax > 0 ? ($meta['value'] / $niceMax) * $plotHeight : 0.0;
            $y = $plotBottom - $h;

            if ($h > 0) {
                $xStr = number_format($x, 2, '.', '');
                $yStr = number_format($y, 2, '.', '');
                $hStr = number_format($h, 2, '.', '');
                $sxStr = number_format($x + 2, 2, '.', '');
                $syStr = number_format($y + 2, 2, '.', '');
                $barsSvg .= "<rect x=\"{$sxStr}\" y=\"{$syStr}\" width=\"{$barWidth}\" height=\"{$hStr}\" fill=\"#D0D7DE\" />";
                $barsSvg .= "<rect x=\"{$xStr}\" y=\"{$yStr}\" width=\"{$barWidth}\" height=\"{$hStr}\" fill=\"#4F81BD\" />";
            }

            $cxStr = number_format($cx, 2, '.', '');
            foreach ($meta['lines'] as $lineIdx => $lineText) {
                $ly = $plotBottom + 13 + ($lineIdx * 10);
                $escaped = htmlspecialchars($lineText, ENT_XML1, 'UTF-8');
                $barsSvg .= "<text x=\"{$cxStr}\" y=\"{$ly}\" text-anchor=\"middle\" font-family=\"DejaVu Sans, Arial, sans-serif\" font-size=\"7.5\" fill=\"#222222\">{$escaped}</text>";
            }
        }

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="320" height="245" viewBox="0 0 320 245">
    <rect width="320" height="245" fill="#ffffff" />
    <text x="165" y="18" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="12" font-weight="bold" fill="#111111">Volume d'Emails par Statut</text>
    <text x="13" y="114" text-anchor="middle" transform="rotate(-90 13 114)" font-family="DejaVu Sans, Arial, sans-serif" font-size="9" font-weight="bold" fill="#111111">Nombre d'emails</text>
    {$gridlines}
    <line x1="{$plotLeft}" y1="{$plotTop}" x2="{$plotLeft}" y2="{$plotBottom}" stroke="#868686" stroke-width="0.9" />
    {$barsSvg}
    <text x="186" y="236" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="9" font-weight="bold" fill="#111111">Statut</text>
</svg>
SVG;
    }

    private function buildPieChartSvg(int $delivered, int $opened, int $invalid): string
    {
        $slices = [
            ['label' => 'Emails Livrés avec Succès', 'value' => $delivered, 'color' => '#4F81BD'],
            ['label' => 'Emails Ouverts', 'value' => $opened, 'color' => '#C0504D'],
            ['label' => 'Emails Invalides / NPAI', 'value' => $invalid, 'color' => '#9BBB59'],
        ];

        $total = $delivered + $opened + $invalid;
        $cx = 94.0;
        $cy = 132.0;
        $r = 72.0;
        $pieSvg = '';

        if ($total <= 0) {
            $pieSvg .= "<circle cx=\"{$cx}\" cy=\"{$cy}\" r=\"{$r}\" fill=\"#E5E7EB\" />";
        } else {
            $nonZero = array_values(array_filter($slices, static fn (array $s): bool => $s['value'] > 0));
            if (count($nonZero) === 1) {
                $pieSvg .= "<circle cx=\"{$cx}\" cy=\"{$cy}\" r=\"{$r}\" fill=\"{$nonZero[0]['color']}\" />";
            } else {
                $angle = -M_PI / 2;
                foreach ($slices as $slice) {
                    if ($slice['value'] <= 0) {
                        continue;
                    }
                    $sweep = ($slice['value'] / $total) * 2 * M_PI;
                    $endAngle = $angle + $sweep;

                    $x1 = $cx + $r * cos($angle);
                    $y1 = $cy + $r * sin($angle);
                    $x2 = $cx + $r * cos($endAngle);
                    $y2 = $cy + $r * sin($endAngle);
                    $largeArc = $sweep > M_PI ? 1 : 0;

                    $d = sprintf(
                        'M %.2f %.2f L %.2f %.2f A %.2f %.2f 0 %d 1 %.2f %.2f Z',
                        $cx,
                        $cy,
                        $x1,
                        $y1,
                        $r,
                        $r,
                        $largeArc,
                        $x2,
                        $y2
                    );
                    $pieSvg .= "<path d=\"{$d}\" fill=\"{$slice['color']}\" />";
                    $angle = $endAngle;
                }
            }
        }

        $legendSvg = '';
        foreach ($slices as $idx => $slice) {
            $ly = 108 + ($idx * 20);
            $label = htmlspecialchars($slice['label'], ENT_XML1, 'UTF-8');
            $legendSvg .= "<rect x=\"182\" y=\"{$ly}\" width=\"8\" height=\"8\" fill=\"{$slice['color']}\" />";
            $legendSvg .= "<text x=\"195\" y=\"".($ly + 7)."\" font-family=\"DejaVu Sans, Arial, sans-serif\" font-size=\"8.5\" fill=\"#222222\">{$label}</text>";
        }

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="320" height="245" viewBox="0 0 320 245">
    <rect width="320" height="245" fill="#ffffff" />
    <text x="160" y="18" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="12" font-weight="bold" fill="#111111">Répartition des Statuts</text>
    {$pieSvg}
    {$legendSvg}
</svg>
SVG;
    }

    /**
     * @return array{0: int, 1: int} [niceMax, step]
     */
    private function niceScale(int $maxValue): array
    {
        if ($maxValue <= 0) {
            return [10, 2];
        }

        $rawStep = $maxValue / 6;
        $magnitude = (int) pow(10, floor(log10($rawStep)));
        $residual = $rawStep / max(1, $magnitude);

        $niceResidual = match (true) {
            $residual <= 1.0 => 1,
            $residual <= 2.0 => 2,
            $residual <= 5.0 => 5,
            default => 10,
        };

        $step = max(1, $niceResidual * $magnitude);
        $niceMax = (int) (ceil($maxValue / $step) * $step);

        if ($niceMax < $maxValue + ($step * 0.05)) {
            $niceMax += $step;
        }

        return [$niceMax, $step];
    }
}
