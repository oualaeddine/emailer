<?php

namespace App\Modules\Senders\Services;

use App\Modules\Senders\Models\Sender;
use App\Modules\Senders\Models\SendingDomain;
use Symfony\Component\Mime\Crypto\DkimOptions;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Throwable;

/**
 * docs/43 §43.4.14 — signs outgoing mail with the DKIM key of the From domain, so
 * mailboxes see it as authenticated by that domain (DMARC alignment) even though
 * it leaves through a shared SMTP account.
 *
 * Only once the last DNS check found our public key: a signature that no published
 * key can verify is worse than none. Everything else goes out unsigned, as before.
 */
class DkimMessageSigner
{
    /** Often rewritten by SMTP relays after us, which would break the signature. */
    private const UNSIGNED_HEADERS = ['Message-ID', 'Date', 'Sender'];

    public function sign(Email $email): Message
    {
        $from = $email->getFrom()[0] ?? null;
        if ($from === null) {
            return $email;
        }

        try {
            $domain = SendingDomain::query()->where('domain', Sender::domainOf($from->getAddress()))->first();
            if ($domain === null || ! $domain->canSign()) {
                return $email;
            }

            $signer = new DkimSigner((string) $domain->dkim_private_key, $domain->domain, $domain->dkim_selector);

            return $signer->sign($email, (new DkimOptions())->headersToIgnore(self::UNSIGNED_HEADERS)->toArray());
        } catch (Throwable $e) {
            report($e); // e.g. key encrypted with an older APP_KEY: send unsigned rather than not at all

            return $email;
        }
    }
}
