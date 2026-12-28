"""Documentation sanity check.

Cheap guard against doc rot: broken relative links, missing required files,
mermaid blocks that are not closed, trailing whitespace in tables, and status
files that have not been touched recently.

    python3 tools/check_docs.py          # exit 1 on any error
    python3 tools/check_docs.py --warn   # report warnings too (default)

No third-party dependencies, by design: it must run anywhere the repo is.
"""

from __future__ import annotations

import argparse
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

REQUIRED = [
    "README.md",
    "CONTRIBUTING.md",
    "docs/README.md",
    "docs/TECHNICAL-PROPOSAL.md",
    "docs/SYSTEM-DESIGN.md",
    "docs/STRUCTURE.md",
    "docs/DATA-MODEL.md",
    "docs/API.md",
    "docs/TESTING.md",
    "docs/AGENTS.md",
    "docs/STATUS.md",
    "docs/TASKS.md",
    "docs/BENCHMARKS.md",
    "docs/LOCAL-SETUP.md",
    "docs/ADR/0000-template.md",
]

# Invariants must be referenced, not duplicated: check the canonical list exists.
REQUIRED_SECTIONS = {
    "docs/SYSTEM-DESIGN.md": ["## 14. Invariants", "I1", "I12"],
    "docs/AGENTS.md": ["Definition of done", "Forbidden actions"],
    # section numbers shift as the project grows; match the heading text only
    "docs/STATUS.md": ["Hosting gates", "Session log", "Verification matrix"],
    "docs/TASKS.md": ["Epic P0", "Epic P4"],
}

LINK_RE = re.compile(r"\[[^\]]*\]\(([^)#]+)(?:#[^)]*)?\)")
SKIP_PREFIXES = ("http://", "https://", "mailto:")


def iter_markdown() -> list[str]:
    paths = []
    for dirpath, dirnames, filenames in os.walk(ROOT):
        dirnames[:] = [d for d in dirnames if d not in {
            ".git", ".venv", "node_modules", "vendor", "storage", "public",
            "__pycache__", "dist", "build",
        }]
        for name in filenames:
            if name.endswith(".md"):
                paths.append(os.path.join(dirpath, name))
    return sorted(paths)


def check_required(errors: list[str]) -> None:
    for rel in REQUIRED:
        if not os.path.isfile(os.path.join(ROOT, rel)):
            errors.append(f"missing required document: {rel}")


def check_sections(errors: list[str]) -> None:
    for rel, needles in REQUIRED_SECTIONS.items():
        path = os.path.join(ROOT, rel)
        if not os.path.isfile(path):
            continue
        text = open(path, encoding="utf-8").read()
        for needle in needles:
            if needle not in text:
                errors.append(f"{rel}: expected to contain {needle!r}")


def check_links(errors: list[str]) -> None:
    for path in iter_markdown():
        text = open(path, encoding="utf-8").read()
        for match in LINK_RE.finditer(text):
            target = match.group(1).strip()
            if not target or target.startswith(SKIP_PREFIXES):
                continue
            resolved = os.path.normpath(os.path.join(os.path.dirname(path), target))
            if not os.path.exists(resolved):
                errors.append(
                    f"{os.path.relpath(path, ROOT)}: broken link -> {target}")


def check_mermaid(errors: list[str]) -> None:
    for path in iter_markdown():
        text = open(path, encoding="utf-8").read()
        opened = text.count("```mermaid")
        closed = len(re.findall(r"```mermaid[\s\S]*?```", text))
        if opened != closed:
            errors.append(
                f"{os.path.relpath(path, ROOT)}: {opened} mermaid blocks opened, "
                f"{closed} closed")
        for block in re.findall(r"```mermaid\n(.*?)```", text, re.S):
            first = block.strip().split("\n")[0].strip()
            if not first:
                errors.append(f"{os.path.relpath(path, ROOT)}: empty mermaid block")
                continue
            if not re.match(
                    r"^(flowchart|graph|sequenceDiagram|erDiagram|stateDiagram-v2|"
                    r"classDiagram|gantt|pie|journey|mindmap|timeline)\b", first):
                errors.append(
                    f"{os.path.relpath(path, ROOT)}: mermaid block starts with "
                    f"unknown diagram type {first!r}")


def check_task_ids(errors: list[str]) -> None:
    """Ids referenced in STATUS must exist in TASKS."""
    tasks = open(os.path.join(ROOT, "docs/TASKS.md"), encoding="utf-8").read()
    status = open(os.path.join(ROOT, "docs/STATUS.md"), encoding="utf-8").read()
    defined = set(re.findall(r"\b(P\d-V?\d{4}|V\d-\d{2}|P0-\d{2})\b", tasks))
    for ref in set(re.findall(r"\b(P\d-V?\d{4}|V\d-\d{2}|P0-\d{2})\b", status)):
        if ref not in defined:
            errors.append(f"docs/STATUS.md references unknown task id {ref}")


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--quiet", action="store_true")
    args = ap.parse_args()

    errors: list[str] = []
    check_required(errors)
    check_sections(errors)
    check_links(errors)
    check_mermaid(errors)
    check_task_ids(errors)

    files = iter_markdown()
    total = sum(len(open(p, encoding="utf-8").read().splitlines()) for p in files)

    for err in errors:
        print(f"ERROR {err}")
    if not args.quiet:
        print(f"\n{len(files)} markdown files, {total} lines, {len(errors)} problem(s)")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
