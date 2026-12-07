<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Action;
use Dinubo\Mailer\Event;
use Dinubo\Mailer\Http\Controllers\NewsletterSendController;
use Dinubo\Mailer\Jobs\SendNewsletter;
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Models\Newsletter;
use Dinubo\Mailer\Placeholder;
use Dinubo\Mailer\Tests\Fixtures\SoftDeletingRecipient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class PlaceholderUsageTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'array', 'mailer.recipient_model' => SoftDeletingRecipient::class]);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('test_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('name');
            $table->softDeletes();
        });
    }

    public function test_a_newsletter_without_a_token_does_not_build_its_placeholder(): void
    {
        $this->register();

        $this->send($this->newsletter('Hi', 'Hello', 'signed-up', 'grant'));

        $this->assertSame(['execute'], $this->calls);
    }

    public function test_a_used_placeholder_is_built_once_per_mail(): void
    {
        $this->register();
        $newsletter = $this->newsletter('{{link}}', 'Go {{link}} {{url}} {{credit}}', 'signed-up', 'grant');

        $this->send($newsletter);
        $this->send($newsletter);

        $this->assertEqualsCanonicalizing(
            ['execute', 'execute', 'action credit', 'action credit', 'event url', 'event url', 'global link', 'global link'],
            $this->calls,
        );

        foreach (Mail::mailer('array')->getSymfonyTransport()->messages() as $sent) {
            $email = $sent->getOriginalMessage();

            $this->assertStringContainsString($email->getSubject(), $email->getHtmlBody());
        }
    }

    public function test_only_the_winning_placeholder_of_a_shared_name_runs(): void
    {
        Mailer::placeholders($this->counted('global', 'url'));
        Mailer::events(Event::make('signed-up', 'Signed up')->placeholders($this->counted('event', 'url')));
        Mailer::actions(Action::make('grant', 'Grant credit')->execute(fn () => [])->placeholders($this->counted('action', 'url')));

        $this->send($this->newsletter('Hi', 'Go {{url}}', 'signed-up', 'grant'));
        $this->send($this->newsletter('Hi', 'Go {{url}}', 'signed-up'));
        $this->send($this->newsletter('Hi', 'Go {{url}}'));

        $this->assertSame(['action url', 'event url', 'global url'], $this->calls);
    }

    public function test_preview_runs_a_sample_only_when_its_placeholders_are_used(): void
    {
        $this->register();

        $this->newsletter('Hi', 'Hello', 'signed-up', 'grant')->preview($this->recipient());

        $this->assertSame([], $this->calls);

        $this->newsletter('Hi', 'Go {{url}}', 'signed-up', 'grant')->preview($this->recipient());

        $this->assertSame(['event sample', 'event url'], $this->calls);
    }

    public function test_test_send_runs_a_sample_only_when_its_placeholders_are_used(): void
    {
        $this->register();
        $user = $this->recipient();
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        (new NewsletterSendController())($request, $this->newsletter('Hi', 'Use {{credit}}', 'signed-up', 'grant'));

        $this->assertSame(['action sample', 'action credit'], $this->calls);
    }

    private function register(): void
    {
        Mailer::placeholders($this->counted('global', 'link'));

        Mailer::events(
            Event::make('signed-up', 'Signed up')
                ->sample(function () {
                    $this->calls[] = 'event sample';

                    return [];
                })
                ->placeholders($this->counted('event', 'url'))
        );

        Mailer::actions(
            Action::make('grant', 'Grant credit')
                ->sample(function () {
                    $this->calls[] = 'action sample';

                    return [];
                })
                ->execute(function () {
                    $this->calls[] = 'execute';

                    return [];
                })
                ->placeholders($this->counted('action', 'credit'))
        );
    }

    private function counted(string $source, string $id): Placeholder
    {
        return Placeholder::make($id, function () use ($source, $id) {
            $this->calls[] = "$source $id";

            return "$source-$id-" . count($this->calls);
        });
    }

    private function newsletter(string $subject, string $body, ?string $event = null, ?string $action = null): Newsletter
    {
        return Newsletter::create([
            'category' => 'general',
            'is_active' => true,
            'after_sec' => 0,
            'subject' => $subject,
            'body' => $body,
            'event' => $event,
            'action' => $action,
        ]);
    }

    private function recipient(): SoftDeletingRecipient
    {
        return SoftDeletingRecipient::create(['email' => 'ada@example.com', 'name' => 'Ada']);
    }

    private function send(Newsletter $newsletter): void
    {
        $message = $newsletter->message($this->recipient());
        $message->save();

        (new SendNewsletter($message, $newsletter->event))->handle();
    }
}
