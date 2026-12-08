<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Http\Middleware\VerifyPostmarkSignature;
use Dinubo\Mailer\Http\Middleware\VerifyResendSignature;
use Dinubo\Mailer\Models\Contact;
use Dinubo\Mailer\Models\Message;
use Dinubo\Mailer\Tests\Fixtures\Recipient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

class BounceCallbackTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $fired = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([VerifyPostmarkSignature::class, VerifyResendSignature::class]);

        foreach (['bounced', 'unsubscribed'] as $event) {
            Event::listen("eloquent.$event: " . Recipient::class, function () use ($event) {
                $this->fired[] = $event;
            });
        }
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
     * @return array<string, array{array<string, mixed>}>
     */
    public static function postmarkSoftBounces(): array
    {
        return [
            'SoftBounce' => [['Type' => 'SoftBounce', 'Inactive' => false]],
            'Transient' => [['Type' => 'Transient', 'Inactive' => false]],
            'AutoResponder' => [['Type' => 'AutoResponder', 'Inactive' => false]],
            'SpamNotification' => [['Type' => 'SpamNotification', 'Inactive' => false]],
            'no Inactive' => [['Type' => 'HardBounce']],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('postmarkSoftBounces')]
    public function test_a_postmark_soft_bounce_marks_only_the_message(array $payload): void
    {
        $message = $this->message();

        $this->postmark($payload);

        $this->assertSoftBounced($message);
    }

    public function test_a_postmark_hard_bounce_marks_the_message_the_contact_and_the_recipient(): void
    {
        $message = $this->message();

        $this->postmark(['Type' => 'HardBounce', 'Inactive' => true]);

        $this->assertHardBounced($message);
    }

    public function test_a_postmark_unsubscribe_bounce_unsubscribes(): void
    {
        $message = $this->message();

        $this->postmark(['Type' => 'Unsubscribe', 'Inactive' => false]);

        $message->refresh();
        $this->assertNull($message->bounce_at);
        $this->assertNotNull($message->unsubscribe_at);
        $this->assertNull($message->contact->bounce_at);
        $this->assertNotNull($message->contact->unsubscribe_at);
        $this->assertSame(['unsubscribed'], $this->fired);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function resendSoftBounces(): array
    {
        return [
            'Transient' => [['bounce' => ['type' => 'Transient']]],
            'Undetermined' => [['bounce' => ['type' => 'Undetermined']]],
            'no type' => [[]],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('resendSoftBounces')]
    public function test_a_resend_soft_bounce_marks_only_the_message(array $data): void
    {
        $message = $this->message();

        $this->resend($data);

        $this->assertSoftBounced($message);
    }

    public function test_a_resend_permanent_bounce_marks_the_message_the_contact_and_the_recipient(): void
    {
        $message = $this->message();

        $this->resend(['bounce' => ['type' => 'Permanent']]);

        $this->assertHardBounced($message);
    }

    public function test_a_hard_bounce_after_a_soft_one_marks_the_contact_and_moves_the_bounce_time(): void
    {
        $message = $this->message();

        $this->postmark(['Type' => 'SoftBounce', 'Inactive' => false]);
        $this->travel(1)->hours();
        $this->postmark(['Type' => 'HardBounce', 'Inactive' => true]);

        $this->assertHardBounced($message, logs: 2);
        $this->assertEquals(now()->startOfSecond(), $message->fresh()->bounce_at);
    }

    public function test_a_repeated_hard_bounce_is_recorded_once(): void
    {
        $message = $this->message();

        $this->postmark(['Type' => 'HardBounce', 'Inactive' => true]);
        $this->postmark(['Type' => 'HardBounce', 'Inactive' => true]);

        $this->assertHardBounced($message);
    }

    public function test_a_soft_bounce_after_a_hard_one_changes_nothing(): void
    {
        $message = $this->message();

        $this->postmark(['Type' => 'HardBounce', 'Inactive' => true]);
        $bouncedAt = $message->fresh()->bounce_at;
        $this->travel(1)->hours();
        $this->postmark(['Type' => 'SoftBounce', 'Inactive' => false]);

        $this->assertHardBounced($message);
        $this->assertEquals($bouncedAt, $message->fresh()->bounce_at);
    }

    public function test_a_hard_bounce_on_a_message_bounced_before_the_column_existed_does_nothing(): void
    {
        $message = $this->message();
        $message->forceFill(['bounce_at' => now()->subDay()])->save();

        $this->postmark(['Type' => 'HardBounce', 'Inactive' => true]);

        $this->assertNull($message->fresh()->is_hard_bounce);
        $this->assertSame(0, $message->logs()->count());
        $this->assertNull($message->contact->fresh()->bounce_at);
        $this->assertSame([], $this->fired);
    }

    public function test_a_given_time_is_stored(): void
    {
        $at = Carbon::parse('2026-01-02 03:04:05');

        foreach (['bounce' => fn (Message $m) => $m->bounce($at), 'spam' => fn (Message $m) => $m->spam($at), 'unsubscribe' => fn (Message $m) => $m->unsubscribe($at)] as $action => $mark) {
            $message = $this->message($action);
            $mark($message);

            $this->assertEquals($at, $message->logs()->sole()->action_at, $action);
            $this->assertEquals($at, $message->fresh()->{$action . '_at'}, $action);
            $this->assertEquals($at, $message->contact->fresh()->{$action . '_at'}, $action);
        }

        $message = $this->message('soft');
        $message->bounce($at, hard: false);

        $this->assertEquals($at, $message->logs()->sole()->action_at);
        $this->assertEquals($at, $message->fresh()->bounce_at);
        $this->assertNull($message->contact->fresh()->bounce_at);
    }

    private function message(string $id = 'msg-1'): Message
    {
        $message = Contact::from("$id@example.com")->messages()->make([
            'category' => 'communication',
            'subject' => 'x',
            'message_id' => $id,
        ]);

        $message->setReceivable(Recipient::create(['email' => "$id@example.com", 'name' => 'Ada']))->save();

        return $message;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postmark(array $payload): void
    {
        $this->postJson(route('mailer.callback.postmark'), ['RecordType' => 'Bounce', 'MessageID' => 'msg-1'] + $payload)->assertOk();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resend(array $data): void
    {
        $this->postJson(route('mailer.callback.resend'), ['type' => 'email.bounced', 'data' => ['email_id' => 'msg-1'] + $data])->assertOk();
    }

    private function assertSoftBounced(Message $message): void
    {
        $message->refresh();
        $this->assertNotNull($message->bounce_at);
        $this->assertFalse($message->is_hard_bounce);
        $this->assertSame(1, $message->logs()->where('action', 'bounce')->count());
        $this->assertNull($message->contact->bounce_at);
        $this->assertSame([], $this->fired);
    }

    private function assertHardBounced(Message $message, int $logs = 1): void
    {
        $message->refresh();
        $this->assertNotNull($message->bounce_at);
        $this->assertTrue($message->is_hard_bounce);
        $this->assertSame($logs, $message->logs()->where('action', 'bounce')->count());
        $this->assertEquals($message->bounce_at, $message->contact->bounce_at);
        $this->assertSame(['bounced'], $this->fired);
    }
}
