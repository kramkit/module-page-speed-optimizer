# Build storefront CSS and JavaScript

The asset builder publishes approved files for a specific store view and Magento full action name. A single input can be minified, and an ordered group can be combined with or without minification. Magento's installed CSSmin and JShrink adapters perform deploy-time minification.

## Prepare a plan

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

## Publish and verify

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
