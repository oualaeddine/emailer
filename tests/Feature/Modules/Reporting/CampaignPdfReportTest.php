<?php

namespace Tests\Feature\Modules\Reporting;

use App\Domain\Enums\RoleName;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Services\CampaignPdfReportService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Modules\Reporting\Support\SeedsReportData;
use Tests\TestCase;

class CampaignPdfReportTest extends TestCase
{
    use RefreshDatabase, SeedsReportData;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->manager = User::factory()->withRole(RoleName::MarketingManager)->create();
    }

    public function test_downloads_pdf_report_for_sent_campaign(): void
    {
        $campaign = $this->sentCampaign([
            'name' => 'HTC - Envoi de la newsletter HTML pour la campagne E-mailing',
            'subject' => 'e-Mailing',
            'sent_at' => Carbon::parse('2026-10-21 06:59:00', 'UTC'),
            'timezone' => 'Africa/Algiers',
            'sent_count' => 32000,
            'delivered_count' => 24285,
            'unique_opens' => 18942,
            'hard_bounces' => 5000,
            'soft_bounces' => 343,
        ]);

        $response = $this->actingAs($this->manager)
            ->get("/api/v1/campaigns/{$campaign->uuid}/report/pdf?organization=HIS+TRAINING+CENTER,+SARL");

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString(
            'attachment; filename="rapport-htc-envoi-de-la-newsletter-html-pour-la-campagne-e-mailing.pdf"',
            (string) $response->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('%PDF-', $response->getContent());

        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'report.exported',
            'subject_id' => $campaign->id,
        ]);
    }

    public function test_builds_view_data_matching_email_report_metrics(): void
    {
        $campaign = $this->sentCampaign([
            'name' => 'HTC - Envoi de la newsletter HTML',
            'subject' => 'e-Mailing',
            'sent_at' => Carbon::parse('2026-10-21 06:59:00', 'UTC'),
            'timezone' => 'Africa/Algiers',
            'sent_count' => 32000,
            'delivered_count' => 24285,
            'unique_opens' => 18942,
            'hard_bounces' => 5000,
            'soft_bounces' => 343,
        ]);

        $data = app(CampaignPdfReportService::class)->buildViewData($campaign, 'HIS TRAINING CENTER, SARL');

        $this->assertSame('HIS TRAINING CENTER, SARL', $data['organization']);
        $this->assertSame('HTC - Envoi de la newsletter HTML', $data['campaignName']);
        $this->assertSame('e-Mailing', $data['subject']);
        $this->assertSame('21/10/2026 07:59', $data['sentAt']);

        $this->assertSame('32 000', $data['kpis'][0]['value']);
        $this->assertSame('75,9%', $data['kpis'][1]['value']);
        $this->assertSame('59,2%', $data['kpis'][2]['value']);
        $this->assertSame('16,7%', $data['kpis'][3]['value']);

        $this->assertSame('24 285', $data['rows'][1]['volume']);
        $this->assertSame('18 942', $data['rows'][2]['volume']);
        $this->assertSame('5 343', $data['rows'][3]['volume']);

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $data['barChartSvg']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $data['pieChartSvg']);
    }

    public function test_handles_zero_sent_campaign_without_division_by_zero(): void
    {
        $campaign = $this->sentCampaign([
            'sent_count' => 0,
            'delivered_count' => 0,
            'unique_opens' => 0,
            'hard_bounces' => 0,
            'soft_bounces' => 0,
        ]);

        $response = $this->actingAs($this->manager)
            ->get("/api/v1/campaigns/{$campaign->uuid}/report/pdf");

        $response->assertOk();
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_rejects_draft_campaign_with_409(): void
    {
        $draft = Campaign::factory()->create(['status' => 'draft']);

        $this->actingAs($this->manager)
            ->getJson("/api/v1/campaigns/{$draft->uuid}/report/pdf")
            ->assertStatus(409);
    }

    public function test_requires_reporting_export_permission(): void
    {
        $campaign = $this->sentCampaign();
        $viewer = User::factory()->withRole(RoleName::Analyst)->create();

        $this->actingAs($viewer)
            ->getJson("/api/v1/campaigns/{$campaign->uuid}/report/pdf")
            ->assertForbidden();
    }
}
