<?php

namespace App\Modules\Campaigns\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Campaigns\Exceptions\CampaignStateConflictException;
use App\Modules\Campaigns\Http\Resources\CampaignDetailResource;
use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Composer\Models\Attachment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Upload and remove file attachments on a campaign so they are sent
 * along with every email of the campaign (and test sends).
 */
class CampaignAttachmentController extends Controller
{
    public const DISK = 'local';

    public const DIRECTORY = 'campaign-attachments';

    public const MAX_TOTAL_BYTES = 10 * 1024 * 1024; // 10 Mo

    private const DETAIL_RELATIONS = [
        'template',
        'recipientList',
        'segment',
        'folder',
        'createdBy',
        'approvedBy',
        'clonedFrom',
        'parentCampaign',
        'singleSmtpAccount',
        'winnerVariant',
        'attachment',
        'attachments',
    ];

    public function store(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorize('update', $campaign);
        $this->assertEditable($campaign);

        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
        ]);

        $file = $request->file('file');
        $size = (int) $file->getSize();
        $existingSize = (int) $campaign->allAttachments()->sum('size_bytes');

        if ($existingSize + $size > self::MAX_TOTAL_BYTES) {
            throw ValidationException::withMessages([
                'file' => 'Les pièces jointes dépassent la taille maximale autorisée (10 Mo au total).',
            ]);
        }

        $originalName = $this->sanitizeFilename((string) $file->getClientOriginalName());
        $mimeType = (string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream');
        $storedName = Str::uuid()->toString().'-'.$originalName;
        $path = $file->storeAs(self::DIRECTORY.'/'.$campaign->uuid, $storedName, ['disk' => self::DISK]);

        DB::transaction(function () use ($campaign, $path, $originalName, $mimeType, $size): void {
            $attachment = Attachment::query()->create([
                'attachable_type' => Campaign::class,
                'attachable_id' => $campaign->id,
                'disk' => self::DISK,
                'path' => $path,
                'original_filename' => $originalName,
                'mime_type' => $mimeType,
                'size_bytes' => $size,
            ]);

            if ($campaign->attachment_id === null) {
                $campaign->update(['attachment_id' => $attachment->id]);
            }
        });

        return (new CampaignDetailResource($campaign->fresh()->load(self::DETAIL_RELATIONS)))
            ->response()
            ->setStatusCode(201);
    }

    public function destroy(Campaign $campaign, Attachment $attachment): CampaignDetailResource
    {
        $this->authorize('update', $campaign);
        $this->assertEditable($campaign);

        $belongsToCampaign = ($attachment->attachable_type === Campaign::class && (int) $attachment->attachable_id === (int) $campaign->id)
            || (int) $campaign->attachment_id === (int) $attachment->id;

        if (! $belongsToCampaign) {
            abort(404);
        }

        DB::transaction(function () use ($campaign, $attachment): void {
            Storage::disk($attachment->disk)->delete($attachment->path);
            $wasPrimary = (int) $campaign->attachment_id === (int) $attachment->id;
            $attachment->delete();

            if ($wasPrimary) {
                $nextId = $campaign->attachments()->value('id');
                $campaign->update(['attachment_id' => $nextId]);
            }
        });

        return new CampaignDetailResource($campaign->fresh()->load(self::DETAIL_RELATIONS));
    }

    private function assertEditable(Campaign $campaign): void
    {
        if ($campaign->isArchived() || ! $campaign->statusEnum()->isEditable()) {
            throw new CampaignStateConflictException('Seules les campagnes en brouillon, programmées ou suspendues peuvent être modifiées.');
        }
    }

    private function sanitizeFilename(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $clean = preg_replace('/[^\w.\- ()]/u', '_', $base) ?? 'attachment';
        $clean = ltrim($clean, '.');

        return $clean !== '' ? Str::limit($clean, 200, '') : 'attachment';
    }
}
