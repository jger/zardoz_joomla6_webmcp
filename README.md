# Zardoz WebMCP — WebMCP annotations for Joomla 6

A Joomla system plugin that exposes your site to browser AI agents through the
[WebMCP](https://developer.chrome.com/docs/ai/webmcp) standard, using **both**
WebMCP APIs:

- **Declarative** — adds `toolname`, `tooldescription`, `toolparamdescription`
  and (optionally) `toolautosubmit` to forms you choose, turning them into tools
  whose parameters are the form's own fields.
- **Imperative** — registers read-only discovery tools with
  `document.modelContext.registerTool()`, backed by a com_ajax endpoint.

Everything is a plugin parameter, and the configuration screen doubles as the
documentation: each field carries inline help explaining what it does and what
it costs you.

## Tools

| Tool | API | What an agent gets |
|---|---|---|
| `search_site` | imperative | Titles, URLs and excerpts matching a query. Uses the Smart Search index when available, otherwise searches articles directly. |
| `list_articles` | imperative | Published articles, optionally by category, sorted by date/title/hits. |
| `list_categories` | imperative | Content categories with URLs and article counts. |
| `navigate_to` | imperative | Opens a page. Same-origin URLs only. |
| `get_page_context` | imperative | Title, URL, meta description, headings and available form tools for the current page. |
| `send_contact_message` | declarative | The com_contact form, filled on screen. No autosubmit by default. |
| `fill_login_form` | declarative | The login form. **Disabled by default**; autosubmit is force-disabled. |
| *(custom)* | declarative | Any other form, via admin-configured CSS selector and field descriptions. |

## Requirements

- Joomla **6.0+**, PHP **8.2+**
- HTTPS (WebMCP is secure-context only)
- The site must **not** send `Origin-Agent-Cluster: ?0` — that disables WebMCP
- Chrome 149+ with an [origin trial token](https://developer.chrome.com/origintrials/#/register_trial/4163014905550602241),
  or `chrome://flags/#enable-webmcp-testing` for local development

The plugin's **About & requirements** tab checks all of these live and shows
pass/warn/fail badges.

## Install

```bash
./build.sh          # produces dist/plg_system_zardozwebmcp-1.0.0.zip
```

Install the zip through **System → Install → Extensions**, then enable
**System - Zardoz WebMCP** and open its settings.

## Configuration tabs

1. **About & requirements** — what WebMCP is, how each API is used, what leaves
   your site (nothing), and a live requirement check.
2. **General** — master switch, origin trial token, injection method
   (browser-side / server-side / both), menu assignment, debug logging.
3. **Discovery tools** — per tool: enable, name, description, limits, ordering,
   search backend.
4. **Form tools** — per form: enable, CSS selector, name, description,
   autosubmit; plus repeatable custom form mappings with per-field descriptions.
5. **Security & limits** — rate limit, guests-only mode, untrusted-content hint,
   HTML stripping, excerpt length.

## Testing

```bash
make test              # assertions vs recorded fixtures, no docker needed
make test-integration  # installs the plugin on a real Joomla site in docker
```

The integration test builds the zip, installs it on a throwaway Joomla site,
seeds a page containing a contact-shaped form, and asserts the annotations
appear with the plugin on and vanish with it off. See
[`tests/integration/README.md`](tests/integration/README.md).

Manual check of the parts that need a real browser:

1. Enable `chrome://flags/#enable-webmcp-testing` and restart Chrome.
2. Install the [Model Context Tool Inspector](https://chromewebstore.google.com/detail/model-context-tool-inspec/gbpdfapgefenggkahomfgkhfehlcenpd)
   extension.
3. Turn on **Debug logging** in the plugin, load a site page, and check the
   console for `[WebMCP] Registered tool "..."` lines.
4. In the inspector, list the tools, call them manually, and check the returned
   JSON Schema and results.

## Security notes

- Every query is filtered by the **current session's** view access levels,
  publish state, publish dates and language. No elevated access path exists.
- Tool descriptions are administrator-authored only — visitor-submitted content
  is never placed where an agent reads it as instructions.
- Results carry `untrustedContentHint`, and excerpts are stripped to plain text.
- `navigate_to` refuses anything that is not same-origin `http(s)`.
- The AJAX endpoints are rate limited per session (default 60/min).

## Layout

```
plg_system_zardozwebmcp/
├── zardozwebmcp.xml              manifest + full parameter definition
├── script.php                    install checks + post-install message
├── services/provider.php         DI service provider
├── src/
│   ├── Extension/ZardozWebmcp.php    event subscriber, AJAX router, rate limit
│   ├── Helper/ToolConfigHelper.php   params → client config; server-side annotation
│   ├── Helper/ContentHelper.php      ACL-filtered content queries
│   └── Field/WebmcpstatusField.php   live requirement check field
├── media/
│   ├── joomla.asset.json
│   ├── css/webmcp.css            :tool-form-active / :tool-submit-active styling
│   └── js/{webmcp,declarative,imperative,util}.js
└── language/en-GB/*.ini
```

## Caveat

WebMCP is an active origin trial and the API surface still moves —
`navigator.modelContext` was deprecated in favour of `document.modelContext` in
Chrome 150. All browser API access is isolated in `media/js/util.js`
(`getModelContext()`), which feature-detects both, so adapting to future changes
means editing one function.
