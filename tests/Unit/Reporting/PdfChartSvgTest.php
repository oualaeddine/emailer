<?php

namespace Tests\Unit\Reporting;

use App\Modules\Reporting\Support\PdfChartSvg;
use PHPUnit\Framework\TestCase;

class PdfChartSvgTest extends TestCase
{
    private function assertValidSvg(string $svg): \SimpleXMLElement
    {
        $xml = simplexml_load_string($svg);
        $this->assertNotFalse($xml, 'The chart must be well-formed XML.');
        $this->assertSame('svg', $xml->getName());

        return $xml;
    }

    public function test_bar_chart_is_valid_and_escapes_labels(): void
    {
        $svg = PdfChartSvg::bar([
            ['value' => 10, 'lines' => ['<Hard> & co']],
            ['value' => 0, 'lines' => ['Soft']],
        ], 'Rebonds "par" type', 'Type', 'Rebonds');

        $this->assertValidSvg($svg);
        $this->assertStringContainsString('&lt;Hard&gt; &amp; co', $svg);
    }

    public function test_full_width_bar_chart_has_one_bar_per_value(): void
    {
        $bars = array_map(static fn (int $h): array => ['value' => $h + 1, 'lines' => [$h.'h']], range(0, 23));
        $xml = $this->assertValidSvg(PdfChartSvg::bar($bars, 'Heures', 'Heure', 'Ouvertures', 640));

        $this->assertSame('640', (string) $xml['width']);
        // Each bar is drawn twice: its shadow and itself, plus the background rect.
        $this->assertCount(24 * 2 + 1, $xml->rect);
    }

    public function test_charts_handle_empty_and_zero_data(): void
    {
        $this->assertValidSvg(PdfChartSvg::bar([], 'Vide', 'x', 'y'));
        $this->assertValidSvg(PdfChartSvg::pie([['label' => 'A', 'value' => 0, 'color' => '#4F81BD']], 'Vide'));
        $this->assertValidSvg(PdfChartSvg::line([], [], 'Vide', 'y'));
        $this->assertValidSvg(PdfChartSvg::line([['label' => 'A', 'color' => '#4F81BD', 'values' => [3]]], ['d1'], 'Un point', 'y'));
        $this->assertValidSvg(PdfChartSvg::hbar([], 'Vide'));
    }

    public function test_pie_draws_one_path_per_non_zero_slice(): void
    {
        $xml = $this->assertValidSvg(PdfChartSvg::pie([
            ['label' => 'A', 'value' => 3, 'color' => '#4F81BD'],
            ['label' => 'B', 'value' => 0, 'color' => '#C0504D'],
            ['label' => 'C', 'value' => 1, 'color' => '#9BBB59'],
        ], 'Parts'));

        $this->assertCount(2, $xml->path);
    }

    public function test_line_and_hbar_render_their_series(): void
    {
        $line = $this->assertValidSvg(PdfChartSvg::line([
            ['label' => 'Ouvertures', 'color' => '#4F81BD', 'values' => [1, 5, 2]],
            ['label' => 'Clics', 'color' => '#C0504D', 'values' => [0, 2, 1]],
        ], ['a', 'b', 'c'], 'Évolution', 'Destinataires'));
        $this->assertCount(2, $line->polyline);

        $hbar = PdfChartSvg::hbar([
            ['label' => 'https://pagesjaunes.dz/une-tres-longue-adresse', 'value' => 12],
            ['label' => 'Court', 'value' => 6],
        ], 'Liens');
        $this->assertValidSvg($hbar);
        $this->assertStringContainsString('…', $hbar);
    }

    public function test_nice_scale_rounds_the_axis(): void
    {
        $this->assertSame([10, 2], PdfChartSvg::niceScale(0));
        [$max, $step] = PdfChartSvg::niceScale(32000);
        $this->assertGreaterThan(32000, $max);
        $this->assertSame(0, $max % $step);
    }
}
