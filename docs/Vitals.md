# Real user monitoring

Real user monitoring records performance from consenting storefront visits. It is off by default. Configure it for the intended store view in Stores → Configuration → KramKit → KramKit Page Speed Optimizer, and use Live delivery mode. Only eligible home, category, product, CMS, and search pages receive the collector. Clear Full Page Cache after changing settings that affect the tag.

## Connect shopper consent

Map the consent management platform's performance analytics category to the storefront contract below. Place the integration in the theme or consent platform, using the storefront's CSP-compatible script loading. Initialize the consent value separately for each visitor. Keep both variables out of shared or full-page-cached HTML.

- `window.kramkitVitalsConsent` must be the boolean `true` for collection.
- `window.kramkitVitalsConsentOnNavigation` may be `true` only when an existing analytics grant was in effect when the page loaded. Set it before the collector initializes. This permits reading buffered navigation and paint entries for a visit that started with consent.
- On consent changes, update the boolean and dispatch `kramkit:vitals-consent` on `window`. Set the navigation marker to `false` on a new grant or withdrawal. When a consent decision is absent, unavailable, or still loading, keep consent false until it is resolved.

Example for a theme integration. The theme or consent platform supplies the actual consent values.

```js
function initializePerformanceConsent(hasExistingGrant) {
    window.kramkitVitalsConsentOnNavigation = hasExistingGrant === true;
    window.kramkitVitalsConsent = hasExistingGrant === true;
}

function updatePerformanceConsent(granted) {
    window.kramkitVitalsConsentOnNavigation = false;
    window.kramkitVitalsConsent = granted === true;
    window.dispatchEvent(new Event('kramkit:vitals-consent'));
}
```

If consent resolves after the collector has loaded, call `updatePerformanceConsent` so observations begin when the status becomes known. Timing entries from before a new grant are excluded. In particular, if a shopper grants consent after the first response or paint, those early values cannot be reported for that visit. The next navigation can report them when consent persists. Withdrawing consent stops observers and discards buffered aggregates for the current page.

## Read the report

Open the Real User Experience panel for the store view and select a 7-, 30-, or 90-day range. Filter by page type, device class, or browser family. Each metric shows its own sample count, a 75th-percentile estimate, and a daily trend. The latest range includes today in UTC, so the final day may be partial. Gaps represent days with no measurements for that metric. Expand the daily table for values and counts.

Percentiles use the inclusive upper bound of the bucket containing the 75th-percentile visit. The range percentile is calculated from merged visit counts across the selected days. The slowest page types rank by LCP p75, with the most common coarse LCP element category to guide diagnosis.

| Metric | Measurement | Good at or below |
| --- | --- | ---: |
| LCP | Largest eligible content paint in the main document | 2,500 ms |
| INP | Interaction latency estimated from Event Timing with outlier adjustment when the browser exposes interaction count | 200 ms |
| CLS | Largest layout-shift session, excluding shifts that follow qualifying recent input | 0.100 |
| FCP | First contentful paint in the main document | 1,800 ms |
| TTFB | Navigation response start | 800 ms |

The good targets follow the published [Core Web Vitals](https://web.dev/articles/vitals), [FCP](https://web.dev/articles/fcp), and [TTFB](https://web.dev/articles/ttfb) guidance. Measurements depend on browser support, consent timing, and page lifecycle. Metrics from unavailable APIs and interaction metrics from visits without a qualifying observed interaction are omitted. Reports cover the main document and send once at the first page hide. Treat small samples as directional.

Threshold alerts use the selected period. Regression alerts compare the last seven complete UTC days with the seven before them using the configured performance-budget regression percentage. A rise from a zero baseline appears as a change in measured value, since a percentage cannot be calculated. Each alert requires at least 20 measurements per metric in each period it uses.

## Data handling and operation

Each beacon sends supported timing values and fixed categories for page type, device, and browser. The LCP diagnostic sends only `image`, `text`, or `other`. The collector uses the existing Magento form-key cookie to submit a same-origin POST. It creates no cookies or visitor identifiers and does not transmit the page path, query string, or LCP resource URL. The endpoint requires the same origin, Magento form-key validation, a consent signal and an enabled store view in Live mode. Its payload is limited to 512 bytes and admits up to 240 beacons per store view per minute. Contended writes are dropped.

The module keeps daily histograms in private `var/kramkit-pagespeed/vitals/store-<id>` directories. Histograms contain only bucket counts, with zero row-level records. The admission counter keeps only the current minute and accepted count. Files are replaced atomically while holding a per-store lock. Cron prunes data after the most recent 90 UTC days, and collection also prunes at the first write of a new UTC day. Use shared private storage with working file locks when multiple application nodes serve the same store. Configure web server and telemetry logging separately to exclude request bodies, cookies, and other operational request metadata from RUM logs.

## Verify the store view

1. Visit an eligible storefront with the consent platform set to decline analytics. Use the browser Network panel to confirm the beacon remains absent after navigating away.
2. Grant analytics consent and navigate to another eligible page so the next navigation starts with consent. Interact with the page, then navigate away or hide the tab. With a valid Magento form-key cookie and same-origin endpoint, the Network panel should show a POST with an empty HTTP 204 response from `kkspeed-vitals/beacon/index`. Cache and redirect rules should leave this POST untouched.
3. Refresh the admin report for the matching store view. Check the relevant day, page type, device class, and browser family.
4. Repeat with consent withdrawn before leaving. The report should receive no new measurements for that visit.
