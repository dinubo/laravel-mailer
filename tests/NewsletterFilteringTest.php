<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Http\Controllers\NewsletterController;
use Dinubo\Mailer\Models\Newsletter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class NewsletterFilteringTest extends TestCase
{
    use RefreshDatabase;

    private function newsletter(array $attributes): Newsletter
    {
        return Newsletter::create(array_merge([
            'category' => 'general',
            'after_sec' => 0,
            'subject' => 'subject',
            'body' => 'body',
        ], $attributes));
    }

    /** @return array<int> the newsletter ids the index controller would render */
    private function indexIds(array $query): array
    {
        return $this->idsFor(Request::create('/', 'GET', $query));
    }

    /** @return array<int> */
    private function idsFor(Request $request): array
    {
        $view = (new NewsletterController())->index($request);

        return $view->getData()['newsletters']->pluck('id')->all();
    }

    public function test_filters_by_active_status(): void
    {
        $on = $this->newsletter(['is_active' => true]);
        $off = $this->newsletter(['is_active' => false]);

        $this->assertSame([$on->id], $this->indexIds(['status' => 'active']));
        $this->assertSame([$off->id], $this->indexIds(['status' => 'inactive']));
    }

    public function test_filters_by_a_column_value(): void
    {
        $welcome = $this->newsletter(['segment' => 'welcome']);
        $this->newsletter(['segment' => 'winback']);

        $this->assertSame([$welcome->id], $this->indexIds(['segment' => 'welcome']));
    }

    public function test_combines_a_filter_with_sorting(): void
    {
        $a = $this->newsletter(['is_active' => true, 'subject' => 'Apple']);
        $b = $this->newsletter(['is_active' => true, 'subject' => 'Banana']);
        $this->newsletter(['is_active' => false, 'subject' => 'Cherry']);

        $this->assertSame(
            [$b->id, $a->id],
            $this->indexIds(['status' => 'active', 'sort' => 'subject', 'dir' => 'desc']),
        );
    }

    public function test_a_filter_persists_in_the_session(): void
    {
        $on = $this->newsletter(['is_active' => true]);
        $this->newsletter(['is_active' => false]);

        $this->indexIds(['status' => 'active']);

        $this->assertSame([$on->id], $this->indexIds([]));
    }

    public function test_the_all_choice_clears_a_sticky_filter(): void
    {
        $on = $this->newsletter(['is_active' => true]);
        $off = $this->newsletter(['is_active' => false]);

        $this->indexIds(['status' => 'active']);

        // "All" submits an empty value; the HTTP kernel normalises it to null
        // (ConvertEmptyStringsToNull), and a present-but-null param clears the filter.
        $request = Request::create('/', 'GET', []);
        $request->query->set('status', null);

        $this->assertSame([$on->id, $off->id], $this->idsFor($request));
        $this->assertSame([$on->id, $off->id], $this->indexIds([]));
    }

    public function test_rejects_an_unknown_filter_value(): void
    {
        $this->expectException(HttpException::class);

        $this->indexIds(['status' => 'bogus']);
    }
}
