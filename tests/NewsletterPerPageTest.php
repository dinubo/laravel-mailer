<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Http\Controllers\NewsletterController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class NewsletterPerPageTest extends TestCase
{
    use RefreshDatabase;

    private function perPage(array $query): int
    {
        $view = (new NewsletterController())->index(Request::create('/', 'GET', $query));

        return $view->getData()['newsletters']->perPage();
    }

    public function test_defaults_to_25_per_page(): void
    {
        $this->assertSame(25, $this->perPage([]));
    }

    public function test_honours_a_chosen_per_page(): void
    {
        $this->assertSame(50, $this->perPage(['per_page' => '50']));
    }

    public function test_rejects_an_unknown_per_page(): void
    {
        $this->expectException(HttpException::class);

        $this->perPage(['per_page' => '7']);
    }

    public function test_per_page_persists_in_the_session(): void
    {
        $this->perPage(['per_page' => '100']);

        $this->assertSame(100, $this->perPage([]));
    }
}
