# Performance audits

The audit history accepts a Lighthouse JSON export from a local file or an upload controller. A PageSpeed Insights response is accepted when it contains the `lighthouseResult` object. Local imports and CLI budget checks make no outbound requests.

## Optional on-demand measurements

Open **Lighthouse budgets** in the module configuration and enable **Allow manual Google PageSpeed Insights checks** for a public HTTPS storefront. Grant the operator **Request a Google PageSpeed Insights report** and the workspace view permission. The setting is off by default. Import permission alone does not grant permission to run external checks.

Open Speed Lab and expand **Run a Google PageSpeed Insights check**. Verify the displayed store base, enter a public relative path such as `/summer.html`, select Mobile or Desktop and confirm that the page is public. Select **Send URL to Google** to send the store URL and device strategy to the [PageSpeed Insights API](https://developers.google.com/speed/docs/insights/rest/v5/pagespeedapi/runpagespeed). The server calls a fixed Google endpoint. It never uses the submitted path as the service address. No cookies or HTML from the merchant's browser are forwarded. The returned report uses the same history and budgets as local imports.

Use only public pages that can be shared with Google. The input permits ASCII letters, digits, underscores, periods, hyphens and slashes. Query strings, fragments, IP addresses, local hostnames and common private routes are rejected. A public-looking hostname alone does not guarantee that a site is public. Keep this option off on staging, intranets and restricted stores.

The client waits up to 45 seconds. Google quotas, store availability, response size, web-server timeouts and API restrictions can prevent completion. An operator can supply a [Google API key](https://developers.google.com/speed/docs/insights/v5/get-started) through Magento deployment configuration at `kramkit_speed/pagespeed_api_key` in the protected environment configuration. Use the existing deployment secret-management process. Do not commit keys to source control. The admin screen and history never display the key.

## Local import and CI

Run an import for a Magento store.

```sh
bin/magento kramkit:speed:audit --file=/tmp/lighthouse.json --store=1
```

Add `--json` for a machine-readable record or `--ci` to return a failing exit code when any budget or regression fails. CI mode still stores the report. The initial result for a path and device has no regression baseline. Configured budgets are checked immediately.

### Review a monitored release

After selecting a passing baseline and publishing, have the authorized deployment job submit each fresh report for the same store, origin, path and device. Enable this only on a trusted pipeline. Keep reports from untrusted builds away from this job.

```sh
bin/magento kramkit:speed:audit --store=1 --file=/tmp/lighthouse.json --review-release --ci --json
```

The optional `release_review` result includes the revision, pinned comparison, watch status and any recovery revision. The ordinary audit compares with the previous matching import. Release review compares every eligible run with the pinned baseline. Two distinct consecutive measurements must regress on a common metric. A single failure can fail CI without rolling back. Submit the confirmation independently even if the earlier check exited with failure. A rollback, changed policy or unavailable legacy baseline also fails CI. Inspect the status to distinguish an inactive, expired or skipped watch from an observed measurement. After recovery purge any separate edge HTML caches.

Lighthouse form factor separates `mobile` and `desktop` histories. Comparisons use only prior records with the same store, origin, normalized path and device. Histories are bounded to the newest 500 reports per store, and records are returned newest first by `History::recent($storeId)`.

Stored records contain `id`, `captured_at`, `measured_at`, `origin`, `store_id`, `path`, `device`, `metrics`, `budgets`, `regressions`, `regression_limit` and `passed`. Metric fields are `lcp_ms`, `cls`, `tbt_ms`, and `score`. Regression percentages describe worsening versus the previous matching record. A value of `null` means no comparable nonzero baseline. The regression gate is applied to worsening metrics only.

The configured thresholds are `budget/lcp` (milliseconds, default 2500), `budget/cls` (default 0.1), `budget/tbt` (milliseconds, default 200), `budget/score` (0–100, default 90), and `budget/regression` (percent, default 10). Configuration is evaluated for the selected store.

History is private data under `var/kramkit-pagespeed/audits`, with restrictive directory and file permissions. It stores metric summaries, timing, a digest of the origin and the path. Older records without an origin stay visible and are excluded from new comparisons. Query strings, fragments, raw HTML, and the original JSON are not retained.
