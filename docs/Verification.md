# Release checks and boundaries

## Tested environment

The local verification target was Magento Open Source 2.4.9 with PHP 8.4.18, GD, WebP and AVIF support. The local installation has Hyvä and Luma store views. The module was installed through Magento's module and upgrade commands. Delivery is disabled by default.

| Check | Evidence |
| --- | --- |
| Magento integration | Five console commands registered, both store views resolved, 14 XML files validated against Magento schemas. The revision table was created in the shared development database with Magento’s declarative schema writer, scoped to this table. |
| Admin rendering | The delivery configuration includes the new store-scoped Adaptive switch. The nine workspace panels rendered for each view. POST forms included form keys. Isolated browser renders covered Overview, profile switching, Custom selection, the expandable activity row and Speed Lab. |
| Storefront | Local HTTP checks covered Preview, Live, independent store scopes, both themes, a cached Hyvä home response and protected cart pages. The local storefront was returned to Off after testing. |
| Recovery | Applied a profile, rejected a stale undo, restored inheritance, then verified that two matching regressions restored the preceding policy and cleaned the test revisions. |
| Measurement | With a simulated storefront form-key cookie, the local HTTP endpoint returned 403 for a foreign origin, 400 for missing consent and 204 for a valid example. The daily histogram and LCP category were verified. |
| PHP tests | 72 tests and 1,158 assertions with PHPUnit 12.5.50. Coverage includes URL and file boundaries, media conversion, immutable assets, conditional publication, aggregate reports, script protection, profiles and recovery. |
| JavaScript | The Node test runner recorded 17 passes covering storefront delivery, consent changes, coverage and comparison logic. Chromium replay of a local fixture produced both 390 × 844 screenshots, an accepted report and a critical CSS rule. Only the two approved asset paths reached the fixture server. |
| Distribution | PHP and template syntax, Composer metadata, English sources, handbook anchors and archive integrity checked before delivery. |

### Version 2.1 checks

- The six saved storefront responses covered home, category and product on both themes. Four prior configurations produced byte-identical HTML across versions. With 25 timed runs per case and one warm-up, Balanced reduced mean page-median processing from 4.909 to 2.357 ms on Hyvä and from 2.750 to 1.338 ms on Luma. Adaptive skipped full rewriting on these placeholder pages.
- A separate 216-visit mobile Chromium run covered Off, Safe, Balanced, Aggressive, Adaptive and Custom, each with a fresh and repeat visit. All visits returned HTTP 200 on the expected pages without local resource or script errors. Cache status and host load varied. These tests are local observations.
- A controlled category replay with five photos fetched 2,696,410 bytes of original JPEGs and 76,198 bytes with Adaptive on each theme. The latter used two WebP and three AVIF images. The fixture used a mobile viewport and pre-generated variants.
- A transactional Magento check switched a live Safe profile to Adaptive. Two distinct simulated LCP regressions restored Safe, a duplicate measurement was ignored, and the second store was unaffected. The test transaction was rolled back and both scopes verified Off.
- Rendered snapshots for both store views exercised the Adaptive switches, Live baseline control, processing details and recovery history at desktop and mobile widths. Wide history tables scroll locally. Signed-in admin submission and external purges were outside these checks.

### Reproduce the checks

Use the full source checkout in `app/code` for these commands. Distribution archives omit `dev/` and `Test/Lab/`. Run the following from the Magento root. The PHP tests use test files in the OS temporary directory. They do not require a Google key.

```bash
module=app/code/KramKit/PageSpeedOptimizer
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap "$module/Test/bootstrap.php" "$module/Test"
node --test "$module"/Test/Frontend/*.js "$module"/Test/Vitals/*.js "$module"/Test/Lab/*.js "$module"/Test/Lab/*.mjs
php "$module/Test/Integration/Smoke.php"
bin/magento list kramkit:speed
bin/magento kramkit:speed:media --store=default --status
```

The integration check uses the running Magento application's store definitions. The tests require the Magento development dependencies and GD with WebP support. Use `MAGENTO_ROOT` to point the PHPUnit bootstrap at a separate local Magento installation when testing the package outside the application.

## Operational boundaries

- No production release or production traffic was used. The external Google, Cloudflare and S3 requests and public cache-warmer transport were tested with simulated responses. No real account or public origin was contacted for these checks. The lab's two-factor flow prevented a signed-in browser walkthrough. Server-side admin rendering and configuration saves were checked separately.
- A lower HTML byte count is a structural measurement. It does not establish a faster page, improved Core Web Vitals or a particular Lighthouse score. Measure real pages under repeatable conditions before and after deployment.
- File-based media and asset publication require writable local storage, same-filesystem hard links, coherent static deployments and coordinated HTML cache invalidation. The optional S3 tool publishes selected verified local derivatives. Cloud-only source processing, multi-node replication and customized CDN rules need separate qualification.
- The module preserves original images and animated media. It does not crop images, load remote sources, infer art direction from user agents or patch vendor files. Image discovery is incremental. New uploads become eligible on a subsequent batch.
- Static bundles use explicit lists of compatible files. The builder does not infer a RequireJS dependency graph. Check combinations against actual theme behavior. Magento's native critical CSS feature must already be in use for the page-specific supplement.
- Browser history eligibility, CSP enforcement and customer-data behavior vary by browser and theme. Verify against the store's actual payment, privacy and shopping workflows. Additional Magento versions, alternate PHP runtimes and third-party checkouts have not been qualified.
