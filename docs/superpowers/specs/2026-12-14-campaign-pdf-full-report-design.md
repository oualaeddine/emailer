# Rapport PDF de campagne : inclure toutes les informations

**Date :** 2026-12-14
**Statut :** implémenté (voir §10 pour les écarts avec ce document)
**Concerne :** `GET /campaigns/{campaign}/report/pdf` (bouton **Rapport PDF** de la page rapport)

## 1. Le problème

Le PDF ne montre aujourd'hui qu'une page : 4 KPI, 4 lignes de détail et 2 graphiques
(barres + camembert), tous tirés de `ReportQueryService::globalStats()`.

La page rapport web, elle, a 5 onglets (Vue d'ensemble, Délivrabilité, Ouvertures,
Clics, Désinscriptions) avec environ 25 KPI, 6 graphiques, 9 tableaux, une chronologie,
un test A/B et des sélecteurs. Le PDF n'en reprend presque rien.

**Objectif :** le PDF contient tout ce que contient la page web, sous forme statique,
**avec la structure et le style actuels**. La page 1 ne change pas. Les pages suivantes
reprennent les mêmes composants visuels.

Fichiers actuels :

| Rôle | Fichier |
|---|---|
| Données + SVG | [CampaignPdfReportService.php](../../../app/Modules/Reporting/Services/CampaignPdfReportService.php) |
| Gabarit Blade | [campaign-pdf.blade.php](../../../resources/views/reports/campaign-pdf.blade.php) |
| Contrôleur | [ReportExportController.php](../../../app/Modules/Reporting/Http/Controllers/ReportExportController.php) (`campaignPdf`) |
| Bouton | [ExportButton.tsx](../../../resources/js/Components/Reports/ExportButton.tsx) (`PdfExportButton`) |
| Source de toutes les données | [ReportQueryService.php](../../../app/Modules/Reporting/Services/ReportQueryService.php) (`overview`, `deliverability`, `opens`, `unsubscriptions`, `links`) |

## 2. Règles de design à conserver

Tout nouvel élément réutilise les classes CSS existantes du gabarit. Ne créez pas de
nouveau style visuel.

| Élément | Classe existante | Rendu |
|---|---|---|
| Bandeau de titre | `.banner` | fond `#ffee00`, texte `#9c0006`, gras, centré |
| Titre de section | `.section-header` | fond `#2d2d2d`, texte blanc, MAJUSCULES |
| Paires libellé / valeur | `.info-table` + `.info-label` | libellé gras, 175 px |
| Ligne de KPI | `.kpi-table` / `.kpi-label` / `.kpi-value` | fond `#fbf1f1`, valeur rouge `#d0232b`, 4 colonnes |
| Tableau de données | `.details-table` | en-tête jaune `#ffee00` / `#9c0006`, nombres à droite, colonne remarque `#f8f9fa` |
| Cadre de 2 graphiques | `.charts-box` + `.left-chart` | bordure `#a6a6a6`, 2 colonnes de 50 % |
| Espacement | `.section-spacer` | 14 à 20 px |

Graphiques SVG (comme `buildBarChartSvg` / `buildPieChartSvg`) :

- canvas `320×245`, police `DejaVu Sans`, titre 12 px gras `#111111`, texte 7,5 à 9 px `#222222` ;
- grilles `#868686` 0,7 px, échelle via `niceScale()` ;
- barres `#4F81BD` avec ombre `#D0D7DE` décalée de 2 px ;
- palette des séries, dans l'ordre : `#4F81BD`, `#C0504D`, `#9BBB59`, `#8064A2`, `#4BACC6`, `#F79646`
  (les 3 premières sont déjà utilisées ; les 3 suivantes viennent de la même palette Office) ;
- encodage en data URI base64 via `svgDataUri()`, affiché avec `<img class="chart-img">`.

Pour un graphique pleine largeur, utilisez un canvas `640×245` dans une `.charts-box`
à une seule cellule (`colspan`).

Libellés en français, nombres au format `number_format($v, 0, ',', ' ')`, pourcentages
`75,9%`, dates `d/m/Y H:i` dans le fuseau de la campagne (`$campaign->timezone`, sinon
`Africa/Algiers`), comme le fait déjà le service.

## 3. Plan du PDF complet

Chaque bloc ci-dessous suit le même schéma : `.section-header`, puis ligne de KPI et/ou
tableau et/ou `.charts-box`. Les sections sans données sont **omises** (pas de tableau vide),
sauf indication contraire.

### Page 1 : Synthèse (inchangée)

Logos, bandeau, INFORMATIONS GÉNÉRALES, KPI, STATISTIQUES DÉTAILLÉES, 2 graphiques.

Ajouts dans **INFORMATIONS GÉNÉRALES** (mêmes lignes `.info-table`), source `header()` :

| Libellé | Champ |
|---|---|
| Expéditeur : | `sender.name` + `<sender.email>` |
| Texte d'aperçu : | `preview_text` (ligne omise si vide) |
| Statut : | `brevo_status` traduit (mêmes libellés que la page web) |
| Fin d'envoi : | `completed_at` |
| Tags : | `tags` joints par `, ` (ligne omise si vide) |
| Lien de la version en ligne : | `share_link` |

**Correction du camembert « Répartition des Statuts » :** il additionne aujourd'hui
`delivered + opened + invalid`, or les ouverts font partie des livrés : ils sont comptés deux fois.
Gardez le même graphique, les mêmes couleurs et la même légende, mais avec des parts exclusives :

| Part | Valeur | Couleur |
|---|---|---|
| Livrés non ouverts | `delivered - uniqueViews` | `#4F81BD` |
| Emails Ouverts | `uniqueViews` | `#C0504D` |
| Emails Invalides / NPAI | `hardBounces + softBounces` | `#9BBB59` |
| Autres non livrés (différés, en file) | `max(0, sent - delivered - invalid)` | `#8064A2` (omise si 0) |

Les KPI de la page 1 gardent leur calcul actuel (taux d'ouverture rapporté aux **envoyés**,
verrouillé par `CampaignPdfReportTest::test_builds_view_data_matching_email_report_metrics`).
La page web calcule le taux d'ouverture sur les **livrés**. La section 2 du PDF affiche
le taux web sous le libellé exact « Taux d'ouverture (sur livrés) », pour que les deux
valeurs ne se contredisent pas.

### Section 2 : VUE D'ENSEMBLE (`overview()`)

Commencez sur une nouvelle page (`page-break-before: always`).

1. **INDICATEURS DE PERFORMANCE** : 2 lignes `.kpi-table` de 4 cases :
   - Livrés · Taux d'ouverture (sur livrés) · Taux de clic · Taux de clic / ouverture
   - Désinscriptions · Plaintes · Restants · Ignorés (liste noire)

   Sous chaque taux, en petit texte gris (`#666666`, 9 px), l'écart à la moyenne du compte sur
   90 jours, issu de `vs_account_average` : « +3,2 pts vs moyenne ». C'est l'équivalent statique
   de la bulle d'info des `KpiTile`.
2. **Note Apple MPP** : si `apple_mpp_note` est vrai, ajoutez un paragraphe `.note` reprenant
   le texte de [AppleMppNote.tsx](../../../resources/js/Components/Reports/AppleMppNote.tsx)
   (`appleMppOpens`, `trackableViews`).
3. **TEST A/B** : seulement si `ab_test` n'est pas `null`. Ajoutez un `.details-table`
   avec les colonnes Variante · Objet · Envoyés · Ouvertures uniques · Taux d'ouverture · Clics uniques · Taux de clic · Gagnant (✓).
   Au-dessus, une ligne `.info-table` : phase, critère, gagnant choisi le … (auto / manuel).
4. **PERFORMANCE DANS LE TEMPS** : un graphique en courbes pleine largeur (nouveau
   `buildLineChartSvg`) avec les séries Ouvertures uniques `#4F81BD`, Clics uniques `#C0504D` et
   Désinscriptions `#9BBB59`, plus une légende comme celle du camembert. Granularité : voir §4.
   Ajoutez en dessous le `.details-table` des points (Date · Envoyés · Livrés · Ouvertures uniques ·
   Clics uniques · Désinscriptions · Rebonds), comme le bouton « Afficher le tableau » du web.
5. **AUDIENCE** : `.info-table` avec les listes, les listes d'exclusion, les segments et les segments exclus
   (nom + nombre de contacts), puis le total des destinataires.
   Ensuite, le `.details-table` « Performance par liste / segment » issu de `campaignStats` :
   Nom · Envoyés · Livrés · Ouvertures uniques · Taux d'ouverture · Clics uniques · Désinscriptions.
6. **CHRONOLOGIE** : `.details-table` de `timeline` avec Date · Action (libellés de
   `fr.campaignReport.timelineActions`) · Par (`actor.name` ou « Système »).
7. **APPAREILS (OUVERTURES)** : camembert (réutilisez `buildPieChartSvg`, généralisé en
   `pie(array $slices, string $title)`) pour Ordinateur / Mobile / Tablette / Inconnu, avec la
   somme de `uniqueViews` par appareil (`statsByDevice[device][client].uniqueViews`).
   Placez-le dans une `.charts-box` à côté du graphique de la section 4.3 (Clics par appareil), pour remplir les 2 colonnes.
8. **TOP 10 DES LIENS** : `.details-table` avec # · URL (tronquée à 70 caractères, libellé dessous
   si présent) · Clics uniques · Clics totaux · Part (%).

### Section 3 : DÉLIVRABILITÉ (`deliverability()`)

1. **KPI** : 2 lignes de 4 : Livrés · Taux de livraison · Hard bounces (% des envoyés) · Soft bounces (%) ;
   Bloqués (liste de suppression) · Différés · En file · Taux de plainte.
2. **Graphiques** (`.charts-box`, 2 colonnes) :
   - gauche : barres « Rebonds par type » (Hard / Soft), avec le style de barres existant ;
   - droite : barres horizontales « Top 5 des motifs de rebond » (nouveau `buildHBarChartSvg`).
3. **MOTIFS DE REBOND** : `.details-table` avec Type (Hard / Soft) · Motif · Nombre, triés par nombre
   décroissant, 20 lignes maximum (l'API en renvoie 50). Voir §4 pour le filtre Tous / Hard / Soft.
4. **PAR COMPTE SMTP** : `.details-table` avec Compte · Envoyés · Livrés · Taux de livraison · Hard · Soft.
5. **PAR DOMAINE** : `.details-table` de `statsByDomain` (top 25, déjà limité par le service) :
   Domaine · Envoyés · Livrés · Hard · Soft · Ouvertures uniques · Clics uniques.

### Section 4 : OUVERTURES (`opens()`)

1. **KPI** : Ouvertures uniques · Ouvertures totales · Taux d'ouverture · Ouvertures estimées (MPP).
2. **OUVERTURES PAR HEURE DE LA JOURNÉE** : barres pleine largeur, 24 colonnes (0 h à 23 h, fuseau
   de la campagne) depuis `by_hour_of_day`, avec le style de barres existant. Mettez en évidence l'heure maximale
   en `#C0504D`.
3. **Graphiques** (`.charts-box`) : à gauche, le camembert Appareils (s'il n'est pas déjà en §2.7, sinon
   « Clics par appareil », voir §5.3) ; à droite, les barres horizontales « Top 8 des clients e-mail / navigateurs »
   depuis `statsByBrowser` (`uniqueViews`).
4. **PAR CLIENT E-MAIL** : `.details-table` avec Client · Ouvertures · Ouvertures uniques · Clics uniques (top 15).
5. **PAR DOMAINE (ENGAGEMENT)** : Domaine · Livrés · Ouvertures uniques · Taux d'ouverture · Clics uniques.
6. **PAR PAYS** : Pays (nom en français à partir du code ISO, `unknown` → « Inconnu ») ·
   Ouvertures uniques · Clics uniques (top 15).

### Section 5 : CLICS (`links()` + `globalStats()` + `rates()`)

N'appelez **pas** `ReportQueryService::clicks()` : elle rend le HTML de la carte des clics
(`RenderingPipeline::clickMapHtml`), coûteux et inutile en PDF. Assemblez plutôt :
`links($campaign)` (toutes les lignes), `globalStats`, `rates`, `averages()` et les
`statsByDevice` / `statsByBrowser` déjà obtenus par `opens()`.

1. **KPI** : Clics uniques · Clics totaux (`$campaign->total_clicks`) · Cliqueurs · Taux de clic / ouverture.
2. **CLICS PAR LIEN** : `.details-table` complet (et pas seulement le top 10), plus des barres horizontales
   « Top 8 des liens » (libellé ou URL courte).
3. **CLICS PAR APPAREIL** : camembert de `uniqueClicks` par appareil.
4. **Carte des clics** : non reproductible en PDF. Ajoutez une ligne `.note` : « Carte des clics
   interactive disponible dans le rapport en ligne », avec `share_link` / l'URL de la page rapport.

### Section 6 : DÉSINSCRIPTIONS (`unsubscriptions()`)

1. **KPI** : Désinscriptions · Taux de désinscription · Plaintes · Taux de plainte.
2. **PAR LISTE** : `.details-table` avec Liste · Désinscriptions · Plaintes.
3. **MOTIFS** : `reasons` est toujours `[]` aujourd'hui. Gardez le bloc (barres horizontales + tableau) pour
   le jour où il sera rempli, mais omettez-le tant qu'il est vide.
4. **Désinscrits récents** : `recent` contient des e-mails et des noms, donc des **données personnelles**. Ne les mettez **pas**
   dans le PDF par défaut, car le PDF est fait pour être envoyé au client. Voir l'option `include_contacts` en §5.

### Pied de page (toutes les pages)

« Rapport de performance – {nom de campagne} · Généré le {date} · Page X / Y », en 8 px gris,
via `$dompdf->getCanvas()->page_text(...)` après `render()` (dompdf ne gère pas `counter(pages)` en CSS).

## 4. Sélecteurs et listes déroulantes de la page web

Un PDF n'est pas interactif. Chaque sélecteur du web est remplacé par son contenu affiché d'un coup :

| Sélecteur web | Composant | Dans le PDF |
|---|---|---|
| Onglets du rapport (5) | `Report.tsx` `TabList` | Toutes les sections, l'une après l'autre (§3) |
| **Par heure / Par jour** | `TimeSeriesChart` | Granularité automatique : par heure si les points couvrent ≤ 72 h (`timeseries.granularity === 'hour'` et aucun point `day`), sinon par jour (regroupez les points horaires par jour). Le titre l'indique : « … (par heure) » ou « … (par jour) ». |
| **Graphique / Tableau** | `TableToggle` | Les deux : le graphique, puis le tableau de données |
| **Tous / Hard / Soft** (rebonds) | `DeliverabilityTab` | Un seul tableau avec une colonne Type, plus le graphique Hard vs Soft |
| **Voir les contacts** (menu des métriques) | `ViewContactsButton` | Non inclus (données personnelles) : seuls les totaux de chaque métrique apparaissent dans les KPI |
| **Comparer** | `CompareDrawer` | Hors périmètre (le PDF porte sur une seule campagne) |
| **Voir l'e-mail** | `EmailPreviewDialog` | Optionnel : vignette `thumbnail_url` (si stockée localement, en data URI) dans INFORMATIONS GÉNÉRALES |
| Bulles d'info des KPI (moyenne du compte) | `KpiTile` | Texte « ±x pts vs moyenne » sous le KPI |

## 5. Nouvelle liste déroulante : contenu du PDF

Remplacez le bouton simple **Rapport PDF** par un `Menu` Fluent UI, sur le modèle de
[ViewContactsButton.tsx](../../../resources/js/Components/Reports/ViewContactsButton.tsx) :

```
[📄 Rapport PDF ▾]
   ├─ Rapport complet            → ?sections=all            (par défaut)
   ├─ Synthèse (1 page)          → ?sections=summary        (PDF actuel)
   ├─ ──────────
   ├─ Personnaliser…             → boîte de dialogue avec des cases à cocher :
   │      ☑ Vue d'ensemble  ☑ Délivrabilité  ☑ Ouvertures  ☑ Clics  ☑ Désinscriptions
   │      ☐ Inclure la liste des désinscrits (données personnelles)
   │      Entreprise / Organisme : [__________]   (paramètre `organization` déjà accepté)
   │      [Annuler] [Télécharger]
```

Back-end, dans `ReportExportController::campaignPdf` :

```php
$validated = $request->validate([
    'organization'     => ['nullable', 'string', 'max:255'],
    'sections'         => ['nullable', 'array'],            // ou une chaîne : 'all' | 'summary'
    'sections.*'       => ['string', Rule::in(['overview', 'deliverability', 'opens', 'clicks', 'unsubscriptions'])],
    'include_contacts' => ['nullable', 'boolean'],
]);
```

- La synthèse (page 1) est **toujours** incluse.
- Sans paramètre `sections` : rapport complet. Ce choix change le comportement par défaut du bouton actuel ;
  le menu le montre clairement à l'utilisateur.
- `include_contacts=1` ajoute le tableau « Désinscrits récents » (E-mail · Nom · Date) et doit être journalisé :
  ajoutez `include_contacts` aux métadonnées de `report.exported`. Il demande en plus la permission de voir les contacts,
  si elle existe (à vérifier dans `PermissionName`).
- Enregistrez `sections` dans les métadonnées de l'audit.

Front-end : `downloadReportPdf(campaignId, filename, { sections, includeContacts, organization })`
dans [reports.ts](../../../resources/js/Lib/api/reports.ts). Ajoutez les libellés dans `fr.ts`
(`campaignReport.pdfMenu.*`) et **en arabe** (fichier i18n `ar` correspondant).

## 6. Changements de code

### `CampaignPdfReportService`

```php
public function render(Campaign $campaign, ?string $organization = null, array $options = []): string
public function buildViewData(Campaign $campaign, ?string $organization = null, array $options = []): array
```

- Gardez **toutes les clés actuelles** de `buildViewData` (`kpis`, `rows`, `barChartSvg`, `pieChartSvg`, …),
  car les tests existants les vérifient. Ajoutez une clé par section : `overview`, `deliverability`,
  `opens`, `clicks`, `unsubscriptions`. Chacune vaut `null` si la section n'est pas demandée et contient
  des valeurs **déjà formatées** (chaînes) et des SVG en data URI. Le Blade ne fait aucun calcul.
- Appelez `ReportQueryService` une seule fois par section, et `globalStats()` une seule fois, puis passez le résultat
  (aujourd'hui chaque méthode d'onglet le recalcule ; les moyennes sont déjà en cache pendant 1 h).
- Ajoutez une limite de lignes par tableau (constantes `MAX_LINKS = 50`, `MAX_DOMAINS = 25`,
  `MAX_BOUNCE_REASONS = 20`, `MAX_CLIENTS = 15`, `MAX_COUNTRIES = 15`, `MAX_TIMESERIES_ROWS = 48`)
  pour borner la taille et le temps de rendu de dompdf.

### Nouveau `App\Modules\Reporting\Support\PdfChartSvg`

Sortez les générateurs SVG du service vers une classe sans état, pour les tester un par un :

| Méthode | Remplace / ajoute | Utilisée par |
|---|---|---|
| `bar(array $bars, string $title, string $xLabel, string $yLabel, int $width = 320): string` | `buildBarChartSvg` généralisé | page 1, rebonds, heure de la journée (640 px) |
| `pie(array $slices, string $title): string` | `buildPieChartSvg` généralisé | page 1, appareils (ouvertures / clics) |
| `line(array $series, array $xLabels, string $title, int $width = 640): string` | nouveau | performance dans le temps |
| `hbar(array $bars, string $title): string` | nouveau (style de [HorizontalBars.tsx](../../../resources/js/Components/Reports/HorizontalBars.tsx)) | motifs de rebond, clients, liens |
| `niceScale(int $max): array` | déplacé tel quel | tous |

Échappez tout texte avec `htmlspecialchars(..., ENT_XML1, 'UTF-8')`, comme aujourd'hui :
URL, noms de liste et motifs de rebond viennent des utilisateurs ou des serveurs SMTP.

### `campaign-pdf.blade.php`

- Ne touchez pas à la page 1, à part les lignes ajoutées dans INFORMATIONS GÉNÉRALES.
- Ajoutez un partial par section : `resources/views/reports/pdf/_overview.blade.php`,
  `_deliverability`, `_opens`, `_clicks`, `_unsubscriptions`, et des partials réutilisables
  `_kpi-row.blade.php` (4 cases), `_table.blade.php` (en-têtes + lignes + colonnes numériques)
  et `_charts.blade.php` (1 ou 2 graphiques).
- Ajoutez au `<style>` uniquement :

  ```css
  .page-break { page-break-before: always; }
  .keep-together { page-break-inside: avoid; }
  .kpi-delta { display: block; font-size: 9px; font-weight: normal; color: #666666; padding-top: 2px; }
  .note { font-size: 9.5px; color: #666666; padding: 6px 2px; }
  .details-table thead { display: table-header-group; }   /* en-têtes répétés sur chaque page */
  ```
- Enveloppez chaque titre de section et son premier bloc dans `.keep-together`, pour qu'un titre ne
  reste pas seul en bas de page.

### Limites de dompdf à respecter

- Pas de flexbox ni de grid : mise en page uniquement en `<table>`, comme aujourd'hui.
- Pas de JavaScript : tous les graphiques sont des SVG générés en PHP.
- `isRemoteEnabled` reste à `false` : les images (logos, vignette) sont lues en local et encodées en data URI.
- Pour les caractères arabes ou spéciaux dans les noms de liste, `DejaVu Sans` les couvre ; ne changez pas de police.

## 7. Tests

Gardez les 7 tests existants verts. Ajoutez :

- `tests/Unit/Reporting/PdfChartSvgTest.php` : chaque méthode renvoie un SVG valide
  (`simplexml_load_string`), gère les valeurs nulles ou vides (pas de division par zéro) et échappe `<&>`.
- Dans `CampaignPdfReportTest` (réutilisez `SeedsReportData`) :
  - `sections=summary` : le PDF ne contient que les clés de la page 1 (les clés de section valent `null`) ;
  - par défaut : les 5 sections sont présentes et `opens.kpis[0]` = ouvertures uniques formatées ;
  - camembert de la page 1 : la somme des parts vaut `sent` (plus de double comptage) ;
  - `ab_test` absent : pas de section A/B ;
  - `include_contacts` absent : aucun e-mail de destinataire dans le HTML rendu (`view(...)->render()`) ;
  - `sections[]=foo` → 422 ;
  - audit : `report.exported` contient `sections` et `include_contacts`.
- Performance : une campagne avec 50 liens, 25 domaines et 72 points horaires se génère en moins de 5 s
  (le dépassement de temps de dompdf est le risque principal).

## 8. Documentation

- Mettez à jour les pages d'aide `resources/docs/fr/pages/campaign-report.md` **et**
  `resources/docs/ar/pages/campaign-report.md` (menu Rapport PDF : complet, synthèse, personnaliser).
- Ajoutez une ligne dans [25-reporting.md](../../25-reporting.md) sur le PDF et ses paramètres.
- Ajoutez une entrée dans [49-notes-de-version.md](../../49-notes-de-version.md).

## 9. Critères d'acceptation

- [ ] La page 1 du PDF complet est identique à celle d'aujourd'hui, à part les lignes d'informations ajoutées et le camembert corrigé.
- [ ] Chaque KPI, graphique et tableau des 5 onglets web a son équivalent dans le PDF (§3), sauf la carte des clics, la comparaison et la liste des contacts (exclus volontairement, §4).
- [ ] Les nombres du PDF correspondent à ceux de la page web pour la même campagne (même source : `ReportQueryService`).
- [ ] Tous les nouveaux éléments utilisent les styles du §2. Aucune nouvelle couleur en dehors de la palette listée.
- [ ] Le menu **Rapport PDF** propose Complet / Synthèse / Personnaliser, en français et en arabe.
- [ ] Aucune donnée personnelle dans le PDF sans `include_contacts`, et ce choix est journalisé.
- [ ] Aucun tableau vide : une section sans données est omise.

## 10. Écarts de l'implémentation

- **Partials Blade :** au lieu d'un partial par onglet, chaque partie est une liste de blocs (`header`, `kpis`, `table`,
  `charts`, `info`, `note`) préparée par `CampaignPdfReportService` et rendue par un seul
  `reports/pdf/_section.blade.php` (+ `_kpi-rows`, `_table`, `_charts`). Le Blade ne calcule rien.
- **Valeur par défaut :** `buildViewData()` / `render()` sans `sections` produisent la synthèse seule (les tests unitaires
  existants en dépendent) ; c'est le contrôleur qui choisit « toutes les parties » quand le paramètre est absent.
- **Page 1 :** les informations ajoutées sont affichées deux par ligne et le lien miroir signé devient un lien court
  « Ouvrir l'e-mail en ligne », sinon les deux graphiques passaient en page 2.
- **Vue d'ensemble :** le camembert des appareils est accompagné d'un graphique « Entonnoir d'engagement »
  (Délivrés → Ouvertures → Clics → Désinscriptions) au lieu d'être couplé à la partie Clics.
- **Libellés :** l'interface n'a qu'un dictionnaire (`fr.ts`) ; l'arabe est ajouté dans la page d'aide seulement.
- **Non fait :** vignette de l'e-mail en page 1, entrée dans `49-notes-de-version.md` (document d'annonce de mise en service, pas un journal des versions).
- **Tests existants corrigés :** trois tests de `CampaignPdfReportTest` échouaient déjà avant ce travail
  (colonne d'audit `subject_id` → `auditable_id`, rôle `Analyst` inexistant → `Viewer`, totaux lus dans `campaign_stats_hourly`).
