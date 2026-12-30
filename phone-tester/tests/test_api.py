"""API defaults and download guards; no network or uploaded files required."""
from __future__ import annotations

import copy
import csv
import io
import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import server
from optimizer.solver import solve_job


class ApiRegressionTests(unittest.TestCase):
    def test_pc_request_defaults_and_boolean_parsing(self):
        settings = server.solve_settings({})
        self.assertEqual(
            (settings["stock_len_mm"], settings["kerf_mm"], settings["trim_mm"],
             settings["min_reusable_offcut_mm"]),
            (12000, 5, 20, 1000),
        )
        self.assertFalse(server.solve_settings({"allow_partial": "false"})["allow_partial"])
        self.assertTrue(server.solve_settings({"allow_partial": "true"})["allow_partial"])
        for bad in [
            {"stock_len_mm": 100}, {"kerf_mm": 51}, {"trim_mm": 501},
            {"min_reusable_offcut_mm": 6001},
            {"stock_len_mm": 1000, "trim_mm": 500},
            {"stock_len_mm": 12000, "min_reusable_offcut_mm": 6000},
            {"kerf_mm": True}, {"trim_mm": False},
            {"min_reusable_offcut_mm": True},
        ]:
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                server.solve_settings(bad)

    def _record(self):
        group = {"diameter": 12, "grade": "=formula", "lengths": [600], "quantities": [2]}
        settings = server.solve_settings({})
        result = solve_job([group], 12000, 5, 20, 1000, mode="heuristic")
        return {"result": result, "settings": settings, "groups": [group],
                "excluded_rows": [], "import_stats": {}}

    def test_heuristic_csv_is_validated_and_carries_status(self):
        record = self._record()
        self.assertEqual(record["result"]["validation"]["status"], "checked")
        data = server.export_cut_list(record).decode("utf-8-sig")
        rows = list(csv.reader(io.StringIO(data)))
        self.assertEqual(rows[0][-3:], ["optimality", "calculation", "engineering_input"])
        self.assertTrue(rows[1][1].startswith("'="))
        self.assertEqual(rows[1][-1], "not_checked")

    def test_tampered_or_invalid_record_cannot_be_exported(self):
        record = self._record()
        bad = copy.deepcopy(record)
        bad["result"]["groups"][0]["bars"][0]["remainder_mm"] += 1
        with self.assertRaises(ValueError):
            server.export_cut_list(bad)
        bad = copy.deepcopy(record)
        bad["result"]["validation"]["exportable"] = False
        with self.assertRaises(ValueError):
            server.export_cut_list(bad)

    def test_validation_envelope_is_recomputed_not_serialized(self):
        record = self._record()
        expected = record["result"]["totals"]["bars_used"]
        record["result"]["validation"]["totals"]["bars_used"] = expected + 100
        record["result"]["validation"]["optimisation"] = "feasible"
        server.checked_record(record)
        self.assertEqual(record["result"]["validation"]["totals"]["bars_used"], expected)
        self.assertEqual(record["result"]["validation"]["optimisation"], "proven")

    def test_malformed_stored_validation_cannot_be_resurrected(self):
        for invalid in ["INVALID_RESULT", None, [], {"status": "checked"}]:
            with self.subTest(invalid=invalid):
                record = self._record()
                record["result"]["validation"] = invalid
                with self.assertRaises(ValueError):
                    server.export_cut_list(record)

    def test_float_tampering_cannot_be_exported(self):
        mutations = [
            lambda result: result["groups"][0].__setitem__(
                "bars_used", float(result["groups"][0]["bars_used"])),
            lambda result: result["totals"].__setitem__(
                "utilisation_pct", float("nan")),
            lambda result: result["totals"].__setitem__(
                "waste_pct", result["totals"]["waste_pct"] + 0.01),
        ]
        for mutate in mutations:
            record = self._record()
            mutate(record["result"])
            with self.subTest(mutate=mutate):
                with self.assertRaises(ValueError):
                    server.export_cut_list(record)


if __name__ == "__main__":
    unittest.main()
