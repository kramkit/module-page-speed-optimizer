# KramKit Page Speed Optimizer delivery plan

## Objective

Let a merchant inspect a store view, try a reversible loading policy, publish smaller media and assets, and judge a release against a repeatable performance budget. Keep purchasing and account pages outside the optimizer. Never require an external service or store a copy of the page to inspect it.

## Work and acceptance

1. **Integration and boundaries.** Register a Magento module, store-view configuration, role permissions, console commands and an admin workspace. Start off. Verify installation, area-specific dependency injection and permissions.
2. **Rendering.** Use a byte-preserving HTML scanner on public page results before full-page cache storage. Tune priority by action, lazy loading, responsive pictures, connection hints, selected scripts, print CSS and deferred media. Check sensitive routes, existing attributes, comments, raw text, malformed markup, private data and repeat processing.
3. **Media library.** Prepare new and existing public images in bounded manual and scheduled batches. Publish only independent derivatives and keep source files intact. Test resizing, codecs, transparency, path boundaries, restart and fallback behavior.
4. **Static delivery.** Build explicitly selected CSS and JavaScript for individual page types. Require a reproducible manifest and retain the original tags when a deployment differs. Verify order and asset paths.
5. **Measurement.** Show before/after HTML diagnostics in an isolated preview. Import comparable Lighthouse reports for each device and path, display budget changes and expose a CI gate. Validate isolation, invalid inputs and regression handling.
6. **Operations.** Verify restricted cache warming, consent-aware measurements, visual comparison, script activation and the boundaries of optional external services.
7. **Recovery.** Verify managed scope inheritance, baseline identity, distinct measurements and stale-change protection.
8. **Release.** Check both local store themes, admin, console and page cache. Document evidence, limits, rollback and supported configuration. Verify the archive and English handbook.

## Further qualification

Test additional Magento and PHP versions, CDN invalidation, remote media backends, custom themes, slow devices and traffic from real storefronts before extending compatibility claims. Keep emerging optimizations behind explicit activation and require repeatable evidence for speed claims.
