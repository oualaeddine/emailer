<?php

namespace App\Console\Commands;

use App\Domain\Enums\SmtpHealthStatus;
use App\Modules\DeliveryEngine\Models\SmtpAccount;
use App\Modules\DeliveryEngine\Services\SmtpConnectionTesterContract;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * docs/19-throttling.md §19.5 — the Failover Engine only lets an account
 * recover on a successful send, but an `unhealthy` account is never picked
 * by the rotation, so it never gets that send and stays out for good. On
 * 2026-12-03 the only account went unhealthy after its server refused
 * connections for a few minutes, and nothing was sent for two days.
 *
 * Every 5 minutes this opens an SMTP connection to each active unhealthy
 * account; when the server answers, the account goes back to `degraded`
 * (still in rotation; the next successful send makes it `healthy`) and its
 * failure streak is cleared. No e-mail is sent by the probe.
 */
class ProbeUnhealthySmtpAccountsCommand extends Command
{
    protected $signature = 'smtp:probe-unhealthy';

    protected $description = 'Re-test unhealthy SMTP accounts and put the reachable ones back in rotation';

    public function handle(SmtpConnectionTesterContract $tester): int
    {
        $accounts = SmtpAccount::query()
            ->where('is_active', true)
            ->where('health_status', SmtpHealthStatus::Unhealthy->value)
            ->get();

        foreach ($accounts as $account) {
            $result = $tester->testConnection($account);

            if (! $result->success) {
                $this->line("#{$account->id} still unreachable: {$result->rawResponse}");

                continue;
            }

            Cache::forget("smtp:{$account->id}:consecutive_failures");
            $account->health_status = SmtpHealthStatus::Degraded->value;
            $account->save();

            Log::info('SMTP account back in rotation after a successful probe', ['smtp_account_id' => $account->id]);
            $this->info("#{$account->id} reachable again: back in rotation (degraded).");
        }

        return self::SUCCESS;
    }
}
