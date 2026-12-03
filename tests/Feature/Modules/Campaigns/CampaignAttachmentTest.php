<?php

namespace Tests\Feature\Modules\Campaigns;

use App\Domain\Enums\RoleName;
use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Composer\Models\Attachment;
use App\Modules\DeliveryEngine\Jobs\SendEmailJob;
use App\Modules\DeliveryEngine\Models\SmtpAccount;
use App\Modules\DeliveryEngine\Services\SmtpManagerContract;
use App\Modules\Identity\Models\User;
use App\Modules\Recipients\Models\Recipient;
use App\Modules\Tracking\Models\Message;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class CampaignAttachmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_upload_and_delete_campaign_attachments(): void
    {
        Storage::fake('local');

        $admin = User::factory()->withRole(RoleName::Administrator)->create();
        $campaign = Campaign::factory()->create(['created_by' => $admin->id]);

        $file = UploadedFile::fake()->create('brochure.pdf', 120, 'application/pdf');

        $upload = $this->actingAs($admin)->postJson("/api/v1/campaigns/{$campaign->uuid}/attachments", [
            'file' => $file,
        ]);

        $upload->assertCreated()
            ->assertJsonPath('data.attachment.filename', 'brochure.pdf')
            ->assertJsonCount(1, 'data.attachments');

        $attachment = Attachment::query()->where('attachable_id', $campaign->id)->first();
        $this->assertNotNull($attachment);
        Storage::disk('local')->assertExists($attachment->path);

        $delete = $this->actingAs($admin)->deleteJson("/api/v1/campaigns/{$campaign->uuid}/attachments/{$attachment->uuid}");

        $delete->assertOk()
            ->assertJsonPath('data.attachment', null)
            ->assertJsonCount(0, 'data.attachments');

        Storage::disk('local')->assertMissing($attachment->path);
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }

    public function test_send_email_job_attaches_campaign_attachments(): void
    {
        Storage::fake('local');

        $admin = User::factory()->withRole(RoleName::Administrator)->create();
        $campaign = Campaign::factory()->create([
            'created_by' => $admin->id,
            'subject' => 'Campagne avec PJ',
            'html_body' => '<p>Bonjour</p>',
        ]);

        $path = "campaign-attachments/{$campaign->uuid}/catalogue.pdf";
        Storage::disk('local')->put($path, 'PDF-BYTES');

        $attachment = Attachment::query()->create([
            'attachable_type' => Campaign::class,
            'attachable_id' => $campaign->id,
            'disk' => 'local',
            'path' => $path,
            'original_filename' => 'catalogue.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 9,
        ]);
        $campaign->update(['attachment_id' => $attachment->id]);

        $recipient = Recipient::factory()->create(['email' => 'client@example.dz']);
        $account = SmtpAccount::factory()->create();

        $message = Message::query()->create([
            'campaign_id' => $campaign->id,
            'recipient_id' => $recipient->id,
            'subject_rendered' => 'Campagne avec PJ',
            'html_rendered' => '<p>Bonjour</p>',
            'text_rendered' => 'Bonjour',
            'status' => 'queued',
            'queued_at' => now(),
        ]);

        $captured = null;
        $smtp = Mockery::mock(SmtpManagerContract::class);
        $smtp->shouldReceive('send')
            ->once()
            ->withArgs(function (SmtpAccount $acc, Email $email) use (&$captured): bool {
                $captured = $email;

                return true;
            });
        $this->app->instance(SmtpManagerContract::class, $smtp);

        (new SendEmailJob($message->id))->handle(
            $smtp,
            app(\App\Modules\DeliveryEngine\Services\RotationEngine::class),
            app(\App\Modules\DeliveryEngine\Services\QuotaManager::class),
            app(\App\Modules\DeliveryEngine\Services\RetryEngine::class),
            app(\App\Modules\DeliveryEngine\Services\FailoverEngine::class),
            app(\App\Modules\DeliveryEngine\Rendering\RenderingPipeline::class),
        );

        $this->assertNotNull($captured);
        $attachments = $captured->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertSame('catalogue.pdf', $attachments[0]->getFilename());
        $this->assertSame('PDF-BYTES', $attachments[0]->getBody());
    }
}
