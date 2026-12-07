<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Mail\Newsletter as NewsletterMail;
use Dinubo\Mailer\Models\Contact;
use Dinubo\Mailer\Models\Message;
use Dinubo\Mailer\Models\Newsletter;
use Dinubo\Mailer\Tests\Fixtures\Recipient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mime\Email;

class UnsubscribeTest extends TestCase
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

    public function test_opening_the_link_asks_for_confirmation_without_unsubscribing(): void
    {
        $message = $this->message();

        $this->get(route('mailer.unsubscribe', $message->refId()))
            ->assertOk()
            ->assertViewIs('mailer::unsubscribe-confirm')
            ->assertSee('<form method="POST" action="' . route('mailer.unsubscribe.store', $message->refId()) . '">', false);

        $this->assertNull($message->fresh()->unsubscribe_at);
        $this->assertNull($message->contact->fresh()->unsubscribe_at);
    }

    public function test_opening_the_link_when_already_unsubscribed_shows_the_unsubscribed_page(): void
    {
        $message = $this->message();
        $message->contact->unsubscribe_at = now();
        $message->contact->save();

        $this->get(route('mailer.unsubscribe', $message->refId()))
            ->assertOk()
            ->assertViewIs('mailer::unsubscribe');

        $this->assertNull($message->fresh()->unsubscribe_at);
        $this->assertTrue($message->logs()->doesntExist());
    }

    public function test_a_one_click_post_unsubscribes_without_a_csrf_token(): void
    {
        $this->app['env'] = 'local';

        $message = $this->message();

        $this->post(route('mailer.unsubscribe.store', $message->refId()), ['List-Unsubscribe' => 'One-Click'])
            ->assertOk()
            ->assertViewIs('mailer::unsubscribe');

        $this->assertNotNull($message->fresh()->unsubscribe_at);
        $this->assertNotNull($message->contact->fresh()->unsubscribe_at);
    }

    public function test_an_unknown_ref_id_is_not_found(): void
    {
        $refId = str_repeat('0', 32);

        $this->get(route('mailer.unsubscribe', $refId))->assertNotFound();
        $this->post(route('mailer.unsubscribe.store', $refId))->assertNotFound();
    }

    public function test_communication_mail_carries_the_one_click_headers(): void
    {
        $headers = $this->sendNewsletter()->getHeaders();

        $this->assertSame('<' . route('mailer.unsubscribe.store', Message::sole()->refId()) . '>', $headers->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')->getBodyAsString());
    }

    public function test_the_mailto_address_is_kept_when_configured(): void
    {
        config(['mailer.unsubscribe_address' => 'unsubscribe@example.com']);

        $headers = $this->sendNewsletter()->getHeaders();
        $refId = Message::sole()->refId();

        $this->assertSame(
            '<' . route('mailer.unsubscribe.store', $refId) . '>, <mailto:unsubscribe@example.com?subject=unsubscribe-' . $refId . '>',
            $headers->get('List-Unsubscribe')->getBodyAsString(),
        );
    }

    public function test_mail_without_enforced_unsubscriptions_carries_no_unsubscribe_headers(): void
    {
        config(['mail.default' => 'array', 'mailer.unsubscribe_address' => 'unsubscribe@example.com']);

        Mail::html('<p>Receipt</p>', fn ($message) => $message->to('ada@example.com')->subject('Receipt'));

        $headers = $this->sentEmail()->getHeaders();

        $this->assertFalse($headers->has('List-Unsubscribe'));
        $this->assertFalse($headers->has('List-Unsubscribe-Post'));
    }

    private function message(): Message
    {
        return Contact::from('ada@example.com')->messages()->create([
            'category' => 'communication',
            'subject' => 'x',
        ]);
    }

    private function sendNewsletter(): Email
    {
        config(['mail.default' => 'array']);

        $newsletter = Newsletter::create([
            'subject' => 'Hi',
            'body' => 'Hello',
            'category' => 'communication',
            'after_sec' => 0,
        ]);

        $message = $newsletter->message(Recipient::create(['email' => 'ada@example.com', 'name' => 'Ada']));
        $message->save();

        Mail::send(new NewsletterMail($message, []));

        return $this->sentEmail();
    }

    private function sentEmail(): Email
    {
        return Mail::getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    }
}
