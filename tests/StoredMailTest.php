<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class StoredMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_sent_mail_is_not_stored_by_default(): void
    {
        $this->sendSignInLink();

        foreach (['mailer_contacts', 'mailer_messages', 'mailer_logs'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => Arr::except((array) $row, 'links'));

            $this->assertNotEmpty($rows);
            $this->assertStringNotContainsString('s1gn4tur3', json_encode($rows), $table);
        }
    }

    public function test_sent_mail_is_stored_when_enabled(): void
    {
        config(['mailer.store_body' => true]);

        $this->sendSignInLink();

        $this->assertStringContainsString('s1gn4tur3', Message::sole()->body);
    }

    private function sendSignInLink(): void
    {
        config(['mail.default' => 'array']);

        Mail::html('<p><a href="https://example.com/login?signature=s1gn4tur3">Sign in</a></p>', function ($message) {
            $message->from('from@example.com')
                ->to('to@example.com')
                ->subject('Sign in');
        });
    }
}
