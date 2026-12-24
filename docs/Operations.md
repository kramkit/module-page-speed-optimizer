# KramKit Page Speed Optimizer

## Start with one store view

Use the workspace to see what would change before serving new markup. The module ships with **Off** selected. All local workflows work without an external account. Google measurements require a separate explicit action.

1. Open **System → Tools → KramKit Page Speed Optimizer**. Select the store view at the top. Check that the name next to the mode matches your storefront.
2. Run Lighthouse on a representative product, category and home page under repeatable settings. Save the original reports outside the public web root. Import one baseline per page and device in **Speed Lab → Performance budgets**.
3. Choose **Preview** and select **Apply mode**. This creates a store-view override. Refresh **Full Page Cache**, then purge the relevant HTML from any reverse proxy or CDN. Open fresh storefront pages and return to the workspace.
4. Expand each **Page activity** row. Review the eager limit, eligible image count, new lazy hints, byte change and affected scripts. Check the theme's existing image hints before changing the limits.
5. In **Media Library**, use **Test batch** to estimate work without publishing. Use **Prepare batch** to publish derivatives. Open **Configure this view** to enable delivery of prepared images. Issuing a batch command alone does not switch the storefront to Live.
6. Change one group of settings at a time. Choose **Live** on staging first, refresh page caches and repeat the same Lighthouse runs. Verify visual stability, drop-downs, product options, gallery, add-to-cart, browser back navigation, mini cart, sign-in and checkout.
7. Deploy the reviewed configuration to the intended production store view through the normal release process. Repeat the checks with production caching and the actual theme. Leave the module off on views that have not been tested.

The top-level mode applies to storefront delivery. Manual media batches, local audit imports and the asset builder can run while delivery is off. Scheduled media processing and viewed-image prioritization are separate opt-in settings. Preview can populate these if you enable them.

## Install and upgrade

The module identifier is `KramKit_PageSpeedOptimizer`. Its Composer package name is `kramkit/module-page-speed-optimizer`. The ZIP contains the module files at its root. Extract them into a clean `app/code/KramKit/PageSpeedOptimizer` directory in a new release. Keep a single installed copy.

Use a PHP version supported by the target Magento installation. The package requires PHP 8.2 or later in the PHP 8 series and Magento framework 103.0.7 or later in the 103 series. Check Composer dependencies, GD codec availability, memory, writable local storage and disk capacity before enabling scheduled processing. Application and cron processes must have compatible permissions. Use the same deployment version and shared asset state across nodes.

Run these commands from the Magento root during the normal deployment window. Add your store locales to the deployment command as required.

```bash
bin/magento module:enable KramKit_PageSpeedOptimizer
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f en_US
bin/magento cache:clean config layout block_html full_page
bin/magento list kramkit:speed
```

Production deployments should build static assets before switching traffic. Keep existing media, cache infrastructure, cron schedules and customer sessions available. Version 2 adds the store-scoped kramkit_speed_revision table. Run setup:upgrade before using the workspace. Global Magento developer settings are unchanged.

### Roles and inheritance

Grant cache diagnostics, Cloudflare eviction, variant cleanup, local comparisons and visitor reports separately where needed. Grant **View page speed diagnostics** to users who need the workspace. Grant **Prepare optimized media** only to staff who may run media jobs. Grant **Import performance reports** to staff who manage local measurements. Only grant the separate Google request permission to staff authorized to share public page URLs. The separate configuration resource controls settings and store mode changes. Changes use Magento admin POST forms and form keys.

Open **Stores → Configuration → KramKit → KramKit Page Speed Optimizer** for inherited settings. Choose the correct scope before saving. To remove an override, restore inheritance for that field at the website or store view. A locked deployment setting is read-only. Saving a configuration can invalidate the full-page cache. Refresh it and purge stale edge HTML before testing a mode change.

## Understand a page sample

A sample records the latest eligible fresh render for one store view and one action. It expires after 24 hours and may disappear earlier during cache cleanup. It contains numeric counters, mode, state and time. No sample contains page HTML, customer identifiers or page URLs. Cache hits reuse the cached HTML. Visit a fresh page after a cache clean to obtain a new sample. The mode shown inside the expanded row identifies when it was collected.

| Observation | What to check |
| --- | --- |
| Skipped | The optimizer found no work requiring a full rewrite. Script and stylesheet counts are unavailable for this sample. Explicit bundle processing may have run before the check. |
| HTML processing | Elapsed time in the optimizer includes the content check. It excludes Magento page generation, cache delivery, sample storage and the browser. |
| No sample | Confirm Preview or Live mode, current store view, page type, exclusion rules and cache status. |
| Check HTML | Inspect the document for malformed attributes, unclosed elements and missing body closure. The page was left unchanged. |
| Size limit | Check the page against the 4 MiB input limit. Reduce inline content before raising infrastructure limits. |
| HTML grew | Responsive sources, dimensions and preloads add markup. Compare actual transferred bytes and browser metrics. |
| Zero lazy hints | The theme may already provide hints. Check excluded logos, placeholders, dynamic sources and the eager count. |
| Zero pictures | Verify media batches, URL scope and source size. Existing picture and srcset markup is preserved. |
| No bundle replacements | Check store, route, deployment version, asset paths, order and tag attributes against the published plan. |

A small reduction in HTML bytes does not predict a PageSpeed score. Compare multiple runs with the same cache state, URL, device and network conditions. The report table shows up to 20 recent imports. Individual metric limits use the values in force when the report was imported. The summary above the table shows current limits.

## Choose a loading policy

The storefront plugin runs on full HTML page results before Magento's built-in page cache stores the response. It handles successful GET requests only. AJAX, attachments, encoded content, ETags, non-HTML responses, unknown actions and oversized input are skipped. A parsing failure leaves the response unchanged. Critical CSS uses its own native rendering hook described below.

| Page | Magento full action | Default eager limit | Theme CSS file |
| --- | --- | --- | --- |
| Home | `cms_index_index` | 2 | `home.css` |
| Category | `catalog_category_view` | 4 | `category.css` |
| Product | `catalog_product_view` | 2 | `product.css` |
| CMS | `cms_page_view` | 1 | `cms.css` |
| Search | `catalogsearch_result_index` | 4 | `search.css` |

Set a count from 0 to 20. A value of -1 excludes that action. Counts follow eligible image order in the HTML. They do not measure screen coordinates. Adjust the limit to cover the first viewport on the devices your shoppers use. Checkout, cart, account, API and custom full actions are outside the list. Use **Excluded URL prefixes** to skip particular pages, one case-sensitive path per line. A prefix of `/outlet/` covers its descendants.

### Preserve theme intent

The optimizer leaves explicit loading, decoding and priority attributes intact. It can mark the first eligible eager image with high priority and add lazy loading and asynchronous decoding to later images. Existing picture elements and source sets retain their art direction. The image worker can supply dimensions for an eligible image when both dimensions are absent. Review CSS selectors that depend on the immediate parent of an image before enabling automatic picture wrapping.

Use one literal fragment per line to ignore selected image URLs, IDs or class names. Put `data-kk-skip` on an individual image, frame, video, script or link to skip its tag-level changes. Existing dynamic image loaders and common placeholders are protected. Keep already managed third-party or consent-gated embeds outside the optimizer.

Frames with an existing loading policy or inline document stay unchanged. Optional video tuning adds metadata preloading only when the theme supplies neither autoplay nor a preload setting. Optional lazy backgrounds require an explicit root-relative image path. Provide a theme fallback and reserve the layout area.

```html
<section class="collection-banner" data-kk-background="/media/wysiwyg/collection.webp">
    <h2>Summer collection</h2>
</section>
```

The optional external script observes marked elements within 320 pixels of the viewport. It loads them immediately if the browser lacks IntersectionObserver. It introduces no inline script or external service. Background styling must be permitted by the active content security policy.

### Browser history

Enable **Refresh the cart on back and forward navigation** to react to browser-restored pages. A persisted pageshow requests a section refresh through Hyvä or the already loaded Luma customer-data module. Ordinary page loads are ignored. The browser decides back-forward cache eligibility. The extension leaves privacy and cache-control headers unchanged.

### Resource hints and script timing

Use up to four HTTPS origins for early connections. Check the storefront consent policy first. For preloads, use one entry per line and at most eight entries. Each entry contains a type and URL. Image entries may end in `mobile` for widths up to 767 pixels or `desktop` for widths starting at 768 pixels.

```text
font /media/fonts/heading.woff2
image /media/wysiwyg/hero-small.webp mobile
image /media/wysiwyg/hero-large.webp desktop
style /media/brand/first-view.css
```

Replace the example paths with stable assets actually used by the page. A preload can waste bandwidth when a generated responsive source replaces the original. Limit preloads to assets that are shared by all eligible pages in that store. Duplicate matching hints are suppressed. Hints go before the first script or stylesheet when possible. Existing head elements retain their order.

Script timing uses exact root-relative URL paths or full HTTPS URLs, one per line. A path matches across origins. Prefer a full URL when origins share a path. Omit query parameters. When overlapping rules exist, the priority order is defer, async, footer placement, then delay until interaction. Eligible scripts are external classic scripts with empty bodies. Existing module, async, defer, payment, checkout, consent, captcha, jQuery and RequireJS bootstrap scripts are protected by attributes or source-name filters. Review every selection with the theme developer. Select the published URL when a bundle has already replaced the original script tags.

Optional print handling moves simple print-only stylesheet links to the body end. Check print preview and stylesheet order. Structural HTML compaction leaves comments and raw-text areas intact. It replaces runs of whitespace between selected structural elements with a single space. Leave it off on themes that rely on whitespace for layout.

### Page-specific critical styles

For themes using Magento's native critical CSS block, enable **Add page-specific critical CSS** and supply the matching file under the active theme's `web/css/kramkit/` directory. The table above lists the five filenames. The native block must be enabled and rendered by the theme. Only Live mode appends these developer-supplied styles to the existing critical CSS. Preview and the standalone HTML inspector do not render this theme hook.

Use plain UTF-8 CSS up to 16 KiB per page type. Imports, charset directives, URL references and closing HTML tags cause the supplement to be skipped. Keep only the styles needed for initial layout. Test against the actual store CSP and cache. Leave the setting off if the theme supplies a separate critical style pipeline.

## Inspect a local snapshot

Save an eligible full HTML response in a private local file. Run the command with the real store code, action and original public path. It respects page policy even when storefront delivery is Off. It does not fetch a URL, publish variants or write storefront configuration.

```bash
bin/magento kramkit:speed:inspect --store=default --file=/tmp/store-page.html --action=catalog_product_view --path=/sample.html
```

The default output is a JSON summary. Add `--html` to print the proposed HTML. Treat snapshots and output as sensitive because the original page may include tokens. The offline preview excludes the theme-rendered critical CSS hook and the visitor collector. Pass --runtime-url to include features that use the storefront delivery helper.

## Roll back safely

1. Set the affected store view to **Off**. If inheritance is required, restore the intended website value under Configuration.
2. Clean full-page cache. Purge affected reverse-proxy and CDN HTML. Confirm newly rendered pages use the expected original sources.
3. Keep all previously referenced generated files available until cached HTML has expired. Remove obsolete derivatives only after checking that no other store view still uses them.
4. Disable the module through the normal deployment process if required. Preserve private audit summaries and original files according to the site's retention policy. The module never deletes original media.

