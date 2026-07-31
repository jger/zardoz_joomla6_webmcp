# Integration test

Installs the plugin on a throwaway Joomla site and checks that the site's HTML
comes back annotated.

```bash
make test              # fast: assertions vs recorded fixtures, no docker
make test-integration  # full: real Joomla site in docker
```

## What it does

1. Builds the extension zip from source.
2. Starts Joomla + MySQL via `docker-compose.yml` (database in tmpfs, discarded
   afterwards).
3. Installs the zip through Joomla's own `Installer` API — the same code path as
   uploading it in the admin.
4. Seeds a fixture article whose body contains a form shaped exactly like the
   Joomla contact form, so the test exercises the selector and field
   descriptions the plugin **ships with**, not something invented for the test.
5. Fetches that page twice: once with the plugin enabled, once disabled.
6. Asserts the difference with `assert_annotations.py`.

## What it asserts

| Check | Why it matters |
|---|---|
| `toolname="send_contact_message"` on the form | the plugin ran and used the configured name |
| non-trivial `tooldescription` | the agent-facing description resolved from the language file rather than coming out empty |
| **no** `toolautosubmit` | with autosubmit off, an agent must never be able to submit the form |
| `toolparamdescription` on all four `jform[...]` fields | field-level descriptions are written, scoped to the right form |
| control form `#unrelated-form` untouched | the CSS selector actually restricts what gets annotated |
| every attribute gone when disabled | the plugin is the thing producing them |

## Why server-side injection

The test sets `injection_method=server`, so the attributes are in the HTML that
`curl` receives. The default client-side mode would need a real browser to
observe. That is a deliberate trade-off: this covers the plugin's own logic and
the full Joomla install/enable/render path without a headless browser in CI.

Client-side annotation and actual tool registration still need manual testing in
Chrome with `chrome://flags/#enable-webmcp-testing` and the Model Context Tool
Inspector — see the main README.

## Fixtures

`fixtures/disabled.html` is the page as Joomla renders it; `fixtures/enabled.html`
is the same page after the annotator has run. They let `make test` verify the
assertions in milliseconds, and — more importantly — CI checks that the
assertions **fail** on un-annotated HTML, so a test that silently passes on
everything gets caught.

If you change the shipped contact-form defaults, regenerate `enabled.html` by
running the full test with `--keep` and copying `artifacts/enabled.html` over it.

## Troubleshooting

- **The site never comes up.** The compose file pins `joomla:6-php8.3-apache`.
  If that tag does not exist yet, point at one that does:
  `JOOMLA_IMAGE=joomla:5-php8.3-apache ./run.sh`
- **Port already in use.** `JOOMLA_PORT=9000 ./run.sh`
- **Want to look around.** `./run.sh --keep` leaves the site running and prints
  the admin credentials.
