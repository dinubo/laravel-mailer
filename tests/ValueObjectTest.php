<?php

namespace Dinubo\Mailer\Tests;

use Dinubo\Mailer\Action;
use Dinubo\Mailer\Models\Newsletter;
use Dinubo\Mailer\Placeholder;
use Illuminate\Database\Eloquent\Model;

class ValueObjectTest extends TestCase
{
    public function test_placeholder_build_casts_a_non_string_closure_result_to_string(): void
    {
        $recipient = new class extends Model {
            protected $guarded = [];
        };

        // Closures may legitimately return non-strings; build() must not TypeError.
        $this->assertSame('42', Placeholder::make('credits', fn () => 42)->build($recipient));
        $this->assertSame('', Placeholder::make('maybe', fn () => null)->build($recipient));
    }

    public function test_placeholder_preview_value_replaces_the_real_one_only_in_previews(): void
    {
        $recipient = new class extends Model {
            protected $guarded = [];
        };

        $this->assertSame('real', Placeholder::make('link', fn () => 'real', 'stand-in')->build($recipient));
        $this->assertSame('stand-in', Placeholder::make('link', fn () => 'real', 'stand-in')->build($recipient, [], true));
        $this->assertSame('', Placeholder::make('link', fn () => 'real', '')->build($recipient, [], true));
        $this->assertSame('real', Placeholder::make('link', fn () => 'real')->build($recipient, [], true));
        $this->assertSame('date', Placeholder::make('word', 'date')->build($recipient));
        $this->assertSame('date', Placeholder::make('word', fn () => 'real', 'date')->build($recipient, [], true));
    }

    public function test_action_process_returns_empty_when_no_execute_closure_is_set(): void
    {
        $recipient = new class extends Model {
            protected $guarded = [];
        };

        // No execute() configured — must return [] instead of calling a null callable.
        $this->assertSame([], Action::make('noop', 'No-op')->process($recipient, new Newsletter()));
    }
}
