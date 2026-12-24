# Work in the Performance Center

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

## Choose a profile

Start with **Preview** on a test view. Switching from Live to Preview stops live transformations after cache refresh. For a test with no store configuration changes, use the local snapshot command instead. In **Optimization**, the highlighted switches differ from the current store values. Selecting a preset replaces the twelve switches below. Editing an individual switch selects Custom.

| Profile | Settings |
| --- | --- |
| Safe | Lazy images, asynchronous decoding for late images and lazy frames. The remaining profile switches are off. |
| Balanced | Safe plus structural compaction, high image priority, hero detection, prepared pictures, intrinsic dimensions and smallest modern format first. |
| Aggressive | Balanced plus delayed simple print styles and video metadata preloading. |
| Adaptive | Use Safe for frames, Balanced for eligible images and Aggressive when a video needs a preload hint. Skip a full rewrite when there is no eligible work. |
| Custom | Choose each switch. Selecting Custom initially loads the current values. |

The suggestion uses available page samples, the latest audit and the media worker status. It favors Safe when fewer than two page types have samples, layout shift exceeds the latest budget, or the latest media batch reports errors. If the remaining samples include a page type without eligible images, it recommends Adaptive. Otherwise it recommends Balanced. Prepared pictures require valid generated variants. A profile leaves existing page exclusions, script rules, bundles, critical CSS, tracking, scheduling, external services and embed settings alone. Review those settings separately.

### Adaptive delivery

Adaptive decides on each fresh page render using the actual markup. It uses no visitor identifier, device or cookie. Logos, exclusions, bound sources, protected templates and existing loading attributes retain their normal protections. A frame-only page stays on Safe. A video with autoplay or its own preload value cannot trigger Aggressive. Individual switches in Custom limit what Adaptive can do. Enabling Adapt to page content never turns on a disabled switch. Compaction requires an eligible image or video, and relocating print CSS requires a video needing a preload hint.

A preliminary scan can also bypass the full rewrite on a fixed profile without eligible work. An explicit compaction rule on a fixed profile still runs, even on a text page. Independently configured script plans, hints, bundles, runtime features and visitor measurement retain their own controls. An ambiguous media match falls back to the full scanner. Inspect the chosen behavior and processing time in **Overview → Page activity**. In the CLI summary, `processing_us` is elapsed microseconds, `bypassed` marks a skipped full rewrite, and `adaptive` is 0 for pass through, 1 for Safe, 2 for Balanced or 3 for Aggressive.

### Check the hero and third-party elements

Automatic hero selection considers the first twelve eligible images. It looks at size, early position and common banner or product markers. It avoids small thumbnails and preserves explicit priority and loading attributes. Set a positive eager limit for the relevant page. A theme can mark a single eligible cover with `data-kk-hero`. Keep above-the-fold images eager even when the primary image appears later in the HTML. Check the actual LCP element using a browser capture. HTML order cannot predict the final viewport.

Enable click-to-load embeds separately to place recognized YouTube, Vimeo and Google Maps frames behind a disclosure. A visitor opens it to load the original frame. This feature requires the storefront delivery script. Reserve space in the theme, check keyboard behavior and keep consent-managed frames under the consent platform's control. Use `data-kk-skip` where the embed must remain unchanged.

Script Manager accepts one path or HTTPS URL per line. It rejects duplicate entries and entries containing queries. Put only independent scripts in the interaction group. A trusted key press, pointer press, touch or wheel event triggers that group once. Without interaction those scripts stay dormant. Loading after interaction does not provide consent. Keep customer data, payment and checkout scripts, consent managers, analytics and bootstrap dependencies under their original integration. Protected URL patterns are a secondary safeguard and cannot identify every vendor's scripts.

## Test a change without publishing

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

## Publish and recover

Changes from **Overview**, **Optimization** and **Script Manager** create store-scoped revisions. The last 50 are retained in `kramkit_speed_revision`. Each revision records the operator, time, changed settings and their previous store overrides. Undo restores an inherited value by removing the override. It creates a new revision. Deployment locks are respected. Changes in Stores → Configuration, deployment files or the configuration CLI do not create workspace revisions. The workspace checks the managed policy and overrides before undoing a change. Refresh the view after any concurrent edit.

1. Import a passing Lighthouse report with a valid `fetchTime` from the last 24 hours. Use the target view, origin, public path and device. Reports without a measurement time can still inform budgets.
2. In **Optimization**, choose a profile, select **Publish to this store view**, and select the passing baseline before applying. This works even if another profile is already live. For a mode-only release from Off or Preview, use **Overview → Live** with the baseline. Leaving the baseline blank disables monitoring for the new revision.
3. Refresh independent proxy caches. Repeat the measurement under the same conditions. Submit the results through Speed Lab using an administrator with configuration permission and the appropriate import or Google measurement permission.
4. For 24 hours the latest monitored revision watches the original baseline, its metric budgets and the regression limit at publication. **History & Rollback** shows the pinned values, latest matching measurement and any metric that triggered recovery. Only distinct, increasingly recent measurements taken after the switch count. Two consecutive comparable runs must worsen the same metric beyond the regression limit or its budget. A passing run clears the sequence. A different page, origin or device is ignored. Zero-valued baselines use the absolute budget.
5. On recovery, Magento restores the settings from before that revision and cleans its configuration and full-page cache. Check the history and separately purge external HTML caches. A more recent revision supersedes the watch. Changes to managed settings outside the workspace prevent automatic undo.

Recovery reacts to authorized measurements. It schedules no external calls. Only an explicit `--review-release` on a trusted CLI import or an authorized administrator submission can initiate recovery. Anonymous beacons, visual comparisons and ordinary CI budget checks cannot trigger it. A monitored profile publication restores all settings changed by that publication, including inherited values. Recovery of a monitored Live switch restores the preceding mode and retains the profile that was already prepared in Preview. Keep the earlier application release available for theme, code, infrastructure or content changes.
