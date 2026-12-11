# Changelog

All notable changes to `dinubo/laravel-mailer` will be documented in this file.

## v0.4.0 — 2026-12-11

Hardens rendering, sending, unsubscribing and provider webhooks. Contains breaking changes: read **Upgrading** first.

### Upgrading

- Requires Laravel 11+ and PHP 8.2+. Laravel 10 and PHP 8.1 are no longer supported.
- Add the nullable boolean column `mailer_messages.is_hard_bounce` before deploying. It was added to the package's initial migration, which has already run on existing databases. Without it, bounce webhooks fail.

  ``` php
  Schema::table('mailer_messages', function (Blueprint $table) {
      $table->boolean('is_hard_bounce')->nullable()->after('bounce_at');
  });
  ```
- Set the webhook secret of each provider you use (`MAILER_POSTMARK_WEBHOOK_SECRET`, `MAILER_RESEND_WEBHOOK_SECRET`). The callback routes now refuse every request (401) while their secret is unset, instead of accepting it with a logged warning.
- The global recipient filter (`Mailer::filter`) now also applies to event newsletters, and again when each message is sent. Its closures get a third argument: the `Event` that queued the message, or `null` for a segment newsletter. A filter meant for segment newsletters only must check it.
- Placeholders: `Newsletter::buildPlaceholders($recipient, ?Event $event, array $args)` now returns all of one mail's values, globals included, and `Newsletter::samplePlaceholders($recipient, $preview)` the sample values. `Mail\Newsletter` only substitutes the values it's given. Removed: `HasPlaceholders::buildPlaceholders()`, `Newsletter::processAction()` and `Mailer::action()`. `Action::process()` now returns the arguments of `execute`.
- `Message::bounce()` takes `bool $hard` as its second argument; `$options` moves to the third.
- `UnsubscribeController::__invoke` is replaced by `show` (GET) and `store` (POST).
- The admin layout no longer loads jQuery, Bootstrap's JavaScript or Material Icons. Overridden views that rely on them must load them.
- A copy of each sent mail is no longer stored by default. Set `MAILER_STORE_BODY=true` (`mailer.store_body`) to keep storing it. Rows stored by older versions are left as they are.

### Changed

- Previews and the display of a sent message use a placeholder's preview value when it has one (`Placeholder::make($id, $value, $preview)` or `->preview(...)`), and no longer create a user or a contact row. `Message::preview()` renders a sent message for display: `['subject' => …, 'html' => …]`, or `null`.
- Only the placeholders a newsletter's subject or body uses are built, once per mail. An action's `execute` now runs before event placeholders are built.
- Placeholders are substituted in one pass: a `{{…}}` token inside a value is left as it is.
- Opening the unsubscribe link shows a confirmation page (new `mailer::unsubscribe-confirm` view); the unsubscribe happens on its POST. Mail with unsubscriptions enforced carries `List-Unsubscribe` (HTTPS) and `List-Unsubscribe-Post` for one-click unsubscribe (RFC 8058).
- Queued newsletter mail is dropped when its newsletter is switched off or deleted before it's due.
- Queued newsletter mail follows the recipient's current address when it's due: that address's suppression decides, and unsubscribes, bounces and complaints mark it. A recipient with no address is no longer queued (it threw before), and is dropped if the address is gone when due.
- Only a hard bounce (Postmark `Inactive`, Resend `Permanent`) stops mail to an address and fires `bounced`; any other bounce marks only the message. A Postmark `Unsubscribe` bounce unsubscribes.
- A time passed to `bounce()`, `spam()` or `unsubscribe()` is now stored.
- A provider callback whose message id is missing, empty or not a string changes nothing.
- Links written as a path on your site (`/…`) are click-tracked again (0.3.0 left them out), and get your app's full address in every mail when click tracking is off. A tracked link to your app's own address is stored as its path. `Message::utmUrl()` tags paths too.
- Only the links in a mail's HTML are changed: the rest is no longer parsed and rewritten, so mail without a charset declaration keeps its text and gets no added doctype or `<html>` wrapper. Links inside HTML comments are now processed too.
- UTM tags on mail that isn't a newsletter follow `mailer.transactional.enable_utm` (they followed the communication setting).
- Invalid query values on the admin's GET pages are answered with a 422 instead of being flashed to the session.
- The admin views work under a nonce-only Content-Security-Policy (nonce from `Vite::cspNonce()`). CDN files carry `integrity`, and Chart.js is pinned to 4.6.1.
- Messages scheduled from a newsletter are stored with `is_transactional` set to false.

### Added

- `Newsletter::allows($recipient, ?Event $event)` runs the global filter for one recipient.
- README sections on previews, Content-Security-Policy, unsubscribing, click tracking (link targets are kept in clear in `mailer_messages.links`) and stored mail.

## v0.3.0 — 2026-06-16

- Add UTM tagging (`utm_source`, `utm_medium`, `utm_campaign`, `utm_content`, `uid`) to links in outgoing communication newsletters. Tags are applied at the click redirect when click tracking is on, or to the link itself when it's off; configurable via the new `mailer.utm` config and per-category `enable_utm` flag.
- Add status and column filters to the newsletters index.
- Add a per-page selector to the newsletters index.

## v0.2.0 — 2026-06-12

- Add a date-range picker to the statistics charts.
- Add per-newsletter Sent / Clicks / Unsubscribes columns to the newsletters overview.
- Add sortable columns to the newsletters index.

## v0.1.0

First public release.
