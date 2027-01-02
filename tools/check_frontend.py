#!/usr/bin/env python3
"""Front-end consistency checks that do not need a browser.

The agent cannot render the interface, so the cheapest real check is textual:

1. every class name used in a `.tsx` file exists in the stylesheet (a typo like
   `banner--warn` silently renders an unstyled block),
2. the stylesheet has balanced braces and no duplicated selector blocks,
3. no CSS custom property is used without being declared,
4. design tokens that are declared but unused are reported as information.

Known blind spot: a class name computed at runtime (for example
`remainderClass()` in `PlanPreview.tsx`, which returns `plan__seg--offcut` or
`plan__seg--scrap`) cannot be seen here, so such names show up as "not
referenced in TSX". Keep those two lists in sync by hand.

Exit code 1 on any problem, so it can join `scripts/test.ps1`.

    python3 tools/check_frontend.py
    python3 tools/check_frontend.py --verbose
"""

from __future__ import annotations

import argparse
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
RESOURCES = ROOT / "resources"
CSS_DIR = RESOURCES / "styles"
CSS_FILES = sorted(CSS_DIR.glob("*.css"))

# The two forms this codebase uses: a plain attribute and a template literal.
CLASS_STATIC = re.compile(r'className="([^"]*)"')
CLASS_TEMPLATE = re.compile(r"className=\{`([^`]*)`\}")
# Inside a template literal: `${cond ? '' : ' some-class'}` — the quoted strings
# are class fragments, the surrounding expression is not.
TEMPLATE_EXPR = re.compile(r"\$\{[^}]*\}")
QUOTED = re.compile(r"'([^']*)'|\"([^\"]*)\"")
# `healthTone(data) === 'ok'` compares against a class name; it does not apply
# one. A fragment is only a class when it is not the right-hand side of an
# operator.
COMPARISON_TAIL = re.compile(r"[=!<>]\s*$")
CUSTOM_PROP_DECL = re.compile(r"(--[a-z0-9-]+)\s*:")
CUSTOM_PROP_USE = re.compile(r"var\((--[a-z0-9-]+)")


def read_css() -> str:
    return "\n".join(path.read_text(encoding="utf-8") for path in CSS_FILES)


def strip_comments(css: str) -> str:
    return re.sub(r"/\*.*?\*/", "", css, flags=re.S)


def defined_classes(css: str) -> set[str]:
    """Class selectors in rule position (before a `{`, not after a `:`)."""
    without_comments = strip_comments(css)
    found: set[str] = set()
    for match in re.finditer(r"([^{}]+)\{", without_comments):
        selector = match.group(1)
        # Skip at-rule preludes like `@media (max-width: 620px)`.
        if selector.strip().startswith("@"):
            continue
        for name in re.finditer(r"\.([A-Za-z_][A-Za-z0-9_-]*)", selector):
            found.add(name.group(1))
    return found


def brace_balance(css: str) -> int:
    without_comments = strip_comments(css)
    without_strings = re.sub(r'"[^"\n]*"|\'[^\'\n]*\'', "", without_comments)
    return without_strings.count("{") - without_strings.count("}")


def duplicate_blocks(css: str) -> list[str]:
    """Duplicate *top-level* selectors.

    Responsive overrides inside `@media` repeat a selector on purpose, so only
    depth-1 duplicates are a mistake.
    """
    without_comments = strip_comments(css)
    seen: dict[str, int] = {}
    duplicates: list[str] = []
    buffer = ""
    depth = 0
    for char in without_comments:
        if char == "{":
            if depth == 0:
                selector = " ".join(buffer.split())
                buffer = ""
                if selector and not selector.startswith("@"):
                    if selector in seen:
                        duplicates.append(selector)
                    seen[selector] = seen.get(selector, 0) + 1
            depth += 1
        elif char == "}":
            depth = max(0, depth - 1)
            if depth == 0:
                buffer = ""
        elif depth == 0:
            buffer += char
    return duplicates


def used_classes() -> dict[str, list[str]]:
    """Map class name -> files that use it."""
    used: dict[str, list[str]] = {}
    for tsx in sorted(RESOURCES.rglob("*.tsx")):
        source = tsx.read_text(encoding="utf-8")
        try:
            relative = str(tsx.relative_to(ROOT))
        except ValueError:  # tests point RESOURCES somewhere else
            relative = str(tsx)
        candidates: list[str] = []

        for match in CLASS_STATIC.finditer(source):
            candidates.extend(match.group(1).split())

        for match in CLASS_TEMPLATE.finditer(source):
            body = match.group(1)
            # Quoted class fragments inside `${...}` first (they are classes),
            # then the static text with the expressions removed.
            for expr in TEMPLATE_EXPR.findall(body):
                for quoted in QUOTED.finditer(expr):
                    if COMPARISON_TAIL.search(expr[: quoted.start()]):
                        continue
                    candidates.extend((quoted.group(1) or quoted.group(2) or "").split())
            candidates.extend(TEMPLATE_EXPR.sub(" ", body).split())

        for name in candidates:
            if not re.fullmatch(r"[a-z][a-z0-9_-]*", name):
                continue
            used.setdefault(name, []).append(relative)
    return used


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--verbose", action="store_true", help="list unused CSS classes too")
    args = parser.parse_args()

    if not (CSS_DIR / "app.css").is_file() or not CSS_FILES:
        print(f"FAIL  {CSS_DIR.relative_to(ROOT)} is missing app.css or any stylesheets")
        return 1

    css = read_css()
    problems: list[str] = []
    notes: list[str] = []

    balance = brace_balance(css)
    if balance != 0:
        problems.append(f"stylesheet braces are unbalanced by {balance:+d}")

    duplicates = duplicate_blocks(css)
    if duplicates:
        for selector in sorted(set(duplicates)):
            problems.append(f"selector defined twice: {selector}")

    defined = defined_classes(css)
    used = used_classes()

    missing = sorted(name for name in used if name not in defined)
    for name in missing:
        problems.append(f"class used but not styled: .{name}  ({', '.join(sorted(set(used[name])))})")

    declared_props = set(CUSTOM_PROP_DECL.findall(css))
    used_props = set(CUSTOM_PROP_USE.findall(css))
    for prop in sorted(used_props - declared_props):
        problems.append(f"custom property used but never declared: {prop}")

    unused = sorted(name for name in defined if name not in used)
    if unused:
        notes.append(f"{len(unused)} styled class(es) not referenced in TSX: " + ", ".join("." + n for n in unused))

    print(f"stylesheet: {len(defined)} class selectors, {len(declared_props)} tokens, {len(used)} classes used in TSX")

    if args.verbose:
        for note in notes:
            print("  info  " + note)

    for problem in problems:
        print("  FAIL  " + problem)

    print()
    if problems:
        print(f"{len(problems)} front-end problem(s).")
        return 1

    print("0 problem(s).")
    return 0


if __name__ == "__main__":
    sys.exit(main())
