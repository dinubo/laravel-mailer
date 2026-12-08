<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Models\Contact;
use Dinubo\Mailer\Models\Log;
use Dinubo\Mailer\Models\Message;
use Dinubo\Mailer\Tests\Fixtures\Recipient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

class WebhookCallbackTest extends TestCase
{
    use RefreshDatabase;

    private const RESEND_SECRET = 'whsec_c3VwZXItc2VjcmV0LWtleQ==';

    /** @var list<string> */
    private array $fired = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['spamReported', 'bounced', 'unsubscribed'] as $event) {
            Event::listen("eloquent.$event: " . Recipient::class, function () use ($event) {
                $this->fired[] = $event;
            });
        }

        $this->message('msg-1', 'sent@example.com');
        $this->message(null, 'queued@example.com');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('test_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('name');
        });
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function complaints(): array
    {
        return [
            'Postmark, real id' => ['postmark', ['RecordType' => 'SpamComplaint', 'MessageID' => 'msg-1']],
            'Postmark, null id' => ['postmark', ['RecordType' => 'SpamComplaint', 'MessageID' => null]],
            'Resend, real id' => ['resend', ['type' => 'email.complained', 'data' => ['email_id' => 'msg-1']]],
            'Resend, null id' => ['resend', ['type' => 'email.complained', 'data' => ['email_id' => null]]],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('complaints')]
    public function test_without_secrets_every_callback_is_refused_and_changes_nothing(string $provider, array $payload): void
    {
        $this->postJson(route("mailer.callback.$provider"), $payload)->assertUnauthorized();

        $this->assertNothingMarked();
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function signedCallbacks(): array
    {
        return [
            'Postmark bounce' => ['postmark', ['RecordType' => 'Bounce', 'MessageID' => 'msg-1', 'Inactive' => true], 'bounce_at'],
            'Postmark complaint' => ['postmark', ['RecordType' => 'SpamComplaint', 'MessageID' => 'msg-1'], 'spam_at'],
            'Resend bounce' => ['resend', ['type' => 'email.bounced', 'data' => ['email_id' => 'msg-1', 'bounce' => ['type' => 'Permanent']]], 'bounce_at'],
            'Resend complaint' => ['resend', ['type' => 'email.complained', 'data' => ['email_id' => 'msg-1']], 'spam_at'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('signedCallbacks')]
    public function test_signed_callbacks_still_mark_the_message_and_the_contact(string $provider, array $payload, string $attribute): void
    {
        $this->signed($provider, $payload)->assertOk();

        $message = Message::firstWhere('message_id', 'msg-1');
        $this->assertNotNull($message->$attribute);
        $this->assertNotNull($message->contact->$attribute);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function unusableIds(): array
    {
        return [
            'Postmark, missing id' => ['postmark', ['RecordType' => 'SpamComplaint']],
            'Postmark, null id' => ['postmark', ['RecordType' => 'SpamComplaint', 'MessageID' => null]],
            'Postmark, empty id' => ['postmark', ['RecordType' => 'SpamComplaint', 'MessageID' => '']],
            'Postmark, integer id' => ['postmark', ['RecordType' => 'SpamComplaint', 'MessageID' => 1]],
            'Resend, missing id' => ['resend', ['type' => 'email.complained', 'data' => []]],
            'Resend, null id' => ['resend', ['type' => 'email.complained', 'data' => ['email_id' => null]]],
            'Resend, empty id' => ['resend', ['type' => 'email.complained', 'data' => ['email_id' => '']]],
            'Resend, integer id' => ['resend', ['type' => 'email.complained', 'data' => ['email_id' => 1]]],
            'Resend, no data' => ['resend', ['type' => 'email.complained']],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('unusableIds')]
    public function test_a_signed_callback_without_a_usable_id_marks_nothing(string $provider, array $payload): void
    {
        $this->signed($provider, $payload)->assertOk();

        $this->assertNothingMarked();
    }

    private function message(?string $id, string $email): void
    {
        $message = Contact::from($email)->messages()->make([
            'category' => 'communication',
            'subject' => 'x',
            'message_id' => $id,
        ]);

        $message->setReceivable(Recipient::create(['email' => $email, 'name' => 'Ada']))->save();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function signed(string $provider, array $payload): TestResponse
    {
        config(['mailer.postmark.webhook_secret' => 's3cret', 'mailer.resend.webhook_secret' => self::RESEND_SECRET]);

        if ($provider === 'postmark') {
            return $this->withBasicAuth('postmark', 's3cret')->postJson(route('mailer.callback.postmark'), $payload);
        }

        return $this->postJson(route('mailer.callback.resend'), $payload, $this->svixHeaders(json_encode($payload), self::RESEND_SECRET));
    }

    private function assertNothingMarked(): void
    {
        $this->assertSame(0, Log::count());
        $this->assertSame([], $this->fired);
    }
}
