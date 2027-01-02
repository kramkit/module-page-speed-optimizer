# KramKit Page Speed Optimizer

> [Guided demo](https://kramkit.com/extensions/page-speed-optimizer/#demo) · [Screenshots](https://kramkit.com/extensions/page-speed-optimizer/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/page-speed-optimizer/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=page-speed-optimizer)

## 2.1.1-rc.1 · Staging release

Admin and CLI imports enforce the 8 MiB Lighthouse report limit while reading the file. HTML inspection accepts local files up to 4 MiB.

Test on a staging copy before production use. Use the normal Magento deployment process and clean the affected caches.

The KramKit Performance Center brings delivery profiles, responsive media, script rules, cache diagnostics, opt-in visitor metrics and reversible publishing into one Magento 2 workspace. It starts in **Off** mode. Each store view can run a different policy.

## Adaptive delivery

Start with Adaptive in Preview for catalogs that mix photos with placeholder or text pages. The workspace shows the chosen behavior and HTML processing time per page type. A monitored switch between live profiles can restore the previous settings if two trusted Lighthouse measurements confirm the same regression. See [publishing and recovery](docs/PerformanceCenter.md#publish-and-recover).

## Quick start

Install the package at `app/code/KramKit/PageSpeedOptimizer` in a development or staging release. Run the following commands at the Magento root using the application account.

```bash
bin/magento module:enable KramKit_PageSpeedOptimizer
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f en_US
bin/magento cache:clean config layout block_html full_page
```

Open **System → Tools → KramKit Page Speed Optimizer**. Select the store view, choose **Preview**, apply it and refresh the full-page cache. Visit public pages, then return to the dashboard and expand the sample rows. Test media in a small batch before enabling delivery. Review the store scope and cache behavior before switching to **Live**.

The package targets Magento 2.4.7 and later 2.4 releases with PHP 8.2 or newer supported by your Magento version. PHP GD and local media storage are required for image processing. See [verification](docs/Verification.md) for environments actually exercised.

## Documentation

- [Merchant and developer handbook](docs/Handbook.md)
- [Profiles, local testing and recovery](docs/PerformanceCenter.md)
- [Browser capture and critical CSS](docs/Capture.md)
- [Cache Center](docs/Cache.md)
- [Visitor metrics and consent](docs/Vitals.md)
- [Image preparation and storage](docs/Media.md)
- [Optional S3 delivery](docs/ObjectStorage.md)
- [Deploy-time asset plans](docs/Assets.md)
- [Lighthouse import and CI checks](docs/Audits.md)
- [Delivery plan](docs/Plan.md)
- [Release checks and boundaries](docs/Verification.md)
- [Change history](CHANGELOG.md)

## Rollback

Use **History & Rollback** to undo the latest unchanged workspace revision, or return the affected store view to **Off**. Refresh Magento full-page cache and purge cached HTML at the reverse proxy and CDN. Keep generated media and static assets available until stale pages have expired. Preparing files leaves original media and static files intact.
