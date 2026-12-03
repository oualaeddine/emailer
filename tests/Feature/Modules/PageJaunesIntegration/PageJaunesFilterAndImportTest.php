<?php

namespace Tests\Feature\Modules\PageJaunesIntegration;

use App\Domain\Enums\RecipientSource;
use App\Domain\Enums\RoleName;
use App\Modules\PageJaunesIntegration\DataTransferObjects\PageJaunesCompanyDto;
use App\Modules\PageJaunesIntegration\DataTransferObjects\PageJaunesEmailDto;
use App\Modules\PageJaunesIntegration\Models\PageJaunesCompanyCache;
use App\Modules\PageJaunesIntegration\Repositories\PageJaunesCompanyRepository;
use App\Modules\Recipients\Models\Recipient;
use App\Modules\Recipients\Models\RecipientList;
use App\Modules\Identity\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class PageJaunesFilterAndImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_search_forwards_sector_wilaya_and_other_filters_to_repository(): void
    {
        $dto = new PageJaunesCompanyDto(
            externalId: 101,
            code: 'BTP101',
            companyName: 'SARL Atlas BTP',
            abvCompanyName: 'ATLAS',
            slug: 'sarl-atlas-btp',
            legalFormLabel: 'SARL',
            countryLabel: 'Algérie',
            wilayaLabel: 'Alger',
            localityLabel: 'Hydra',
            address: '12 Rue Didouche',
            about: 'Entreprise de BTP et construction',
            isDistributor: false,
            isExporter: false,
            isImporter: false,
            isProducer: true,
            isCustomer: false,
            nbEmployee: '50',
            mainPictureUrl: null,
            sourceCreatedAt: null,
            sourceDeletedAt: null,
            emails: [new PageJaunesEmailDto(externalId: 1001, email: 'contact@atlas-btp.dz')],
            rawSourceData: [],
        );

        $mock = Mockery::mock(PageJaunesCompanyRepository::class);
        $mock->shouldReceive('searchFiltered')
            ->once()
            ->withArgs(function (array $filters, int $limit, int $offset): bool {
                return $filters['sector'] === 'BTP'
                    && $filters['wilaya'] === 'Alger'
                    && $filters['locality'] === 'Hydra'
                    && $filters['legal_form'] === 'SARL'
                    && $filters['is_producer'] === true
                    && $filters['has_email'] === true
                    && $limit === 25
                    && $offset === 0;
            })
            ->andReturn(['items' => collect([$dto]), 'total' => 1]);

        $this->app->instance(PageJaunesCompanyRepository::class, $mock);

        $admin = User::factory()->withRole(RoleName::Administrator)->create();

        $response = $this->actingAs($admin)->getJson(
            '/api/v1/pagejaunes/search?sector=BTP&wilaya=Alger&locality=Hydra&legal_form=SARL&is_producer=1&has_email=1',
        );

        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonFragment(['company_name' => 'SARL Atlas BTP', 'wilaya_label' => 'Alger']);
    }

    public function test_filter_options_endpoint_returns_wilayas_and_legal_forms(): void
    {
        $mock = Mockery::mock(PageJaunesCompanyRepository::class);
        $mock->shouldReceive('getFilterOptions')
            ->once()
            ->andReturn([
                'wilayas' => ['Alger', 'Bejaia', 'Oran'],
                'legal_forms' => ['EURL', 'SARL', 'SPA'],
            ]);

        $this->app->instance(PageJaunesCompanyRepository::class, $mock);

        $admin = User::factory()->withRole(RoleName::Administrator)->create();

        $this->actingAs($admin)
            ->getJson('/api/v1/pagejaunes/filters')
            ->assertOk()
            ->assertJsonPath('data.wilayas', ['Alger', 'Bejaia', 'Oran'])
            ->assertJsonPath('data.legal_forms', ['EURL', 'SARL', 'SPA']);
    }

    public function test_import_to_list_creates_recipients_and_assigns_to_existing_and_new_lists(): void
    {
        $admin = User::factory()->withRole(RoleName::Administrator)->create();

        $cache = PageJaunesCompanyCache::query()->create([
            'pagejaunes_company_id' => 5001,
            'pagejaunes_code' => 'PJ5001',
            'company_name' => 'Menuiserie Bejaia',
            'wilaya_label' => 'Bejaia',
        ]);
        $cache->emails()->create([
            'pagejaunes_email_id' => 9001,
            'email' => 'contact@menuiserie-bejaia.dz',
            'synced_at' => now(),
        ]);

        $existingList = RecipientList::query()->create([
            'name' => 'Prospects Bejaia',
            'type' => 'static',
            'created_by' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->postJson('/api/v1/pagejaunes/import', [
            'external_ids' => [5001],
            'contacts' => [
                [
                    'email' => 'contact@menuiserie-bejaia.dz',
                    'company_name' => 'Menuiserie Bejaia',
                    'external_id' => 5001,
                ],
            ],
            'list_ids' => [$existingList->uuid],
            'new_list' => ['name' => 'Menuisiers 06'],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.total_contacts', 1)
            ->assertJsonCount(2, 'data.lists');

        $recipient = Recipient::query()->where('email', 'contact@menuiserie-bejaia.dz')->first();
        $this->assertNotNull($recipient);
        $this->assertSame(RecipientSource::PageJaunes->value, $recipient->source);
        $this->assertSame($cache->id, $recipient->pagejaunes_company_cache_id);

        $this->assertDatabaseHas('recipient_list_members', [
            'recipient_list_id' => $existingList->id,
            'recipient_id' => $recipient->id,
        ]);

        $newList = RecipientList::query()->where('name', 'Menuisiers 06')->first();
        $this->assertNotNull($newList);
        $this->assertDatabaseHas('recipient_list_members', [
            'recipient_list_id' => $newList->id,
            'recipient_id' => $recipient->id,
        ]);
    }
}
