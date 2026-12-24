<?php

namespace Tests\Feature\Modules\PageJaunesIntegration;

use App\Domain\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Importing\Jobs\CollectPageJaunesImportJob;
use App\Modules\Importing\Models\ImportJob;
use App\Modules\PageJaunesIntegration\DataTransferObjects\PageJaunesCompanyDto;
use App\Modules\PageJaunesIntegration\DataTransferObjects\PageJaunesEmailDto;
use App\Modules\PageJaunesIntegration\Models\PageJaunesCompanyCache;
use App\Modules\PageJaunesIntegration\Repositories\PageJaunesCompanyRepository;
use App\Modules\PageJaunesIntegration\Services\PageJaunesSyncService;
use App\Modules\Recipients\Models\Recipient;
use App\Modules\Recipients\Models\RecipientList;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PageJaunesImportAllTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_import_all_creates_collecting_job_and_dispatches_collect(): void
    {
        Queue::fake();
        $this->mockRepository(count: 3);
        $admin = $this->admin();
        $list = $this->list($admin);

        $response = $this->actingAs($admin)->postJson('/api/v1/pagejaunes/import-all', [
            'wilaya' => 'Bejaia',
            'is_producer' => true,
            'list_ids' => [$list->uuid],
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('data.status', 'collecting')
            ->assertJsonPath('data.source_type', 'pagejaunes')
            ->assertJsonPath('data.list_ids', [$list->uuid])
            ->assertJsonPath('data.update_existing', false)
            ->assertJsonPath('data.original_filename', 'PagesJaunes — 3 entreprises filtrées');

        Queue::assertPushed(CollectPageJaunesImportJob::class, function (CollectPageJaunesImportJob $job): bool {
            return $job->filters['wilaya'] === 'Bejaia' && $job->filters['is_producer'] === true;
        });
    }

    public function test_wizard_select_all_needs_no_list_and_does_not_commit(): void
    {
        Queue::fake();
        $this->mockRepository(count: 312);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/api/v1/pagejaunes/import-all', ['wilaya' => 'Bejaia', 'wizard' => true])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'collecting')
            ->assertJsonPath('data.list_ids', [])
            ->assertJsonPath('data.mapping', []);

        Queue::assertPushed(CollectPageJaunesImportJob::class, fn (CollectPageJaunesImportJob $job): bool => $job->commit === false);
        $this->assertFalse(ImportJob::query()->sole()->isWizardJob());
    }

    public function test_wizard_select_all_collects_every_page_then_waits_for_the_next_steps(): void
    {
        $admin = $this->admin();
        // 60 companies in 3 chunks: more than the 25 of one results page.
        $chunks = array_chunk(array_map(
            fn (int $i): PageJaunesCompanyDto => $this->company($i, "Société {$i}", ["contact{$i}@exemple.dz"]),
            range(1, 60),
        ), 20);
        $this->mockRepository(count: 60, chunks: $chunks);

        $id = $this->actingAs($admin)->postJson('/api/v1/pagejaunes/import-all', ['wilaya' => 'Alger', 'wizard' => true])
            ->assertStatus(202)->json('data.id');

        $this->actingAs($admin)->getJson("/api/v1/import-jobs/{$id}")
            ->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.total_rows', 60);
        $this->assertSame(0, Recipient::query()->count());

        $mapping = $this->actingAs($admin)->getJson("/api/v1/import-jobs/{$id}/preview")
            ->assertOk()->assertJsonPath('data.total_rows', 60)->json('data.suggested_mapping');
        $list = $this->list($admin);
        $this->actingAs($admin)->putJson("/api/v1/import-jobs/{$id}/mapping", ['mapping' => $mapping])->assertOk();
        $this->actingAs($admin)->putJson("/api/v1/import-jobs/{$id}/settings", ['list_ids' => [$list->uuid], 'update_existing' => true])->assertOk();
        $this->actingAs($admin)->postJson("/api/v1/import-jobs/{$id}/commit")->assertStatus(202);

        $this->assertSame(60, $list->recipients()->count());
    }

    public function test_an_import_still_collecting_cannot_be_edited_or_previewed(): void
    {
        $admin = $this->admin();
        $job = $this->collectingJob($admin, $this->list($admin));

        $this->actingAs($admin)->getJson("/api/v1/import-jobs/{$job->uuid}/preview")->assertStatus(409);
        $this->actingAs($admin)->putJson("/api/v1/import-jobs/{$job->uuid}/mapping", ['mapping' => CollectPageJaunesImportJob::MAPPING])
            ->assertStatus(409);
    }

    public function test_import_all_requires_a_filter(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/api/v1/pagejaunes/import-all', [
            'list_ids' => [$this->list($admin)->uuid],
        ])->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_import_all_does_not_count_has_email_alone_as_a_filter(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/api/v1/pagejaunes/import-all', [
            'has_email' => 1,
            'list_ids' => [$this->list($admin)->uuid],
        ])->assertStatus(422)->assertJsonValidationErrors('filters');

        Queue::assertNothingPushed();
    }

    public function test_import_all_requires_a_list(): void
    {
        Queue::fake();

        $this->actingAs($this->admin())->postJson('/api/v1/pagejaunes/import-all', ['wilaya' => 'Bejaia'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('list_ids');
    }

    public function test_import_all_refuses_above_cap(): void
    {
        Queue::fake();
        $this->mockRepository(count: 50001);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/api/v1/pagejaunes/import-all', [
            'wilaya' => 'Alger',
            'list_ids' => [$this->list($admin)->uuid],
        ])->assertStatus(422)->assertJsonValidationErrors('filters');

        $this->assertSame(0, ImportJob::query()->count());
    }

    public function test_import_all_refuses_when_nothing_matches(): void
    {
        Queue::fake();
        $this->mockRepository(count: 0);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/api/v1/pagejaunes/import-all', [
            'wilaya' => 'Alger',
            'list_ids' => [$this->list($admin)->uuid],
        ])->assertStatus(422)->assertJsonValidationErrors('filters');
    }

    public function test_viewer_cannot_import_all(): void
    {
        Queue::fake();
        $viewer = User::factory()->withRole(RoleName::Viewer)->create();

        $this->actingAs($viewer)->postJson('/api/v1/pagejaunes/import-all', [
            'wilaya' => 'Alger',
            'list_ids' => [$this->list($this->admin())->uuid],
        ])->assertForbidden();
    }

    public function test_collect_job_writes_deduplicated_csv_and_imports_into_lists(): void
    {
        $admin = $this->admin();
        $list = $this->list($admin);
        $existing = Recipient::factory()->create(['email' => 'shared@atlas.dz', 'company_name' => 'Nom existant']);

        $this->mockRepository(chunks: [[
            $this->company(101, 'Atlas BTP', ['contact@atlas.dz', 'shared@atlas.dz']),
            $this->company(102, 'Atlas Bis', ['SHARED@atlas.dz']),
            $this->company(103, 'Sans Email', []),
        ]]);

        $job = $this->collectingJob($admin, $list);
        CollectPageJaunesImportJob::dispatch($job->id, ['wilaya' => 'Alger']);

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertSame(2, $job->total_rows);

        $memberEmails = $list->recipients()->pluck('email')->map(fn ($e) => mb_strtolower($e))->sort()->values()->all();
        $this->assertSame(['contact@atlas.dz', 'shared@atlas.dz'], $memberEmails);

        $this->assertSame('Nom existant', $existing->fresh()->company_name);
        $this->assertSame(1, Recipient::query()->whereRaw('LOWER(email) = ?', ['shared@atlas.dz'])->count());
        $this->assertTrue(PageJaunesCompanyCache::query()->where('pagejaunes_company_id', 101)->exists());
    }

    public function test_collect_job_fails_when_no_email(): void
    {
        $admin = $this->admin();
        $this->mockRepository(chunks: [[$this->company(103, 'Sans Email', [])]]);

        $job = $this->collectingJob($admin, $this->list($admin));
        CollectPageJaunesImportJob::dispatch($job->id, ['wilaya' => 'Alger']);

        $job->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertTrue($job->errors()->where('error_code', 'no_email')->exists());
    }

    public function test_collect_job_marks_failed_when_source_unreachable(): void
    {
        $admin = $this->admin();
        $mock = Mockery::mock(PageJaunesCompanyRepository::class);
        $mock->shouldReceive('eachFilteredChunk')->andThrow(new RuntimeException('SQLSTATE[HY000] [2002] Connection refused'));
        $this->app->instance(PageJaunesCompanyRepository::class, $mock);

        $job = $this->collectingJob($admin, $this->list($admin));

        try {
            CollectPageJaunesImportJob::dispatch($job->id, ['wilaya' => 'Alger']);
        } catch (RuntimeException) {
            // the sync queue rethrows after failed() ran
        }

        $job->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertTrue($job->errors()->where('error_code', 'collect_failed')->exists());
    }

    public function test_a_duplicate_collect_run_does_nothing(): void
    {
        $admin = $this->admin();
        $this->mockRepository(chunks: [[$this->company(101, 'Atlas BTP', ['contact@atlas.dz'])]]);

        $job = $this->collectingJob($admin, $this->list($admin));
        $job->update(['started_at' => now()]); // a first run already claimed it

        CollectPageJaunesImportJob::dispatch($job->id, ['wilaya' => 'Alger']);

        $job->refresh();
        $this->assertSame('collecting', $job->status);
        $this->assertNull($job->file_path);
    }

    public function test_failed_leaves_an_import_that_moved_on_untouched(): void
    {
        $admin = $this->admin();
        $job = $this->collectingJob($admin, $this->list($admin));
        $job->update(['status' => 'completed']);

        (new CollectPageJaunesImportJob($job->id, ['wilaya' => 'Alger']))->failed(new RuntimeException('max attempts'));

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertSame(0, $job->errors()->count());
    }

    public function test_collect_job_only_upserts_companies_missing_from_cache(): void
    {
        $admin = $this->admin();
        $cache = PageJaunesCompanyCache::query()->create([
            'pagejaunes_company_id' => 101,
            'pagejaunes_code' => 'PJ101',
            'company_name' => 'Atlas BTP',
        ]);
        $cache->emails()->create(['pagejaunes_email_id' => 10100, 'email' => 'contact@atlas.dz', 'synced_at' => now()]);

        $this->mockRepository(chunks: [[
            $this->company(101, 'Atlas BTP', ['contact@atlas.dz']),
            $this->company(102, 'Nouvelle SARL', ['info@nouvelle.dz']),
        ]]);

        $sync = Mockery::mock(PageJaunesSyncService::class);
        $sync->shouldReceive('upsertCompany')
            ->once()
            ->withArgs(fn (PageJaunesCompanyDto $dto): bool => $dto->externalId === 102)
            ->andReturn(new PageJaunesCompanyCache());
        $this->app->instance(PageJaunesSyncService::class, $sync);

        $job = $this->collectingJob($admin, $this->list($admin));
        CollectPageJaunesImportJob::dispatch($job->id, ['wilaya' => 'Alger']);

        $this->assertSame('completed', $job->refresh()->status);
    }

    /**
     * @param  list<list<PageJaunesCompanyDto>>  $chunks
     */
    private function mockRepository(int $count = 0, array $chunks = []): void
    {
        $mock = Mockery::mock(PageJaunesCompanyRepository::class);
        $mock->shouldReceive('countFiltered')->andReturn($count);
        $mock->shouldReceive('eachFilteredChunk')->andReturnUsing(function (array $filters, int $size, callable $callback) use ($chunks): void {
            foreach ($chunks as $chunk) {
                $callback(collect($chunk));
            }
        });
        $this->app->instance(PageJaunesCompanyRepository::class, $mock);
    }

    /** @param  list<string>  $emails */
    private function company(int $id, string $name, array $emails): PageJaunesCompanyDto
    {
        return new PageJaunesCompanyDto(
            externalId: $id,
            code: 'PJ'.$id,
            companyName: $name,
            abvCompanyName: null,
            slug: 'pj-'.$id,
            legalFormLabel: 'SARL',
            countryLabel: 'Algérie',
            wilayaLabel: 'Alger',
            localityLabel: null,
            address: null,
            about: null,
            isDistributor: false,
            isExporter: false,
            isImporter: false,
            isProducer: true,
            isCustomer: false,
            nbEmployee: null,
            mainPictureUrl: null,
            sourceCreatedAt: null,
            sourceDeletedAt: null,
            emails: array_map(fn (string $e, int $i) => new PageJaunesEmailDto(externalId: $id * 100 + $i, email: $e), $emails, array_keys($emails)),
            rawSourceData: [],
        );
    }

    private function collectingJob(User $user, RecipientList $list): ImportJob
    {
        return ImportJob::query()->create([
            'user_id' => $user->id,
            'source_type' => 'pagejaunes',
            'original_filename' => 'PagesJaunes — test',
            'status' => 'collecting',
            'list_ids' => [$list->uuid],
            'mapping' => CollectPageJaunesImportJob::MAPPING,
            'update_existing' => false,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->withRole(RoleName::Administrator)->create();
    }

    private function list(User $owner): RecipientList
    {
        return RecipientList::query()->create(['name' => 'Prospects', 'type' => 'static', 'created_by' => $owner->id]);
    }
}
