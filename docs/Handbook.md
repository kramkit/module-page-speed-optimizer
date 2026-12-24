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

## Work in the Performance Center

Open **System → Tools → KramKit Page Speed Optimizer**. Keep the intended store view selected when switching panels. The workspace follows Magento role permissions. The same role may have read access to samples and no authority to publish changes.

| Panel | Merchant task |
| --- | --- |
| Overview | Check the active mode and open recent page samples. Choose a baseline when publishing a monitored release. |
| Optimization | See a suggested profile, inspect individual switches and choose Preview or Live. |
| Speed Lab | Compare local screenshot pairs, review browser coverage and import Lighthouse performance reports. |
| Media Library | Estimate or prepare a batch, compare derivatives, find duplicate sources and review stale files. |
| Script Manager | Give an independent external script one delivery rule. |
| Cache Center | Review cache behavior, update approved public pages and evict one confirmed Cloudflare URL. |
| Real User Experience | Review visit-weighted latency and stability estimates across opted-in visits. |
| Recommendations | Inspect sample gaps, image dimensions and budget failures before making a change. |
| History & Rollback | See who changed delivery, compare values and undo the latest unchanged revision. |

### Choose a profile

Start with **Preview** on a test view. Switching from Live to Preview stops live transformations after cache refresh. For a test with no store configuration changes, use the local snapshot command instead. In **Optimization**, the highlighted switches differ from the current store values. Selecting a preset replaces the twelve switches below. Editing an individual switch selects Custom.

| Profile | Settings |
| --- | --- |
| Safe | Lazy images, asynchronous decoding for late images and lazy frames. The remaining profile switches are off. |
| Balanced | Safe plus structural compaction, high image priority, hero detection, prepared pictures, intrinsic dimensions and smallest modern format first. |
| Aggressive | Balanced plus delayed simple print styles and video metadata preloading. |
| Adaptive | Use Safe for frames, Balanced for eligible images and Aggressive when a video needs a preload hint. Skip a full rewrite when there is no eligible work. |
| Custom | Choose each switch. Selecting Custom initially loads the current values. |

The suggestion uses available page samples, the latest audit and the media worker status. It favors Safe when fewer than two page types have samples, layout shift exceeds the latest budget, or the latest media batch reports errors. If the remaining samples include a page type without eligible images, it recommends Adaptive. Otherwise it recommends Balanced. Prepared pictures require valid generated variants. A profile leaves existing page exclusions, script rules, bundles, critical CSS, tracking, scheduling, external services and embed settings alone. Review those settings separately.

#### Adaptive delivery

Adaptive decides on each fresh page render using the actual markup. It uses no visitor identifier, device or cookie. Logos, exclusions, bound sources, protected templates and existing loading attributes retain their normal protections. A frame-only page stays on Safe. A video with autoplay or its own preload value cannot trigger Aggressive. Individual switches in Custom limit what Adaptive can do. Enabling Adapt to page content never turns on a disabled switch. Compaction requires an eligible image or video, and relocating print CSS requires a video needing a preload hint.

A preliminary scan can also bypass the full rewrite on a fixed profile without eligible work. An explicit compaction rule on a fixed profile still runs, even on a text page. Independently configured script plans, hints, bundles, runtime features and visitor measurement retain their own controls. An ambiguous media match falls back to the full scanner. Inspect the chosen behavior and processing time in **Overview → Page activity**. In the CLI summary, `processing_us` is elapsed microseconds, `bypassed` marks a skipped full rewrite, and `adaptive` is 0 for pass through, 1 for Safe, 2 for Balanced or 3 for Aggressive.

#### Check the hero and third-party elements

Automatic hero selection considers the first twelve eligible images. It looks at size, early position and common banner or product markers. It avoids small thumbnails and preserves explicit priority and loading attributes. Set a positive eager limit for the relevant page. A theme can mark a single eligible cover with `data-kk-hero`. Keep above-the-fold images eager even when the primary image appears later in the HTML. Check the actual LCP element using a browser capture. HTML order cannot predict the final viewport.

Enable click-to-load embeds separately to place recognized YouTube, Vimeo and Google Maps frames behind a disclosure. A visitor opens it to load the original frame. This feature requires the storefront delivery script. Reserve space in the theme, check keyboard behavior and keep consent-managed frames under the consent platform's control. Use `data-kk-skip` where the embed must remain unchanged.

Script Manager accepts one path or HTTPS URL per line. It rejects duplicate entries and entries containing queries. Put only independent scripts in the interaction group. A trusted key press, pointer press, touch or wheel event triggers that group once. Without interaction those scripts stay dormant. Loading after interaction does not provide consent. Keep customer data, payment and checkout scripts, consent managers, analytics and bootstrap dependencies under their original integration. Protected URL patterns are a secondary safeguard and cannot identify every vendor's scripts.

### Test a change without publishing

Use the installed store's actual page type, path and delivery script URL. Work from a private folder with synthetic data. The inspector runs a temporary profile in the current CLI process. It leaves the store configuration, delivery mode and revision history untouched.

```bash
umask 077
bin/magento kramkit:speed:inspect --store=default \
  --file=/private/snapshots/before.html --action=catalog_product_view \
  --path=/catalog/sample.html --profile=balanced \
  --runtime-url=/static/frontend/Example/theme/en_US/KramKit_PageSpeedOptimizer/js/delivery.js \
  --html > /private/snapshots/after.html
```

Omit `--profile` for current store settings. Omitting `--runtime-url` skips operations dependent on the delivery helper. Check the exit code before opening the generated file. Use the capture workflow to create matched PNG files and a coverage report. In **Speed Lab**, open both PNGs and set the per-channel tolerance and acceptable percentage of changed pixels. A pixel counts as changed if any color or alpha channel differs by more than the tolerance. Drag the slider to inspect location and review the heatmap. A failed comparison flags a visual difference for review. It does not publish or roll back a store.

Open the capture's `report.json` in the local analysis area. Files remain in the admin browser. Use the separate budget import form for Lighthouse or PageSpeed Insights JSON. Screenshots, coverage reports and Lighthouse reports have different formats.

### Publish and recover

Changes from **Overview**, **Optimization** and **Script Manager** create store-scoped revisions. The last 50 are retained in `kramkit_speed_revision`. Each revision records the operator, time, changed settings and their previous store overrides. Undo restores an inherited value by removing the override. It creates a new revision. Deployment locks are respected. Changes in Stores → Configuration, deployment files or the configuration CLI do not create workspace revisions. The workspace checks the managed policy and overrides before undoing a change. Refresh the view after any concurrent edit.

1. Import a passing Lighthouse report with a valid `fetchTime` from the last 24 hours. Use the target view, origin, public path and device. Reports without a measurement time can still inform budgets.
2. In **Optimization**, choose a profile, select **Publish to this store view**, and select the passing baseline before applying. This works even if another profile is already live. For a mode-only release from Off or Preview, use **Overview → Live** with the baseline. Leaving the baseline blank disables monitoring for the new revision.
3. Refresh independent proxy caches. Repeat the measurement under the same conditions. Submit the results through Speed Lab using an administrator with configuration permission and the appropriate import or Google measurement permission.
4. For 24 hours the latest monitored revision watches the original baseline, its metric budgets and the regression limit at publication. **History & Rollback** shows the pinned values, latest matching measurement and any metric that triggered recovery. Only distinct, increasingly recent measurements taken after the switch count. Two consecutive comparable runs must worsen the same metric beyond the regression limit or its budget. A passing run clears the sequence. A different page, origin or device is ignored. Zero-valued baselines use the absolute budget.
5. On recovery, Magento restores the settings from before that revision and cleans its configuration and full-page cache. Check the history and separately purge external HTML caches. A more recent revision supersedes the watch. Changes to managed settings outside the workspace prevent automatic undo.

Recovery reacts to authorized measurements. It schedules no external calls. Only an explicit `--review-release` on a trusted CLI import or an authorized administrator submission can initiate recovery. Anonymous beacons, visual comparisons and ordinary CI budget checks cannot trigger it. A monitored profile publication restores all settings changed by that publication, including inherited values. Recovery of a monitored Live switch restores the preceding mode and retains the profile that was already prepared in Preview. Keep the earlier application release available for theme, code, infrastructure or content changes.

## Media optimization

The media batch prepares smaller JPEG, PNG, single-frame GIF, WebP, and AVIF files from local JPEG, PNG, and single-frame GIF images. Magento continues to manage the source files. Storefront pages reference completed variants through the store view's Magento media URL. The storefront never runs an encoder.

### Prepare a store view

1. Configure the image formats, responsive widths, quality, and source folders for the store view. A folder is relative to the Magento media directory. Use `catalog/product` for the product gallery and generated catalog image cache, `catalog/category` for category images, or `wysiwyg` for CMS images. You can list narrower subfolders within these roots.
2. Run a dry run to estimate one batch. Use the store view's code or ID in `--store`. Omitting `--store` selects the default storefront view.

```bash
bin/magento kramkit:speed:media --store=default --limit=20 --dry-run
```

3. Run a batch to publish files, or enable scheduled media optimization for the store view. Each invocation resumes its current pass. Later passes discover additional images, including catalog cache files generated after products were saved.

```bash
bin/magento kramkit:speed:media --store=default --limit=20
bin/magento kramkit:speed:media --store=default --status
```

4. Enable storefront media optimization. Clear the affected Magento full-page, reverse-proxy, and CDN HTML caches as appropriate when you need cached pages to pick up newly prepared variants. Check a product page and a CMS page at representative viewport widths.

The scheduled job runs every 15 minutes when the store view has scheduling enabled and the optimizer is in Preview or Live mode. Manual batches work independently of the storefront toggle. Use `--dry-run` to encode representative files temporarily and see expected results without publishing images or advancing the saved scan position.

Enable **Prioritize recently viewed images** to let batches start with images found on recently rendered storefront pages eligible for optimization. The store view keeps a bounded local cache of public relative image paths and their observation times for up to 24 hours. An observation can contribute up to 12 images. At least half the image limit remains available for the normal folder scan. A batch limited to one image uses the folder scan. The **Prioritized** metric counts the viewed images that reached the processing stage.

Enable **Prioritize new product images** to queue eligible gallery images when an administrator saves a product. The next scheduled batch or manual run can process the finished public files using the same priority budget. Unsaved product uploads and files added through CMS, external integrations, or remote-only storage still follow the normal media scan after they are available locally.

### Compare images

Open the **Media Library** panel in the admin workspace and expand an indexed image. Use the slider to reveal the optimized image, then select a different output format to compare it. Each option shows the exact bytes on disk and the difference from the original at the same dimensions. The library lists up to 16 indexed paths with identical source bytes for the same configuration. It checks that those sources still match the index before displaying them. Existing variants become visible in the library after their sources are reindexed in a media batch.

The smallest-format setting orders the verified AVIF and WebP sources according to the actual full-size file sizes, while keeping compatible alternatives in the picture element. The optional blur setting prepares a local, alpha-preserving PNG up to 24 pixels on its longest side and 4 KiB in size. The placeholder is an additional small asset and is excluded from reported transfer savings.

### Formats and safeguards

- GD is required on the machine that runs the batches. JPEG, PNG, and GIF output require the corresponding GD codec. AVIF and WebP output use the codecs available in that PHP installation. The same-format alternative keeps the source format and intrinsic dimensions when encoding produces a smaller file.
- The batch accepts up to eight distinct responsive widths from 64 through 4096 pixels and uses widths below the source width. It retains a modern format only when its full-size variant saves bytes, so each responsive set includes a full-resolution candidate. Each published candidate must be smaller than its source. Quality ranges from 50 through 95 and applies to JPEG, WebP, and AVIF output.
- Animated GIF and APNG, unsupported formats, mismatched extensions, symbolic links within the scanned or generated directories, and hidden paths are ignored. JPEGs with nonstandard EXIF orientation, CMYK, or ICC profiles and PNGs with EXIF, ICC profiles, or 16-bit channels are skipped to preserve image appearance. Limits are 16 MiB per file, 8,192 pixels on either side, and 12 megapixels. The batch also checks available PHP memory before decoding.
- Storefront lookup accepts matching Magento media URLs and root-relative media paths. It checks the source metadata and confirms generated files exist before returning their URLs. Media URLs with query strings are left to their originating image service. Once a product cache image exists, it is processed like any other eligible file.

### Storage and monitoring

Generated images live under `pub/media/kramkit-pagespeed/`. Files have content-derived names and each completed asset is published atomically in that tree. Use a media filesystem that supports hard links within this directory. Keep source media, generated media, and `var/kramkit-pagespeed/media/` consistent on application nodes that share a media origin. CDN-backed stores must serve the generated directory through their media origin. Configure the server to send `image/avif` and `image/webp` for the corresponding extensions. The PHP storefront process needs read access to the private index and the CLI/cron account needs write access to the generated directory and state. Use the same application account for manual batches and cron, or grant both accounts the necessary permissions.

The status is scoped to the store view and shows the most recently saved batch for its current settings. `Processed` counts eligible files considered for encoding. `Converted` counts sources with at least one usable variant. `Generated` counts new files. `Saved bytes` sums each new file's byte reduction relative to the source and represents potential savings across encoded candidates rather than per-page transfer savings. `Complete` marks the end of one pass. Each batch bounds candidate count, scan steps, and the time budget between scan steps. One already-started encode may extend beyond the time budget. Subsequent passes account for directory additions and removals. One writer lock coordinates batches that share the same private state directory.

### Reclaim stale variants

Clear or expire HTML caches that may refer to retired variants before cleanup. Use **Preview cleanup** in the image library or run:

```bash
bin/magento kramkit:speed:media --cleanup --dry-run --limit=100
```

Use **Remove eligible stale variants** or omit `--dry-run` to apply cleanup. A cleanup pass records the first time a managed asset is found stale. Later passes can remove its derivatives after at least seven days if none of the store views can still use that asset. Source files, current derivatives, and legacy derivatives without ownership records are preserved. Cleanup uses the media writer lock. Dry runs leave ownership records and the cleanup scan position alone. Each run inspects up to 100 asset records and a live run advances the scan.

### External media origins

A CDN can serve generated images from the same **local** media origin used by Magento. Keep the originals, generated files, and private index accessible to the application. For a CDN with an S3 origin, publish selected generated objects with the optional S3 tool. Generation still requires local sources and index files. Magento's native `remote-storage:sync` can copy local media to its configured remote backend during an existing Magento migration workflow. The optimizer's preparation and cleanup run on the local copy and leave remote copies to the origin's own lifecycle.

## Delivery through Amazon S3

The optional tools are in the `dev/` directory of the KramKit source repository. If your distribution omits this directory, copy it from the same revision into the module directory before running the commands below.

Use the optional publisher when a private Amazon S3 bucket backs part of your media CDN. Magento still prepares variants from local originals. Keep `pub/media/` and `var/kramkit-pagespeed/media/` accessible to Magento so it can generate images, verify what it serves, and manage its local variants. The publisher reads selected derivatives, then creates the corresponding objects in S3.

### Choose the destination

Use an AWS S3 general-purpose bucket in its actual region. Point the CDN behavior for generated images at the matching bucket and key path. For example, with a media URL ending in `/media/`, a request for `/media/kramkit-pagespeed/...` can resolve to the S3 key `media/kramkit-pagespeed/...`. Pass `--prefix=media` for that mapping. Omit `--prefix` when the origin resolves that request to `kramkit-pagespeed/...`. Match your CDN's existing request routing and origin path.

The apply operation uses the optional `aws/aws-sdk-php` package in Magento's Composer installation. Use an SDK whose S3 API supports conditional `PutObject` and SHA-256 checksums for `PutObject` and `HeadObject`. SDK version 3.415.3 was used for local verification. Supply `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, and `AWS_SESSION_TOKEN` for temporary credentials through the process environment. Keep these values in your credential manager. The publisher uses the environment credential provider and the normal AWS endpoints.

Grant the publishing identity `s3:PutObject` and `s3:GetObject` on the selected `kramkit-pagespeed/` key namespace, including the prefix if configured. Use your private bucket's authorized CDN origin access. For a bucket using AWS KMS, ensure the identity also has the KMS permissions required by the bucket's encryption configuration and checksum retrieval. [Amazon S3 PutObject](https://docs.aws.amazon.com/AmazonS3/latest/API/API_PutObject.html), [Amazon S3 HeadObject](https://docs.aws.amazon.com/AmazonS3/latest/API/API_HeadObject.html)

### Preview and publish

Prepare the desired variants using the media preparation workflow. Select exact generated paths from the storefront image URLs or from `pub/media/kramkit-pagespeed/`. Use paths relative to `pub/media` and pass up to 25 per invocation. Pass all responsive widths, formats, and placeholders that the target pages use. Run the publisher from the Magento root using the module's installed path, and replace the example path with a file generated by your installation.

```bash
publisher=app/code/KramKit/PageSpeedOptimizer/dev/publish-media.php
variant=kramkit-pagespeed/ab/ab0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcd-480.webp

php "$publisher" --bucket=store-media-example --region=us-east-1 --prefix=media -- "$variant"
php "$publisher" --bucket=store-media-example --region=us-east-1 --prefix=media --apply -- "$variant"
```

The first command verifies the selected local images and previews destination keys with no AWS calls. The publisher requires a canonical generated filename, an active ownership record, a current index reference backed by the local source, and matching local image type and width. A running media batch or cleanup can temporarily block local verification. Repeat the command when the local writer finishes.

The second command uses conditional `PutObject` with `If-None-Match: *`, the image MIME type, an immutable cache header, and a SHA-256 checksum. It supplies no object ACL. An existing key counts as `present` only when S3 reports the same checksum, length, and MIME type for an unencoded object. Existing objects without a verifiable checksum or with different bytes or image metadata produce `conflict`. Resolve conflicts at the origin before directing traffic to the object. [Amazon S3 conditional writes](https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-writes.html)

The JSON report lists the outcome for each destination key. An apply invocation succeeds when each selected path is `uploaded` or `present`. A conflict or per-file error returns exit code 1. Invalid input or an unsupported SDK returns exit code 2. A batch can publish some files before another file fails. Rerun the same selection after the error clears or after a concurrent S3 write ends. Conditional writes preserve existing objects throughout retries.

### Verify delivery

Fetch each published image through its storefront-facing media URL and confirm that the CDN serves the expected image bytes and MIME type. Keep a working media origin for newly prepared paths while publishing them to S3. Run publication again as new variants are prepared and before rolling out CDN routes that require those objects.

Plan S3 retention separately from Magento media cleanup. Preserve objects while cached storefront markup can reference them. The publisher creates generated objects only. Manage source synchronization, remote retention, and any remote deletion in your media-origin workflow.

## Build storefront CSS and JavaScript

The asset builder publishes approved files for a specific store view and Magento full action name. A single input can be minified, and an ordered group can be combined with or without minification. Magento's installed CSSmin and JShrink adapters perform deploy-time minification.

### Prepare a plan

Inspect the rendered head in the intended store view. Use the deployed filenames, including any Magento `.min.css` or `.min.js` suffix. Copy each URL path starting at `frontend/` into the plan. For a combined group, use the order in which the tags arrive in the storefront HTML.

Save the plan as a local JSON file in your deployment configuration. Replace the sample store ID, theme and files with your own.

```json
{
  "version": 1,
  "routes": [
    {
      "store_id": 1,
      "action": "catalog_product_view",
      "bundles": [
        {
          "type": "css",
          "minify": true,
          "font_display": "swap",
          "assets": [
            "frontend/Example/theme/en_US/css/product-base.css",
            "frontend/Example/theme/en_US/css/product-details.css"
          ]
        },
        {
          "type": "js",
          "minify": true,
          "assets": [
            "frontend/Example/theme/en_US/js/product-tabs.js"
          ]
        }
      ]
    }
  ]
}
```

Every bundle uses regular UTF-8 files from one deployed frontend directory. The output lives beside its inputs, so relative CSS image, font and other URLs resolve from the same directory. Copy the native static deployment artifacts into the release when the deploy method would otherwise leave symlinks in an input path. Each bundle accepts up to 32 assets, each route up to 32 bundles, and the plan up to 128 routes. The input and built JSON manifests each have a 256 KiB limit. Each input and output file has an 8 MiB limit. Store and action pairs and the input paths within a pair must be unique.

Approve CSS that can share a stylesheet and JavaScript that can share a classic script. Check script initialization order, global scope, browser console errors, dependencies and URL or script-element introspection. Review publisher licensing and keep any required notices in the generated output. Keep source-map references, CSS with `@import`, `@charset` or `@namespace`, and scripts with `currentScript` references out of the plan. Plan separate JavaScript files when a strict-mode directive, independent execution after a script error, or per-element script lifecycle matters. Magento RequireJS bootstrap files and scripts that use anonymous AMD definitions as individually loaded modules should stay separate.

A CSS bundle can set `font_display` to `swap`, `optional` or `fallback`. The builder adds that descriptor to each eligible `@font-face` rule that lacks one. It preserves any existing `font-display` value and ignores examples inside comments, strings and URLs. The rule can be at the top level or inside a supported grouping rule such as `@media` or `@supports`. A font display strategy can build a single stylesheet with `"minify": false`. With this option enabled, the build checks for malformed or unsupported font-face syntax before and after minification. A failed check keeps the previous plan active.

### Publish and verify

1. Run Magento static content deployment for the target release and locale. Use the same native deployment version and asset tree on every node serving the release.
2. Run the builder as the deployment user after static deployment finishes.

```bash
bin/magento kramkit:speed:build --manifest=/path/to/storefront-bundles.json
```

3. Include the generated `kramkit-pagespeed-<digest>.css` and `.js` files in static asset synchronization to any configured Magento static CDN. The deployment filesystem must support hard links within the static directory for atomic file publication. The command publishes the store and action map at `var/kramkit-pagespeed/bundles.json` after the assets are ready. Include that file on every application node using the plan.
4. Enable **Use published asset manifests** in the module's **Styles, scripts and resource hints** settings for the intended store view. Keep the module and affected page type enabled. Clean Magento full-page cache and purge affected pages from any reverse proxy.
5. Check every affected page and layout variant. Confirm the page head references the expected files and the browser receives them with the correct MIME type and content. Verify styling, script initialization and request order, including production CSP and any configured static CDN. Compare page loads with the original configuration before widening the plan.

The storefront matches a plan only for its configured store, full action and deployed static version. Tags must appear within the document's explicit head and in the plan's order, with only whitespace between them. The tags must use absolute URLs under the store's configured static base, with no query or fragment. Adjacent script tags must be classic external scripts with empty bodies and identical supported attributes. Supported optional attributes are `type="text/javascript"` and `defer`. Stylesheets must use `rel="stylesheet"` with matching supported attributes. Supported optional attributes are `type="text/css"` and `media` set to `all`, `screen` or `print`. Additional attributes, including async, module type, nonce, integrity, crossorigin and event handlers, leave the original tags in place. Comments, intervening markup, missing output files, ambiguous HTML and deployment version changes also prevent a rewrite.

The builder publishes immutable content-addressed files and activates the map atomically. Rebuild whenever the native static deployment changes. Publish while the asset tree is stable and before opening the release to traffic. A failed build retains the previous map. Files published before a late failure remain eligible for ordinary release cleanup. Keep previous files available while cached pages reference them.

To roll back, disable the storefront setting or publish a plan with `"routes": []`. Clean Magento full-page cache and purge affected pages from other HTML caches. Original Magento assets remain available throughout this process.

## Capture a storefront comparison

The optional tools are in the `dev/` directory of the KramKit source repository. If your distribution omits this directory, copy it from the same revision into the module directory before running the commands below.

The optional KramKit capture command compares two saved HTML responses for the same public storefront route. Use an authorized staging store with synthetic data. Save the original HTML response and the response from your candidate configuration as UTF-8 files, using the same store view, theme, locale, and route. Keep the matching static deployment accessible while you run the comparison.

### Set up the capture tool

Install Node.js 22 or newer and Playwright on a developer workstation with Chromium sandbox support. Keep the Playwright installation in a private tools directory outside Magento.

```bash
npm install --prefix "$HOME/kramkit-tools" playwright
"$HOME/kramkit-tools/node_modules/.bin/playwright" install chromium
export KRAMKIT_PLAYWRIGHT_PATH="$HOME/kramkit-tools/node_modules/playwright"
```

From the installed module directory, run the command with a fresh private output directory. Set `--page` to `home`, `category`, `product`, `cms`, or `search`.

```bash
node dev/lab.mjs \
  --url https://staging.example.test/catalog/sample.html \
  --before /private/snapshots/before.html \
  --after /private/snapshots/after.html \
  --out /private/captures/sample-mobile \
  --page product \
  --device mobile
```

Use `--device desktop` for a 1440 × 900 viewport. The mobile viewport is 390 × 844. For Magento installed in a subdirectory, add a flag such as `--base-path /shop` to allow assets under `/shop/static/` and `/shop/media/`. The staging URL must be an HTTP or HTTPS address without credentials, a query, or a fragment. Each HTML file can be up to 8 MiB. The output directory must be owned by the current user with mode 0700. The command creates a missing directory and preserves existing output files.

### Review the artifacts

- **report.json** contains the version 1 comparison. Use this file with the two screenshots in Speed Lab.
- **before.png** and **after.png** show the first viewport. Compare layout, fonts, and imagery before using the timing figures.
- **critical.css** contains an optional CSS candidate from the after snapshot for theme review. Keep it alongside the capture while you inspect it.

Check that the captures show the intended staging page. The command serves only the saved HTML for the initial document. Each snapshot runs in a fresh browser context with service workers blocked, no saved cookies, and no interactions. Asset requests use credential-free GETs for recognized files under same-origin Magento static and media paths. Requests carrying queries, redirects, separate static domains, API calls, and subsequent navigation are blocked. Assets also need to return a supported MIME type and fit within the capture limits of 256 requests, 8 MiB per asset, and 32 MiB per snapshot. Live runtime changes remain outside the command's scope.

The report strips queries and fragments from URLs. Use public staging paths free of customer identifiers, and keep the HTML, screenshots, and reports inside a private workspace. Screenshots can contain any data rendered by the snapshot.

### Interpret the measurements

LCP and long-task measurements use Chromium's local replay on the selected viewport. The observation window runs for three seconds after DOM content loads. The report lists the observed LCP element by structural selector and identifies the longest observed resource phase when its timing is available. The comparison's blocking value is the sum of long-task time above 50 ms during the observation. Each CSS or JavaScript resource's blocking value is the resource duration when the browser classifies it as render-blocking. Concurrent resource durations can overlap.

The table reports decoded CSS and JavaScript response sizes and estimated unused bytes from Chromium coverage. A blank coverage value means coverage was unavailable. Magento module attribution comes from deployed paths such as `frontend/Example/theme/en_US/Magento_Catalog/`. The report also includes same-origin initiators, a module summary, and the ten highest-ranked CSS or JavaScript resources based on blocking duration and unused bytes. Theme and shared assets appear under **Unattributed** when their deployed paths lack a module name.

Use the report to form hypotheses under a consistent replay setup. Local timing depends on the workstation, the staging connection, and which resources load within the window. This replay uses a local HTML response, a synthetic browser policy, and a restricted asset set. Recheck changes against real staging response headers, layout variants, and production asset routing before release. Coverage is specific to the captured state. Keep interactive, responsive, and later-loaded code available for the states that require it.

### Review the CSS candidate

The command copies complete top-level rules from deployed theme CSS when Chromium reports the rule used and a matching element intersects the first viewport. It preserves stylesheet and rule order among the copied rules. It skips grouped and nested rules, disabled stylesheets, ambiguous repeated stylesheets, stylesheets with import, charset, namespace or source-map directives, and declarations with URL-related syntax. The candidate is limited to 16 KiB and may contain only a comment when there are no eligible rules.

Review the candidate in your theme's existing cascade and preserve required licensing notices. Test responsive states, CSP, and the complete unmodified stylesheets before changing delivery. For a reviewed page supplement, copy the candidate to the matching theme file such as `web/css/kramkit/product.css` and deploy through the native critical CSS workflow. Asset bundles have a separate publishing workflow.

## Performance audits

The audit history accepts a Lighthouse JSON export from a local file or an upload controller. A PageSpeed Insights response is accepted when it contains the `lighthouseResult` object. Local imports and CLI budget checks make no outbound requests.

### Optional on-demand measurements

Open **Lighthouse budgets** in the module configuration and enable **Allow manual Google PageSpeed Insights checks** for a public HTTPS storefront. Grant the operator **Request a Google PageSpeed Insights report** and the workspace view permission. The setting is off by default. Import permission alone does not grant permission to run external checks.

Open Speed Lab and expand **Run a Google PageSpeed Insights check**. Verify the displayed store base, enter a public relative path such as `/summer.html`, select Mobile or Desktop and confirm that the page is public. Select **Send URL to Google** to send the store URL and device strategy to the [PageSpeed Insights API](https://developers.google.com/speed/docs/insights/rest/v5/pagespeedapi/runpagespeed). The server calls a fixed Google endpoint. It never uses the submitted path as the service address. No cookies or HTML from the merchant's browser are forwarded. The returned report uses the same history and budgets as local imports.

Use only public pages that can be shared with Google. The input permits ASCII letters, digits, underscores, periods, hyphens and slashes. Query strings, fragments, IP addresses, local hostnames and common private routes are rejected. A public-looking hostname alone does not guarantee that a site is public. Keep this option off on staging, intranets and restricted stores.

The client waits up to 45 seconds. Google quotas, store availability, response size, web-server timeouts and API restrictions can prevent completion. An operator can supply a [Google API key](https://developers.google.com/speed/docs/insights/v5/get-started) through Magento deployment configuration at `kramkit_speed/pagespeed_api_key` in the protected environment configuration. Use the existing deployment secret-management process. Do not commit keys to source control. The admin screen and history never display the key.

### Local import and CI

Run an import for a Magento store.

```sh
bin/magento kramkit:speed:audit --file=/tmp/lighthouse.json --store=1
```

Add `--json` for a machine-readable record or `--ci` to return a failing exit code when any budget or regression fails. CI mode still stores the report. The initial result for a path and device has no regression baseline. Configured budgets are checked immediately.

#### Review a monitored release

After selecting a passing baseline and publishing, have the authorized deployment job submit each fresh report for the same store, origin, path and device. Enable this only on a trusted pipeline. Keep reports from untrusted builds away from this job.

```sh
bin/magento kramkit:speed:audit --store=1 --file=/tmp/lighthouse.json --review-release --ci --json
```

The optional `release_review` result includes the revision, pinned comparison, watch status and any recovery revision. The ordinary audit compares with the previous matching import. Release review compares every eligible run with the pinned baseline. Two distinct consecutive measurements must regress on a common metric. A single failure can fail CI without rolling back. Submit the confirmation independently even if the earlier check exited with failure. A rollback, changed policy or unavailable legacy baseline also fails CI. Inspect the status to distinguish an inactive, expired or skipped watch from an observed measurement. After recovery purge any separate edge HTML caches.

Lighthouse form factor separates `mobile` and `desktop` histories. Comparisons use only prior records with the same store, origin, normalized path and device. Histories are bounded to the newest 500 reports per store, and records are returned newest first by `History::recent($storeId)`.

Stored records contain `id`, `captured_at`, `measured_at`, `origin`, `store_id`, `path`, `device`, `metrics`, `budgets`, `regressions`, `regression_limit` and `passed`. Metric fields are `lcp_ms`, `cls`, `tbt_ms`, and `score`. Regression percentages describe worsening versus the previous matching record. A value of `null` means no comparable nonzero baseline. The regression gate is applied to worsening metrics only.

The configured thresholds are `budget/lcp` (milliseconds, default 2500), `budget/cls` (default 0.1), `budget/tbt` (milliseconds, default 200), `budget/score` (0–100, default 90), and `budget/regression` (percent, default 10). Configuration is evaluated for the selected store.

History is private data under `var/kramkit-pagespeed/audits`, with restrictive directory and file permissions. It stores metric summaries, timing, a digest of the origin and the path. Older records without an origin stay visible and are excluded from new comparisons. Query strings, fragments, raw HTML, and the original JSON are not retained.

## Cache Center

Open System → Tools → KramKit Page Speed Optimizer → Cache Center and select the storefront store view. A role needs **Inspect cache and warm configured pages** to read observations or run a batch. All storefront requests and frontend collection are off by default.

### Warm approved pages

In the store view configuration, enable the warmer and list each public page you want to warm. Choose canonical Magento homepage, catalog or CMS URLs which return public HTML to an anonymous visitor. Enter one store-base-relative path per line. For a storefront at `https://shop.example.com/en/`, enter `/`, `/sale.html`, and `/products/linen-shirt.html` to warm these URLs within `/en/`. Add an explicit secure Magento base URL and use Magento URL rewrites. A single list can hold up to 100 paths. The same list limits Cloudflare eviction.

The warmer rejects absolute URLs, query strings, fragments, dot segments, known private endpoints and registered storefront action routes. Merchants are responsible for approving public URLs, including any public aliases created through rewrites or custom code. Use the store view's HTTPS hostname on port 443 with public DNS. Store views must be addressable by their host or URL prefix without a store-switch query or cookie. Redirects require configuring the canonical destination instead. Each request sends an anonymous GET with Brotli and Gzip accepted and verifies TLS using the storefront hostname. The request uses a validated public DNS address and discards response bodies. Each batch sends consecutive requests with no login, cookies, or proxy.

The default batch size is five requests. Configure up to 20 per store view. Cron runs every 15 minutes when the warmer and its schedule are both enabled. Each cron run visits up to five eligible store views in rotation and attempts up to 20 requests total. Cron and manual batches share Magento's lock provider. On multiple application nodes, configure a shared Magento lock provider and shared Magento cache to coordinate batches and observations. Each transfer has a five-second timeout and a 4 MiB response limit. The batch stops starting transfers after its 20-second budget. DNS resolution uses the operating system resolver and can add delay before a transfer. HTTP 429, HTTP 503 or a `Retry-After` header pauses the affected store's warmer for at least 15 minutes. A valid longer `Retry-After` is respected for up to one day.

The **Warm next batch** button runs a manual batch using the selected store view. The CLI has the same feature and path gates. `--limit` further reduces the configured limit.

```bash
bin/magento kramkit:speed:warm --store default --limit 3
bin/magento kramkit:speed:warm --store default --status
```

Optional popularity sampling counts roughly one in 16 eligible, approved HTML requests served by Magento and keeps hourly counts for 24 hours. Counts are approximate and include traffic served by Magento's built-in FPC. CDN- or Varnish-served hits may bypass PHP and cannot contribute. The counts contain no visitor identifiers, cookies, or headers. Warming requests are excluded. Pages attempted in older two-hour intervals take priority, with popularity deciding the order within each interval. Turning sampling off removes its influence on scheduling immediately.

### Read the observations

The page table shows the last observed status, HTTP result, compression, and supported cache headers seen by the anonymous request. Magento, Cloudflare and generic proxy hints are listed individually because each layer can report a different result. An intermediary can forward a previously cached Magento `MISS` header. HTTP 200 confirms an HTML response when the content type matches, but the cache outcome stays unknown when a recognized header is absent. A response may use Brotli, Gzip, another encoding or identity. The warmer observes the selected response encoding without changing web server settings.

Two consecutive Magento MISS responses for the same approved path show an advisory. A hit, an unknown status or a failed request resets the count. The warmer records only whether the response set an X-Magento-Vary cookie. It never saves or sends the value. Compare a cookie-free GET, a second GET with the same cookie jar and a repeat in a normal browser. Store selection and background requests can change the context between visits. A MISS without cookies alone does not establish that Magento cannot cache the page. Check the store hostname, lifetime and layout first. Keep customer-specific cache boundaries intact.

The panel reports Magento Full Page Cache state, selected caching application, configured Redis backend presence and the admin PHP process's OPcache usage. Built-in filesystem FPC size covers the configured local directory when it can be scanned safely. A bounded scan may show a lower bound. Redis configuration and Magento's Varnish selection indicate deployment settings. Check the hosting tools for actual Redis and Varnish memory usage and service health. Opening the panel or reading CLI status sends no storefront or Cloudflare requests.

Optional layout diagnostics sample actual Magento renders for supported storefront page types. A sample lists up to 20 blocks declared `cacheable="false"` that are present in that layout structure. A cache hit at an intermediary cannot produce a layout sample. Other conditions can also prevent caching, including headers, extensions and private request state. Samples expire after 24 hours. Refresh through normal storefront visits as needed. Saved observations can be discarded when Magento's default cache is flushed.

### Cloudflare URL eviction

Enable Cloudflare eviction separately and set the selected store view's Cloudflare zone ID and an API token restricted to cache purge for that zone. Set the token in the encrypted Admin configuration field. Grant the **Purge individual Cloudflare URLs** permission only to roles responsible for eviction. Select the store view and an approved URL in Cache Center, check the confirmation box, and send the request. The module sends the single configured store URL to the fixed Cloudflare API endpoint. This operation evicts that Cloudflare URL only. Magento's FPC, Varnish, and Cloudflare cache keys that require custom request headers are managed through their own tools.

## Real user monitoring

Real user monitoring records performance from consenting storefront visits. It is off by default. Configure it for the intended store view in Stores → Configuration → KramKit → KramKit Page Speed Optimizer, and use Live delivery mode. Only eligible home, category, product, CMS, and search pages receive the collector. Clear Full Page Cache after changing settings that affect the tag.

### Connect shopper consent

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

### Read the report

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

### Data handling and operation

Each beacon sends supported timing values and fixed categories for page type, device, and browser. The LCP diagnostic sends only `image`, `text`, or `other`. The collector uses the existing Magento form-key cookie to submit a same-origin POST. It creates no cookies or visitor identifiers and does not transmit the page path, query string, or LCP resource URL. The endpoint requires the same origin, Magento form-key validation, a consent signal and an enabled store view in Live mode. Its payload is limited to 512 bytes and admits up to 240 beacons per store view per minute. Contended writes are dropped.

The module keeps daily histograms in private `var/kramkit-pagespeed/vitals/store-<id>` directories. Histograms contain only bucket counts, with zero row-level records. The admission counter keeps only the current minute and accepted count. Files are replaced atomically while holding a per-store lock. Cron prunes data after the most recent 90 UTC days, and collection also prunes at the first write of a new UTC day. Use shared private storage with working file locks when multiple application nodes serve the same store. Configure web server and telemetry logging separately to exclude request bodies, cookies, and other operational request metadata from RUM logs.

### Verify the store view

1. Visit an eligible storefront with the consent platform set to decline analytics. Use the browser Network panel to confirm the beacon remains absent after navigating away.
2. Grant analytics consent and navigate to another eligible page so the next navigation starts with consent. Interact with the page, then navigate away or hide the tab. With a valid Magento form-key cookie and same-origin endpoint, the Network panel should show a POST with an empty HTTP 204 response from `kkspeed-vitals/beacon/index`. Cache and redirect rules should leave this POST untouched.
3. Refresh the admin report for the matching store view. Check the relevant day, page type, device class, and browser family.
4. Repeat with consent withdrawn before leaving. The report should receive no new measurements for that visit.

## Release checks and boundaries

### Tested environment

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

#### Version 2.1 checks

- The six saved storefront responses covered home, category and product on both themes. Four prior configurations produced byte-identical HTML across versions. With 25 timed runs per case and one warm-up, Balanced reduced mean page-median processing from 4.909 to 2.357 ms on Hyvä and from 2.750 to 1.338 ms on Luma. Adaptive skipped full rewriting on these placeholder pages.
- A separate 216-visit mobile Chromium run covered Off, Safe, Balanced, Aggressive, Adaptive and Custom, each with a fresh and repeat visit. All visits returned HTTP 200 on the expected pages without local resource or script errors. Cache status and host load varied. These tests are local observations.
- A controlled category replay with five photos fetched 2,696,410 bytes of original JPEGs and 76,198 bytes with Adaptive on each theme. The latter used two WebP and three AVIF images. The fixture used a mobile viewport and pre-generated variants.
- A transactional Magento check switched a live Safe profile to Adaptive. Two distinct simulated LCP regressions restored Safe, a duplicate measurement was ignored, and the second store was unaffected. The test transaction was rolled back and both scopes verified Off.
- Rendered snapshots for both store views exercised the Adaptive switches, Live baseline control, processing details and recovery history at desktop and mobile widths. Wide history tables scroll locally. Signed-in admin submission and external purges were outside these checks.

#### Reproduce the checks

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

### Operational boundaries

- No production release or production traffic was used. The external Google, Cloudflare and S3 requests and public cache-warmer transport were tested with simulated responses. No real account or public origin was contacted for these checks. The lab's two-factor flow prevented a signed-in browser walkthrough. Server-side admin rendering and configuration saves were checked separately.
- A lower HTML byte count is a structural measurement. It does not establish a faster page, improved Core Web Vitals or a particular Lighthouse score. Measure real pages under repeatable conditions before and after deployment.
- File-based media and asset publication require writable local storage, same-filesystem hard links, coherent static deployments and coordinated HTML cache invalidation. The optional S3 tool publishes selected verified local derivatives. Cloud-only source processing, multi-node replication and customized CDN rules need separate qualification.
- The module preserves original images and animated media. It does not crop images, load remote sources, infer art direction from user agents or patch vendor files. Image discovery is incremental. New uploads become eligible on a subsequent batch.
- Static bundles use explicit lists of compatible files. The builder does not infer a RequireJS dependency graph. Check combinations against actual theme behavior. Magento's native critical CSS feature must already be in use for the page-specific supplement.
- Browser history eligibility, CSP enforcement and customer-data behavior vary by browser and theme. Verify against the store's actual payment, privacy and shopping workflows. Additional Magento versions, alternate PHP runtimes and third-party checkouts have not been qualified.
