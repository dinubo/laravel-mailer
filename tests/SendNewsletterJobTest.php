<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Action;
use Dinubo\Mailer\Event;
use Dinubo\Mailer\Jobs\SendNewsletter;
use Dinubo\Mailer\Mail\Newsletter as NewsletterMail;
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Models\Contact;
use Dinubo\Mailer\Models\Message;
use Dinubo\Mailer\Models\Newsletter;
use Dinubo\Mailer\Placeholder;
use Dinubo\Mailer\Tests\Fixtures\SoftDeletingRecipient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class SendNewsletterJobTest extends TestCase
{
    use RefreshDatabase;

    private int $executed = 0;

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('test_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('email')->nullable();
            $table->string('name');
            $table->softDeletes();
        });
    }

    public function test_the_queued_job_stores_the_event_id_and_is_serializable(): void
    {
        // Register an event whose placeholders carry a closure.
        $event = Event::make('signup', 'Signup')
            ->placeholders([Placeholder::make('name', fn (Model $recipient) => $recipient->name)]);

        Mailer::events($event);

        $job = new SendNewsletter(new Message(), $event->id, ['foo' => 'bar']);

        // The job holds the event *id* (string), not the closure-bearing Event object...
        $this->assertSame('signup', $job->event);

        // ...so it survives queue serialization. Storing the Event object would throw
        // "Serialization of 'Closure' is not allowed" here.
        $this->assertIsString(serialize($job));
    }

    public function test_switching_a_newsletter_off_drops_its_queued_messages(): void
    {
        $this->queueMessages()->update(['is_active' => false]);

        $this->runQueuedJobs();

        $this->assertDroppedWithoutSending();
    }

    public function test_deleting_a_newsletter_drops_its_queued_messages(): void
    {
        $this->queueMessages()->delete();

        $this->runQueuedJobs();

        $this->assertDroppedWithoutSending();
    }

    public function test_a_message_is_dropped_when_the_current_address_is_suppressed(): void
    {
        $this->queueFor('a@example.com')->update(['email' => 'b@example.com']);

        Contact::from('b@example.com')->forceFill(['unsubscribe_at' => now()])->save();

        $this->runQueuedJobs();

        Mail::assertNothingSent();
        $this->assertNotNull(Message::sole()->drop_at);
    }

    public function test_a_message_goes_to_the_current_address_and_marks_its_contact(): void
    {
        $this->queueFor('a@example.com')->update(['email' => 'b@example.com']);

        $this->runQueuedJobs();

        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail) => $mail->hasTo('b@example.com'));

        $message = Message::sole();

        $this->assertSame('b@example.com', $message->contact->address);

        $this->post(route('mailer.unsubscribe.store', $message->refId()))->assertOk();

        $this->assertNotNull(Contact::where('address', 'b@example.com')->sole()->unsubscribe_at);
        $this->assertNull(Contact::where('address', 'a@example.com')->sole()->unsubscribe_at);
    }

    public function test_the_queued_address_no_longer_counts_once_the_address_changed(): void
    {
        $recipient = $this->queueFor('a@example.com');

        Contact::where('address', 'a@example.com')->update(['unsubscribe_at' => now()]);

        $recipient->update(['email' => 'b@example.com']);

        $this->runQueuedJobs();

        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail) => $mail->hasTo('b@example.com'));
    }

    public function test_a_message_is_dropped_when_the_recipient_has_no_address_when_due(): void
    {
        $this->queueFor('a@example.com')->update(['email' => null]);

        $this->runQueuedJobs();

        Mail::assertNothingSent();
        $this->assertNotNull(Message::sole()->drop_at);
    }

    public function test_a_recipient_without_an_address_is_not_queued(): void
    {
        $this->queueFor(null);

        Bus::assertNotDispatched(SendNewsletter::class);
        $this->assertSame(0, Message::count());
    }

    private function queueFor(?string $address): SoftDeletingRecipient
    {
        Bus::fake();
        Mail::fake();

        Mailer::events(Event::make('signed-up', 'Signed up'));

        Newsletter::create([
            'category' => 'general',
            'event' => 'signed-up',
            'is_active' => true,
            'after_sec' => 0,
            'subject' => 'Hi',
            'body' => 'Hello',
        ]);

        $recipient = SoftDeletingRecipient::create(['email' => $address, 'name' => 'Ada']);

        Mailer::event('signed-up', $recipient);

        return $recipient;
    }

    private function queueMessages(): Newsletter
    {
        Bus::fake();
        Mail::fake();

        Mailer::events(Event::make('signed-up', 'Signed up'));

        Mailer::actions(Action::make('grant', 'Grant credit')->execute(function () {
            $this->executed++;
        }));

        $newsletter = Newsletter::create([
            'category' => 'general',
            'event' => 'signed-up',
            'action' => 'grant',
            'is_active' => true,
            'after_sec' => 3600,
            'subject' => 'Hi',
            'body' => 'Hello',
        ]);

        $recipient = SoftDeletingRecipient::create(['email' => 'ada@example.com', 'name' => 'Ada']);

        $newsletter->schedule($recipient, now()->addMinutes(10));

        Mailer::event('signed-up', $recipient);

        return $newsletter;
    }

    private function runQueuedJobs(): void
    {
        Bus::dispatched(SendNewsletter::class)->each(fn (SendNewsletter $job) => unserialize(serialize($job))->handle());
    }

    private function assertDroppedWithoutSending(): void
    {
        Mail::assertNothingSent();

        $this->assertSame(0, $this->executed);
        $this->assertSame(2, Message::whereNotNull('drop_at')->count());
    }
}
