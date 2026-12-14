# Pages Jaunes: add all filtered results to a list — design

Date: 2026-12-14 · Size: small change

## Intent

On the Pages Jaunes search page, after filtering, the user wants one button that adds
**every** matching company's e-mails to one or more lists — not only the companies ticked
by hand or the 25 on the current page. Results can be in the thousands, so the work runs
in the background.

## Goals / non-goals

- Goal: one click (plus the existing list dialog) adds all results of the active filters,
  across all pages, to the chosen lists.
- Goal: it shows up as a normal import (progress, created/updated/skipped summary,
  history entry, errors CSV) on the Imports page.
- Non-goal: changing the import wizard's Pages Jaunes tab or the existing
  "Assign to list" button for hand-picked companies (both stay as they are).
- Anti-goal: a "live" list that keeps syncing new Pages Jaunes companies later. This is a
  one-time snapshot of the results at the moment of the click.

## Approaches

- **A. Regular import (chosen).** The server re-runs the filters, builds the contacts and
  creates a Pages Jaunes `ImportJob` with the lists already chosen, then commits it through
  the existing `CommitImportJob`. Gets history, progress, summary and errors CSV for free;
  needs one new "collecting" stage before the commit.
- B. Separate background task reusing `PageJaunesImportController` logic in batches, with
  progress in cache. Less code, but nothing is kept once done and it duplicates import logic.

Chosen by the user: A.

## Design

**UI — `resources/js/Pages/Recipients/PageJaunesSearch.tsx`**
- New toolbar button "Ajouter les {count} résultats à une liste", shown when a search has
  run and `meta.total > 0`. Opens the **same** list dialog as today (existing lists +
  new list); the dialog text states that N companies match and those without e-mail are
  skipped.
- Submitting sends the **active** filters (`activeFilters`, not the unsaved form state)
  plus `list_ids` / `new_list`. On success: success banner "Import lancé" with a link to the
  Imports page; the dialog closes.

**API — `POST /api/v1/pagejaunes/import-all`** (in `routes/api/pagejaunes.php`)
- Body: the same filter fields as `GET pagejaunes/search`, plus `list_ids`, `new_list`.
- Same permission checks as the existing `pagejaunes/import` (RecipientsImport;
  RecipientsManage when creating a list). Same "at least one list or a new list" rule.
- Refuses an empty filter set (same rule as search: no filter → no results).
- Filter parsing is shared with `PageJaunesSearchController` (extract it, don't copy it).
- Creates an `ImportJob`: `source_type = pagejaunes`, status `collecting`, a readable
  `original_filename` (e.g. "PagesJaunes — 1 240 entreprises filtrées"), `list_ids` /
  `new_list`, mapping preset to `EMAIL → email`, `SOCIETE → company_name`.
  Returns 202 with the job.

**Background — new `CollectPageJaunesImportJob`** (queue `imports`)
1. Pages through `PageJaunesCompanyRepository::searchFiltered` with the stored filters in
   large chunks, collecting companies that have at least one e-mail.
2. Upserts those companies into `pagejaunes_company_cache` (via `PageJaunesSyncService`) so
   the commit links recipients to their company, as the current flow does.
3. Writes the `EMAIL;SOCIETE` CSV (deduplicated by e-mail, invalid e-mails dropped), sets
   `total_rows`, flips the status to `importing`, and dispatches `CommitImportJob`.
4. On error (source DB unreachable, etc.): status `failed` with the reason in `summary`,
   visible on the Imports page.
5. No e-mails found → status `failed` with "Aucune adresse e-mail…" (same message family
   as today).

**Imports page** — add the `collecting` status label (fr/ar) in `t.imports.statusLabels`.

## Calls made by Claude (to check)

- `update_existing = false`, `empty_values_overwrite = false`: existing contacts keep
  their data and are just added to the lists.
- Safety cap: 50 000 matching companies. Above that the endpoint refuses and asks to narrow
  the filters (protects the shared 2-core server).
- Companies without e-mail are silently skipped; the summary count shows what was added.

## Left to the builder

- Chunk size and whether offset paging on the source DB is fast enough at the cap, or
  needs keyset paging on company id.
- Whether the Imports page needs polling to show `collecting → importing` live.
- Tests: endpoint validation/permissions, the collect job (filters → CSV → commit
  dispatched), failure path.
