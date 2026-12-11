<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Mail\Newsletter as NewsletterMail;
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Models\Message;
use Dinubo\Mailer\Models\Newsletter;
use Dinubo\Mailer\Tests\Fixtures\Recipient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class LinkProcessingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'array']);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('test_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('name');
        });
    }

    public function test_a_tracked_path_link_is_stored_as_written_and_redirects_to_the_site(): void
    {
        config(['mailer.communication.enable_utm' => false]);

        $message = $this->sendNewsletter('[share](/share/abc) [x](https://example.com/x) [mail](mailto:a@b.c) [top](#top)');

        $html = $this->sentHtml();

        $this->assertStringContainsString('href="' . e($this->clickUrl($message, '/share/abc')) . '"', $html);
        $this->assertStringContainsString('href="' . e($this->clickUrl($message, 'https://example.com/x')) . '"', $html);
        $this->assertStringContainsString('href="mailto:a@b.c"', $html);
        $this->assertStringContainsString('href="#top"', $html);

        $this->get($this->clickUrl($message, '/share/abc'))->assertRedirect('http://localhost/share/abc');
    }

    public function test_a_tracked_link_to_the_sites_own_address_is_stored_as_a_path(): void
    {
        config(['mailer.communication.enable_utm' => false]);

        $message = $this->sendNewsletter('[a](http://localhost/page?x=1&y=2) [b](https://example.com/x) [c](//example.com/y)');

        $links = $message->refresh()->links;

        $this->assertContains('/page?x=1&y=2', $links);
        $this->assertNotContains('http://localhost/page?x=1&y=2', $links);
        $this->assertContains('https://example.com/x', $links);
        $this->assertStringContainsString('href="//example.com/y"', $this->sentHtml());

        $this->get($this->clickUrl($message, '/page?x=1&y=2'))->assertRedirect('http://localhost/page?x=1&y=2');
    }

    public function test_without_tracking_a_path_link_gets_the_sites_address(): void
    {
        Mail::html('<p><a href="/share/abc">a</a> <a href="https://example.com/x">b</a></p>', fn ($mail) => $mail->to('ada@example.com')->subject('Hi'));

        $this->assertSame('<p><a href="http://localhost/share/abc">a</a> <a href="https://example.com/x">b</a></p>', $this->sentHtml());
    }

    public function test_without_tracking_utm_tags_go_on_the_link_itself(): void
    {
        config(['mailer.transactional.enable_utm' => true, 'mailer.communication.enable_utm' => false]);

        Mail::html('<p><a href="/share/abc">a</a> <a href="https://example.com/x">b</a></p>', fn ($mail) => $mail->to('ada@example.com')->subject('Hi'));

        $html = $this->sentHtml();

        $this->assertStringContainsString('href="http://localhost/share/abc?utm_source=newsletter', $html);
        $this->assertStringContainsString('href="https://example.com/x?utm_source=newsletter', $html);
    }

    public function test_only_the_links_change_in_the_sent_html(): void
    {
        config(['mailer.transactional.enable_click_tracking' => true]);

        Mail::html("<p>Καλημέρα <a class='x' href='https://example.com/x'>x</a></p>", fn ($mail) => $mail->to('ada@example.com')->subject('Hi'));

        $click = $this->clickUrl(Message::sole(), 'https://example.com/x');

        $this->assertSame("<p>Καλημέρα <a class='x' href='" . e($click) . "'>x</a></p>", $this->sentHtml());
    }

    private function sendNewsletter(string $body): Message
    {
        $newsletter = Newsletter::create(['subject' => 'Hi', 'body' => $body, 'category' => 'communication', 'after_sec' => 0]);

        $message = $newsletter->message(Recipient::create(['email' => 'ada@example.com', 'name' => 'Ada']));
        $message->save();

        Mail::send(new NewsletterMail($message, []));

        return $message;
    }

    private function sentHtml(): string
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody();
    }

    private function clickUrl(Message $message, string $link): string
    {
        $key = array_search($link, $message->refresh()->links ?? [], true);

        $this->assertNotFalse($key, "'$link' isn't among the stored links");

        return route('mailer.click', ['refId' => $message->refId(), 'key' => Mailer::toPlainId($key)]);
    }
}
