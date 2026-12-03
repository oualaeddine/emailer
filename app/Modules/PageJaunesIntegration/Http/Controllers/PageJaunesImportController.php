<?php

namespace App\Modules\PageJaunesIntegration\Http\Controllers;

use App\Domain\Enums\PermissionName;
use App\Domain\Enums\RecipientSource;
use App\Http\Controllers\Controller;
use App\Modules\Importing\Services\PageJaunesContactResolver;
use App\Modules\PageJaunesIntegration\Models\PageJaunesCompanyEmailCache;
use App\Modules\Recipients\DataTransferObjects\CreateRecipientData;
use App\Modules\Recipients\Lists\Contracts\ListMembershipService;
use App\Modules\Recipients\Lists\Services\ListService;
use App\Modules\Recipients\Models\RecipientList;
use App\Modules\Recipients\Services\RecipientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Direct PageJaunes search-to-list assignment endpoint (docs/29 §29.4).
 * Resolves selected companies/emails from the PageJaunes source/cache,
 * creates or merges recipients, and assigns them to the chosen lists.
 */
class PageJaunesImportController extends Controller
{
    public function __construct(
        private readonly PageJaunesContactResolver $resolver,
        private readonly RecipientService $recipients,
        private readonly ListService $lists,
        private readonly ListMembershipService $members,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        Gate::authorize(PermissionName::RecipientsImport->value);

        $data = $request->validate([
            'external_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'external_ids.*' => ['integer'],
            'contacts' => ['nullable', 'array', 'max:20000'],
            'contacts.*.email' => ['required_with:contacts', 'string', 'max:255'],
            'contacts.*.company_name' => ['nullable', 'string', 'max:255'],
            'contacts.*.external_id' => ['nullable', 'integer'],
            'list_ids' => ['nullable', 'array'],
            'list_ids.*' => ['string', 'max:64'],
            'new_list' => ['nullable', 'array'],
            'new_list.name' => ['required_with:new_list', 'string', 'max:191'],
        ]);

        $listIds = array_values(array_unique(array_filter((array) ($data['list_ids'] ?? []))));
        $newListName = trim((string) ($data['new_list']['name'] ?? ''));

        if ($newListName !== '') {
            Gate::authorize(PermissionName::RecipientsManage->value);
        }

        if ($listIds === [] && $newListName === '') {
            throw ValidationException::withMessages([
                'list_ids' => 'Sélectionnez au moins une liste ou créez-en une nouvelle.',
            ]);
        }

        $targetLists = $listIds !== []
            ? RecipientList::query()->whereIn('uuid', $listIds)->get()->all()
            : [];

        $resolved = $this->resolver->resolve(
            (array) $data['external_ids'],
            (array) ($data['contacts'] ?? []),
        );

        $validContacts = array_values(array_filter(
            $resolved,
            fn (array $c): bool => filter_var($c['email'], FILTER_VALIDATE_EMAIL) !== false,
        ));

        if ($validContacts === []) {
            throw ValidationException::withMessages([
                'contacts' => 'Aucune adresse e-mail valide à importer pour les entreprises sélectionnées.',
            ]);
        }

        $emails = array_column($validContacts, 'email');
        $cacheMap = PageJaunesCompanyEmailCache::query()
            ->whereIn('email', $emails)
            ->pluck('pagejaunes_company_cache_id', 'email')
            ->all();

        $result = DB::transaction(function () use ($validContacts, $cacheMap, $targetLists, $newListName, $request): array {
            if ($newListName !== '') {
                $targetLists[] = $this->lists->create(['name' => $newListName], $request->user());
            }

            $recipientIds = [];
            foreach ($validContacts as $contact) {
                $email = $contact['email'];
                $recipient = $this->recipients->createOrMerge(new CreateRecipientData(
                    email: $email,
                    source: RecipientSource::PageJaunes,
                    companyName: $contact['company_name'] !== '' ? $contact['company_name'] : null,
                    pageJaunesCompanyCacheId: isset($cacheMap[$email]) ? (int) $cacheMap[$email] : null,
                ));
                $recipientIds[] = $recipient->id;
            }

            $recipientIds = array_values(array_unique($recipientIds));
            $listSummaries = [];

            foreach ($targetLists as $list) {
                $added = $this->members->add($list, $recipientIds, 'pagejaunes');
                $listSummaries[] = [
                    'id' => $list->uuid,
                    'name' => $list->name,
                    'added' => $added,
                ];
            }

            return [
                'total_contacts' => count($recipientIds),
                'lists' => $listSummaries,
            ];
        });

        return response()->json(['data' => $result], 201);
    }
}
