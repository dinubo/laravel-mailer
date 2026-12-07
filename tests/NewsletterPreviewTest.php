<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Action;
use Dinubo\Mailer\Event;
use Dinubo\Mailer\Http\Controllers\NewsletterController;
use Dinubo\Mailer\Http\Controllers\NewsletterPreviewController;
use Dinubo\Mailer\Http\Controllers\NewsletterSendController;
use Dinubo\Mailer\Mail\Newsletter as NewsletterMail;
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Models\Contact;
use Dinubo\Mailer\Models\Log;
use Dinubo\Mailer\Models\Message;
use Dinubo\Mailer\Models\Newsletter;
use Dinubo\Mailer\Placeholder;
use Dinubo\Mailer\Tests\Fixtures\Recipient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

class NewsletterPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mailer.recipient_model' => Recipient::class]);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('test_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('name');
        });
    }

    protected function defineRoutes($router)
    {
        $router->get('sign-in/{recipient}', fn () => 'ok')->name('sign-in');
    }

    public function test_preview_uses_preview_closures_and_writes_nothing(): void
    {
        $this->registerHostPlaceholders();
        $ada = $this->ada();
        $newsletter = $this->newsletter();
        $before = $this->rowCounts();

        $html = (string) (new NewsletterPreviewController())($this->requestAs($ada), $newsletter);

        $this->assertStringContainsString('Hello Ada.', $html);
        $this->assertStringContainsString('https://example.com/chat', $html);
        $this->assertStringContainsString('row-preview', $html);
        $this->assertStringNotContainsString('signature=', $html);
        $this->assertSame($before, $this->rowCounts());
    }

    public function test_a_stored_message_previews_for_its_recipient_after_its_newsletter_is_deleted(): void
    {
        $this->registerHostPlaceholders();
        $newsletter = $this->newsletter();
        $message = $newsletter->message($this->ada());
        $message->save();
        $newsletter->delete();
        $message = Message::find($message->id);
        $before = $this->rowCounts();

        $preview = $message->preview();

        $this->assertSame('Hi Ada https://example.com/chat', $preview['subject']);
        $this->assertStringContainsString('Hello Ada.', $preview['html']);
        $this->assertStringContainsString('row-preview', $preview['html']);
        $this->assertStringNotContainsString('signature=', $preview['html']);
        $this->assertSame($before, $this->rowCounts());
    }

    public function test_event_and_action_preview_closures_get_the_sample_args(): void
    {
        $calls = [];

        Mailer::events(
            Event::make('signed-up', 'Signed up')
                ->sample(fn (Recipient $recipient) => ['sample-reading'])
                ->placeholders(
                    Placeholder::make('url', function () use (&$calls) {
                        $calls[] = 'event placeholder';

                        return 'real';
                    })->preview(fn (Recipient $recipient, string $reading) => "event-$reading")
                )
        );

        Mailer::actions(
            Action::make('grant', 'Grant credit')
                ->sample(fn (Recipient $recipient, Newsletter $newsletter) => ['sample-credit'])
                ->execute(function () use (&$calls) {
                    $calls[] = 'execute';

                    return [];
                })
                ->placeholders(
                    Placeholder::make('credit', function () use (&$calls) {
                        $calls[] = 'action placeholder';

                        return 'real';
                    })->preview(fn (Recipient $recipient, string $credit) => "action-$credit")
                )
        );

        $newsletter = $this->newsletter([
            'event' => 'signed-up',
            'action' => 'grant',
            'subject' => 'Hi',
            'body' => 'Read {{url}} and use {{credit}}',
        ]);

        $html = (string) (new NewsletterPreviewController())($this->requestAs($this->ada()), $newsletter);

        $this->assertStringContainsString('event-sample-reading', $html);
        $this->assertStringContainsString('action-sample-credit', $html);
        $this->assertSame([], $calls);
    }

    public function test_preview_without_a_recipient_user_uses_an_unsaved_blank_recipient(): void
    {
        $this->registerHostPlaceholders();
        $newsletter = $this->newsletter();
        $staff = new class extends Model {};
        $before = $this->rowCounts();

        foreach ([null, $staff] as $user) {
            $html = (string) (new NewsletterPreviewController())($this->requestAs($user), $newsletter);

            $this->assertStringContainsString('Hello .', $html);
            $this->assertStringContainsString('https://example.com/chat', $html);
        }

        $this->assertSame($before, $this->rowCounts());
    }

    public function test_preview_returns_null_for_a_message_it_cannot_render(): void
    {
        $ada = $this->ada();
        $gone = Recipient::create(['email' => 'gone@example.com', 'name' => 'Gone']);
        $newsletter = $this->newsletter();

        $messages = [
            'no mailable' => $this->storedMessage(null, $ada),
            'another model' => $this->storedMessage($ada, $ada),
            'no recipient' => $this->storedMessage($newsletter, null),
            'hard-deleted recipient' => $this->storedMessage($newsletter, $gone),
            'unknown recipient class' => $this->storedMessage($newsletter, $ada, ['receivable_type' => 'App\\Models\\Gone']),
            'unknown mailable class' => $this->storedMessage($newsletter, $ada, ['mailable_type' => 'App\\Models\\Gone']),
        ];

        $gone->delete();

        foreach ($messages as $case => $message) {
            $this->assertNull(Message::find($message->id)->preview(), $case);
        }
    }

    public function test_test_send_keeps_using_the_real_closures(): void
    {
        Mail::fake();

        Mailer::placeholders(Placeholder::make('code', fn () => 'real-code')->preview(fn () => 'preview-code'));

        Mailer::events(
            Event::make('signed-up', 'Signed up')
                ->sample(fn (Recipient $recipient) => ['sample-reading'])
                ->placeholders(
                    Placeholder::make('url', fn (Recipient $recipient, string $reading) => "real-$reading")
                        ->preview(fn () => 'preview-url')
                )
        );

        $newsletter = $this->newsletter([
            'event' => 'signed-up',
            'subject' => 'Hi',
            'body' => 'Code {{code}}, reading {{url}}',
        ]);

        (new NewsletterSendController())($this->requestAs($this->ada()), $newsletter);

        Mail::assertSent(NewsletterMail::class, function (NewsletterMail $mail) {
            $html = $mail->render();

            return str_contains($html, 'real-code')
                && str_contains($html, 'real-sample-reading')
                && ! str_contains($html, 'preview-');
        });
    }

    public function test_the_show_page_gets_the_rendered_subject(): void
    {
        $this->registerHostPlaceholders();
        $newsletter = $this->newsletter();

        $view = (new NewsletterController())->show($this->requestAs($this->ada()), $newsletter);

        $this->assertSame('Hi Ada https://example.com/chat', $view->getData()['subject']);
    }

    public function test_the_show_page_has_no_subject_line_when_the_preview_fails(): void
    {
        Mailer::events(
            Event::make('signed-up', 'Signed up')
                ->sample(fn () => throw new \RuntimeException('Missing content'))
                ->placeholders(Placeholder::make('url', fn () => 'real'))
        );
        $newsletter = $this->newsletter(['event' => 'signed-up', 'body' => 'Read {{url}}']);

        $view = (new NewsletterController())->show($this->requestAs($this->ada()), $newsletter);

        $this->assertNull($view->getData()['subject']);
        $this->assertStringNotContainsString('<strong>Subject:</strong>', $view->render());
    }

    private function registerHostPlaceholders(): void
    {
        Mailer::placeholders([
            Placeholder::make('name', fn (Recipient $recipient) => $recipient->name),
            Placeholder::make('link', fn (Recipient $recipient) => URL::temporarySignedRoute('sign-in', now()->addDays(7), ['recipient' => $recipient->id]))
                ->preview(fn (Recipient $recipient) => 'https://example.com/chat'),
            Placeholder::make('row', function (Recipient $recipient) {
                Recipient::create(['email' => 'row@example.com', 'name' => 'Row']);

                return 'row-created';
            }, 'row-preview'),
        ]);
    }

    private function ada(): Recipient
    {
        return Recipient::create(['email' => 'ada@example.com', 'name' => 'Ada']);
    }

    private function newsletter(array $attributes = []): Newsletter
    {
        return Newsletter::create(array_merge([
            'category' => 'general',
            'after_sec' => 0,
            'subject' => 'Hi {{name}} {{link}}',
            'body' => 'Hello {{name}}. Chat: {{link}} Reading: {{row}}',
        ], $attributes));
    }

    private function storedMessage(?Model $mailable, ?Model $recipient, array $overrides = []): Message
    {
        $message = Contact::from('ada@example.com')->messages()->make(['subject' => 'Subject']);

        $message->setMailable($mailable)->setReceivable($recipient)->forceFill($overrides)->save();

        return $message;
    }

    private function requestAs(?object $user): Request
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    /** @return array<int, int> */
    private function rowCounts(): array
    {
        return [Recipient::count(), Contact::count(), Message::count(), Log::count()];
    }
}
