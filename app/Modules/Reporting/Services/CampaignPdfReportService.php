<?php

namespace App\Modules\Reporting\Services;

use App\Domain\Enums\BrandingSettingKey;
use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Campaigns\Support\ExternalReferences;
use App\Modules\DeliveryEngine\Rendering\Support\SystemUrls;
use App\Modules\Reporting\Support\PdfChartSvg;
use App\Modules\Settings\Services\SettingsService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Generates the branded PDF performance report for a sent campaign.
 *
 * Page 1 is the "Rapport Statistique mailing" summary. With `sections`, one part per tab of the
 * web report follows (Vue d'ensemble, Délivrabilité, Ouvertures, Clics, Désinscriptions), built
 * from the same {@see ReportQueryService} data so both show the same figures.
 * See docs/superpowers/specs/2026-12-14-campaign-pdf-full-report-design.md.
 */
class CampaignPdfReportService
{
    /** Report parts after the summary page, in print order. */
    public const SECTIONS = ['overview', 'deliverability', 'opens', 'clicks', 'unsubscriptions'];

    public const MAX_LINKS = 50;

    public const MAX_TOP_LINKS = 10;

    public const MAX_DOMAINS = 25;

    public const MAX_BOUNCE_REASONS = 20;

    public const MAX_CLIENTS = 15;

    public const MAX_COUNTRIES = 15;

    public const MAX_TIMESERIES_ROWS = 48;

    public const MAX_CONTACTS = 20;

    private const SECTION_TITLES = [
        'overview' => "VUE D'ENSEMBLE",
        'deliverability' => 'DÉLIVRABILITÉ',
        'opens' => 'OUVERTURES',
        'clicks' => 'CLICS',
        'unsubscriptions' => 'DÉSINSCRIPTIONS',
    ];

    private const STATUS_LABELS = [
        'draft' => 'Brouillon',
        'queued' => 'Programmée',
        'in_review' => 'En cours de validation',
        'in_process' => 'En cours d’envoi',
        'sent' => 'Envoyée',
        'suspended' => 'Suspendue',
        'cancelling' => 'Annulation en cours',
        'cancelled' => 'Annulée',
        'archive' => 'Archivée',
    ];

    private const TIMELINE_LABELS = [
        'created' => 'Campagne créée',
        'scheduled' => 'Campagne programmée',
        'unscheduled' => 'Programmation annulée',
        'sent' => 'Envoi démarré',
        'paused' => 'Envoi mis en pause',
        'resumed' => 'Envoi repris',
        'suspended' => 'Envoi suspendu',
        'cancelled' => 'Campagne annulée',
        'completed' => 'Envoi terminé',
        'ab_winner_picked' => 'Version gagnante choisie',
        'archived' => 'Campagne archivée',
        'unarchived' => 'Campagne désarchivée',
        'test_sent' => 'E-mail de test envoyé',
    ];

    private const DEVICE_LABELS = [
        'desktop' => 'Ordinateur',
        'mobile' => 'Mobile',
        'tablet' => 'Tablette',
        'unknown' => 'Inconnu',
    ];

    private const AB_PHASES = [
        'not_started' => 'Non démarré',
        'testing' => 'Test en cours',
        'winner_picked' => 'Version gagnante choisie',
        'completed' => 'Terminé',
    ];

    public function __construct(
        private readonly ReportQueryService $reports,
        private readonly SettingsService $settings,
    ) {}

    public function filename(Campaign $campaign): string
    {
        $slug = Str::slug($campaign->name ?: $campaign->uuid);

        return 'rapport-'.($slug !== '' ? $slug : $campaign->uuid).'.pdf';
    }

    /**
     * @param  array{sections?: list<string>, include_contacts?: bool}  $options  no `sections` = summary page only
     */
    public function render(Campaign $campaign, ?string $organization = null, array $options = []): string
    {
        $data = $this->buildViewData($campaign, $organization, $options);
        $html = view('reports.campaign-pdf', $data)->render();

        $pdfOptions = new Options;
        $pdfOptions->set('defaultFont', 'DejaVu Sans');
        $pdfOptions->set('isRemoteEnabled', false);
        $pdfOptions->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($pdfOptions);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $this->addFooter($dompdf, (string) $data['footer']);

        return $dompdf->output();
    }

    /**
     * @param  array{sections?: list<string>, include_contacts?: bool}  $options
     * @return array<string, mixed>
     */
    public function buildViewData(Campaign $campaign, ?string $organization = null, array $options = []): array
    {
        $sections = self::normaliseSections($options['sections'] ?? []);
        $includeContacts = (bool) ($options['include_contacts'] ?? false);

        $stats = $this->reports->globalStats($campaign);

        $sent = (int) ($stats['sent'] ?? 0);
        $delivered = (int) ($stats['delivered'] ?? 0);
        $opened = (int) ($stats['uniqueViews'] ?? 0);
        $invalid = (int) ($stats['hardBounces'] ?? 0) + (int) ($stats['softBounces'] ?? 0);

        $pct = static fn (int $value, int $total): float => $total > 0 ? round(($value / $total) * 100, 1) : 0.0;
        $fmtPct = static fn (float $value): string => number_format($value, 1, ',', ' ').'%';

        // The summary page keeps the email layout's figures: every rate is a share of the emails sent.
        $sentPct = $sent > 0 ? 100.0 : 0.0;
        $deliveryPct = $pct($delivered, $sent);
        $openPct = $pct($opened, $sent);
        $invalidPct = $pct($invalid, $sent);

        $tz = $this->timezone($campaign);
        $sentAt = $campaign->sent_at !== null
            ? Carbon::instance($campaign->sent_at)->setTimezone($tz)->format('d/m/Y H:i')
            : '—';

        $data = [
            'pagesJaunesLogo' => $this->logoDataUri('pages-jaunes.png'),
            'emailerLogo' => $this->logoDataUri('emailer.png'),
            'organization' => $this->resolveOrganization($campaign, $organization),
            'campaignName' => $campaign->name ?: '—',
            'subject' => $campaign->subject ?: '—',
            'sentAt' => $sentAt,
            'extraInfo' => $this->extraInfo($campaign, $tz),
            'kpis' => [
                ['label' => 'Total Envoyés', 'value' => self::int($sent)],
                ['label' => 'Taux de Livraison', 'value' => $fmtPct($deliveryPct)],
                ['label' => "Taux d'Ouverture", 'value' => $fmtPct($openPct)],
                ['label' => "Taux d'Invalides / NPAI", 'value' => $fmtPct($invalidPct)],
            ],
            'rows' => [
                [
                    'metric' => 'Total Emails Envoyés',
                    'volume' => self::int($sent),
                    'proportion' => $fmtPct($sentPct),
                    'note' => "Volume total d'emails transmis lors de la campagne",
                    'bold' => true,
                ],
                [
                    'metric' => 'Emails Livrés avec Succès',
                    'volume' => self::int($delivered),
                    'proportion' => $fmtPct($deliveryPct),
                    'note' => 'Emails ayant atteint la boîte de réception des destinataires',
                    'bold' => false,
                ],
                [
                    'metric' => 'Emails Ouverts',
                    'volume' => self::int($opened),
                    'proportion' => $fmtPct($openPct),
                    'note' => "Destinataires ayant ouvert l'email",
                    'bold' => false,
                ],
                [
                    'metric' => 'Emails Invalides / NPAI',
                    'volume' => self::int($invalid),
                    'proportion' => $fmtPct($invalidPct),
                    'note' => 'Adresses erronées, inexistantes ou rebondies',
                    'bold' => false,
                ],
            ],
            'barChartSvg' => PdfChartSvg::dataUri(PdfChartSvg::bar([
                ['value' => $sent, 'lines' => ['Total Emails', 'Envoyés']],
                ['value' => $delivered, 'lines' => ['Emails Livrés', 'avec Succès']],
                ['value' => $opened, 'lines' => ['Emails Ouverts']],
                ['value' => $invalid, 'lines' => ['Emails Invalides', '/ NPAI']],
            ], "Volume d'Emails par Statut", 'Statut', "Nombre d'emails")),
            'pieChartSvg' => PdfChartSvg::dataUri(PdfChartSvg::pie(
                self::statusSlices($sent, $delivered, $opened, $invalid),
                'Répartition des Statuts',
            )),
            'sections' => [],
            'footer' => sprintf(
                'Rapport de performance – %s · Généré le %s',
                Str::limit($campaign->name ?: '—', 60),
                now()->setTimezone($tz)->format('d/m/Y H:i'),
            ),
        ];

        foreach (self::SECTIONS as $key) {
            $data[$key] = null;
        }

        foreach ($sections as $key) {
            $blocks = match ($key) {
                'overview' => $this->overviewBlocks($campaign, $tz),
                'deliverability' => $this->deliverabilityBlocks($campaign),
                'opens' => $this->opensBlocks($campaign),
                'clicks' => $this->clicksBlocks($campaign, $stats),
                'unsubscriptions' => $this->unsubscriptionsBlocks($campaign, $tz, $includeContacts),
            };
            $data[$key] = ['key' => $key, 'title' => self::SECTION_TITLES[$key], 'blocks' => $blocks];
            $data['sections'][] = $data[$key];
        }

        return $data;
    }

    /**
     * Keeps the known sections, in print order.
     *
     * @param  array<int, mixed>  $sections
     * @return list<string>
     */
    public static function normaliseSections(array $sections): array
    {
        return array_values(array_filter(self::SECTIONS, static fn (string $s): bool => in_array($s, $sections, true)));
    }

    /**
     * Mutually exclusive shares of the emails sent (opened emails are part of the delivered ones).
     *
     * @return list<array{label: string, value: int, color: string}>
     */
    public static function statusSlices(int $sent, int $delivered, int $opened, int $invalid): array
    {
        $slices = [
            ['label' => 'Livrés non ouverts', 'value' => max(0, $delivered - $opened), 'color' => '#4F81BD'],
            ['label' => 'Emails Ouverts', 'value' => $opened, 'color' => '#C0504D'],
            ['label' => 'Emails Invalides / NPAI', 'value' => $invalid, 'color' => '#9BBB59'],
        ];

        $other = max(0, $sent - $delivered - $invalid);
        if ($other > 0) {
            $slices[] = ['label' => 'Autres non livrés', 'value' => $other, 'color' => '#8064A2'];
        }

        return $slices;
    }

    // ------------------------------------------------------------------ page 1

    /**
     * Extra lines of INFORMATIONS GÉNÉRALES (empty values are left out), printed two per row so the
     * summary still fits on page 1.
     *
     * @return list<array{label: string, value: string, href?: string}>
     */
    private function extraInfo(Campaign $campaign, string $tz): array
    {
        $rows = [];

        $sender = app(ExternalReferences::class)->sender($campaign->sender_id);
        if (is_array($sender) && (! empty($sender['name']) || ! empty($sender['email']))) {
            $rows[] = ['label' => 'Expéditeur :', 'value' => trim(($sender['name'] ?? '').' <'.($sender['email'] ?? '').'>')];
        }

        if (filled($campaign->preview_text)) {
            $rows[] = ['label' => "Texte d'aperçu :", 'value' => (string) $campaign->preview_text];
        }

        $status = $campaign->status !== null
            ? $campaign->statusEnum()->brevoStatus($campaign->isArchived())->value
            : null;
        if ($status !== null) {
            $rows[] = ['label' => 'Statut :', 'value' => self::STATUS_LABELS[$status] ?? $status];
        }

        if ($campaign->completed_at !== null) {
            $rows[] = ['label' => "Fin d'envoi :", 'value' => Carbon::instance($campaign->completed_at)->setTimezone($tz)->format('d/m/Y H:i')];
        }

        $tags = array_filter((array) ($campaign->tags ?? []), static fn ($t): bool => is_string($t) && $t !== '');
        if ($tags !== []) {
            $rows[] = ['label' => 'Tags :', 'value' => implode(', ', $tags)];
        }

        if ($campaign->sent_at !== null && $campaign->uuid !== null) {
            $rows[] = ['label' => 'Version en ligne :', 'value' => 'Ouvrir l’e-mail en ligne', 'href' => app(SystemUrls::class)->campaignMirror($campaign)];
        }

        return $rows;
    }

    // ------------------------------------------------------------------ sections

    /**
     * @return list<array<string, mixed>>
     */
    private function overviewBlocks(Campaign $campaign, string $tz): array
    {
        $o = $this->reports->overview($campaign);
        $s = $o['globalStats'];
        $r = $o['rates'];
        $a = $o['averages'];

        $blocks = [
            self::header('INDICATEURS DE PERFORMANCE'),
            self::kpis([
                [
                    self::kpi('Délivrés', self::int($s['delivered']), self::pct($r['delivery_rate']).' des envoyés'),
                    self::kpi("Taux d'ouverture (sur livrés)", self::pct($r['open_rate']), self::delta($r['open_rate'], $a['open_rate'] ?? 0)),
                    self::kpi('Taux de clic', self::pct($r['click_rate']), self::delta($r['click_rate'], $a['click_rate'] ?? 0)),
                    self::kpi('Taux de réactivité', self::pct($r['click_to_open_rate']), self::delta($r['click_to_open_rate'], $a['click_to_open_rate'] ?? 0)),
                ],
                [
                    self::kpi('Désinscriptions', self::int($s['unsubscriptions']), self::pct($r['unsubscribe_rate']).' des livrés'),
                    self::kpi('Plaintes', self::int($s['complaints']), self::pct($r['complaint_rate']).' des livrés'),
                    self::kpi('Restants', self::int($o['remaining'])),
                    self::kpi('Ignorés (liste noire)', self::int($o['skipped'])),
                ],
            ]),
            self::note('Écarts calculés par rapport à la moyenne des campagnes du compte sur les 90 derniers jours. Taux de réactivité = clics uniques / ouvertures uniques.'),
        ];

        if ($o['apple_mpp_note']) {
            $blocks[] = self::mppNote((int) $s['appleMppOpens'], (int) $s['trackableViews']);
        }

        if (is_array($o['ab_test'])) {
            array_push($blocks, ...$this->abTestBlocks($o['ab_test'], $tz));
        }

        array_push($blocks, ...$this->timeseriesBlocks($o['timeseries'], $tz));

        $audience = $this->audienceInfo($o['audience']);
        $blocks[] = self::header('AUDIENCE DE LA CAMPAGNE');
        $blocks[] = ['type' => 'info', 'rows' => $audience];
        if ($o['campaignStats'] !== []) {
            $blocks[] = self::table(
                ['Liste / segment', 'Type', 'Envoyés', 'Délivrés', 'Ouv. uniques', "Taux d'ouv.", 'Clics uniques', 'Désinscr.'],
                array_map(static fn (array $e): array => [
                    $e['name'],
                    $e['segmentId'] !== null ? 'Segment' : 'Liste',
                    self::int($e['sent']),
                    self::int($e['delivered']),
                    self::int($e['uniqueViews']),
                    self::pct(self::ratio($e['uniqueViews'], $e['delivered'])),
                    self::int($e['uniqueClicks']),
                    self::int($e['unsubscriptions']),
                ], $o['campaignStats']),
                [2, 3, 4, 5, 6, 7],
                'Performance par liste / segment',
            );
        }

        if ($o['timeline'] !== []) {
            $blocks[] = self::header('CHRONOLOGIE');
            $blocks[] = self::table(
                ['Date', 'Action', 'Par'],
                array_map(fn (array $item): array => [
                    self::date($item['occurred_at'], $tz),
                    self::TIMELINE_LABELS[$item['action']] ?? $item['action'],
                    $item['actor']['name'] ?? 'Système',
                ], $o['timeline']),
                [],
            );
        }

        $blocks[] = self::header('APPAREILS ET ENGAGEMENT');
        $blocks[] = self::charts(
            PdfChartSvg::pie(self::deviceSlices($o['statsByDevice'], 'uniqueViews'), 'Ouvertures par appareil'),
            PdfChartSvg::bar([
                ['value' => (int) $s['delivered'], 'lines' => ['Délivrés']],
                ['value' => (int) $s['uniqueViews'], 'lines' => ['Ouvertures', 'uniques']],
                ['value' => (int) $s['uniqueClicks'], 'lines' => ['Clics', 'uniques']],
                ['value' => (int) $s['unsubscriptions'], 'lines' => ['Désinscrip-', 'tions']],
            ], "Entonnoir d'engagement", 'Étape', 'Destinataires'),
        );

        if ($o['links'] !== []) {
            $blocks[] = self::header('LIENS LES PLUS CLIQUÉS');
            $blocks[] = self::linksTable(array_slice($o['links'], 0, self::MAX_TOP_LINKS));
        }

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $ab
     * @return list<array<string, mixed>>
     */
    private function abTestBlocks(array $ab, string $tz): array
    {
        $config = $ab['config'];
        $winnerId = $ab['winner_variant_id'];

        $info = [
            ['label' => 'Type de test :', 'value' => ($config['type'] ?? '') === 'content' ? 'Contenu' : 'Objet'],
            ['label' => 'Critère :', 'value' => ($config['winner_metric'] ?? '') === 'clicks' ? 'Taux de clic' : "Taux d'ouverture"],
            ['label' => 'Échantillon :', 'value' => ($config['sample_percent'] ?? 0).' % de l’audience'],
            ['label' => 'Durée du test :', 'value' => self::duration((int) ($config['test_duration_minutes'] ?? 0))],
            ['label' => 'Phase :', 'value' => self::AB_PHASES[$ab['phase']] ?? (string) $ab['phase']],
        ];

        $winner = collect($ab['variants'])->firstWhere('variant_id', $winnerId);
        if ($winner !== null) {
            $by = match ($ab['picked_by']) {
                'auto' => ' (automatique)',
                'manual' => ' (manuel)',
                default => '',
            };
            $info[] = ['label' => 'Version gagnante :', 'value' => 'Version '.$winner['label'].$by.' le '.self::date($ab['picked_at'], $tz)];
        }

        return [
            self::header('TEST A/B'),
            ['type' => 'info', 'rows' => $info],
            self::table(
                ['Version', 'Objet', 'Envoyés', 'Ouv. uniques', "Taux d'ouv.", 'Clics uniques', 'Taux de clic', 'Gagnante'],
                array_map(static fn (array $v): array => [
                    'Version '.$v['label'],
                    (string) ($v['subject'] ?? '—'),
                    self::int($v['globalStats']['sent']),
                    self::int($v['globalStats']['uniqueViews']),
                    self::pct($v['rates']['open_rate']),
                    self::int($v['globalStats']['uniqueClicks']),
                    self::pct($v['rates']['click_rate']),
                    $v['variant_id'] === $winnerId ? '✓' : '',
                ], $ab['variants']),
                [2, 3, 4, 5, 6],
            ),
        ];
    }

    /**
     * "Par heure / Par jour" of the web chart: hourly while the data fits one table, else per day.
     *
     * @param  array{granularity: string, points: list<array<string, mixed>>}  $timeseries
     * @return list<array<string, mixed>>
     */
    private function timeseriesBlocks(array $timeseries, string $tz): array
    {
        $points = $timeseries['points'] ?? [];
        $blocks = [self::header('OUVERTURES ET CLICS DANS LE TEMPS')];

        if ($points === []) {
            $blocks[] = self::note('Aucune donnée pour le moment.');

            return $blocks;
        }

        $hasDaily = collect($points)->contains(static fn (array $p): bool => ($p['granularity'] ?? null) === 'day');
        $hourly = ! $hasDaily && count($points) <= self::MAX_TIMESERIES_ROWS;

        $fields = ['sent', 'delivered', 'uniqueViews', 'uniqueClicks', 'unsubscriptions', 'hardBounces', 'softBounces'];
        $buckets = [];
        foreach ($points as $p) {
            $t = Carbon::parse($p['t'], 'UTC');
            $isDay = ($p['granularity'] ?? null) === 'day';
            $key = $hourly
                ? $t->copy()->setTimezone($tz)->format('Y-m-d H')
                : ($isDay ? $t->format('Y-m-d') : $t->copy()->setTimezone($tz)->format('Y-m-d'));
            $label = $hourly ? $t->copy()->setTimezone($tz)->format('d/m H\h') : Carbon::parse(substr($key, 0, 10))->format('d/m/Y');

            $buckets[$key] ??= ['label' => $label] + array_fill_keys($fields, 0);
            foreach ($fields as $f) {
                $buckets[$key][$f] += (int) ($p[$f] ?? 0);
            }
        }
        ksort($buckets);
        $buckets = array_values($buckets);

        $per = $hourly ? 'par heure' : 'par jour';
        $blocks[] = self::chart(PdfChartSvg::line([
            ['label' => 'Ouvertures uniques', 'color' => PdfChartSvg::PALETTE[0], 'values' => array_column($buckets, 'uniqueViews')],
            ['label' => 'Clics uniques', 'color' => PdfChartSvg::PALETTE[1], 'values' => array_column($buckets, 'uniqueClicks')],
            ['label' => 'Désinscriptions', 'color' => PdfChartSvg::PALETTE[2], 'values' => array_column($buckets, 'unsubscriptions')],
        ], array_column($buckets, 'label'), "Évolution ({$per})", 'Destinataires'));

        $rows = array_map(static fn (array $b): array => [
            $b['label'],
            self::int($b['sent']),
            self::int($b['delivered']),
            self::int($b['uniqueViews']),
            self::int($b['uniqueClicks']),
            self::int($b['unsubscriptions']),
            self::int($b['hardBounces'] + $b['softBounces']),
        ], $buckets);

        $table = self::table(
            [$hourly ? 'Heure' : 'Date', 'Envoyés', 'Délivrés', 'Ouv. uniques', 'Clics uniques', 'Désinscr.', 'Rebonds'],
            array_slice($rows, 0, self::MAX_TIMESERIES_ROWS),
            [1, 2, 3, 4, 5, 6],
        );
        if (count($rows) > self::MAX_TIMESERIES_ROWS) {
            $table['footnote'] = sprintf('%d premières lignes sur %d. Données complètes dans l’export CSV.', self::MAX_TIMESERIES_ROWS, count($rows));
        }
        $blocks[] = $table;

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $audience
     * @return list<array{label: string, value: string}>
     */
    private function audienceInfo(array $audience): array
    {
        $join = static fn (array $refs): string => implode(', ', array_map(
            static fn (array $r): string => $r['name'].' ('.self::int($r['contact_count']).' contacts)',
            $refs,
        ));

        $rows = [];
        foreach (['lists' => 'Listes ciblées :', 'segments' => 'Segments ciblés :', 'exclusion_lists' => 'Listes exclues :', 'excluded_segments' => 'Segments exclus :'] as $key => $label) {
            if (! empty($audience[$key])) {
                $rows[] = ['label' => $label, 'value' => $join($audience[$key])];
            }
        }
        $rows[] = ['label' => 'Destinataires :', 'value' => self::int($audience['recipients'] ?? 0)];

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deliverabilityBlocks(Campaign $campaign): array
    {
        $d = $this->reports->deliverability($campaign);
        $s = $d['globalStats'];
        $r = $d['rates'];
        $sent = (int) $s['sent'];

        $blocks = [
            self::header('INDICATEURS DE DÉLIVRABILITÉ'),
            self::kpis([
                [
                    self::kpi('Délivrés', self::int($s['delivered'])),
                    self::kpi('Taux de délivrabilité', self::pct($r['delivery_rate'])),
                    self::kpi('Rebonds hard', self::int($s['hardBounces']), self::pct(self::ratio($s['hardBounces'], $sent)).' des envoyés'),
                    self::kpi('Rebonds soft', self::int($s['softBounces']), self::pct(self::ratio($s['softBounces'], $sent)).' des envoyés'),
                ],
                [
                    self::kpi('Bloqués par la liste noire', self::int($d['blocked_by_suppression'])),
                    self::kpi('Différés', self::int($s['deferred'])),
                    self::kpi('En file d’attente', self::int($d['queued'])),
                    self::kpi('Taux de plainte', self::pct($r['complaint_rate'])),
                ],
            ]),
        ];

        $reasons = $d['bounce_reasons'];
        if ((int) $s['hardBounces'] + (int) $s['softBounces'] > 0) {
            $blocks[] = self::header('REBONDS');
            $blocks[] = self::charts(
                PdfChartSvg::bar([
                    ['value' => (int) $s['hardBounces'], 'lines' => ['Hard'], 'color' => PdfChartSvg::PALETTE[1]],
                    ['value' => (int) $s['softBounces'], 'lines' => ['Soft'], 'color' => PdfChartSvg::PALETTE[5]],
                ], 'Rebonds par type', 'Type', 'Rebonds'),
                PdfChartSvg::hbar(array_map(static fn (array $row): array => [
                    'label' => ucfirst($row['type']).' · '.$row['reason'],
                    'value' => $row['count'],
                ], array_slice($reasons, 0, 5)), 'Top 5 des motifs'),
            );
        }

        if ($reasons !== []) {
            $table = self::table(
                ['Type', 'Motif', 'Nombre'],
                array_map(static fn (array $row): array => [
                    $row['type'] === 'hard' ? 'Hard' : 'Soft',
                    Str::limit($row['reason'], 140),
                    self::int($row['count']),
                ], array_slice($reasons, 0, self::MAX_BOUNCE_REASONS)),
                [2],
                'Motifs de rebond',
            );
            $table['widths'] = [12, 73, 15];
            $blocks[] = $table;
        }

        if ($d['by_smtp_account'] !== []) {
            $blocks[] = self::header('PAR COMPTE SMTP');
            $blocks[] = self::table(
                ['Compte', 'Envoyés', 'Délivrés', 'Taux de délivr.', 'Rebonds hard', 'Rebonds soft'],
                array_map(static fn (array $row): array => [
                    (string) ($row['name'] ?? '—'),
                    self::int($row['sent']),
                    self::int($row['delivered']),
                    self::pct(self::ratio($row['delivered'], $row['sent'])),
                    self::int($row['hardBounces']),
                    self::int($row['softBounces']),
                ], $d['by_smtp_account']),
                [1, 2, 3, 4, 5],
            );
        }

        $domains = array_slice((array) $d['statsByDomain'], 0, self::MAX_DOMAINS, true);
        if ($domains !== []) {
            $blocks[] = self::header('PAR DOMAINE');
            $blocks[] = self::table(
                ['Domaine', 'Envoyés', 'Délivrés', 'Hard', 'Soft', 'Ouv. uniques', 'Clics uniques'],
                array_map(static fn (string $domain, $row): array => [
                    $domain,
                    self::int(((array) $row)['sent'] ?? 0),
                    self::int(((array) $row)['delivered'] ?? 0),
                    self::int(((array) $row)['hardBounces'] ?? 0),
                    self::int(((array) $row)['softBounces'] ?? 0),
                    self::int(((array) $row)['uniqueViews'] ?? 0),
                    self::int(((array) $row)['uniqueClicks'] ?? 0),
                ], array_keys($domains), $domains),
                [1, 2, 3, 4, 5, 6],
            );
        }

        return $blocks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function opensBlocks(Campaign $campaign): array
    {
        $op = $this->reports->opens($campaign);
        $openRate = ((float) $op['opensRate']) / 100;

        $blocks = [
            self::header('INDICATEURS D’OUVERTURE'),
            self::kpis([[
                self::kpi('Ouvertures uniques', self::int($op['uniqueViews'])),
                self::kpi('Ouvertures totales', self::int($op['viewed'])),
                self::kpi("Taux d'ouverture (sur livrés)", self::pct($openRate), self::delta($openRate, $op['averages']['open_rate'] ?? 0)),
                self::kpi('Ouvertures Apple Mail Privacy', self::int($op['appleMppOpens']), 'traçables : '.self::int($op['trackableViews'])),
            ]]),
        ];

        if ((int) $op['appleMppOpens'] > 0) {
            $blocks[] = self::mppNote((int) $op['appleMppOpens'], (int) $op['trackableViews']);
        }

        $hours = $op['by_hour_of_day'];
        $blocks[] = self::header('OUVERTURES PAR HEURE DE LA JOURNÉE');
        $views = array_column($hours, 'uniqueViews');
        if (array_sum($views) > 0) {
            $peak = max($views);
            $blocks[] = self::chart(PdfChartSvg::bar(array_map(static fn (array $h): array => [
                'value' => (int) $h['uniqueViews'],
                'lines' => [$h['hour'].'h'],
                'color' => (int) $h['uniqueViews'] === $peak ? PdfChartSvg::PALETTE[1] : PdfChartSvg::BAR,
            ], $hours), 'Ouvertures uniques par heure (fuseau de la campagne)', 'Heure', 'Ouvertures uniques', 640));
        } else {
            $blocks[] = self::note('Aucune ouverture enregistrée.');
        }

        $clients = self::sortBy((array) $op['statsByBrowser'], 'uniqueViews');
        $countries = self::sortBy((array) $op['statsByCountry'], 'uniqueViews');

        if ($clients !== [] || $countries !== []) {
            $blocks[] = self::header('CLIENTS DE MESSAGERIE ET PAYS');
            $blocks[] = self::charts(
                PdfChartSvg::hbar(self::topBars($clients, 'uniqueViews', 8), 'Top 8 des clients e-mail'),
                $countries !== []
                    ? PdfChartSvg::hbar(self::topBars($countries, 'uniqueViews', 8, fn (string $c): string => $this->countryName($c)), 'Top 8 des pays')
                    : null,
            );
        }

        if ($clients !== []) {
            $blocks[] = self::table(
                ['Client de messagerie', 'Ouvertures', 'Ouv. uniques', 'Clics uniques'],
                array_map(static fn (string $name, array $b): array => [
                    $name, self::int($b['viewed'] ?? 0), self::int($b['uniqueViews'] ?? 0), self::int($b['uniqueClicks'] ?? 0),
                ], array_keys(array_slice($clients, 0, self::MAX_CLIENTS, true)), array_slice($clients, 0, self::MAX_CLIENTS, true)),
                [1, 2, 3],
                'Par client de messagerie',
            );
        }

        $domains = array_slice((array) $op['statsByDomain'], 0, self::MAX_DOMAINS, true);
        if ($domains !== []) {
            $blocks[] = self::table(
                ['Domaine', 'Délivrés', 'Ouv. uniques', "Taux d'ouv.", 'Clics uniques'],
                array_map(static function (string $domain, $row): array {
                    $row = (array) $row;

                    return [
                        $domain,
                        self::int($row['delivered'] ?? 0),
                        self::int($row['uniqueViews'] ?? 0),
                        self::pct(self::ratio($row['uniqueViews'] ?? 0, $row['delivered'] ?? 0)),
                        self::int($row['uniqueClicks'] ?? 0),
                    ];
                }, array_keys($domains), $domains),
                [1, 2, 3, 4],
                'Par domaine',
            );
        }

        if ($countries !== []) {
            $top = array_slice($countries, 0, self::MAX_COUNTRIES, true);
            $blocks[] = self::table(
                ['Pays', 'Ouv. uniques', 'Clics uniques'],
                array_map(fn (string $code, array $b): array => [
                    $this->countryName($code), self::int($b['uniqueViews'] ?? 0), self::int($b['uniqueClicks'] ?? 0),
                ], array_keys($top), $top),
                [1, 2],
                'Par pays',
            );
        }

        return $blocks;
    }

    /**
     * Built from `links()` and the engagement cache, not `ReportQueryService::clicks()`, which also renders the
     * click-map HTML (useless in a PDF).
     *
     * @param  array<string, int|float>  $stats
     * @return list<array<string, mixed>>
     */
    private function clicksBlocks(Campaign $campaign, array $stats): array
    {
        $rates = ReportQueryService::rates($stats);
        $averages = $this->reports->averages();
        $links = $this->reports->links($campaign);
        $engagement = $this->reports->engagement($campaign);

        $blocks = [
            self::header('INDICATEURS DE CLIC'),
            self::kpis([[
                self::kpi('Clics uniques', self::int($stats['uniqueClicks']), 'taux de clic : '.self::pct($rates['click_rate'])),
                self::kpi('Clics totaux', self::int((int) $campaign->total_clicks)),
                self::kpi('Cliqueurs', self::int($stats['clickers'])),
                self::kpi('Taux de réactivité', self::pct($rates['click_to_open_rate']), self::delta($rates['click_to_open_rate'], $averages['click_to_open_rate'] ?? 0)),
            ]]),
        ];

        $blocks[] = self::header('RÉPARTITION DES CLICS');
        $blocks[] = self::charts(
            PdfChartSvg::pie(self::deviceSlices($engagement['device'], 'uniqueClicks'), 'Clics par appareil'),
            PdfChartSvg::hbar(array_map(static fn (array $l): array => [
                'label' => self::linkLabel($l),
                'value' => $l['unique_clicks'],
            ], array_slice($links, 0, 8)), 'Top 8 des liens (clics uniques)'),
        );

        if ($links !== []) {
            $blocks[] = self::header('CLICS PAR LIEN');
            $table = self::linksTable(array_slice($links, 0, self::MAX_LINKS));
            if (count($links) > self::MAX_LINKS) {
                $table['footnote'] = sprintf('%d premiers liens sur %d.', self::MAX_LINKS, count($links));
            }
            $blocks[] = $table;
        }

        $blocks[] = self::note('La carte des clics interactive est disponible dans le rapport en ligne : '
            .url('campaigns/'.$campaign->uuid.'/report?tab=clicks'));

        return $blocks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function unsubscriptionsBlocks(Campaign $campaign, string $tz, bool $includeContacts): array
    {
        $u = $this->reports->unsubscriptions($campaign);
        $averages = $this->reports->averages();

        $blocks = [
            self::header('INDICATEURS DE DÉSINSCRIPTION'),
            self::kpis([[
                self::kpi('Désinscriptions', self::int($u['unsubscriptions'])),
                self::kpi('Taux de désinscription', self::pct($u['unsubscribe_rate']), self::delta($u['unsubscribe_rate'], $averages['unsubscribe_rate'] ?? 0)),
                self::kpi('Plaintes', self::int($u['complaints'])),
                self::kpi('Taux de plainte', self::pct($u['complaint_rate']), self::delta($u['complaint_rate'], $averages['complaint_rate'] ?? 0)),
            ]]),
        ];

        if ($u['by_list'] !== []) {
            $blocks[] = self::header('PAR LISTE');
            $blocks[] = self::table(
                ['Liste', 'Désinscriptions', 'Plaintes'],
                array_map(static fn (array $row): array => [
                    $row['name'], self::int($row['unsubscriptions']), self::int($row['complaints']),
                ], $u['by_list']),
                [1, 2],
            );
        }

        if ($u['reasons'] !== []) {
            $blocks[] = self::header('MOTIFS DE DÉSINSCRIPTION');
            $blocks[] = self::chart(PdfChartSvg::hbar(array_map(static fn (array $r): array => [
                'label' => $r['reason'], 'value' => $r['count'],
            ], array_slice($u['reasons'], 0, 8)), 'Motifs de désinscription', 640));
            $blocks[] = self::table(
                ['Motif', 'Nombre'],
                array_map(static fn (array $r): array => [$r['reason'], self::int($r['count'])], $u['reasons']),
                [1],
            );
        }

        if ($includeContacts) {
            $blocks[] = self::header('DÉSINSCRITS RÉCENTS');
            $recent = array_slice($u['recent'], 0, self::MAX_CONTACTS);
            $blocks[] = $recent === []
                ? self::note('Aucune désinscription.')
                : self::table(
                    ['E-mail', 'Nom', 'Date'],
                    array_map(static fn (array $c): array => [
                        $c['email'],
                        trim(($c['first_name'] ?? '').' '.($c['last_name'] ?? '')) ?: '—',
                        self::date($c['occurred_at'], $tz),
                    ], $recent),
                    [],
                );
        }

        return $blocks;
    }

    // ------------------------------------------------------------------ block builders

    /** @return array<string, mixed> */
    private static function header(string $text): array
    {
        return ['type' => 'header', 'text' => $text];
    }

    /** @return array<string, mixed> */
    private static function note(string $text): array
    {
        return ['type' => 'note', 'text' => $text];
    }

    /**
     * @param  list<list<array{label: string, value: string, sub: ?string}>>  $rows
     * @return array<string, mixed>
     */
    private static function kpis(array $rows): array
    {
        return ['type' => 'kpis', 'rows' => $rows];
    }

    /** @return array{label: string, value: string, sub: ?string} */
    private static function kpi(string $label, string $value, ?string $sub = null): array
    {
        return ['label' => $label, 'value' => $value, 'sub' => $sub];
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     * @param  list<int>  $numeric  indexes of right-aligned columns
     * @return array<string, mixed>
     */
    private static function table(array $headers, array $rows, array $numeric, ?string $caption = null): array
    {
        return ['type' => 'table', 'caption' => $caption, 'headers' => $headers, 'rows' => $rows, 'numeric' => $numeric, 'widths' => null, 'footnote' => null];
    }

    /** One full-width chart. @return array<string, mixed> */
    private static function chart(string $svg): array
    {
        return ['type' => 'charts', 'left' => PdfChartSvg::dataUri($svg), 'right' => null, 'full' => true];
    }

    /** Two charts side by side (right may be empty). @return array<string, mixed> */
    private static function charts(string $left, ?string $right): array
    {
        return ['type' => 'charts', 'left' => PdfChartSvg::dataUri($left), 'right' => $right !== null ? PdfChartSvg::dataUri($right) : null, 'full' => false];
    }

    /** @return array<string, mixed> */
    private static function mppNote(int $mpp, int $trackable): array
    {
        return self::note(sprintf(
            'Apple Mail Privacy Protection charge automatiquement les images des e-mails : une partie des ouvertures ne reflète pas une lecture réelle. '
            .'Ouvertures Apple Mail Privacy : %s · ouvertures traçables : %s.',
            self::int($mpp),
            self::int($trackable),
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $links
     * @return array<string, mixed>
     */
    private static function linksTable(array $links): array
    {
        $table = self::table(
            ['#', 'Lien', 'Clics uniques', 'Clics totaux', 'Part des clics'],
            array_map(static fn (int $i, array $l): array => [
                (string) ($i + 1),
                filled($l['label']) ? $l['label'].' · '.Str::limit($l['url'], 70) : Str::limit($l['url'], 70),
                self::int($l['unique_clicks']),
                self::int($l['total_clicks']),
                self::pct($l['share']),
            ], array_keys($links), $links),
            [0, 2, 3, 4],
        );
        $table['widths'] = [5, 56, 13, 13, 13];

        return $table;
    }

    // ------------------------------------------------------------------ data helpers

    /**
     * @param  array<string, mixed>|\stdClass  $byDevice
     * @return list<array{label: string, value: int, color: string}>
     */
    private static function deviceSlices(array|\stdClass $byDevice, string $metric): array
    {
        $byDevice = (array) $byDevice;
        $totals = [];
        foreach (array_keys(self::DEVICE_LABELS) as $device) {
            $sum = 0;
            foreach ((array) ($byDevice[$device] ?? []) as $breakdown) {
                $sum += (int) (((array) $breakdown)[$metric] ?? 0);
            }
            $totals[$device] = $sum;
        }

        $all = array_sum($totals);
        $slices = [];
        $i = 0;
        foreach ($totals as $device => $value) {
            $share = $all > 0 ? ' ('.self::pct($value / $all).')' : '';
            $slices[] = ['label' => self::DEVICE_LABELS[$device].$share, 'value' => $value, 'color' => PdfChartSvg::PALETTE[$i++]];
        }

        return $slices;
    }

    /**
     * @param  array<string, mixed>  $breakdowns
     * @return array<string, array<string, int>>
     */
    private static function sortBy(array $breakdowns, string $metric): array
    {
        $rows = array_map(static fn ($b): array => (array) $b, $breakdowns);
        uasort($rows, static fn (array $a, array $b): int => ((int) ($b[$metric] ?? 0)) <=> ((int) ($a[$metric] ?? 0)));

        return $rows;
    }

    /**
     * @param  array<string, array<string, int>>  $rows
     * @return list<array{label: string, value: int}>
     */
    private static function topBars(array $rows, string $metric, int $limit, ?callable $label = null): array
    {
        $out = [];
        foreach (array_slice($rows, 0, $limit, true) as $name => $row) {
            $out[] = ['label' => $label !== null ? $label((string) $name) : (string) $name, 'value' => (int) ($row[$metric] ?? 0)];
        }

        return $out;
    }

    /** @param array<string, mixed> $link */
    private static function linkLabel(array $link): string
    {
        if (filled($link['label'])) {
            return (string) $link['label'];
        }

        $parts = parse_url((string) $link['url']);
        $short = ($parts['host'] ?? '').($parts['path'] ?? '');

        return $short !== '' ? preg_replace('/^www\./', '', $short) : (string) $link['url'];
    }

    private function countryName(string $code): string
    {
        if ($code === '' || strtolower($code) === 'unknown') {
            return 'Inconnu';
        }

        if (class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('-'.strtoupper($code), 'fr');
            if (is_string($name) && $name !== '' && strtoupper($name) !== strtoupper($code)) {
                return $name;
            }
        }

        return strtoupper($code);
    }

    private function timezone(Campaign $campaign): string
    {
        return $campaign->timezone ?: ReportQueryService::DEFAULT_TIMEZONE;
    }

    private static function int(int|float|string|null $value): string
    {
        return number_format((int) $value, 0, ',', ' ');
    }

    /** Ratio 0–1 → "12,3%". */
    private static function pct(float|int $ratio): string
    {
        return number_format(round(((float) $ratio) * 100, 1), 1, ',', ' ').'%';
    }

    /** Gap to the account average, in percentage points. */
    private static function delta(float|int $rate, float|int $average): string
    {
        $diff = round(((float) $rate - (float) $average) * 100, 1);
        $sign = $diff > 0 ? '+' : ($diff < 0 ? '−' : '±');

        return $sign.number_format(abs($diff), 1, ',', ' ').' pts vs moyenne';
    }

    private static function ratio(int|float $value, int|float $total): float
    {
        return $total > 0 ? $value / $total : 0.0;
    }

    private static function date(?string $iso, string $tz): string
    {
        return $iso !== null ? Carbon::parse($iso, 'UTC')->setTimezone($tz)->format('d/m/Y H:i') : '—';
    }

    private static function duration(int $minutes): string
    {
        if ($minutes % 1440 === 0 && $minutes > 0) {
            return ($minutes / 1440).' jour(s)';
        }

        return $minutes % 60 === 0 ? ($minutes / 60).' h' : $minutes.' min';
    }

    // ------------------------------------------------------------------ rendering

    private function addFooter(Dompdf $dompdf, string $text): void
    {
        $canvas = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $font = $metrics->getFont('DejaVu Sans');
        $size = 7;
        $full = $text.' · Page {PAGE_NUM} / {PAGE_COUNT}';
        // Width measured with two-digit page numbers so the footer stays centred.
        $width = $metrics->getTextWidth($text.' · Page 99 / 99', $font, $size);

        $canvas->page_text(($canvas->get_width() - $width) / 2, $canvas->get_height() - 22, $full, $font, $size, [0.4, 0.4, 0.4]);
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
}
