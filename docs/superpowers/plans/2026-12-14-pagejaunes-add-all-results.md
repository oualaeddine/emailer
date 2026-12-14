# Pages Jaunes "add all results to a list" Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One button on the Pages Jaunes search page adds every company matching the active filters (all pages) to chosen lists, as a background import.

**Architecture:** `POST /api/v1/pagejaunes/import-all` creates an `ImportJob` in status `collecting` with lists + a preset EMAIL/SOCIETE mapping, and dispatches `CollectPageJaunesImportJob`. That job walks the source DB by keyset on `companies.id`, upserts the company cache, writes the CSV, then chains the existing `ParseImportFileJob` → `CommitImportJob`.

**Tech Stack:** Laravel 12 (PHP 8.2), queues on Horizon (`imports` queue), React + Fluent UI + Inertia, PHPUnit (MySQL test DB, sync queue).

**Spec:** `docs/superpowers/specs/2026-12-14-pagejaunes-add-all-results-design.md`

## Global Constraints

- Cap: refuse when more than **50 000** companies match (`422`, ask to narrow the filters).
- `update_existing = false`, `empty_values_overwrite = false` on the created job.
- Same permissions as `pagejaunes/import`: `RecipientsImport`; `RecipientsManage` when `new_list` is given.
- An empty filter set is refused (same rule as search).
- User-facing copy in French, in `resources/js/Lib/i18n/fr.ts`; server messages in French.

## Review Focus

- Form edited but not re-searched → the button must send `activeFilters` (what the count shows), not the form state. (Task 3)
- Same e-mail on two companies, or different case → one CSV row. (Task 2 test `test_collect_job_writes_deduplicated_csv_and_imports_into_lists`)
- Contact already in the base with a different company name → not overwritten, only added to the list. (Task 2, same test)
- Source DB down during the collect → job `failed` with an error row, not stuck in `collecting`. (Task 2 test `test_collect_job_marks_failed_when_source_unreachable`)
- Filters return companies but none has an e-mail → job `failed` with "Aucune adresse e-mail…". (Task 2 test `test_collect_job_fails_when_no_email`)

---

### Task 1: Endpoint + shared filter parsing + repository walk

**Files:**
- Create: `app/Modules/PageJaunesIntegration/Support/PageJaunesFilters.php`
- Create: `app/Modules/PageJaunesIntegration/Http/Controllers/PageJaunesImportAllController.php`
- Modify: `app/Modules/PageJaunesIntegration/Http/Controllers/PageJaunesSearchController.php` (use `PageJaunesFilters`)
- Modify: `app/Modules/PageJaunesIntegration/Repositories/PageJaunesCompanyRepository.php` (add `countFiltered`, `eachFilteredChunk`)
- Modify: `routes/api/pagejaunes.php`
- Test: `tests/Feature/Modules/PageJaunesIntegration/PageJaunesImportAllTest.php`

**Interfaces:**
- Produces: `PageJaunesFilters::fromRequest(Request $r): array` (same keys as today's search `$filters`, read with `$request->input()`), `PageJaunesFilters::hasAny(array $f): bool`.
- Produces: `PageJaunesCompanyRepository::countFiltered(array $filters): int`; `eachFilteredChunk(array $filters, int $chunkSize, callable $callback): void` (callback receives `Collection<PageJaunesCompanyDto>`, keyset on `companies.id` ascending).
- Produces: `CollectPageJaunesImportJob::__construct(int $importJobId, array $filters)` (class made in Task 2; Task 1 dispatches it).
- Produces: `PageJaunesImportAllController::MAX_COMPANIES = 50000`; job `original_filename = "PagesJaunes — {n} entreprises filtrées"`; mapping `[{column:0,header:'EMAIL',target:{type:attribute,attribute:EMAIL}},{column:1,header:'SOCIETE',target:{type:attribute,attribute:SOCIETE}}]`.

- [ ] Write tests (Queue::fake, repository mocked): `test_import_all_creates_collecting_job_and_dispatches_collect` (202, `data.status = collecting`, list_ids saved, `update_existing` false, job pushed with the filters), `test_import_all_requires_a_filter` (422), `test_import_all_requires_a_list` (422 on `list_ids`), `test_import_all_refuses_above_cap` (`countFiltered` → 50001 → 422), `test_import_all_refuses_when_nothing_matches` (0 → 422), `test_viewer_cannot_import_all` (403).
- [ ] Run, expect fail (404 route).
- [ ] Implement; the search controller keeps its behaviour (existing `PageJaunesFilterAndImportTest` stays green).
- [ ] Run `php artisan test --filter=PageJaunes` → pass.

### Task 2: `CollectPageJaunesImportJob`

**Files:**
- Create: `app/Modules/Importing/Jobs/CollectPageJaunesImportJob.php`
- Test: same test file

**Interfaces:**
- Consumes: `eachFilteredChunk`, `PageJaunesSyncService::upsertCompany(PageJaunesCompanyDto)`, `ParseImportFileJob(int)`, `CommitImportJob(int)`.
- Behaviour: queue `imports`, `tries = 1`, `timeout = 1800`. Chunk size 500. Writes `imports/{uuid}.txt` (`EMAIL;SOCIETE`, deduped by lower-cased e-mail, `FILTER_VALIDATE_EMAIL` only) on the `local` disk; sets `file_path`, `total_rows`, status `pending`; then `Bus::chain([new ParseImportFileJob($id), new CommitImportJob($id)])->dispatch()`. No e-mail → status `failed` + error `no_email`. Any throwable → `failed()` sets status `failed` + error `collect_failed`.

- [ ] Write tests (sync queue, repository mocked): `test_collect_job_writes_deduplicated_csv_and_imports_into_lists` (2 companies, shared e-mail in different case, one company with no e-mail; an existing recipient with another company name keeps it; job ends `completed`, list holds the 2 distinct recipients, cache rows exist), `test_collect_job_fails_when_no_email`, `test_collect_job_marks_failed_when_source_unreachable`.
- [ ] Run, expect fail; implement; run → pass.

### Task 3: UI

**Files:**
- Modify: `resources/js/Lib/api/pagejaunes.ts` (`importAllPageJaunesToLists(filters, list_ids, new_list): Promise<ImportJobV2>`; reuse `cleanParams` minus page/per_page)
- Modify: `resources/js/Pages/Recipients/PageJaunesSearch.tsx`
- Modify: `resources/js/Lib/i18n/fr.ts` (`pagejaunes.addAllResults`, `addAllDialogBody`, `addAllSubmit`, `addAllStarted`, `viewImports`; `imports.statusLabels.collecting = 'Collecte Pages Jaunes'`)

- [ ] Toolbar button "Ajouter les {count} résultats à une liste" when `searched && meta.total > 0`; dialog reused with a `mode: 'selected' | 'all'`; `all` sends `activeFilters`. Success banner with link to `/contacts/imports`.
- [ ] `npx tsc --noEmit` and `npm run build` → no errors.
- [ ] Check in the browser on the local app if it runs.
