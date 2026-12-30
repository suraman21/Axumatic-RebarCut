"""Self-contained regressions for the phone solver and export safety boundary."""
from __future__ import annotations

import copy
import csv
import io
import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from optimizer.certificate import dual_certificate, exact_dp_certificate, volume_certificate
from optimizer.proofcheck import ProofError, verify_proof
from optimizer.solver import heuristic_solve, solve_job
from optimizer.validation import ResultValidationError, validate_result


class SolverRegressionTests(unittest.TestCase):
    def test_zero_remainder_is_not_reusable_at_zero_threshold(self):
        result = heuristic_solve([600], [2], 1200, kerf=0, trim=0, min_reusable=0)
        self.assertEqual(result.bars_used, 1)
        self.assertEqual(result.bars[0].remainder_mm, 0)
        self.assertFalse(result.bars[0].reusable)
        self.assertEqual(result.reusable_offcut_mm, 0)
        self.assertEqual(result.scrap_mm, 0)

    def test_exact_small_plan_beats_heuristic_and_is_validated(self):
        group = {
            "diameter": 12,
            "grade": "B",
            "lengths": [1165, 2899, 2474, 3363],
            "quantities": [3, 1, 3, 3],
        }
        heuristic = heuristic_solve(
            group["lengths"], group["quantities"], 12000, 5, 20, 0
        )
        self.assertEqual(heuristic.bars_used, 3)
        self.assertEqual(heuristic.optimality, "FEASIBLE")
        result = solve_job([group], 12000, 5, 20, 0, mode="optimizer")
        self.assertEqual(result["groups"][0]["bars_used"], 2)
        self.assertEqual(result["groups"][0]["optimality"], "PROVEN_OPTIMAL")
        self.assertEqual(result["validation"]["status"], "checked")
        self.assertTrue(result["validation"]["exportable"])
        checked = validate_result(
            {"stock_len_mm": 12000, "kerf_mm": 5, "trim_mm": 20,
             "min_reusable_offcut_mm": 0, "groups": [group]},
            result,
        )
        self.assertEqual(checked["totals"]["bars_used"], 2)
        self.assertGreater(checked["totals"]["stock_weight_kg"], checked["totals"]["weight_kg"])

    def test_validator_does_not_apply_api_range_policy_to_custom_geometry(self):
        # The API rejects these request ranges, but the mathematical validator
        # must not reject a feasible direct-solver job merely because of them.
        group = {"diameter": 8, "grade": "B", "lengths": [100], "quantities": [1]}
        settings = {"stock_len_mm": 1000, "kerf_mm": 0, "trim_mm": 600,
                    "min_reusable_offcut_mm": 700}
        result = solve_job([group], 1000, 0, 600, 700, mode="heuristic")
        self.assertEqual(result["validation"]["status"], "checked")
        self.assertGreater(settings["trim_mm"] * 2, settings["stock_len_mm"])
        self.assertGreater(settings["min_reusable_offcut_mm"], settings["stock_len_mm"] // 2)

    def test_invalid_input_is_rejected(self):
        for args in [([], [], 12000), ([1000], [0], 12000), ([13000], [1], 12000)]:
            with self.subTest(args=args), self.assertRaises(ValueError):
                heuristic_solve(*args)


class ProofRegressionTests(unittest.TestCase):
    def setUp(self):
        self.lengths = [1000, 2000, 3000]
        self.quantities = [2, 2, 2]
        self.geometry = (6000, 0, 0)

    def test_independent_checker_verifies_each_proof_family(self):
        certificates = [
            volume_certificate(self.lengths, self.quantities, *self.geometry),
            dual_certificate(self.lengths, self.quantities, *self.geometry,
                             [0.4, 0.3, 0.2]),
            exact_dp_certificate(self.lengths, self.quantities, *self.geometry),
        ]
        for certificate in certificates:
            with self.subTest(kind=certificate["kind"]):
                bound = verify_proof(certificate, self.lengths, self.quantities,
                                     *self.geometry)
                self.assertGreaterEqual(bound, 1)

    def test_tampered_proof_and_plan_are_rejected(self):
        group = {"diameter": 12, "grade": "B", "lengths": [1000], "quantities": [2]}
        result = solve_job([group], 6000, 0, 0, 0, mode="heuristic")
        job = {"stock_len_mm": 6000, "kerf_mm": 0, "trim_mm": 0,
               "min_reusable_offcut_mm": 0, "groups": [group]}
        bad = copy.deepcopy(result)
        bad["groups"][0]["lower_bound_bars"] += 1
        with self.assertRaises(ResultValidationError):
            validate_result(job, bad)
        bad = copy.deepcopy(result)
        bad["groups"][0]["bars"][0]["remainder_mm"] += 1
        with self.assertRaises(ResultValidationError):
            validate_result(job, bad)
        certificate = volume_certificate([1000], [2], 6000, 0, 0)
        certificate["lower_bound_bars"] += 1
        with self.assertRaises(ProofError):
            verify_proof(certificate, [1000], [2], 6000, 0, 0)

    def test_mass_uses_pc_half_up_rounding(self):
        # Ø25 × 324 mm is exactly 1.25 kg under d²/162 kg/m.  PHP rounds this
        # to 1.3 kg; Python's built-in round would incorrectly produce 1.2.
        group = {"diameter": 25, "grade": "B", "lengths": [324], "quantities": [1]}
        result = solve_job([group], 1000, 0, 0, 0, mode="heuristic")
        self.assertEqual(result["validation"]["groups"][0]["weight_kg"], 1.3)
        self.assertEqual(result["validation"]["totals"]["weight_kg"], 1.3)

    def test_boolean_engine_total_is_not_accepted_as_an_integer(self):
        group = {"diameter": 12, "grade": "B", "lengths": [1000], "quantities": [2]}
        result = solve_job([group], 6000, 0, 0, 0, mode="heuristic")
        self.assertEqual(result["totals"]["bars_used"], 1)
        job = {"stock_len_mm": 6000, "kerf_mm": 0, "trim_mm": 0,
               "min_reusable_offcut_mm": 0, "groups": [group]}
        result["totals"]["bars_used"] = True
        with self.assertRaises(ResultValidationError):
            validate_result(job, result)

    def test_float_and_malformed_result_fields_are_rejected(self):
        group = {"diameter": 12, "grade": "B", "lengths": [1000], "quantities": [2]}
        result = solve_job([group], 6000, 0, 0, 0, mode="heuristic")
        job = {"stock_len_mm": 6000, "kerf_mm": 0, "trim_mm": 0,
               "min_reusable_offcut_mm": 0, "groups": [group]}
        mutations = [
            ("float group bar count", lambda value: value["groups"][0].__setitem__(
                "bars_used", float(value["groups"][0]["bars_used"]))),
            ("float bar remainder", lambda value: value["groups"][0]["bars"][0].__setitem__(
                "remainder_mm", float(value["groups"][0]["bars"][0]["remainder_mm"]))),
            ("float total bar count", lambda value: value["totals"].__setitem__(
                "bars_used", float(value["totals"]["bars_used"]))),
            ("NaN percentage", lambda value: value["totals"].__setitem__(
                "utilisation_pct", float("nan"))),
            ("infinite percentage", lambda value: value["totals"].__setitem__(
                "waste_pct", float("inf"))),
            ("NaN mass", lambda value: value["totals"].__setitem__(
                "weight_kg", float("nan"))),
            ("overflowing numeric field", lambda value: value["totals"].__setitem__(
                "weight_kg", 10 ** 1000)),
            ("percentage beyond rounding", lambda value: value["totals"].__setitem__(
                "waste_pct", value["totals"]["waste_pct"] + 0.01)),
            ("malformed optimality", lambda value: value["groups"][0].__setitem__(
                "optimality", [])),
        ]
        for name, mutate in mutations:
            with self.subTest(name=name):
                bad = copy.deepcopy(result)
                mutate(bad)
                with self.assertRaises(ResultValidationError):
                    validate_result(job, bad)
        for acknowledgement in (False, None, 0, "false"):
            with self.subTest(acknowledgement=acknowledgement):
                with self.assertRaises(ResultValidationError):
                    validate_result(job, {"ok": acknowledgement, "result": result})
        self.assertEqual(
            validate_result(job, {"ok": True, "result": result})["status"], "checked"
        )


if __name__ == "__main__":
    unittest.main()
