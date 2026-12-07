<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Models\Newsletter;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;

class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mailer::auth(fn () => true);
        Vite::useCspNonce('test-nonce');
    }

    private function newsletter(): Newsletter
    {
        return Newsletter::create([
            'category' => 'general',
            'after_sec' => 0,
            'subject' => 'subject',
            'body' => 'body',
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    public function test_admin_pages_work_under_a_nonce_only_policy(): void
    {
        $newsletter = $this->newsletter();

        foreach ([
            route('mailer.newsletters.index'),
            route('mailer.newsletters.create'),
            route('mailer.newsletters.show', $newsletter),
            route('mailer.newsletters.edit', $newsletter),
            route('mailer.newsletters.edit', $newsletter).'?delete',
        ] as $url) {
            $xpath = $this->xpath($this->get($url)->assertOk()->getContent());

            foreach ([
                '//script[not(@src)][not(@nonce="test-nonce")]',
                '//style[not(@nonce="test-nonce")]',
                '//@*[starts-with(name(), "on")]',
                '//@style',
                '//script[@src][not(@integrity) or not(@crossorigin)]',
                '//link[@rel="stylesheet"][not(@integrity) or not(@crossorigin)]',
            ] as $query) {
                $this->assertSame(0, $xpath->query($query)->length, "$url: $query");
            }

            foreach ($xpath->query('//script/@src | //link[@rel="stylesheet"]/@href') as $file) {
                $this->assertMatchesRegularExpression('~@\d+\.\d+\.\d+/~', $file->value, $url);
            }
        }
    }

    public function test_the_preview_runs_no_script(): void
    {
        $xpath = $this->xpath($this->get(route('mailer.newsletters.preview', $this->newsletter()))->assertOk()->getContent());

        $this->assertSame(0, $xpath->query('//script | //@*[starts-with(name(), "on")]')->length);
    }
}
