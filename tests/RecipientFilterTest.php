<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Action;
use Dinubo\Mailer\Event;
use Dinubo\Mailer\Filter;
use Dinubo\Mailer\Jobs\SendNewsletter;
use Dinubo\Mailer\Mail\Newsletter as NewsletterMail;
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Models\Message;
use Dinubo\Mailer\Models\Newsletter;
use Dinubo\Mailer\Traits\Receivable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class RecipientFilterTest extends TestCase
{
    use RefreshDatabase;

    private int $executed = 0;

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('filter_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->timestamp('unsubscribed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['mailer.recipient_model' => FilterRecipient::class]);

        Bus::fake();
        Mail::fake();

        Mailer::events(Event::make('signed-up', 'Signed up'));

        Mailer::actions(Action::make('grant', 'Grant credit')->execute(function () {
            $this->executed++;
        }));
    }

    public function test_an_event_newsletter_is_not_queued_for_a_recipient_the_filter_excludes(): void
    {
        Mailer::filter(Filter::make(query: fn (Builder $query) => $query->whereNull('unsubscribed_at')));

        $this->newsletter(['event' => 'signed-up']);

        Mailer::event('signed-up', $this->recipient(['unsubscribed_at' => now()]));

        $this->assertSame(0, Message::count());
        Bus::assertNotDispatched(SendNewsletter::class);
    }

    public function test_a_collection_filter_applies_to_event_newsletters(): void
    {
        Mailer::filter(Filter::make(collection: fn (Collection $recipients) => $recipients->whereNull('unsubscribed_at')));

        $this->newsletter(['event' => 'signed-up']);

        Mailer::event('signed-up', $this->recipient(['unsubscribed_at' => now()]));

        $this->assertSame(0, Message::count());
        Bus::assertNotDispatched(SendNewsletter::class);
    }

    public function test_queued_messages_are_dropped_when_their_recipient_no_longer_passes_the_filter(): void
    {
        Mailer::filter(Filter::make(query: fn (Builder $query) => $query->whereNull('unsubscribed_at')));

        $this->newsletter(['segment' => 'all', 'daily_rate' => 100, 'action' => 'grant']);
        $this->newsletter(['event' => 'signed-up', 'action' => 'grant']);

        $recipient = $this->recipient();

        $this->artisan('mailer:newsletters')->assertExitCode(0);

        Mailer::event('signed-up', $recipient);

        $this->assertSame(2, Message::count());

        $recipient->update(['unsubscribed_at' => now()]);

        $this->runQueuedJobs();

        Mail::assertNothingSent();
        $this->assertSame(0, $this->executed);
        $this->assertSame(2, Message::whereNotNull('drop_at')->count());
    }

    public function test_a_rule_for_segment_newsletters_only_leaves_event_newsletters_alone(): void
    {
        Mailer::filter(Filter::make(query: fn (Builder $query, Newsletter $newsletter, ?Event $event) => $query->when(
            ! $event,
            fn (Builder $query) => $query->where('created_at', '<', now()->subSeconds($newsletter->after_sec)),
        )));

        $this->newsletter(['segment' => 'all', 'daily_rate' => 100, 'after_sec' => 86400]);
        $this->newsletter(['event' => 'signed-up', 'after_sec' => 86400]);

        $recipient = $this->recipient(['created_at' => now()->subMinute()]);

        $this->artisan('mailer:newsletters')->assertExitCode(0);

        $this->assertSame(0, Message::count());

        Mailer::event('signed-up', $recipient);

        $this->assertSame(1, Message::count());

        $this->runQueuedJobs();

        Mail::assertSent(NewsletterMail::class, 1);
    }

    private function newsletter(array $attributes): Newsletter
    {
        return Newsletter::create($attributes + [
            'category' => 'general',
            'is_active' => true,
            'after_sec' => 3600,
            'subject' => 'Hi',
            'body' => 'Hello',
        ]);
    }

    private function recipient(array $attributes = []): FilterRecipient
    {
        return FilterRecipient::create($attributes + ['email' => 'ada@example.com']);
    }

    private function runQueuedJobs(): void
    {
        Bus::dispatched(SendNewsletter::class)->each(fn (SendNewsletter $job) => unserialize(serialize($job))->handle());
    }
}

class FilterRecipient extends Model
{
    use Receivable, SoftDeletes;

    protected $table = 'filter_recipients';

    protected $guarded = [];
}
