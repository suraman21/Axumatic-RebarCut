"""Tests for optimizer/health_probe.py — the JSON probe /api/health runs.

The probe is the only thing that proves the engine can actually start, so its
contract matters: one JSON object on stdout, exit 0 only when the LP solver is
usable, and never a traceback.
"""

from __future__ import annotations

import json
import unittest

from optimizer import health_probe


class ProbeContractTests(unittest.TestCase):
    def test_probe_returns_the_documented_keys(self) -> None:
        info = health_probe.probe()
        for key in ("ok", "python", "ortools", "solvers", "error"):
            self.assertIn(key, info)
        self.assertIsInstance(info["ok"], bool)
        self.assertIsInstance(info["solvers"], dict)
        # Lower-case keys: Health::parseProbe() looks them up by name.
        self.assertEqual({"glop", "scip", "cbc"}, set(info["solvers"]))
        for name, available in info["solvers"].items():
            self.assertIsInstance(available, bool, name)

    def test_ok_is_false_without_a_reason(self) -> None:
        info = health_probe.probe()
        if not info["ok"]:
            self.assertTrue(info["error"], "a failing probe must explain itself")

    def test_ok_requires_the_lp_solver(self) -> None:
        info = health_probe.probe()
        if info["ok"]:
            self.assertTrue(info["solvers"]["glop"])
        else:
            self.assertFalse(info["solvers"]["glop"] and info["ortools"])

    def test_output_is_json_serialisable(self) -> None:
        # The PHP side json_decodes stdout; anything unserialisable would make
        # a healthy engine look broken.
        payload = json.loads(json.dumps(health_probe.probe()))
        self.assertIn("solvers", payload)

    def test_main_exit_code_tracks_ok(self) -> None:
        expected = 0 if health_probe.probe()["ok"] else 1
        self.assertEqual(expected, health_probe.main())


if __name__ == "__main__":
    unittest.main()
