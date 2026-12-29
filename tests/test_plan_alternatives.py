"""Tests for tools/plan_alternatives.py — the "what else could this be cut into" tool.

The numbers here are the ones a customer can check by hand, which is the whole
point of the tool: 28 pieces of Ø16, 7 bars, and ten different ways to spend
those seven bars.
"""

from __future__ import annotations

import importlib.util
import json
import subprocess
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


def _load():
    spec = importlib.util.spec_from_file_location("plan_alternatives", ROOT / "tools" / "plan_alternatives.py")
    module = importlib.util.module_from_spec(spec)
    assert spec.loader is not None
    spec.loader.exec_module(module)
    return module


alternatives = _load()


def analyse(diameter: int, stock: str = "12m", limit: int = 50) -> dict:
    source = alternatives.fixtures(stock)
    params = source["params"]
    for group in source["groups"]:
        if int(group.get("diameter") or 0) != diameter:
            continue
        result = alternatives.analyse_group(
            group,
            stock=int(params["stock_len_mm"]),
            trim=int(params["trim_mm"]),
            kerf=int(params["kerf_mm"]),
            reusable_from=int(params["min_reusable_offcut_mm"]),
            limit=limit,
        )
        assert result is not None
        return result
    raise AssertionError(f"no Ø{diameter} group in the {stock} fixtures")


class MinimumBarPlans(unittest.TestCase):
    """The Ø16 group of the customer's schedule: 16 × 2 435 + 12 × 3 035."""

    def setUp(self) -> None:
        self.group = analyse(16)

    def test_the_bar_count_is_the_proven_minimum(self) -> None:
        # 7 bars is what the engine reports, and it is 7 for every plan the tool
        # finds — that is the certificate, re-derived without OR-Tools.
        self.assertEqual(self.group["min_bars"], 7)
        self.assertEqual(self.group["capacity_mm"], 11_980)  # 12 000 − 20 trim

    def test_every_plan_in_the_list_uses_exactly_the_minimum(self) -> None:
        for plan in self.group["plans"]:
            self.assertEqual(sum(plan["mix"].values()), 7, plan["mix"])

    def test_there_are_ten_ways_to_spend_seven_bars(self) -> None:
        self.assertEqual(self.group["minimum_bar_plans"], 10)
        self.assertEqual(len(self.group["plans"]), 10)

    def test_exactly_three_plans_use_two_patterns_and_ours_is_the_best_of_them(self) -> None:
        # This is the point a reviewer made: the plan is not the only one with a
        # minimal pattern count. Ours is the one with the largest smallest
        # offcut — no 420 mm remnants.
        two_pattern = [plan for plan in self.group["plans"] if len(plan["mix"]) == 2]
        self.assertEqual(len(two_pattern), 3)

        current = [plan for plan in two_pattern if plan["is_current"]]
        self.assertEqual(len(current), 1, "the engine's plan must appear in the list")
        ours = current[0]
        self.assertEqual(ours["smallest_offcut_mm"], 1_020)
        self.assertEqual(ours["scrap_mm"], 0)
        self.assertEqual(max(plan["smallest_offcut_mm"] for plan in two_pattern), 1_020)

    def test_all_ten_plans_buy_the_same_steel_and_cut_the_same_pieces(self) -> None:
        for plan in self.group["plans"]:
            produced = {length: 0 for length in self.group["demand"]}
            for letter, times in plan["mix"].items():
                entry = next(entry for entry in self.group["patterns"] if entry["letter"] == letter)
                for length, count in entry["counts"].items():
                    produced[int(length)] += count * times
            self.assertEqual(produced, self.group["demand"], plan["mix"])
            # Same stock, same total remainder: only the distribution differs.
            total_offcut = sum(length * times for length, times in plan["offcuts"].items())
            self.assertEqual(total_offcut, 8_340, plan["mix"])


class TwelveMillimetreGroup(unittest.TestCase):
    """Ø12 is the group with a five-piece bar: the alternative plans differ more."""

    def test_the_group_enumerates_and_keeps_its_own_bar_count(self) -> None:
        group = analyse(12)
        self.assertEqual(group["min_bars"], 16)
        self.assertGreaterEqual(group["minimum_bar_plans"], 5)
        self.assertEqual(sum(1 for plan in group["plans"] if plan["is_current"]), 1)

    def test_the_plans_reconcile_the_demand(self) -> None:
        group = analyse(12)
        for plan in group["plans"]:
            produced = {length: 0 for length in group["demand"]}
            for letter, times in plan["mix"].items():
                entry = next(entry for entry in group["patterns"] if entry["letter"] == letter)
                for length, count in entry["counts"].items():
                    produced[int(length)] += count * times
            self.assertEqual(produced, group["demand"])


class CommandLine(unittest.TestCase):
    def test_json_output_is_machine_readable(self) -> None:
        result = subprocess.run(
            [sys.executable, str(ROOT / "tools" / "plan_alternatives.py"), "--stock", "12m", "--diameter", "16", "--json"],
            capture_output=True,
            text=True,
            timeout=120,
            check=True,
        )
        payload = json.loads(result.stdout)
        self.assertEqual(payload["stock_len_mm"], 12_000)
        self.assertEqual(len(payload["groups"]), 1)
        group = payload["groups"][0]
        self.assertEqual(group["diameter"], 16)
        self.assertEqual(group["min_bars"], 7)
        self.assertTrue(any(plan["is_current"] for plan in group["plans"]))

    def test_an_unknown_diameter_is_an_error_not_an_empty_report(self) -> None:
        result = subprocess.run(
            [sys.executable, str(ROOT / "tools" / "plan_alternatives.py"), "--stock", "12m", "--diameter", "99"],
            capture_output=True,
            text=True,
            timeout=120,
        )
        self.assertEqual(result.returncode, 2)
        self.assertIn("no group matched", result.stderr)


if __name__ == "__main__":
    unittest.main()
