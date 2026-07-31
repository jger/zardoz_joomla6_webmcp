# Plan: `plg_system_zardozwebmcp` — WebMCP annotations for Joomla 6

Status: **implemented** — see `plg_system_zardozwebmcp/` and `README.md`. Target: Joomla 6, PHP 8.2+, Chrome 149+ (WebMCP origin trial / `chrome://flags/#enable-webmcp-testing`).

## Deviations from this plan during implementation

- **Imperative API surface confirmed**: it is `document.modelContext.registerTool()`
  (`navigator.modelContext` was deprecated in Chrome 150). Both are feature-detected
  in `media/js/util.js` → `getModelContext()`.
- **Config lives in the manifest**, not `forms/config.xml` — Joomla loads plugin
  parameters from the `<config>` element of the manifest XML.
- **`get_page_context` added** as a sixth tool: cheap, client-side, and it stops an
  agent guessing which page it is on.
- **Server-side annotation upgraded** from a `<form>`-tag regex to a form-block regex,
  so `toolparamdescription` is written on the fields too, scoped to their own form.
- **Custom form field** is `WebmcpstatusField` (`type="webmcpstatus"`), resolved via
  `addfieldprefix` on the manifest `<fields>` element.

## 1. Goal

A system plugin that makes a Joomla site legible to browser agents by exposing WebMCP tools, using both APIs:

- **Declarative**: annotate rendered site forms with `toolname` / `tooldescription` / `toolparamdescription` (+ optional `toolautosubmit`).
- **Imperative**: register JS tools for non-form actions (search, content discovery, navigation).

Scope priority = "SEO for agents": the tools that most help an agent discover and use the site's content, in this order:

1. `search_site` — imperative tool wrapping com_finder/com_search (highest discoverability value).
2. `list_categories` / `list_articles` — imperative, reads sitemap-like structure via a JSON endpoint.
3. `navigate_to` — imperative, resolves a menu item / article alias to a URL and navigates.
4. Contact form annotation — declarative (com_contact), the classic conversion form.
5. Login form annotation — declarative, low priority, opt-in (sensitive; never `toolautosubmit`).
6. Generic third-party form annotation via admin-configured selector→tool mappings (stretch goal, v1.1).

## 2. Architecture

### Why a *system* plugin
Needs to run on every site page, late enough to inject assets and (optionally) rewrite output HTML. No component needed in v1 except a lightweight JSON API for the discovery tools.

### Two delivery mechanisms, both client-side-first

**A. Declarative annotations — client-side attribute injection (preferred over server-side HTML rewriting).**
The plugin ships a small JS module plus a JSON config (selector → tool metadata). On DOMContentLoaded it finds matching forms and sets the WebMCP attributes. Rationale: rewriting the response body in `onAfterRender` with regex/DOM parsing is brittle across templates and caches; setting attributes in JS is idempotent, template-agnostic, and per the spec registers the tool the moment attributes exist. Server-side rewriting stays as a documented fallback option if agents are found to snapshot the DOM before JS runs.

**B. Imperative tools — JS module registering tools with the browser agent API** (`window.agent`/`navigator.modelContext` per the current explainer — verify exact surface against the shipped origin-trial API at build time; it is still in flux). Each tool's `execute` calls a site JSON endpoint (see §4) or performs navigation.

### File layout (J6 conventions)

```
plg_system_zardozwebmcp/
├── zardozwebmcp.xml                  # manifest, J6 min version, updateserver
├── services/provider.php             # DI service provider
├── src/Extension/ZardozWebmcp.php    # SubscriberInterface
├── src/Helper/ToolConfigHelper.php   # builds tool config JSON from params + site state
├── forms/config.xml                  # plugin params (see §5)
├── media/                            # registered via joomla.asset.json
│   ├── joomla.asset.json
│   ├── js/webmcp-declarative.js      # attribute injector
│   ├── js/webmcp-imperative.js       # tool registration + execute handlers
│   └── js/webmcp-events.js           # toolactivated/toolcancel listeners, focus CSS hooks
└── language/en-GB/…
```

### Event subscriptions

- `onBeforeCompileHead` (site app only): push assets via WebAssetManager; inline the tool-config JSON as `type="application/json"` script or `ScriptOptions` (`Joomla.getOptions('zardozwebmcp')`).
- `onAfterInitialise` or `onAfterRoute`: guard clauses — site client only, HTML docs only, plugin enabled per-menu-item assignment.
- (Optional, param-gated) `onAfterRender`: server-side annotation fallback.

### HTTP prerequisites the plugin must ensure/warn about

- WebMCP requires **origin isolation**: must NOT send `Origin-Agent-Cluster: ?0`; document/warn in a post-install message and a dashboard check.
- `tools` Permissions-Policy defaults to `self` — fine; only relevant if site embeds itself in iframes.

## 3. Tool inventory (v1)

| Tool | API | Backing | Notes |
|---|---|---|---|
| `search_site` | imperative | GET com_finder/com_ajax JSON | params: `query`, `limit`; returns titles+URLs+snippets |
| `list_categories` | imperative | com_ajax plugin endpoint | published, access-filtered categories |
| `list_articles` | imperative | com_ajax plugin endpoint | params: `category`, `limit`, `order`; respects ACL + state |
| `navigate_to` | imperative | client-side `location.assign` | param: URL from a prior discovery result; same-origin only |
| `submit_contact_form` | declarative | com_contact form annotation | no autosubmit by default; user clicks Submit |
| `login` (opt-in, off by default) | declarative | com_users login form | never autosubmit; description warns agent to ask user |

Discovery endpoints run through **com_ajax** (`?option=com_ajax&plugin=zardozwebmcp&format=json`) handled by the same plugin — no separate component. All queries use core models where possible and always apply access levels of the *current session* (agent acts as the logged-in-or-guest user; no privilege escalation).

## 4. Imperative execute flow

1. Agent calls `search_site({query})`.
2. JS handler fetches the com_ajax endpoint with the site's CSRF token (`Joomla.getOptions('csrf.token')`) for any state-changing call; GETs for reads.
3. Response normalized to a compact JSON shape (title, url, excerpt) and returned to the agent as tool output.
4. Errors returned as structured messages (`{error: "..."}`), never thrown raw.

Declarative flow: annotated forms use `submit` listener + `e.agentInvoked` + `e.respondWith()` to return a structured result ("Message sent", validation errors) instead of a bare navigation.

## 5. Admin configuration (plugin params)

Principle: **every behavior is a parameter — no hard-coded defaults the admin can't override** — and **the config screen doubles as the documentation**. Every field gets a `description` language string (rendered as inline help below the field, J6 style) explaining what the feature does, when to use it, and its security implication. No feature exists that isn't visible and explained in the config.

Layout: `forms/config.xml` organized into tabbed fieldsets:

**Tab 1 — About** (`type="note"` fields only, no inputs)
- What WebMCP is (one paragraph, link to Chrome docs + explainer).
- How this plugin uses the declarative vs imperative API, with one concrete example each.
- Requirements checklist rendered as notes: Chrome 149+/flag, origin-trial token, origin isolation, HTTPS. A custom form field (`src/Field/StatusField.php`) performs live checks (e.g. detects `Origin-Agent-Cluster: ?0` header, missing trial token) and shows pass/fail badges.

**Tab 2 — General**
- Enable on site frontend (yes/no; desc: master switch).
- Origin trial token (textarea; desc: why it's needed in production, link to registration; empty = rely on Chrome flag, dev only).
- Menu-item assignment: include/exclude multiselect (desc: limit tool exposure to specific pages).
- Injection method: client-side JS (default) vs server-side `onAfterRender` (desc: trade-offs — caching, template compatibility, agent snapshot timing).
- Debug mode (desc: logs registration and `toolactivated`/`toolcancel` to console; never enable in production).

**Tab 3 — Discovery tools** (imperative; one collapsible group per tool)
Per tool (`search_site`, `list_articles`, `list_categories`, `navigate_to`):
- Enable (yes/no; desc: what the tool lets an agent do, with an example agent prompt it would serve).
- Tool name (text, validated `[a-zA-Z0-9_]+`; desc: identifier the agent sees).
- Tool description (textarea, language-string default; desc: "this is your meta description for agents — write it for an LLM, state what the tool returns and when to use it").
- Result limit / default ordering where applicable.
- Search backend selector for `search_site` (Smart Search / com_content fallback / auto).

**Tab 4 — Form tools** (declarative)
Per core form (contact, login):
- Enable (login default **off**; desc explains sensitivity).
- Tool name + description (editable, as above).
- Autosubmit (default off; desc: explains `toolautosubmit`, warns it triggers real submission + navigation without a user click).
- Per-field parameter descriptions (subform; desc: maps to `toolparamdescription`, improves agent fill accuracy).

Custom form mappings (v1.1, same tab): repeatable subform — CSS selector, toolname, tooldescription, autosubmit, field→description rows. Desc: how to annotate any third-party extension's form without touching its code.

**Tab 5 — Security & limits**
- Rate limit per session for com_ajax endpoints (int, default e.g. 60/min; desc: prevents agent runaway loops).
- Respect ACL note (non-editable note field: tools always run as the current session's user — stated so admins know there's no escalation).
- Allowed navigation scope for `navigate_to` (same-origin enforced; note field explaining why).

Implementation notes:
- All defaults live in `config.xml` so a fresh install works with zero configuration (sane defaults, sensitive things off).
- Post-install message summarizes the About-tab checklist and links to the plugin config.
- Language files carry every label + description string (`_DESC` suffix), keeping the explanatory text translatable.

## 6. Security posture

- Read-only tools by default; the only write path is form submission the user sees on screen.
- No autosubmit on anything sensitive; login tool disabled by default.
- All endpoint output filtered by Joomla ACL/published-state; CSRF on any POST.
- Follow Chrome's WebMCP tool-security guidance (prompt-injection: never echo untrusted article content into tool *descriptions*; keep descriptions static/admin-authored).
- Rate-limit the com_ajax endpoints lightly (simple per-session counter) to avoid agent runaway loops.

## 7. Build phases

1. **Scaffold** — manifest, provider, empty subscriber, media assets, installable zip. Verify install on J6.
2. **Declarative core** — config JSON emission + attribute injector; annotate com_contact. Verify with Model Context Tool Inspector extension.
3. **Imperative core** — `search_site` + com_ajax endpoint; then `list_categories`/`list_articles`/`navigate_to`.
4. **Submission UX** — `agentInvoked`/`respondWith`, `toolactivated`/`toolcancel` handling, `:tool-form-active` styling.
5. **Admin params + language files.**
6. **Hardening & QA** — see §8. Then tag v1.0.

## 8. Testing

- Chrome 149+ with `#enable-webmcp-testing`; Model Context Tool Inspector extension to list/call tools, validate generated JSON Schema, and run natural-language prompts.
- Matrix: cassiopeia + one third-party template; guest vs logged-in; SEF URLs on/off; page cache on (confirm JS injection survives caching — a reason for the client-side approach).
- Negative tests: WebMCP-less browsers (script must no-op silently), `Origin-Agent-Cluster: ?0` present (warn in debug).

## 9. Risks / open questions

- **API instability**: WebMCP is an origin trial; imperative API surface may change between Chrome versions. Isolate all browser-API touchpoints in one JS module; feature-detect, never assume.
- **Origin trial token**: production sites need to register for the origin trial per-origin — plugin should provide a param to inject the trial `<meta>` token; document this.
- **Agent snapshot timing**: if agents read tools before our JS annotates forms, we flip to the `onAfterRender` server-side fallback for declarative tools.
- **com_finder availability**: if Smart Search is disabled, `search_site` should degrade to com_content search or unregister itself.
