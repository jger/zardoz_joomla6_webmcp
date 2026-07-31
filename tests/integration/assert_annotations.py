#!/usr/bin/env python3
"""Assert that a Joomla page carries the expected WebMCP annotations.

Reads two captures of the same page - one with the plugin enabled, one with it
disabled - and checks that the declarative attributes appear only in the first.

    ./assert_annotations.py --enabled enabled.html --disabled disabled.html

Exits 0 when every check passes, 1 otherwise. Standard library only, so it runs
anywhere Python 3 is available without an install step.
"""

from __future__ import annotations

import argparse
import sys
from html.parser import HTMLParser

# The form the fixture page contains, and the fields the plugin ships default
# descriptions for.
TOOL_FORM_ID = "contact-form"
OTHER_FORM_ID = "unrelated-form"
EXPECTED_TOOL_NAME = "send_contact_message"
ANNOTATED_FIELDS = [
    "jform[contact_name]",
    "jform[contact_email]",
    "jform[contact_subject]",
    "jform[contact_message]",
]

FIELD_TAGS = {"input", "select", "textarea"}


class Form:
    """One <form> element and the fields inside it."""

    def __init__(self, attrs: dict[str, str | None]) -> None:
        self.attrs = attrs
        self.fields: list[dict[str, str | None]] = []

    @property
    def id(self) -> str:
        return self.attrs.get("id") or ""

    def field(self, name: str) -> dict[str, str | None] | None:
        for field in self.fields:
            if field.get("name") == name:
                return field
        return None


class FormCollector(HTMLParser):
    """Collects every form on the page together with its fields."""

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.forms: list[Form] = []
        self._current: Form | None = None

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        bag = dict(attrs)

        if tag == "form":
            self._current = Form(bag)
            self.forms.append(self._current)
        elif tag in FIELD_TAGS and self._current is not None:
            self._current.fields.append(bag)

    def handle_startendtag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        self.handle_starttag(tag, attrs)

    def handle_endtag(self, tag: str) -> None:
        if tag == "form":
            self._current = None

    def by_id(self, form_id: str) -> Form | None:
        for form in self.forms:
            if form.id == form_id:
                return form
        return None


class Checks:
    """Collects results so every failure is reported, not just the first."""

    def __init__(self) -> None:
        self.failures = 0

    def ok(self, condition: bool, description: str, detail: str = "") -> None:
        if condition:
            print(f"  PASS  {description}")
        else:
            self.failures += 1
            print(f"  FAIL  {description}")
            if detail:
                print(f"        {detail}")


def parse(path: str) -> FormCollector:
    with open(path, encoding="utf-8", errors="replace") as handle:
        collector = FormCollector()
        collector.feed(handle.read())
        return collector


def check_enabled(path: str, checks: Checks) -> None:
    print(f"\nPlugin enabled ({path})")
    page = parse(path)

    form = page.by_id(TOOL_FORM_ID)

    checks.ok(
        form is not None,
        f"the fixture form #{TOOL_FORM_ID} is on the page",
        f"forms found: {[f.id for f in page.forms] or 'none'}",
    )

    if form is None:
        return

    checks.ok(
        form.attrs.get("toolname") == EXPECTED_TOOL_NAME,
        f'form carries toolname="{EXPECTED_TOOL_NAME}"',
        f"got: {form.attrs.get('toolname')!r}",
    )

    description = (form.attrs.get("tooldescription") or "").strip()
    checks.ok(
        len(description) > 20,
        "form carries a non-trivial tooldescription",
        f"got: {description!r}",
    )

    # The plugin must never submit a contact form on an agent's behalf unless
    # the administrator opted in, and the test config leaves that off.
    checks.ok(
        "toolautosubmit" not in form.attrs,
        "form is not marked toolautosubmit",
        "toolautosubmit was present with autosubmit disabled in the config",
    )

    for name in ANNOTATED_FIELDS:
        field = form.field(name)

        if field is None:
            checks.ok(False, f'field "{name}" is present', "field missing from the form")
            continue

        value = (field.get("toolparamdescription") or "").strip()
        checks.ok(
            len(value) > 0,
            f'field "{name}" carries a toolparamdescription',
            f"got: {value!r}",
        )

    other = page.by_id(OTHER_FORM_ID)
    checks.ok(other is not None, f"the control form #{OTHER_FORM_ID} is on the page")

    if other is not None:
        checks.ok(
            "toolname" not in other.attrs,
            "a form outside the selector is left alone",
            f"got toolname={other.attrs.get('toolname')!r}",
        )
        checks.ok(
            all("toolparamdescription" not in f for f in other.fields),
            "field descriptions do not leak into another form",
        )


def check_disabled(path: str, checks: Checks) -> None:
    print(f"\nPlugin disabled ({path})")
    page = parse(path)

    form = page.by_id(TOOL_FORM_ID)

    checks.ok(
        form is not None,
        f"the fixture form #{TOOL_FORM_ID} is still on the page",
        "the page did not render - the comparison would be meaningless",
    )

    if form is None:
        return

    checks.ok(
        "toolname" not in form.attrs and "tooldescription" not in form.attrs,
        "no tool attributes on the form",
        f"got: {  {k: v for k, v in form.attrs.items() if k.startswith('tool')} }",
    )
    checks.ok(
        all("toolparamdescription" not in f for f in form.fields),
        "no field descriptions anywhere",
    )


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--enabled", required=True, help="page captured with the plugin on")
    parser.add_argument("--disabled", required=True, help="page captured with the plugin off")
    args = parser.parse_args()

    checks = Checks()
    check_enabled(args.enabled, checks)
    check_disabled(args.disabled, checks)

    print()

    if checks.failures:
        print(f"FAILED: {checks.failures} check(s) did not pass")
        return 1

    print("OK: the site is annotated correctly")
    return 0


if __name__ == "__main__":
    sys.exit(main())
