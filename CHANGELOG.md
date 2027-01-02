# Change history

## 2.1.1-rc.1

Admin and CLI imports enforce the 8 MiB Lighthouse report limit while reading the file. HTML inspection accepts local files up to 4 MiB.

Use the normal Magento deployment process and clean the affected caches. Verify this prerelease in staging.

## 2.1.0

- Added Adaptive delivery, early exits for pages without eligible work, filtered scanning for hero detection and processing times in page samples.
- Added monitored profile changes while Live, pinned budgets, per-metric recovery history and explicit release review from trusted CLI imports.
- Added repeated Magento MISS warnings and a vary-cookie indicator to the anonymous cache warmer. Cookie values are never retained.
- Retained existing profiles and inheritance-aware undo for unchanged revisions from 2.0. Refresh generated dependency injection code, admin assets and Magento caches on upgrade.

## 2.0.0

- Organized the Performance Center into nine permission-aware panels with profile selection and evidence-based recommendations.
- Added revision history, inheritance-aware undo and optional recovery after repeated comparable Lighthouse regressions. Run setup:upgrade before using the workspace.
- Added temporary CLI profiles, browser replay, visual comparison, resource coverage, module attribution and critical CSS candidates.
- Added hero detection, opt-in interaction delays, click-to-load embeds and consent-gated visitor metrics.
- Added image comparisons, duplicate groups, upload scheduling, format ordering, previews, conservative cleanup and an optional create-only S3 publisher.
- Added cache diagnostics, scheduled warming, popularity sampling and confirmed single-URL Cloudflare eviction.

## 1.0.0

- Added a store-view workspace with separate viewing, configuration, media processing and audit permissions.
- Added Preview and Live modes with page-type controls, exclusion rules and a 24-hour sample window.
- Added native lazy loading, responsive pictures, image priority, resource hints, print CSS handling, optional deferred backgrounds and cart refresh after browser history restoration.
- Added a bounded, resumable media worker for scheduled and manual batches, including priority for images observed on recently rendered pages.
- Added a deploy-time asset builder for approved CSS and JavaScript groups, optional font display tuning and integration with native critical CSS.
- Added optional on-demand Google checks, Lighthouse and PageSpeed Insights JSON import, historical comparisons, suggested checks and a command-line budget gate.
