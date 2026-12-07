<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Models\Newsletter;
use Illuminate\Foundation\Testing\RefreshDatabase;

class QueryValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mailer::auth(fn () => true);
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

    public function test_pages_reject_a_bad_query_without_flashing_it(): void
    {
        $newsletter = $this->newsletter();

        foreach ([
            'The selected sort is invalid.' => route('mailer.newsletters.index', ['sort' => 'bogus', 'content' => 'x']),
            'The from field must be a valid date.' => route('mailer.newsletters.show', [$newsletter, 'from' => 'not-a-date', 'content' => 'x']),
        ] as $message => $url) {
            $response = $this->get($url)
                ->assertStatus(422)
                ->assertSessionMissing('_old_input')
                ->assertSessionMissing('errors');

            $this->assertSame($message, $response->exception->getMessage());
        }
    }

    public function test_statistics_reject_a_bad_range_as_json_without_flashing_it(): void
    {
        $newsletter = $this->newsletter();

        foreach ([
            route('mailer.newsletters.statistics.index', ['from' => 'not-a-date', 'content' => 'x']),
            route('mailer.newsletters.statistics.show', [$newsletter, 'from' => 'not-a-date', 'content' => 'x']),
        ] as $url) {
            $this->get($url)
                ->assertStatus(422)
                ->assertJsonValidationErrors('from')
                ->assertSessionMissing('_old_input')
                ->assertSessionMissing('errors');
        }
    }
}
