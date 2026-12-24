<?php

namespace Tests\Feature\Modules\DeliveryEngine;

use App\Modules\DeliveryEngine\Models\SmtpAccount;
use App\Modules\DeliveryEngine\Services\SmtpManagerService;
use App\Modules\DeliveryEngine\Services\SmtpTransportFactory;
use App\Modules\Senders\Contracts\DnsResolverContract;
use App\Modules\Senders\Models\SendingDomain;
use App\Modules\Senders\Services\DomainAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\Support\FakeDnsResolver;
use Tests\TestCase;

/** Mail from an authenticated client domain leaves signed with that domain's DKIM key. */
class DkimSigningTest extends TestCase
{
    use RefreshDatabase;

    private ?RawMessage $sent = null;

    private ?Envelope $envelope = null;

    protected function setUp(): void
    {
        parent::setUp();
        FakeDnsResolver::reset();
        $this->app->bind(DnsResolverContract::class, FakeDnsResolver::class);
    }

    public function test_mail_from_an_authenticated_domain_is_signed_by_it(): void
    {
        $domain = $this->domain(published: true);

        $this->send($this->email('News@Client.dz'));

        $raw = $this->sent->toString();
        $this->assertSame(1, preg_match('/^DKIM-Signature: (.+?)\r\n(?=\S)/ms', $raw, $match));
        $signature = (string) preg_replace('/\s+/', '', $match[1]);
        $this->assertStringContainsString('d=client.dz;', $signature);
        $this->assertStringContainsString('s=pjm1;', $signature);
        $this->assertTrue($this->verifies($raw, $signature, (string) $domain->dkim_public_key));

        preg_match('/;h=([^;]+)/', $signature, $signed);
        $this->assertContains('from', explode(':', strtolower($signed[1])));
        $this->assertEmpty(array_intersect(['message-id', 'date', 'sender'], explode(':', strtolower($signed[1]))));
    }

    public function test_signing_keeps_the_envelope_and_never_shows_the_bcc(): void
    {
        $this->domain(published: true);

        $this->send($this->email('news@client.dz')->sender('relay@smtp.dz')->cc('copie@exemple.dz')->bcc('cache@exemple.dz'));

        $this->assertSame('relay@smtp.dz', $this->envelope->getSender()->getAddress());
        $this->assertSame(
            ['amina@exemple.dz', 'copie@exemple.dz', 'cache@exemple.dz'],
            array_map(fn (Address $a): string => $a->getAddress(), $this->envelope->getRecipients()),
        );
        $this->assertStringNotContainsString('cache@exemple.dz', $this->sent->toString());
    }

    public function test_domain_without_a_published_key_is_not_signed(): void
    {
        $this->domain(published: false);
        $this->send($this->email('news@client.dz'));

        $this->assertStringNotContainsString('DKIM-Signature', $this->sent->toString());
    }

    public function test_other_domains_are_not_signed(): void
    {
        $this->domain(published: true);
        $this->send($this->email('news@autre.dz'));

        $this->assertStringNotContainsString('DKIM-Signature', $this->sent->toString());
    }

    public function test_an_unreadable_key_does_not_block_the_send(): void
    {
        $domain = $this->domain(published: true);
        SendingDomain::query()->whereKey($domain->id)->toBase()->update(['dkim_private_key' => 'illisible']);

        $this->send($this->email('news@client.dz'));

        $this->assertStringNotContainsString('DKIM-Signature', $this->sent->toString());
    }

    private function domain(bool $published): SendingDomain
    {
        $service = app(DomainAuthService::class);
        $domain = $service->create('client.dz', null);
        if ($published) {
            $record = collect($domain->records)->firstWhere('kind', 'dkim');
            FakeDnsResolver::$txt[$record['host']] = [$record['value']];
        }

        return $service->runChecks($domain);
    }

    private function email(string $from): Email
    {
        return (new Email())->from(new Address($from, 'Société Cliente'))->to('amina@exemple.dz')
            ->subject('Offre d’été')->text('Bonjour Amina')->html('<p>Bonjour Amina</p>');
    }

    private function send(Email $email): void
    {
        $transport = Mockery::mock(EsmtpTransport::class);
        $transport->shouldReceive('start', 'stop');
        $transport->shouldReceive('send')->once()->andReturnUsing(function (RawMessage $message, Envelope $envelope) {
            $this->sent = $message;
            $this->envelope = $envelope;

            return null;
        });
        $factory = Mockery::mock(SmtpTransportFactory::class);
        $factory->shouldReceive('build')->andReturn($transport);
        $this->app->instance(SmtpTransportFactory::class, $factory);

        // One message per connection: nothing stays in the static pool between tests.
        $account = SmtpAccount::query()->create([
            'name' => 'Relais', 'provider' => 'custom', 'host' => 'smtp.dz', 'port' => 587, 'encryption' => 'tls',
            'username' => 'u', 'password_encrypted' => 'p', 'from_email' => 'relay@smtp.dz', 'max_messages_per_connection' => 1,
        ]);
        app(SmtpManagerService::class)->send($account->refresh(), $email);
    }

    /** RFC 6376 check (relaxed/relaxed, rsa-sha256) of what was put on the wire. */
    private function verifies(string $raw, string $signature, string $publicKey): bool
    {
        [$head, $body] = explode("\r\n\r\n", $raw, 2);
        $tags = [];
        foreach (array_filter(explode(';', $signature)) as $tag) {
            [$name, $value] = explode('=', $tag, 2);
            $tags[$name] = $value;
        }

        $body = (string) preg_replace(['/[ \t]+/', '/ \r\n/'], [' ', "\r\n"], $body);
        $body = rtrim($body, "\r\n")."\r\n";
        if ($tags['bh'] !== base64_encode(hash('sha256', $body, true))) {
            return false;
        }

        $relax = fn (string $value): string => trim((string) preg_replace('/\s+/', ' ', $value));
        $headers = [];
        foreach (explode("\r\n", (string) preg_replace('/\r\n(?=[ \t])/', '', $head)) as $line) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower($name)] = $relax($value);
        }
        $data = '';
        foreach (explode(':', strtolower($tags['h'])) as $name) {
            $data .= $name.':'.$headers[$name]."\r\n";
        }
        $data .= 'dkim-signature:'.preg_replace('/\bb=[^;]*/', 'b=', $headers['dkim-signature']);

        return openssl_verify($data, (string) base64_decode($tags['b'], true), $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }
}
