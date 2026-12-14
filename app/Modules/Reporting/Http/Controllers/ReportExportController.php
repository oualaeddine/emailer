<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Domain\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Reporting\Http\Requests\ReportExportRequest;
use App\Modules\Reporting\Http\Requests\StatisticsQueryRequest;
use App\Modules\Reporting\Services\CampaignPdfReportService;
use App\Modules\Reporting\Services\ReportExportService;
use App\Modules\Reporting\Services\ReportQueryService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * docs/45 §45.6.5 — `GET /campaigns/{id}/report/export` and `GET /statistics/export` (CSV, `reporting.export`),
 * and `GET /campaigns/{id}/report/pdf` (docs/superpowers/specs/2026-12-14-campaign-pdf-full-report-design.md).
 * Streamed directly: the payload is aggregates only (bounded), so no async operation is needed.
 */
class ReportExportController extends Controller
{
    public function __construct(
        private readonly ReportExportService $exports,
        private readonly ReportQueryService $reports,
        private readonly AuditLogger $audit,
    ) {}

    public function campaign(ReportExportRequest $request, Campaign $campaign): StreamedResponse
    {
        Gate::authorize(PermissionName::ReportingExport->value);
        $this->reports->assertReportable($campaign);

        $tab = $request->string('tab')->toString();
        $sections = $this->exports->campaignSections($campaign, $tab);
        $filename = $this->exports->campaignFilename($campaign, $tab);

        $this->audit->record('report.exported', $campaign, $request->user(), null, [
            'scope' => 'campaign', 'tab' => $tab, 'filename' => $filename,
        ]);

        return $this->download($sections, $filename);
    }

    public function campaignPdf(Request $request, Campaign $campaign, CampaignPdfReportService $pdfReports): Response
    {
        Gate::authorize(PermissionName::ReportingExport->value);
        $this->reports->assertReportable($campaign);

        $validated = $request->validate([
            'organization' => ['nullable', 'string', 'max:255'],
            'include_contacts' => ['nullable', 'boolean'],
        ]);

        $sections = $this->pdfSections($request->input('sections'));
        $includeContacts = (bool) ($validated['include_contacts'] ?? false);
        if ($includeContacts) {
            // Same right as the contact drill-down of the web report: the list holds e-mails and names.
            Gate::authorize(PermissionName::RecipientsView->value);
        }

        $filename = $pdfReports->filename($campaign);
        $pdf = $pdfReports->render($campaign, $validated['organization'] ?? null, [
            'sections' => $sections,
            'include_contacts' => $includeContacts,
        ]);

        $this->audit->record('report.exported', $campaign, $request->user(), null, [
            'scope' => 'campaign', 'format' => 'pdf', 'filename' => $filename,
            'sections' => $sections, 'include_contacts' => $includeContacts,
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * `sections`: absent or `all` = full report, `summary` = page 1 only, else a list (array or comma-separated)
     * of {@see CampaignPdfReportService::SECTIONS}.
     *
     * @return list<string>
     */
    private function pdfSections(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === 'all') {
            return CampaignPdfReportService::SECTIONS;
        }
        if ($raw === 'summary') {
            return [];
        }

        $list = is_string($raw) ? explode(',', $raw) : $raw;
        if (! is_array($list) || $list === []) {
            throw ValidationException::withMessages(['sections' => 'Le champ sections est invalide.']);
        }

        $list = array_map(static fn ($s): string => is_string($s) ? trim($s) : '', $list);
        $unknown = array_diff($list, CampaignPdfReportService::SECTIONS);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['sections' => 'Section inconnue : '.implode(', ', $unknown).'.']);
        }

        return CampaignPdfReportService::normaliseSections($list);
    }

    public function statistics(StatisticsQueryRequest $request): StreamedResponse
    {
        Gate::authorize(PermissionName::ReportingExport->value);

        $table = $request->input('table');
        if ($table === null) {
            throw ValidationException::withMessages(['table' => 'Le champ table est obligatoire.']);
        }

        $sections = $this->exports->statisticsSections($request->validated(), $table);
        $filename = 'statistiques-'.$table.'-'.now()->format('Ymd-His').'.csv';

        $this->audit->record('report.exported', null, $request->user(), null, [
            'scope' => 'statistics', 'table' => $table, 'filename' => $filename,
        ]);

        return $this->download($sections, $filename);
    }

    /**
     * @param  list<array{title: string, headers: list<string>, rows: list<list<mixed>>}>  $sections
     */
    private function download(array $sections, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($sections): void {
            $handle = fopen('php://output', 'w');
            $this->exports->write($handle, $sections);
            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
