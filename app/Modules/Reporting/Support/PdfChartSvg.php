<?php

namespace App\Modules\Reporting\Support;

/**
 * Static SVG charts for the PDF campaign report (dompdf has no JavaScript).
 *
 * Every chart shares the look of the original report: DejaVu Sans, #868686 gridlines,
 * #4F81BD bars with a #D0D7DE drop shadow and the Office palette for series.
 * The default canvas is 320×245 (half of a `.charts-box`); pass 640 for full width.
 */
class PdfChartSvg
{
    /** Series colours, in order. */
    public const PALETTE = ['#4F81BD', '#C0504D', '#9BBB59', '#8064A2', '#4BACC6', '#F79646'];

    public const BAR = '#4F81BD';

    public const HEIGHT = 245;

    private const FONT = 'DejaVu Sans, Arial, sans-serif';

    /**
     * Vertical bars.
     *
     * @param  list<array{value: int, lines: list<string>, color?: string}>  $bars
     */
    public static function bar(array $bars, string $title, string $xLabel, string $yLabel, int $width = 320): string
    {
        $values = array_map(static fn (array $b): int => max(0, (int) $b['value']), $bars);
        [$niceMax, $step] = self::niceScale($values === [] ? 0 : max($values));

        $plotLeft = 62;
        $plotRight = $width - 10;
        $plotTop = 34;
        $plotBottom = 192;
        $plotWidth = $plotRight - $plotLeft;
        $plotHeight = $plotBottom - $plotTop;

        $svg = self::yGrid($niceMax, $step, $plotLeft, $plotRight, $plotTop, $plotBottom);

        $count = max(1, count($bars));
        $slotWidth = $plotWidth / $count;
        $barWidth = min(30.0, $slotWidth * 0.65);
        $labelSize = $count > 12 ? 7 : 7.5;

        foreach (array_values($bars) as $i => $bar) {
            $value = max(0, (int) $bar['value']);
            $cx = $plotLeft + ($i + 0.5) * $slotWidth;
            $x = $cx - ($barWidth / 2);
            $h = $niceMax > 0 ? ($value / $niceMax) * $plotHeight : 0.0;
            $y = $plotBottom - $h;

            if ($h > 0) {
                $color = $bar['color'] ?? self::BAR;
                $svg .= sprintf('<rect x="%s" y="%s" width="%s" height="%s" fill="#D0D7DE" />', self::n($x + 2), self::n($y + 2), self::n($barWidth), self::n($h));
                $svg .= sprintf('<rect x="%s" y="%s" width="%s" height="%s" fill="%s" />', self::n($x), self::n($y), self::n($barWidth), self::n($h), $color);
            }

            foreach ($bar['lines'] as $lineIdx => $line) {
                $ly = $plotBottom + 13 + ($lineIdx * 10);
                $svg .= self::text($cx, $ly, $line, $labelSize, 'middle');
            }
        }

        $titleX = self::n($width / 2 + 5);
        $xLabelX = self::n(($plotLeft + $plotRight) / 2);
        $height = self::HEIGHT;
        $title = self::esc($title);
        $xLabel = self::esc($xLabel);
        $yLabel = self::esc($yLabel);

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="{$width}" height="{$height}" viewBox="0 0 {$width} {$height}">
    <rect width="{$width}" height="{$height}" fill="#ffffff" />
    <text x="{$titleX}" y="18" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="12" font-weight="bold" fill="#111111">{$title}</text>
    <text x="13" y="114" text-anchor="middle" transform="rotate(-90 13 114)" font-family="DejaVu Sans, Arial, sans-serif" font-size="9" font-weight="bold" fill="#111111">{$yLabel}</text>
    {$svg}
    <line x1="{$plotLeft}" y1="{$plotTop}" x2="{$plotLeft}" y2="{$plotBottom}" stroke="#868686" stroke-width="0.9" />
    <text x="{$xLabelX}" y="236" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="9" font-weight="bold" fill="#111111">{$xLabel}</text>
</svg>
SVG;
    }

    /**
     * Pie with a legend on the right. Zero slices are skipped in the pie but kept in the legend.
     *
     * @param  list<array{label: string, value: int, color: string}>  $slices
     */
    public static function pie(array $slices, string $title): string
    {
        $total = array_sum(array_map(static fn (array $s): int => max(0, (int) $s['value']), $slices));
        $cx = 94.0;
        $cy = 132.0;
        $r = 72.0;
        $pie = '';

        $nonZero = array_values(array_filter($slices, static fn (array $s): bool => (int) $s['value'] > 0));
        if ($total <= 0) {
            $pie .= "<circle cx=\"{$cx}\" cy=\"{$cy}\" r=\"{$r}\" fill=\"#E5E7EB\" />";
        } elseif (count($nonZero) === 1) {
            $pie .= "<circle cx=\"{$cx}\" cy=\"{$cy}\" r=\"{$r}\" fill=\"{$nonZero[0]['color']}\" />";
        } else {
            $angle = -M_PI / 2;
            foreach ($nonZero as $slice) {
                $sweep = ((int) $slice['value'] / $total) * 2 * M_PI;
                $end = $angle + $sweep;
                $d = sprintf(
                    'M %.2f %.2f L %.2f %.2f A %.2f %.2f 0 %d 1 %.2f %.2f Z',
                    $cx, $cy, $cx + $r * cos($angle), $cy + $r * sin($angle),
                    $r, $r, $sweep > M_PI ? 1 : 0, $cx + $r * cos($end), $cy + $r * sin($end),
                );
                $pie .= "<path d=\"{$d}\" fill=\"{$slice['color']}\" />";
                $angle = $end;
            }
        }

        $legend = '';
        $first = 132 - (count($slices) * 10) + 6;
        foreach (array_values($slices) as $idx => $slice) {
            $ly = $first + ($idx * 20);
            $legend .= "<rect x=\"182\" y=\"{$ly}\" width=\"8\" height=\"8\" fill=\"{$slice['color']}\" />";
            $legend .= self::text(195, $ly + 7, self::truncate($slice['label'], 24), 8.5);
        }

        $title = self::esc($title);

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="320" height="245" viewBox="0 0 320 245">
    <rect width="320" height="245" fill="#ffffff" />
    <text x="160" y="18" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="12" font-weight="bold" fill="#111111">{$title}</text>
    {$pie}
    {$legend}
</svg>
SVG;
    }

    /**
     * Lines over time, with a horizontal legend under the plot.
     *
     * @param  list<array{label: string, color: string, values: list<int>}>  $series
     * @param  list<string>  $xLabels
     */
    public static function line(array $series, array $xLabels, string $title, string $yLabel, int $width = 640): string
    {
        $all = [];
        foreach ($series as $s) {
            foreach ($s['values'] as $v) {
                $all[] = max(0, (int) $v);
            }
        }
        [$niceMax, $step] = self::niceScale($all === [] ? 0 : max($all));

        $plotLeft = 62;
        $plotRight = $width - 14;
        $plotTop = 34;
        $plotBottom = 180;
        $plotWidth = $plotRight - $plotLeft;
        $plotHeight = $plotBottom - $plotTop;
        $count = count($xLabels);

        $svg = self::yGrid($niceMax, $step, $plotLeft, $plotRight, $plotTop, $plotBottom);
        $svg .= "<line x1=\"{$plotLeft}\" y1=\"{$plotBottom}\" x2=\"{$plotRight}\" y2=\"{$plotBottom}\" stroke=\"#868686\" stroke-width=\"0.9\" />";

        $xAt = static fn (int $i): float => $count <= 1
            ? $plotLeft + $plotWidth / 2
            : $plotLeft + ($i / ($count - 1)) * $plotWidth;
        $yAt = static fn (int $v): float => $plotBottom - ($niceMax > 0 ? (max(0, $v) / $niceMax) * $plotHeight : 0);

        // At most ~10 x labels, never closer than one label width; the last one only when it fits.
        $every = max(1, (int) ceil($count / 10));
        $minGap = 52.0;
        $lastX = null;
        foreach (array_values($xLabels) as $i => $label) {
            $x = $xAt($i);
            $wanted = $i % $every === 0 || $i === $count - 1;
            if ($wanted && ($lastX === null || $x - $lastX >= $minGap)) {
                $svg .= self::text($x, $plotBottom + 13, $label, 7, 'middle');
                $lastX = $x;
            }
        }

        foreach ($series as $s) {
            $points = [];
            foreach (array_values($s['values']) as $i => $v) {
                $points[] = self::n($xAt($i)).','.self::n($yAt((int) $v));
            }
            if (count($points) > 1) {
                $svg .= sprintf('<polyline points="%s" fill="none" stroke="%s" stroke-width="1.6" />', implode(' ', $points), $s['color']);
            }
            if (count($points) <= 48) {
                foreach ($points as $point) {
                    [$px, $py] = explode(',', $point);
                    $svg .= "<circle cx=\"{$px}\" cy=\"{$py}\" r=\"1.8\" fill=\"{$s['color']}\" />";
                }
            }
        }

        // Legend, centred under the axis labels.
        $itemWidth = 150;
        $legendX = ($width - count($series) * $itemWidth) / 2;
        foreach (array_values($series) as $idx => $s) {
            $lx = $legendX + $idx * $itemWidth;
            $svg .= sprintf('<rect x="%s" y="222" width="8" height="8" fill="%s" />', self::n($lx), $s['color']);
            $svg .= self::text($lx + 13, 229, $s['label'], 8.5);
        }

        $titleX = self::n($width / 2 + 5);
        $height = self::HEIGHT;
        $title = self::esc($title);
        $yLabel = self::esc($yLabel);

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="{$width}" height="{$height}" viewBox="0 0 {$width} {$height}">
    <rect width="{$width}" height="{$height}" fill="#ffffff" />
    <text x="{$titleX}" y="18" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="12" font-weight="bold" fill="#111111">{$title}</text>
    <text x="13" y="107" text-anchor="middle" transform="rotate(-90 13 107)" font-family="DejaVu Sans, Arial, sans-serif" font-size="9" font-weight="bold" fill="#111111">{$yLabel}</text>
    {$svg}
    <line x1="{$plotLeft}" y1="{$plotTop}" x2="{$plotLeft}" y2="{$plotBottom}" stroke="#868686" stroke-width="0.9" />
</svg>
SVG;
    }

    /**
     * Horizontal bars (ranking), label on the left and value after the bar.
     *
     * @param  list<array{label: string, value: int}>  $bars
     */
    public static function hbar(array $bars, string $title, int $width = 320): string
    {
        $bars = array_values($bars);
        $max = $bars === [] ? 0 : max(array_map(static fn (array $b): int => max(0, (int) $b['value']), $bars));

        $labelRight = 148;
        $barLeft = 154;
        $barMaxWidth = $width - $barLeft - 44;
        $top = 36;
        $rowHeight = $bars === [] ? 22 : min(22.0, (self::HEIGHT - $top - 10) / count($bars));
        $barHeight = min(12.0, $rowHeight * 0.6);

        $svg = '';
        foreach ($bars as $i => $bar) {
            $value = max(0, (int) $bar['value']);
            $y = $top + $i * $rowHeight;
            $w = $max > 0 ? ($value / $max) * $barMaxWidth : 0.0;
            $textY = $y + $barHeight - 2;

            $svg .= self::text($labelRight, $textY, self::truncate($bar['label'], 30), 7, 'end');
            if ($w > 0) {
                $svg .= sprintf('<rect x="%s" y="%s" width="%s" height="%s" fill="#D0D7DE" />', self::n($barLeft + 2), self::n($y + 2), self::n($w), self::n($barHeight));
                $svg .= sprintf('<rect x="%s" y="%s" width="%s" height="%s" fill="%s" />', self::n($barLeft), self::n($y), self::n($w), self::n($barHeight), self::BAR);
            }
            $svg .= self::text($barLeft + $w + 5, $textY, self::int($value), 7.5);
        }

        if ($bars === []) {
            $svg .= self::text($width / 2, 130, 'Aucune donnée', 9, 'middle');
        }

        $titleX = self::n($width / 2);
        $height = self::HEIGHT;
        $title = self::esc($title);
        $axisBottom = self::n($top + count($bars) * $rowHeight);

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="{$width}" height="{$height}" viewBox="0 0 {$width} {$height}">
    <rect width="{$width}" height="{$height}" fill="#ffffff" />
    <text x="{$titleX}" y="18" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="12" font-weight="bold" fill="#111111">{$title}</text>
    <line x1="{$barLeft}" y1="{$top}" x2="{$barLeft}" y2="{$axisBottom}" stroke="#868686" stroke-width="0.9" />
    {$svg}
</svg>
SVG;
    }

    /**
     * Round axis maximum and step for about 6 gridlines.
     *
     * @return array{0: int, 1: int} [niceMax, step]
     */
    public static function niceScale(int $maxValue): array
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

    public static function dataUri(string $svg): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    private static function yGrid(int $niceMax, int $step, int $left, int $right, int $top, int $bottom): string
    {
        $height = $bottom - $top;
        $out = '';
        for ($tick = 0; $tick <= $niceMax; $tick += $step) {
            $y = $bottom - ($niceMax > 0 ? ($tick / $niceMax) * $height : 0);
            $out .= sprintf('<line x1="%d" y1="%s" x2="%d" y2="%s" stroke="#868686" stroke-width="0.7" />', $left, self::n($y), $right, self::n($y));
            $out .= self::text($left - 6, $y + 3, self::int($tick), 8.5, 'end');
        }

        return $out;
    }

    private static function text(float $x, float $y, string $text, float $size, string $anchor = 'start'): string
    {
        return sprintf(
            '<text x="%s" y="%s" text-anchor="%s" font-family="%s" font-size="%s" fill="#222222">%s</text>',
            self::n($x), self::n($y), $anchor, self::FONT, $size, self::esc($text),
        );
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function truncate(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1).'…' : $text;
    }

    private static function int(int $value): string
    {
        return number_format($value, 0, ',', ' ');
    }

    private static function n(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
