# Capture a storefront comparison

The optional tools are in the `dev/` directory of the KramKit source repository. If your distribution omits this directory, copy it from the same revision into the module directory before running the commands below.

The optional KramKit capture command compares two saved HTML responses for the same public storefront route. Use an authorized staging store with synthetic data. Save the original HTML response and the response from your candidate configuration as UTF-8 files, using the same store view, theme, locale, and route. Keep the matching static deployment accessible while you run the comparison.

## Set up the capture tool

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

## Review the artifacts

- **report.json** contains the version 1 comparison. Use this file with the two screenshots in Speed Lab.
- **before.png** and **after.png** show the first viewport. Compare layout, fonts, and imagery before using the timing figures.
- **critical.css** contains an optional CSS candidate from the after snapshot for theme review. Keep it alongside the capture while you inspect it.

Check that the captures show the intended staging page. The command serves only the saved HTML for the initial document. Each snapshot runs in a fresh browser context with service workers blocked, no saved cookies, and no interactions. Asset requests use credential-free GETs for recognized files under same-origin Magento static and media paths. Requests carrying queries, redirects, separate static domains, API calls, and subsequent navigation are blocked. Assets also need to return a supported MIME type and fit within the capture limits of 256 requests, 8 MiB per asset, and 32 MiB per snapshot. Live runtime changes remain outside the command's scope.

The report strips queries and fragments from URLs. Use public staging paths free of customer identifiers, and keep the HTML, screenshots, and reports inside a private workspace. Screenshots can contain any data rendered by the snapshot.

## Interpret the measurements

LCP and long-task measurements use Chromium's local replay on the selected viewport. The observation window runs for three seconds after DOM content loads. The report lists the observed LCP element by structural selector and identifies the longest observed resource phase when its timing is available. The comparison's blocking value is the sum of long-task time above 50 ms during the observation. Each CSS or JavaScript resource's blocking value is the resource duration when the browser classifies it as render-blocking. Concurrent resource durations can overlap.

The table reports decoded CSS and JavaScript response sizes and estimated unused bytes from Chromium coverage. A blank coverage value means coverage was unavailable. Magento module attribution comes from deployed paths such as `frontend/Example/theme/en_US/Magento_Catalog/`. The report also includes same-origin initiators, a module summary, and the ten highest-ranked CSS or JavaScript resources based on blocking duration and unused bytes. Theme and shared assets appear under **Unattributed** when their deployed paths lack a module name.

Use the report to form hypotheses under a consistent replay setup. Local timing depends on the workstation, the staging connection, and which resources load within the window. This replay uses a local HTML response, a synthetic browser policy, and a restricted asset set. Recheck changes against real staging response headers, layout variants, and production asset routing before release. Coverage is specific to the captured state. Keep interactive, responsive, and later-loaded code available for the states that require it.

## Review the CSS candidate

The command copies complete top-level rules from deployed theme CSS when Chromium reports the rule used and a matching element intersects the first viewport. It preserves stylesheet and rule order among the copied rules. It skips grouped and nested rules, disabled stylesheets, ambiguous repeated stylesheets, stylesheets with import, charset, namespace or source-map directives, and declarations with URL-related syntax. The candidate is limited to 16 KiB and may contain only a comment when there are no eligible rules.

Review the candidate in your theme's existing cascade and preserve required licensing notices. Test responsive states, CSP, and the complete unmodified stylesheets before changing delivery. For a reviewed page supplement, copy the candidate to the matching theme file such as `web/css/kramkit/product.css` and deploy through the native critical CSS workflow. Asset bundles have a separate publishing workflow.
