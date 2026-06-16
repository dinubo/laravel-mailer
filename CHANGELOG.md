# Changelog

All notable changes to `dinubo/laravel-mailer` will be documented in this file.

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
