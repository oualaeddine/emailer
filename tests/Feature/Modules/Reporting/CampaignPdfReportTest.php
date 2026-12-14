<?php

namespace Tests\Feature\Modules\Reporting;

use App\Domain\Enums\RoleName;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Campaigns\Models\CampaignAudience;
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

    /**
     * The "Rapport Statistique mailing" campaign: totals come from the hourly rollup, like the web report.
     */
    private function htcCampaign(): Campaign
    {
        $campaign = $this->sentCampaign([
            'name' => 'HTC - Envoi de la newsletter HTML pour la campagne E-mailing',
            'subject' => 'e-Mailing',
            'sent_at' => Carbon::parse('2026-10-21 06:59:00', 'UTC'),
            'completed_at' => null,
            'timezone' => 'Africa/Algiers',
            'sent_count' => 32000,
            'delivered_count' => 24285,
            'unique_opens' => 18942,
            'hard_bounces' => 5000,
            'soft_bounces' => 343,
        ]);
        $this->hourly($campaign, '2026-10-21 06:00:00', [
            'sent' => 32000, 'delivered' => 24285, 'unique_opens' => 18942, 'opens' => 18942,
            'hard_bounces' => 5000, 'soft_bounces' => 343,
        ]);

        return $campaign;
    }

    /**
     * A campaign with data for every part of the full report.
     */
    private function fullCampaign(): Campaign
    {
        $c = $this->sentCampaign();
        $list = $this->list('Clients 2025', 812);
        CampaignAudience::query()->create(['campaign_id' => $c->id, 'target_type' => 'list', 'target_id' => $list->id, 'mode' => 'include']);

        $m1 = $this->message($c, 'a@gmail.com', ['status' => 'clicked', 'opened_at' => now(), 'clicked_at' => now(), 'open_count' => 2, 'click_count' => 3]);
        $m2 = $this->message($c, 'b@gmail.com', ['status' => 'opened', 'opened_at' => now(), 'open_count' => 1]);
        $this->message($c, 'c@yahoo.fr', ['status' => 'hard_bounced', 'delivered_at' => null, 'bounced_at' => now(), 'last_provider_response' => '550 5.1.1 User unknown']);
        $this->message($c, 'unsub@example.com', ['status' => 'unsubscribed']);
        $this->event($m1, 'opened', ['device_type' => 'mobile', 'email_client' => 'Gmail', 'ip_country' => 'DZ']);
        $this->event($m1, 'clicked', ['device_type' => 'mobile', 'email_client' => 'Gmail', 'ip_country' => 'DZ', 'url' => 'https://pagesjaunes.dz/promo', 'link_id' => 'a1b2c3d4e5f6']);
        $this->event($m2, 'opened', ['device_type' => 'desktop', 'email_client' => 'Outlook', 'ip_country' => 'FR']);
        $this->rollupBreakdowns($c);

        $this->hourly($c, '2026-10-10 09:00:00', ['sent' => 60, 'delivered' => 55, 'opens' => 40, 'unique_opens' => 25, 'proxy_opens' => 5, 'clicks' => 18, 'unique_clicks' => 10, 'hard_bounces' => 4, 'soft_bounces' => 6, 'complaints' => 1, 'deferred' => 3]);
        $this->hourly($c, '2026-10-10 10:00:00', ['sent' => 40, 'delivered' => 35, 'opens' => 30, 'unique_opens' => 15, 'clicks' => 10, 'unique_clicks' => 6, 'unsubscriptions' => 3]);
        $this->hourly($c, '2026-10-14 08:00:00', ['opens' => 10, 'unique_opens' => 5, 'clicks' => 2, 'unique_clicks' => 2]);
        $this->byList($c, 'list', $list->id, ['sent' => 100, 'delivered' => 90, 'unique_opens' => 45, 'unique_clicks' => 18, 'unsubscriptions' => 3, 'complaints' => 1]);
        $this->link($c, 'a1b2c3d4e5f6', 'https://pagesjaunes.dz/promo', 12, 20);
        $this->link($c, 'ffffffffffff', 'https://pagesjaunes.dz/autre', 6, 10);

        $this->audit($c, 'campaign.scheduled', $this->manager, '2026-10-09 10:00:00');
        $this->audit($c, 'campaign.sent', null, '2026-10-10 09:30:00');

        return $c;
    }

    public function test_downloads_pdf_report_for_sent_campaign(): void
    {
        $campaign = $this->htcCampaign();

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
            'auditable_id' => $campaign->id,
        ]);
    }

    public function test_builds_view_data_matching_email_report_metrics(): void
    {
        $campaign = $this->htcCampaign();

        $data = app(CampaignPdfReportService::class)->buildViewData($campaign, 'HIS TRAINING CENTER, SARL');

        $this->assertSame('HIS TRAINING CENTER, SARL', $data['organization']);
        $this->assertSame('HTC - Envoi de la newsletter HTML pour la campagne E-mailing', $data['campaignName']);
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
        $viewer = User::factory()->withRole(RoleName::Viewer)->create();

        $this->actingAs($viewer)
            ->getJson("/api/v1/campaigns/{$campaign->uuid}/report/pdf")
            ->assertForbidden();
    }

    public function test_summary_only_when_no_section_is_asked(): void
    {
        $campaign = $this->fullCampaign();

        $data = app(CampaignPdfReportService::class)->buildViewData($campaign);

        $this->assertSame([], $data['sections']);
        foreach (CampaignPdfReportService::SECTIONS as $key) {
            $this->assertNull($data[$key], $key);
        }
    }

    public function test_full_report_has_every_section_with_the_web_report_figures(): void
    {
        $campaign = $this->fullCampaign();

        $data = app(CampaignPdfReportService::class)->buildViewData($campaign, null, [
            'sections' => CampaignPdfReportService::SECTIONS,
        ]);

        $this->assertSame(CampaignPdfReportService::SECTIONS, array_column($data['sections'], 'key'));

        // Same figures as GET report/opens: 45 unique opens out of 90 delivered.
        $opensKpis = $this->firstKpiRow($data['opens']['blocks']);
        $this->assertSame('Ouvertures uniques', $opensKpis[0]['label']);
        $this->assertSame('45', $opensKpis[0]['value']);
        $this->assertSame('50,0%', $opensKpis[2]['value']);

        $overview = $this->blockTypes($data['overview']['blocks']);
        $this->assertContains('CHRONOLOGIE', $overview);
        $this->assertContains('AUDIENCE DE LA CAMPAGNE', $overview);
        $this->assertContains('LIENS LES PLUS CLIQUÉS', $overview);
        $this->assertContains('OUVERTURES ET CLICS DANS LE TEMPS', $overview);

        $deliverability = $this->blockTypes($data['deliverability']['blocks']);
        $this->assertContains('REBONDS', $deliverability);

        $clicksKpis = $this->firstKpiRow($data['clicks']['blocks']);
        $this->assertSame('18', $clicksKpis[0]['value']);
        $this->assertSame('30', $clicksKpis[1]['value']);

        // No A/B test on this campaign: no A/B part.
        $this->assertNotContains('TEST A/B', $overview);
    }

    public function test_status_pie_counts_each_email_once(): void
    {
        $slices = CampaignPdfReportService::statusSlices(32000, 24285, 18942, 5343);

        $this->assertSame(32000, array_sum(array_column($slices, 'value')));
        $this->assertSame(24285 - 18942, $slices[0]['value']);
        $this->assertSame('Autres non livrés', $slices[3]['label']);
    }

    public function test_contacts_are_left_out_unless_asked(): void
    {
        $campaign = $this->fullCampaign();
        $service = app(CampaignPdfReportService::class);

        $without = view('reports.campaign-pdf', $service->buildViewData($campaign, null, [
            'sections' => ['unsubscriptions'],
        ]))->render();
        $this->assertStringNotContainsString('unsub@example.com', $without);

        $with = view('reports.campaign-pdf', $service->buildViewData($campaign, null, [
            'sections' => ['unsubscriptions'], 'include_contacts' => true,
        ]))->render();
        $this->assertStringContainsString('unsub@example.com', $with);
    }

    public function test_full_pdf_downloads_by_default_and_options_are_audited(): void
    {
        $campaign = $this->fullCampaign();

        $started = microtime(true);
        $response = $this->actingAs($this->manager)->get("/api/v1/campaigns/{$campaign->uuid}/report/pdf");
        $response->assertOk();
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertLessThan(30, microtime(true) - $started, 'The full PDF must render in a reasonable time.');

        $log = AuditLog::query()->where('action', 'report.exported')->latest('id')->firstOrFail();
        $this->assertSame(CampaignPdfReportService::SECTIONS, $log->new_values['sections']);
        $this->assertFalse($log->new_values['include_contacts']);

        $this->actingAs($this->manager)
            ->get("/api/v1/campaigns/{$campaign->uuid}/report/pdf?sections=summary")
            ->assertOk();
        $log = AuditLog::query()->where('action', 'report.exported')->latest('id')->firstOrFail();
        $this->assertSame([], $log->new_values['sections']);

        $this->actingAs($this->manager)
            ->get("/api/v1/campaigns/{$campaign->uuid}/report/pdf?sections[]=clicks&sections[]=overview&include_contacts=1")
            ->assertOk();
        $log = AuditLog::query()->where('action', 'report.exported')->latest('id')->firstOrFail();
        $this->assertSame(['overview', 'clicks'], $log->new_values['sections']);
        $this->assertTrue($log->new_values['include_contacts']);
    }

    public function test_unknown_section_is_rejected(): void
    {
        $campaign = $this->sentCampaign();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/campaigns/{$campaign->uuid}/report/pdf?sections[]=foo")
            ->assertStatus(422)
            ->assertJsonValidationErrors('sections');
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array{label: string, value: string, sub: ?string}>
     */
    private function firstKpiRow(array $blocks): array
    {
        foreach ($blocks as $block) {
            if ($block['type'] === 'kpis') {
                return $block['rows'][0];
            }
        }
        $this->fail('No KPI row.');
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<string> titles of the header blocks
     */
    private function blockTypes(array $blocks): array
    {
        return array_values(array_map(
            static fn (array $b): string => $b['text'],
            array_filter($blocks, static fn (array $b): bool => $b['type'] === 'header'),
        ));
    }
}
