# Mailer

[![Latest Version on Packagist][ico-version]][link-packagist]
[![Tests][ico-tests]][link-tests]
[![Total Downloads][ico-downloads]][link-downloads]

A Laravel newsletter / mailer package: schedule and send segmented newsletters,
resolve per-recipient placeholders, track opens and clicks, handle unsubscribes,
and process provider webhooks (Postmark, Resend) — with a built-in admin UI.

## Installation

Via Composer:

``` bash
composer require dinubo/laravel-mailer
```

The service provider and the package's migrations are auto-discovered. Run them:

``` bash
php artisan migrate
```

Publish whatever you want to customise:

``` bash
php artisan vendor:publish --tag=mailer.config      # config/mailer.php
php artisan vendor:publish --tag=mailer.views       # admin Blade views
php artisan vendor:publish --tag=mailer.migrations  # only if you need to edit the schema
```

## Usage

### Routes

All routes are mounted under the `/mailer` prefix and named with a `mailer.`
prefix. The admin UI lives at `/mailer/newsletters`. Middleware is configurable
per group (`user`, `admin`, `callback`) in `config/mailer.php`.

| Group    | Examples                                                      |
| -------- | ------------------------------------------------------------- |
| user     | `mailer.open`, `mailer.click`, `mailer.unsubscribe`          |
| admin    | `mailer.newsletters.*`, `mailer.newsletters.statistics.*`    |
| callback | `mailer.callback.postmark`, `mailer.callback.resend`        |

The callback (webhook) routes refuse every request (401) until the matching
secret is set (see [Webhooks](#webhooks)); the `mailer.middleware.callback`
group is available for any additional middleware.

### Recipients

By default newsletters are sent to your application's configured user provider
model (`config('auth.providers.users.model')`). Override it in `config/mailer.php`
via `recipient_model`.

### Placeholders, filters & segments (registrar)

Placeholders and filters use closures, so they are registered on the `Mailer`
class rather than stored in config (this keeps config cacheable). Register them
from a service provider's `boot()` method:

``` php
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Placeholder;
use Dinubo\Mailer\Filter;
use Dinubo\Mailer\Segment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

// Available as {{name}} in a newsletter subject/body (plain substitution, not Blade).
Mailer::placeholders([
    Placeholder::make('name', fn (Model $recipient) => $recipient->name),
    Placeholder::make('site', 'Acme Inc.'),
]);

// Global recipient filter, for every newsletter: when queued and again when sent.
Mailer::filter(Filter::make(
    query: fn (Builder $query, $newsletter) => $query->whereNotNull('email_verified_at'),
));

// Segments power the admin dropdown. A built-in "all" (All Users, no filter) is
// always available; register more, each with an optional filter:
Mailer::segments([
    Segment::make('verified', 'Verified users')->filter(Filter::make(
        query: fn (Builder $query, $newsletter) => $query->whereNotNull('email_verified_at'),
    )),
]);
```

A `Filter` may define a `query:` closure (constrains the recipient query) and/or a
`collection:` closure (post-filters the resulting collection). Both also receive
the newsletter and the `Event` that queued the mail, or `null` for a segment
newsletter, so a rule can fit one kind only:

``` php
use Dinubo\Mailer\Event;

Mailer::filter(Filter::make(
    query: fn (Builder $query, $newsletter, ?Event $event) => $query->when(
        ! $event,
        fn (Builder $query) => $query->where('created_at', '<', now()->subSeconds($newsletter->after_sec)),
    ),
));
```

The global filter applies when the scheduler picks a segment's recipients, when
an event queues a newsletter (inside the request that calls `Mailer::event`), and
again when each message is sent: a recipient who no longer passes is dropped (no
mail, no action, counted as a drop). Outside the scheduler it checks one
recipient: the `query:` closure runs on that recipient's own model, and the
`collection:` closure gets a collection holding only that recipient. When a
message is sent it is already saved and scheduled, so a rule that looks at the
recipient's pending mail sees it. A segment's own filter applies only when the
scheduler picks its recipients.

### Events & actions

Trigger event-scheduled newsletters from your app, and compute extra
per-recipient placeholders at send time:

``` php
use Dinubo\Mailer\Mailer;
use Dinubo\Mailer\Event;
use Dinubo\Mailer\Placeholder;
use Illuminate\Database\Eloquent\Model;

Mailer::events([
    Event::make('signup', 'On signup')
        ->placeholders([Placeholder::make('plan', fn (Model $user) => $user->plan)]),
]);

// Elsewhere in your app — schedules any active newsletters bound to this event:
Mailer::event('signup', $user);
```

`Action`s work similarly (`Action::make(...)->execute(...)`, registered via
`Mailer::actions([...])`) for placeholders that run logic per recipient.

A placeholder runs only when its `{{token}}` is in the newsletter's subject or
body, once per mail. When an action, an event and a global placeholder share a
name, the action's is used, then the event's, and only that one runs. An action's
`execute` runs for every mail, so work that must happen whatever the text belongs
there.

Queued mail follows the newsletter as it is when the mail is due. If the
newsletter has been switched off or deleted by then, the mail is dropped: nothing
is sent, the action doesn't run, and it counts as a drop. Otherwise it goes out
with the newsletter's current subject, body and action, so an action added to a
live newsletter also runs for mail already queued.

It also goes to the recipient's address as it is when the mail is due: the mail is
dropped if that address has unsubscribed, bounced or complained, and an unsubscribe,
hard bounce or complaint from the mail is recorded against that address. A recipient
with no address isn't queued, and the mail is dropped if the address is gone by the
time it's due.

### Previews

The admin preview renders a newsletter for display with the same placeholder
closures as a real send, so a placeholder that signs a login link, writes a row
or calls a service would do so on every preview. Give such placeholders a
preview value, as the third argument of `make()` or with `->preview()`: a string,
or a closure that takes the same arguments as the real one. It replaces the real
one when rendering for display.

``` php
Placeholder::make('login_url', fn (Model $user) => URL::temporarySignedRoute('login', now()->addDays(7), ['user' => $user]), 'https://example.com/login'),

Placeholder::make('account_url', fn (Model $user) => URL::signedRoute('account', ['user' => $user]))
    ->preview(fn (Model $user) => route('home')),
```

A string is fixed when it's registered, so compute anything that needs routes or
the request in a closure. Placeholders without a preview value run their real
closure in previews: keeping previews harmless is up to you.

At send time, event and action placeholders get their extra arguments from the
event (`Mailer::event(...)`) or the action's `execute`. In previews they get them
from the event's or action's `sample` closure instead: display-only code that
must not write or return anything sensitive. A sample runs only when the text
uses one of its placeholders.

``` php
Event::make('order-shipped', 'On shipment')
    ->sample(fn (Model $user) => [new Order(['number' => 'A-1001'])])
    ->placeholders([
        Placeholder::make('order_number', fn (Model $user, Order $order) => $order->number),
        Placeholder::make('track_url', fn (Model $user, Order $order) => URL::signedRoute('orders.track', $order))
            ->preview(fn () => route('orders.index')),
    ]),
```

To show a message that was already sent, for example on a staff page, render it
the same way for its recipient:

``` php
$preview = $message->preview(); // ['subject' => '…', 'html' => '…'], or null
```

It returns `null` when the message isn't a newsletter's or its recipient no
longer exists. It shows the newsletter's current text, deleted newsletters
included, and the package writes nothing while rendering it.

The test send ("Send" on a newsletter's page) is a real send to you: it uses the
real closures, with sample arguments for event and action placeholders.

### Admin access

The admin UI (`/mailer/newsletters`) is gated by the `admin` middleware group,
which by default only allows the `local` environment. Authorize real users with
`Mailer::auth()`:

``` php
use Dinubo\Mailer\Mailer;
use Illuminate\Http\Request;

Mailer::auth(fn (Request $request) => (bool) $request->user()?->is_admin);
```

### Content-Security-Policy

The admin views work under a policy that allows inline scripts and styles only by
nonce. They read the nonce from `Vite::cspNonce()`, so hand yours to Laravel with
`Vite::useCspNonce($nonce)`. Their off-site files come from `https://cdn.jsdelivr.net`,
pinned to exact versions with integrity hashes. The package layout loads only
Bootstrap's CSS: no jQuery, Bootstrap JS or icon font.

The preview (`/mailer/newsletters/{newsletter}/preview`) is the email itself, so it
relies on inline styles; it runs no scripts.

### Webhooks

Bounce/complaint webhooks from Postmark and Resend update delivery state. Each
callback route accepts only requests that carry its provider's secret and refuses
every request (401) while that secret is unset, so set the secret of each provider
you use:

``` dotenv
# Sent by Postmark as HTTP Basic Auth — set the webhook URL to
# https://user:SECRET@your-app.test/mailer/callback/postmark
MAILER_POSTMARK_WEBHOOK_SECRET=...

# Resend (Svix) signing secret
MAILER_RESEND_WEBHOOK_SECRET=whsec_...
```

Only a hard bounce stops mail to an address: a Postmark bounce with `Inactive`
true (Postmark deactivated the address) or a Resend bounce of type `Permanent`.
It marks the message and the contact as bounced and fires the `bounced` model
event. Any other bounce (a full mailbox, an out-of-office reply, a payload without
that field) marks only the message; a hard bounce on the same message later still
counts and moves its `bounce_at`. `mailer_messages.is_hard_bounce` tells the two
apart (`null` on messages that bounced before the column was added). A Postmark
bounce of type `Unsubscribe`, a reply asking to be removed, unsubscribes the
address instead.

### Sending

Newsletters scheduled in the admin UI are dispatched by the scheduler command.
Add it to your console schedule:

``` php
$schedule->command('mailer:newsletters')->everyFifteenMinutes();
```

### Unsubscribe

Mail of a type with `enforce_unsubscriptions` on (`mailer.communication.enforce_unsubscriptions`,
on by default; `mailer.transactional.enforce_unsubscriptions`, off by default) carries an
unsubscribe link in its body and the one-click headers of RFC 8058:

```
List-Unsubscribe: <https://your-app.test/mailer/unsubscribe/{refId}>, <mailto:…?subject=unsubscribe-{refId}>
List-Unsubscribe-Post: List-Unsubscribe=One-Click
```

The `mailto` address is added only when `UNSUBSCRIBE_ADDRESS` (`mailer.unsubscribe_address`)
is set. The package doesn't read that mailbox; process it yourself.

Opening the link doesn't unsubscribe, so link scanners can't unsubscribe anyone: it shows a
confirmation page (`mailer::unsubscribe-confirm`) whose button posts to the same URL. The
POST (`mailer.unsubscribe.store`) unsubscribes the address and shows `mailer::unsubscribe`,
as does the link once the address is unsubscribed. Mail providers post without cookies, so
the POST needs no CSRF token; any other middleware in the `user` group still runs on it.
Publish the views (`mailer.views`) to restyle both pages.

Mail providers use one-click only when the URL is `https` (from `APP_URL` for queued mail)
and your sending provider's DKIM signature covers both headers.

### Click tracking

When click tracking is on (`mailer.communication.enable_click_tracking`, on by
default; `mailer.transactional.enable_click_tracking`, off by default), every
`http(s)` link and every link to a path on your site (`/share/abc`) in a mail's
HTML body is replaced by a redirect through `mailer.click`, and the link is stored
in the message's `links` column so the redirect can find it. A link to your app's
own address (`url('')`) is stored as its path, and the redirect sends a path to
that path on your app. UTM tags are added at click time when `enable_utm` is on.

With click tracking off, a path link gets your app's full address instead, in
every mail, with UTM tags when `enable_utm` is on. `mailto:`, `tel:`, `#…` and
`//…` links are left as they are, and so is the rest of the HTML.

These URLs are stored in clear for as long as the message row exists, and the
package never deletes messages. A link that works as a credential, such as a
signed sign-in link or a password-reset link, can therefore be used by anyone
holding a copy of the database until it expires. If your mail carries such links,
either turn click tracking off for that type of mail, or set `links` to null on
older messages (or delete them) on your own schedule. A click on a link that was
cleared lands on the home page and still counts as a click.

### Stored mail

The package doesn't keep a copy of the mail it sends. Set `MAILER_STORE_BODY=true`
(`mailer.store_body`) to store the full raw message of every outgoing mail without
attachments, transactional mail included, in the message's `body` column. The
package never reads that column and never deletes messages. The copy holds every
link the mail carries, such as signed sign-in, password-reset and verification
links, and anyone holding a copy of the database can use them until they expire.

## Change log

Please see the [changelog](CHANGELOG.md) for more information on what has changed recently.

## Testing

The package uses [orchestra/testbench](https://github.com/orchestral/testbench):

``` bash
composer install
vendor/bin/phpunit
```

## Contributing

Please see [CONTRIBUTING.md](CONTRIBUTING.md) for details.

## Security

If you discover any security related issues, please email petros@dinubo.com instead of using the issue tracker.

## Credits

- [Dinubo][link-author]
- [All Contributors][link-contributors]

## License

MIT. Please see the [license file](LICENSE.md) for more information.

[ico-version]: https://img.shields.io/packagist/v/dinubo/laravel-mailer.svg?style=flat-square
[ico-tests]: https://img.shields.io/github/actions/workflow/status/dinubo/laravel-mailer/tests.yml?branch=main&label=tests&style=flat-square
[ico-downloads]: https://img.shields.io/packagist/dt/dinubo/laravel-mailer.svg?style=flat-square

[link-packagist]: https://packagist.org/packages/dinubo/laravel-mailer
[link-tests]: https://github.com/dinubo/laravel-mailer/actions/workflows/tests.yml
[link-downloads]: https://packagist.org/packages/dinubo/laravel-mailer
[link-author]: https://github.com/dinubo
[link-contributors]: ../../contributors
