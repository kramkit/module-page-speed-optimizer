# Media optimization

The media batch prepares smaller JPEG, PNG, single-frame GIF, WebP, and AVIF files from local JPEG, PNG, and single-frame GIF images. Magento continues to manage the source files. Storefront pages reference completed variants through the store view's Magento media URL. The storefront never runs an encoder.

## Prepare a store view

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

## Compare images

Open the **Media Library** panel in the admin workspace and expand an indexed image. Use the slider to reveal the optimized image, then select a different output format to compare it. Each option shows the exact bytes on disk and the difference from the original at the same dimensions. The library lists up to 16 indexed paths with identical source bytes for the same configuration. It checks that those sources still match the index before displaying them. Existing variants become visible in the library after their sources are reindexed in a media batch.

The smallest-format setting orders the verified AVIF and WebP sources according to the actual full-size file sizes, while keeping compatible alternatives in the picture element. The optional blur setting prepares a local, alpha-preserving PNG up to 24 pixels on its longest side and 4 KiB in size. The placeholder is an additional small asset and is excluded from reported transfer savings.

## Formats and safeguards

- GD is required on the machine that runs the batches. JPEG, PNG, and GIF output require the corresponding GD codec. AVIF and WebP output use the codecs available in that PHP installation. The same-format alternative keeps the source format and intrinsic dimensions when encoding produces a smaller file.
- The batch accepts up to eight distinct responsive widths from 64 through 4096 pixels and uses widths below the source width. It retains a modern format only when its full-size variant saves bytes, so each responsive set includes a full-resolution candidate. Each published candidate must be smaller than its source. Quality ranges from 50 through 95 and applies to JPEG, WebP, and AVIF output.
- Animated GIF and APNG, unsupported formats, mismatched extensions, symbolic links within the scanned or generated directories, and hidden paths are ignored. JPEGs with nonstandard EXIF orientation, CMYK, or ICC profiles and PNGs with EXIF, ICC profiles, or 16-bit channels are skipped to preserve image appearance. Limits are 16 MiB per file, 8,192 pixels on either side, and 12 megapixels. The batch also checks available PHP memory before decoding.
- Storefront lookup accepts matching Magento media URLs and root-relative media paths. It checks the source metadata and confirms generated files exist before returning their URLs. Media URLs with query strings are left to their originating image service. Once a product cache image exists, it is processed like any other eligible file.

## Storage and monitoring

Generated images live under `pub/media/kramkit-pagespeed/`. Files have content-derived names and each completed asset is published atomically in that tree. Use a media filesystem that supports hard links within this directory. Keep source media, generated media, and `var/kramkit-pagespeed/media/` consistent on application nodes that share a media origin. CDN-backed stores must serve the generated directory through their media origin. Configure the server to send `image/avif` and `image/webp` for the corresponding extensions. The PHP storefront process needs read access to the private index and the CLI/cron account needs write access to the generated directory and state. Use the same application account for manual batches and cron, or grant both accounts the necessary permissions.

The status is scoped to the store view and shows the most recently saved batch for its current settings. `Processed` counts eligible files considered for encoding. `Converted` counts sources with at least one usable variant. `Generated` counts new files. `Saved bytes` sums each new file's byte reduction relative to the source and represents potential savings across encoded candidates rather than per-page transfer savings. `Complete` marks the end of one pass. Each batch bounds candidate count, scan steps, and the time budget between scan steps. One already-started encode may extend beyond the time budget. Subsequent passes account for directory additions and removals. One writer lock coordinates batches that share the same private state directory.

## Reclaim stale variants

Clear or expire HTML caches that may refer to retired variants before cleanup. Use **Preview cleanup** in the image library or run:

```bash
bin/magento kramkit:speed:media --cleanup --dry-run --limit=100
```

Use **Remove eligible stale variants** or omit `--dry-run` to apply cleanup. A cleanup pass records the first time a managed asset is found stale. Later passes can remove its derivatives after at least seven days if none of the store views can still use that asset. Source files, current derivatives, and legacy derivatives without ownership records are preserved. Cleanup uses the media writer lock. Dry runs leave ownership records and the cleanup scan position alone. Each run inspects up to 100 asset records and a live run advances the scan.

## External media origins

A CDN can serve generated images from the same **local** media origin used by Magento. Keep the originals, generated files, and private index accessible to the application. For a CDN with an S3 origin, publish selected generated objects with the optional S3 tool. Generation still requires local sources and index files. Magento's native `remote-storage:sync` can copy local media to its configured remote backend during an existing Magento migration workflow. The optimizer's preparation and cleanup run on the local copy and leave remote copies to the origin's own lifecycle.
