# Cache Center

Open System → Tools → KramKit Page Speed Optimizer → Cache Center and select the storefront store view. A role needs **Inspect cache and warm configured pages** to read observations or run a batch. All storefront requests and frontend collection are off by default.

## Warm approved pages

In the store view configuration, enable the warmer and list each public page you want to warm. Choose canonical Magento homepage, catalog or CMS URLs which return public HTML to an anonymous visitor. Enter one store-base-relative path per line. For a storefront at `https://shop.example.com/en/`, enter `/`, `/sale.html`, and `/products/linen-shirt.html` to warm these URLs within `/en/`. Add an explicit secure Magento base URL and use Magento URL rewrites. A single list can hold up to 100 paths. The same list limits Cloudflare eviction.

The warmer rejects absolute URLs, query strings, fragments, dot segments, known private endpoints and registered storefront action routes. Merchants are responsible for approving public URLs, including any public aliases created through rewrites or custom code. Use the store view's HTTPS hostname on port 443 with public DNS. Store views must be addressable by their host or URL prefix without a store-switch query or cookie. Redirects require configuring the canonical destination instead. Each request sends an anonymous GET with Brotli and Gzip accepted and verifies TLS using the storefront hostname. The request uses a validated public DNS address and discards response bodies. Each batch sends consecutive requests with no login, cookies, or proxy.

The default batch size is five requests. Configure up to 20 per store view. Cron runs every 15 minutes when the warmer and its schedule are both enabled. Each cron run visits up to five eligible store views in rotation and attempts up to 20 requests total. Cron and manual batches share Magento's lock provider. On multiple application nodes, configure a shared Magento lock provider and shared Magento cache to coordinate batches and observations. Each transfer has a five-second timeout and a 4 MiB response limit. The batch stops starting transfers after its 20-second budget. DNS resolution uses the operating system resolver and can add delay before a transfer. HTTP 429, HTTP 503 or a `Retry-After` header pauses the affected store's warmer for at least 15 minutes. A valid longer `Retry-After` is respected for up to one day.

The **Warm next batch** button runs a manual batch using the selected store view. The CLI has the same feature and path gates. `--limit` further reduces the configured limit.

```bash
bin/magento kramkit:speed:warm --store default --limit 3
bin/magento kramkit:speed:warm --store default --status
```

Optional popularity sampling counts roughly one in 16 eligible, approved HTML requests served by Magento and keeps hourly counts for 24 hours. Counts are approximate and include traffic served by Magento's built-in FPC. CDN- or Varnish-served hits may bypass PHP and cannot contribute. The counts contain no visitor identifiers, cookies, or headers. Warming requests are excluded. Pages attempted in older two-hour intervals take priority, with popularity deciding the order within each interval. Turning sampling off removes its influence on scheduling immediately.

## Read the observations

The page table shows the last observed status, HTTP result, compression, and supported cache headers seen by the anonymous request. Magento, Cloudflare and generic proxy hints are listed individually because each layer can report a different result. An intermediary can forward a previously cached Magento `MISS` header. HTTP 200 confirms an HTML response when the content type matches, but the cache outcome stays unknown when a recognized header is absent. A response may use Brotli, Gzip, another encoding or identity. The warmer observes the selected response encoding without changing web server settings.

Two consecutive Magento MISS responses for the same approved path show an advisory. A hit, an unknown status or a failed request resets the count. The warmer records only whether the response set an X-Magento-Vary cookie. It never saves or sends the value. Compare a cookie-free GET, a second GET with the same cookie jar and a repeat in a normal browser. Store selection and background requests can change the context between visits. A MISS without cookies alone does not establish that Magento cannot cache the page. Check the store hostname, lifetime and layout first. Keep customer-specific cache boundaries intact.

The panel reports Magento Full Page Cache state, selected caching application, configured Redis backend presence and the admin PHP process's OPcache usage. Built-in filesystem FPC size covers the configured local directory when it can be scanned safely. A bounded scan may show a lower bound. Redis configuration and Magento's Varnish selection indicate deployment settings. Check the hosting tools for actual Redis and Varnish memory usage and service health. Opening the panel or reading CLI status sends no storefront or Cloudflare requests.

Optional layout diagnostics sample actual Magento renders for supported storefront page types. A sample lists up to 20 blocks declared `cacheable="false"` that are present in that layout structure. A cache hit at an intermediary cannot produce a layout sample. Other conditions can also prevent caching, including headers, extensions and private request state. Samples expire after 24 hours. Refresh through normal storefront visits as needed. Saved observations can be discarded when Magento's default cache is flushed.

## Cloudflare URL eviction

Enable Cloudflare eviction separately and set the selected store view's Cloudflare zone ID and an API token restricted to cache purge for that zone. Set the token in the encrypted Admin configuration field. Grant the **Purge individual Cloudflare URLs** permission only to roles responsible for eviction. Select the store view and an approved URL in Cache Center, check the confirmation box, and send the request. The module sends the single configured store URL to the fixed Cloudflare API endpoint. This operation evicts that Cloudflare URL only. Magento's FPC, Varnish, and Cloudflare cache keys that require custom request headers are managed through their own tools.
