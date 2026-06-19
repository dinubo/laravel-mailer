<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Jobs\SendNewsletter;
use Dinubo\Mailer\Models\Newsletter;
use Dinubo\Mailer\Tests\Fixtures\Recipient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;

class NewsletterScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('test_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('name');
        });
    }

    public function test_scheduling_a_newsletter_persists_a_non_transactional_message(): void
    {
        Bus::fake();

        $recipient = Recipient::create([
            'email' => 'ada@example.com',
            'name' => 'Ada',
        ]);

        $newsletter = Newsletter::create([
            'subject' => 'Hi {{name}}',
            'body' => 'Hello {{name}}',
            'category' => 'communication',
            'after_sec' => 0,
        ]);

        $newsletter->schedule($recipient);

        Bus::assertDispatched(SendNewsletter::class);

        $this->assertFalse($newsletter->mails()->first()->is_transactional);
    }
}
