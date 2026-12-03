<?php

namespace Tests\Unit\Reporting;

use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Reporting\Services\CampaignPdfReportService;
use App\Modules\Reporting\Services\ReportQueryService;
use App\Modules\Settings\Services\SettingsService;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

class CampaignPdfReportServiceTest extends TestCase
{
    public function test_renders_valid_pdf_with_expected_metrics_and_charts(): void
    {
        $campaign = new Campaign([
            'name' => 'HTC - Envoi de la newsletter HTML pour la campagne E-mailing',
            'subject' => 'e-Mailing',
            'status' => 'completed',
            'timezone' => 'Africa/Algiers',
        ]);
        $campaign->uuid = '00000000-0000-0000-0000-000000000001';
        $campaign->sent_at = Carbon::parse('2026-10-21 06:59:00', 'UTC');

        $reports = Mockery::mock(ReportQueryService::class);
        $reports->shouldReceive('globalStats')->once()->with($campaign)->andReturn(
            ReportQueryService::brevoStats([
                'sent' => 32000,
                'delivered' => 24285,
                'unique_opens' => 18942,
                'hard_bounces' => 5000,
                'soft_bounces' => 343,
            ])
        );

        $settings = Mockery::mock(SettingsService::class);
        $settings->shouldNotReceive('get');

        $service = new CampaignPdfReportService($reports, $settings);
        $data = $service->buildViewData($campaign, 'HIS TRAINING CENTER, SARL');

        $this->assertSame('HIS TRAINING CENTER, SARL', $data['organization']);
        $this->assertSame('21/10/2026 07:59', $data['sentAt']);
        $this->assertSame('32 000', $data['kpis'][0]['value']);
        $this->assertSame('75,9%', $data['kpis'][1]['value']);
        $this->assertSame('59,2%', $data['kpis'][2]['value']);
        $this->assertSame('16,7%', $data['kpis'][3]['value']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $data['barChartSvg']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $data['pieChartSvg']);

        $reports2 = Mockery::mock(ReportQueryService::class);
        $reports2->shouldReceive('globalStats')->once()->with($campaign)->andReturn(
            ReportQueryService::brevoStats([
                'sent' => 32000,
                'delivered' => 24285,
                'unique_opens' => 18942,
                'hard_bounces' => 5000,
                'soft_bounces' => 343,
            ])
        );
        $service2 = new CampaignPdfReportService($reports2, $settings);
        $pdf = $service2->render($campaign, 'HIS TRAINING CENTER, SARL');

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertGreaterThan(1000, strlen($pdf));
    }

    public function test_handles_zero_sent_without_errors(): void
    {
        $campaign = new Campaign([
            'name' => 'Campagne vide',
            'subject' => 'Test',
            'status' => 'completed',
        ]);
        $campaign->uuid = '00000000-0000-0000-0000-000000000002';

        $reports = Mockery::mock(ReportQueryService::class);
        $reports->shouldReceive('globalStats')->once()->with($campaign)->andReturn(
            ReportQueryService::brevoStats([])
        );

        $settings = Mockery::mock(SettingsService::class);
        $settings->shouldReceive('get')->once()->andReturn('Ma Société');

        $service = new CampaignPdfReportService($reports, $settings);
        $data = $service->buildViewData($campaign);

        $this->assertSame('Ma Société', $data['organization']);
        $this->assertSame('0', $data['kpis'][0]['value']);
        $this->assertSame('0,0%', $data['kpis'][1]['value']);
        $this->assertSame('0,0%', $data['kpis'][2]['value']);
        $this->assertSame('0,0%', $data['kpis'][3]['value']);
    }
}
