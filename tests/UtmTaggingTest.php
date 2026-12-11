<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Models\Contact;
use Dinubo\Mailer\Models\Message;
use Dinubo\Mailer\Models\Newsletter;
use Illuminate\Foundation\Testing\RefreshDatabase;

class UtmTaggingTest extends TestCase
{
    use RefreshDatabase;

    private function message(array $attributes = [], bool $withMailable = true): Message
    {
        $message = Contact::from('user@example.com')->messages()->make(array_merge([
            'category' => 'promo-x',
            'is_transactional' => false,
            'subject' => 'x',
        ], $attributes));

        if ($withMailable) {
            $message->setMailable(Newsletter::create(['subject' => 'x', 'body' => 'y', 'category' => 'n', 'after_sec' => 0]));
        }

        $message->save();

        return $message;
    }

    private function utmQuery(string $url): array
    {
        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);

        return $query;
    }

    public function test_it_appends_the_full_utm_set_for_a_communication_message(): void
    {
        $message = $this->message();

        $query = $this->utmQuery($message->utmUrl('https://example.com/page'));

        $this->assertSame('newsletter', $query['utm_source']);
        $this->assertSame('email', $query['utm_medium']);
        $this->assertSame('promo-x', $query['utm_campaign']);
        $this->assertSame('newsletter-' . $message->mailable->getKey(), $query['utm_content']);
        $this->assertSame($message->contact->uuid, $query['uid']);
    }

    public function test_utm_campaign_falls_back_to_the_newsletter_id_without_a_category(): void
    {
        $message = $this->message(['category' => null]);

        $query = $this->utmQuery($message->utmUrl('https://example.com/page'));

        $expected = 'newsletter-' . $message->mailable->getKey();

        $this->assertSame($expected, $query['utm_campaign']);
        $this->assertSame($expected, $query['utm_content']);
    }

    public function test_it_does_not_clobber_params_the_author_already_set(): void
    {
        $message = $this->message();

        $query = $this->utmQuery($message->utmUrl('https://example.com/page?utm_source=manual&ref=42'));

        $this->assertSame('manual', $query['utm_source']);
        $this->assertSame('42', $query['ref']);
        $this->assertSame('email', $query['utm_medium']);
    }

    public function test_it_preserves_the_fragment(): void
    {
        $message = $this->message();

        $url = $message->utmUrl('https://example.com/page#section');

        $this->assertStringEndsWith('#section', $url);
        $this->assertStringContainsString('utm_source=newsletter', $url);
    }

    public function test_it_leaves_non_http_links_untouched(): void
    {
        $message = $this->message();

        foreach (['mailto:hi@example.com', 'tel:+15551234', '#top', '//example.com/x', 'relative', ''] as $url) {
            $this->assertSame($url, $message->utmUrl($url));
        }
    }

    public function test_it_tags_a_path_on_the_site(): void
    {
        $url = $this->message()->utmUrl('/share/abc?ref=42');

        $this->assertStringStartsWith('/share/abc?', $url);
        $this->assertSame('newsletter', $this->utmQuery($url)['utm_source']);
        $this->assertSame('42', $this->utmQuery($url)['ref']);
    }

    public function test_it_skips_tagging_when_disabled_for_the_type(): void
    {
        $url = 'https://example.com/page';

        $transactional = $this->message(['is_transactional' => true]);
        $this->assertSame($url, $transactional->utmUrl($url));

        config(['mailer.communication.enable_utm' => false]);
        $communication = $this->message();
        $this->assertSame($url, $communication->utmUrl($url));
    }
}
