"""Tests for optimizer/bbs.py — reading real Bar Bending Schedules.

The fixtures are built here (not committed) for the messy cases, and the one
committed workbook is the user's own footing schedule, so the "real file" test
cannot drift away from what engineers actually send.
"""

from __future__ import annotations

import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

from optimizer import bbs

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))
from tools import gen_schedule  # noqa: E402  (after sys.path setup)

ROOT = Path(__file__).resolve().parent.parent
REAL = ROOT / "tests" / "fixtures" / "bbs" / "footing-schedule.xlsx"


def make_xlsx(rows: list[list[object]], path: str, sheet: str = "Sheet1") -> str:
    openpyxl = __import__("openpyxl")
    workbook = openpyxl.Workbook()
    worksheet = workbook.active
    worksheet.title = sheet
    for row in rows:
        worksheet.append(list(row))
    workbook.save(path)
    return path


def make_workbook(sheets: dict[str, list[list[object]]], path: str) -> str:
    """Build a small workbook without checking a large binary fixture into Git."""
    openpyxl = __import__("openpyxl")
    workbook = openpyxl.Workbook()
    workbook.remove(workbook.active)
    for name, rows in sheets.items():
        worksheet = workbook.create_sheet(name)
        for row in rows:
            worksheet.append(list(row))
    workbook.save(path)
    return path


class ValueParsingTests(unittest.TestCase):
    def test_millimetres(self) -> None:
        self.assertEqual((3200, None), bbs.to_int_mm(3200))
        self.assertEqual((3200, None), bbs.to_int_mm("3200"))
        self.assertEqual((3200, None), bbs.to_int_mm("3,200"))
        self.assertEqual((3200, None), bbs.to_int_mm("3200 mm"))
        self.assertEqual((3200, None), bbs.to_int_mm(" 3.2 m "))
        self.assertEqual((3200, None), bbs.to_int_mm("3.2", unit_hint="m"))
        self.assertEqual((3200, None), bbs.to_int_mm(3.2, unit_hint="m"))

    def test_rounding_and_rejects(self) -> None:
        self.assertEqual((2351, None), bbs.to_int_mm(2350.6))
        self.assertEqual((None, "empty"), bbs.to_int_mm(None))
        self.assertEqual((None, "empty"), bbs.to_int_mm("   "))
        self.assertEqual((None, "not_positive"), bbs.to_int_mm(0))
        self.assertEqual((None, "not_a_number"), bbs.to_int_mm("n/a"))
        self.assertEqual((None, "too_large"), bbs.to_int_mm(250_000))

    def test_diameters(self) -> None:
        for raw in (12, "12", "Ø12", "ø12", "T12", "Y16", "12 mm", " 16 "):
            with self.subTest(raw=raw):
                self.assertEqual(None, bbs.to_diameter(raw)[1])
        self.assertEqual(12, bbs.to_diameter("Ø12")[0])
        self.assertEqual(16, bbs.to_diameter("T16")[0])
        self.assertEqual((None, "not_a_number"), bbs.to_diameter("twelve"))
        self.assertEqual((None, "too_large"), bbs.to_diameter(999))

    def test_quantities(self) -> None:
        self.assertEqual((16, None), bbs.to_quantity(16))
        self.assertEqual((16, None), bbs.to_quantity("16 nos"))
        self.assertEqual((16, None), bbs.to_quantity("16.0"))
        self.assertEqual((None, "not_a_whole_number"), bbs.to_quantity(2.5))
        self.assertEqual((None, "not_positive"), bbs.to_quantity(-3))
        self.assertEqual((None, "empty"), bbs.to_quantity(None))

    def test_units_stated_in_a_header_win(self) -> None:
        self.assertEqual("m", bbs.unit_from_header("Cutting Length (m)"))
        self.assertEqual("cm", bbs.unit_from_header("length [CM]"))
        self.assertEqual("mm", bbs.unit_from_header("Cutting Length (mm)"))
        self.assertIsNone(bbs.unit_from_header("Cutting Length"))


class RealWorkbookTests(unittest.TestCase):
    """The user's own footing schedule: 8 rows, 104 pieces, 261,180 mm."""

    def test_inspect_proposes_the_header_row(self) -> None:
        result = bbs.inspect_file(str(REAL))
        self.assertTrue(result["ok"])
        self.assertEqual(1, len(result["sheets"]))
        sheet = result["sheets"][0]
        self.assertEqual("Reinforcement Schedule", sheet["name"])
        # Title on row 1, note on row 2, header on row 3 → zero-based index 2.
        self.assertEqual(2, sheet["header"]["row_index"])
        self.assertEqual([], sheet["header"]["missing"])
        self.assertEqual(3, len(sheet["sample_rows"]))

    def test_parse_normalises_the_known_values(self) -> None:
        result = bbs.parse_file(str(REAL), 0, default_grade="B500BWR")
        self.assertEqual(8, result["stats"]["rows"])
        self.assertEqual(104, result["stats"]["pieces"])
        self.assertEqual(261_180, result["stats"]["total_length_mm"])
        self.assertEqual(0, result["stats"]["with_problems"])

        first = result["rows"][0]
        self.assertEqual("F1", first["member_ref"])
        self.assertEqual(12, first["diameter_mm"])
        self.assertEqual(2350, first["length_mm"])
        self.assertEqual(16, first["quantity"])
        self.assertEqual(150, first["spacing_mm"])
        self.assertEqual("B500BWR", first["grade"])
        self.assertEqual("X", first["notes"])
        self.assertEqual(4, first["source_row"])  # 1-based, as shown in Excel

    def test_total_row_is_not_data(self) -> None:
        result = bbs.parse_file(str(REAL), 0)
        self.assertNotIn("TOTAL", {row["member_ref"] for row in result["rows"]})


class MessyWorkbookTests(unittest.TestCase):
    def setUp(self) -> None:
        self.dir = tempfile.mkdtemp()

    def path(self, name: str) -> str:
        return os.path.join(self.dir, name)

    def test_title_rows_units_in_metres_and_a_total_footer(self) -> None:
        path = make_xlsx(
            [
                ["PROJECT: ABC — footing schedule"],
                [],
                ["Bar Mark", "Ø (mm)", "Cutting Length (m)", "Qty", "Spacing c/c"],
                ["A1", "Ø12", 2.35, 16, 150],
                ["A2", "12 mm", "2,950", 12, 150],
                ["A3", 16, 3.035, "8 nos", 150],
                ["TOTAL", "", "", 36, ""],
            ],
            self.path("messy.xlsx"),
        )
        result = bbs.parse_file(path, 0, default_grade="B500BWR")
        self.assertEqual(3, result["stats"]["rows"], "the TOTAL row must stop the parse")
        self.assertEqual("m", result["units"]["length"])
        lengths = [row["length_mm"] for row in result["rows"]]
        # 2.35 m and 3.035 m come from the "(m)" in the header. "2,950" in a metre
        # column would be 2.95 km of bar: the reader refuses to guess and flags
        # the cell instead of quietly importing a wrong length.
        self.assertEqual([2350, None, 3035], lengths)
        self.assertEqual(["too_large"], [p["code"] for p in result["rows"][1]["problems"]])
        self.assertEqual(24, result["stats"]["pieces"], "only believable rows count as importable")
        self.assertEqual(12, result["stats"]["pieces_flagged"])
        self.assertEqual(["A1", "A2", "A3"], [row["bar_mark"] for row in result["rows"]])

    def test_bad_cells_become_row_problems_not_exceptions(self) -> None:
        path = make_xlsx(
            [
                ["Dia (mm)", "Cutting Length (mm)", "Qty"],
                [12, 2350, 4],
                ["", 2400, 3],           # missing diameter
                [12, "n/a", 2],          # unreadable length
                [12, 2350, ""],          # missing quantity
                [12, 2350, 2.5],         # not a whole number
            ],
            self.path("bad.xlsx"),
        )
        result = bbs.parse_file(path, 0)
        self.assertEqual(5, result["stats"]["rows"])
        self.assertEqual(4, result["stats"]["with_problems"])
        codes = [(p["field"], p["code"]) for row in result["rows"] for p in row["problems"]]
        self.assertIn(("diameter_mm", "empty"), codes)
        self.assertIn(("length_mm", "not_a_number"), codes)
        self.assertIn(("quantity", "empty"), codes)
        self.assertIn(("quantity", "not_a_whole_number"), codes)

    def test_blank_rows_between_data_are_skipped(self) -> None:
        path = make_xlsx(
            [
                ["Dia (mm)", "Cutting Length (mm)", "Qty"],
                [12, 2350, 4],
                [],
                [16, 3035, 2],
            ],
            self.path("gaps.xlsx"),
        )
        result = bbs.parse_file(path, 0)
        self.assertEqual(2, result["stats"]["rows"])
        self.assertEqual([2, 4], [row["source_row"] for row in result["rows"]])

    def test_csv_input(self) -> None:
        path = self.path("schedule.csv")
        with open(path, "w", encoding="utf-8") as handle:
            handle.write("Member,Dia,Length,Qty\nF1,12,2350,16\nF1,12,2950,12\n")
        result = bbs.parse_file(path, 0, default_grade="B400BWR")
        self.assertEqual(2, result["stats"]["rows"])
        self.assertEqual(28, result["stats"]["pieces"])
        self.assertEqual("B400BWR", result["rows"][0]["grade"])

    def test_txt_input_uses_the_same_delimited_reader(self) -> None:
        path = self.path("schedule.txt")
        Path(path).write_text(
            "Member,Dia,Length,Qty\nF1,12,2350,16\nF1,12,2950,12\n",
            encoding="utf-8",
        )
        result = bbs.parse_file(path, 0, default_grade="B400BWR")
        self.assertEqual(2, result["stats"]["rows"])
        self.assertEqual(28, result["stats"]["pieces"])
        self.assertEqual([2350, 2950], [row["length_mm"] for row in result["rows"]])
        inspection = bbs.inspect_file(path)
        self.assertEqual("txt", inspection["format"])
        self.assertEqual(1, len(inspection["sheets"]))

    def test_xlsm_input_is_read_as_data(self) -> None:
        path = self.path("schedule.xlsm")
        make_xlsx([["Dia", "Length", "Qty"], [12, 2350, 4]], path)
        result = bbs.parse_file(path, 0)
        self.assertEqual(1, result["stats"]["rows"])
        self.assertEqual(4, result["stats"]["pieces"])

    def test_the_public_format_list_is_explicit(self) -> None:
        self.assertEqual((".xlsx", ".xlsm", ".csv", ".txt"), bbs.SUPPORTED_EXTENSIONS)

    def test_mapping_override_wins_over_detection(self) -> None:
        path = make_xlsx(
            [
                ["Dia", "Cutting Length", "Col C"],
                [12, 2350, 4],
            ],
            self.path("odd-headers.xlsx"),
        )
        with self.assertRaises(bbs.BbsError) as caught:
            bbs.parse_file(path, 0)
        self.assertEqual("missing_columns", caught.exception.code)
        self.assertEqual(["quantity"], caught.exception.detail["missing"])
        self.assertIn("diameter_mm", caught.exception.detail["found"], "the columns it did find come back")

        result = bbs.parse_file(path, 0, mapping_override={"diameter_mm": 0, "length_mm": 1, "quantity": 2})
        self.assertEqual(1, result["stats"]["rows"])
        self.assertEqual(2350, result["rows"][0]["length_mm"])

    def test_a_workbook_without_a_schedule_is_an_error_not_empty_output(self) -> None:
        path = make_xlsx([["Notes"], ["nothing to see"]], self.path("empty.xlsx"))
        with self.assertRaises(bbs.BbsError) as caught:
            bbs.parse_file(path, 0)
        self.assertEqual("no_header", caught.exception.code)

    def test_unsupported_extension(self) -> None:
        for suffix in (".xls", ".tsv", ".pdf"):
            with self.subTest(suffix=suffix):
                path = self.path(f"schedule{suffix}")
                Path(path).write_bytes(b"not a supported schedule")
                with self.assertRaises(bbs.BbsError) as caught:
                    bbs.parse_file(path, 0)
                self.assertEqual("unsupported_format", caught.exception.code)
                self.assertIn(".xlsx, .xlsm, .csv or .txt", caught.exception.message)

    def test_sheet_index_out_of_range(self) -> None:
        path = make_xlsx([["Dia", "Length", "Qty"]], self.path("one.xlsx"))
        with self.assertRaises(bbs.BbsError) as caught:
            bbs.parse_file(path, 3)
        self.assertEqual("no_such_sheet", caught.exception.code)


class AutomaticImportTests(unittest.TestCase):
    """The import must work out the workbook by itself: no mapping screen first."""

    def setUp(self) -> None:
        self.dir = tempfile.mkdtemp()

    def path(self, name: str) -> str:
        return os.path.join(self.dir, name)

    def workbook(self, sheets: dict[str, list[list[object]]], name: str = "auto.xlsx") -> str:
        openpyxl = __import__("openpyxl")
        book = openpyxl.Workbook()
        book.remove(book.active)
        for title, rows in sheets.items():
            sheet = book.create_sheet(title)
            for row in rows:
                sheet.append(list(row))
        path = self.path(name)
        book.save(path)
        return path

    # --- units, per value ---------------------------------------------------
    def test_units_are_read_per_value_not_per_workbook(self) -> None:
        path = self.workbook(
            {
                "BBS": [
                    ["Bar Mark", "Dia", "Cutting Length", "Qty"],
                    ["A1", "Ø12", "120 cm", 4],
                    ["A2", 16, "2.45 m", 3],
                    ["A3", 12, 2450, 2],
                ]
            }
        )
        result = bbs.parse_file(path)
        self.assertEqual([1200, 2450, 2450], [row["length_mm"] for row in result["rows"]])
        self.assertEqual("cell", result["units"]["source"])
        self.assertFalse(result["units"]["ambiguous"], "each cell spoke for itself")
        self.assertEqual([], [note["code"] for note in result["attention"] if note["kind"] == "unit"])

    def test_a_unit_named_in_the_heading_needs_no_question(self) -> None:
        path = self.workbook({"BBS": [["Dia", "Cutting Length (cm)", "Qty"], [12, 235, 4]]})
        result = bbs.parse_file(path)
        self.assertEqual(2350, result["rows"][0]["length_mm"])
        self.assertEqual("header", result["units"]["source"])
        self.assertFalse(result["units"]["ambiguous"])

    def test_bare_decimal_lengths_are_metres_but_the_question_stays_open(self) -> None:
        path = self.workbook({"BBS": [["Dia", "Length", "Qty"], [12, 2.45, 4], [16, 3.2, 3]]})
        result = bbs.parse_file(path)

        self.assertEqual("m", result["units"]["unit"])
        self.assertEqual("magnitude", result["units"]["source"])
        self.assertTrue(result["units"]["ambiguous"])
        self.assertEqual([2450, 3200], [row["length_mm"] for row in result["rows"]])

        unit_notes = [note for note in result["attention"] if note["kind"] == "unit"]
        self.assertEqual(["length_unit_ambiguous"], [note["code"] for note in unit_notes])
        sample = unit_notes[0]["samples"][0]
        self.assertEqual("2.45", sample["raw"])
        self.assertEqual({"mm": 2, "cm": 24, "m": 2450}, sample["readings"])

    def test_answering_the_unit_question_closes_it(self) -> None:
        path = self.workbook({"BBS": [["Dia", "Length", "Qty"], [12, 235, 4]]})
        guessed = bbs.parse_file(path)
        self.assertTrue(guessed["units"]["ambiguous"], "235 could be a small bar or a 2.35 m one")

        answered = bbs.parse_file(path, length_unit="cm", unit_answered=True)
        self.assertFalse(answered["units"]["ambiguous"])
        self.assertEqual("answer", answered["units"]["source"])
        self.assertEqual(2350, answered["rows"][0]["length_mm"])
        self.assertEqual([], [note for note in answered["attention"] if note["kind"] == "unit"])

    def test_a_thousand_millimetre_column_is_not_questioned(self) -> None:
        path = self.workbook({"BBS": [["Dia", "Length", "Qty"], [12, 2350, 4], [16, 3035, 2]]})
        result = bbs.parse_file(path)
        self.assertEqual("mm", result["units"]["unit"])
        self.assertFalse(result["units"]["ambiguous"])

    # --- duplicates ---------------------------------------------------------
    def test_repeated_rows_are_flagged_and_kept(self) -> None:
        path = self.workbook(
            {"BBS": [["Dia", "Length", "Qty"], [12, 2350, 4], [12, 2350, 4], [16, 3035, 2]]}
        )
        result = bbs.parse_file(path)

        self.assertEqual(3, result["stats"]["rows"], "nothing is deleted")
        self.assertEqual(10, result["stats"]["pieces"], "both copies still count")
        self.assertEqual(1, result["duplicates"]["groups"])
        self.assertEqual([2, 3], result["duplicates"]["details"][0]["source_rows"])
        codes = [note["code"] for note in result["attention"]]
        self.assertIn("duplicate_rows", codes)

    # --- several tables, subtotals, group titles ----------------------------
    def test_two_tables_on_one_sheet_are_both_read(self) -> None:
        path = self.workbook(
            {
                "BBS": [
                    ["FOOTING F1"],
                    ["Dia", "Length", "Qty"],
                    [12, 2350, 4],
                    [12, 2950, 3],
                    ["TOTAL", "", 7],
                    [],
                    ["FOOTING F2"],
                    ["Dia", "Length", "Qty"],
                    [16, 3035, 2],
                    [16, 2435, 6],
                ]
            }
        )
        result = bbs.parse_file(path)

        self.assertEqual(2, len(result["tables"]))
        self.assertEqual([1, 7], [table["header_row"] for table in result["tables"]])
        self.assertEqual(4, result["stats"]["rows"], "the subtotal is skipped, not imported")
        self.assertEqual(15, result["stats"]["pieces"])
        self.assertEqual(
            ["FOOTING F1", "FOOTING F1", "FOOTING F2", "FOOTING F2"],
            [row["member_ref"] for row in result["rows"]],
            "the title above each table names its members",
        )

    def test_a_subtotal_does_not_end_the_table(self) -> None:
        path = self.workbook(
            {
                "BBS": [
                    ["Dia", "Length", "Qty"],
                    [12, 2350, 4],
                    ["SUBTOTAL", "", 4],
                    [16, 3035, 2],
                ]
            }
        )
        result = bbs.parse_file(path)
        self.assertEqual(2, result["stats"]["rows"])
        self.assertEqual([2, 4], [row["source_row"] for row in result["rows"]])

    def test_a_two_row_merged_heading_is_understood(self) -> None:
        path = self.workbook(
            {
                "BBS": [
                    ["", "Bar", "", "Cutting", ""],
                    ["Member", "Mark", "Dia (mm)", "Length (mm)", "Qty"],
                    ["F1", "A1", 12, 2350, 4],
                ]
            }
        )
        result = bbs.parse_file(path)

        self.assertEqual([0, 1], result["header"]["header_rows"])
        self.assertEqual(
            {"member_ref": 0, "bar_mark": 1, "diameter_mm": 2, "length_mm": 3, "quantity": 4},
            result["header"]["columns"],
        )
        self.assertEqual(1, result["stats"]["rows"])
        self.assertEqual("F1", result["rows"][0]["member_ref"])

    # --- sheets -------------------------------------------------------------
    def test_the_schedule_sheet_is_chosen_automatically(self) -> None:
        path = self.workbook(
            {
                "Cover": [["PROJECT XYZ"], ["Issued for construction"]],
                "BBS": [["Dia", "Length", "Qty"], [12, 2350, 4], [16, 3035, 2]],
                "Notes": [["Anything else"]],
            }
        )
        inspected = bbs.inspect_file(path)
        self.assertEqual(1, inspected["best_sheet"])
        self.assertEqual([False, True, False], [sheet["best"] for sheet in inspected["sheets"]])

        result = bbs.parse_file(path)
        self.assertEqual("BBS", result["sheet"]["name"])
        self.assertTrue(result["sheet"]["auto_selected"])
        self.assertEqual(3, result["sheet"]["sheets_scanned"])
        self.assertEqual(6, result["stats"]["pieces"])

        # An explicit sheet is still obeyed.
        cover = None
        try:
            bbs.parse_file(path, 0)
        except bbs.BbsError as error:
            cover = error.code
        self.assertEqual("no_header", cover)

    def test_workbook_wide_parse_retains_flagged_rows_and_explicit_sheet_narrows_scope(self) -> None:
        path = self.workbook(
            {
                "Workshop Register": [
                    ["Bar mark", "Diameter", "Cut Length (mm)", "Quantity"],
                    ["W-01", 16, 2350, 4],
                    ["W-02", 20, 3000, 2],
                    ["W-03", 12, 2400, 3],
                ],
                "Annex": [
                    ["Bar mark", "Diameter", "Cut Length (m)", "Quantity"],
                    ["A-01", 12, 2.35, 4],
                    ["A-02", 16, 2.95, 2],
                ],
                "QA Exceptions": [
                    ["Bar mark", "Diameter", "Cut Length (mm)", "Quantity"],
                    ["QA-01", 20, 12600, 12],
                    ["QA-02", 20, 3450, "N/A"],
                    ["QA-03", 16, 2350, 4],
                ],
            },
            "unchanged-mapping.xlsx",
        )

        automatic = bbs.parse_file(path)
        self.assertTrue(automatic["sheet"]["auto_selected"])
        self.assertEqual(8, automatic["stats"]["rows"])
        self.assertEqual(1, automatic["stats"]["with_problems"])
        self.assertIn("rows_need_attention", [note["code"] for note in automatic["attention"]])
        flagged = [row for row in automatic["rows"] if row["problems"]]
        self.assertEqual(1, len(flagged))
        self.assertEqual(("QA Exceptions", 3, "N/A"), (
            flagged[0]["sheet_name"], flagged[0]["source_row"], flagged[0]["raw"]["Quantity"]
        ))

        # This is the old form's request shape. It is a real scope change, not
        # a validation correction: sheet 0 contains only the three clean rows.
        legacy_apply = bbs.parse_file(
            path,
            0,
            mapping_override={"bar_mark": 0, "diameter_mm": 1, "length_mm": 2, "quantity": 3},
            length_unit="mm",
            unit_answered=True,
        )
        self.assertEqual(3, legacy_apply["stats"]["rows"])
        self.assertEqual(0, legacy_apply["stats"]["with_problems"])
        self.assertNotIn("rows_need_attention", [note["code"] for note in legacy_apply["attention"]])

    # --- headings -----------------------------------------------------------
    def test_unusual_headings_are_understood_from_their_values(self) -> None:
        path = self.workbook({"BBS": [["Size", "Len", "Count"], [12, 2350, 4], [16, 3035, 2]]})
        result = bbs.parse_file(path)

        self.assertEqual(
            {"diameter_mm": 0, "length_mm": 1, "quantity": 2}, result["header"]["columns"]
        )
        self.assertEqual(2, result["stats"]["rows"])
        self.assertEqual(6, result["stats"]["pieces"])

    def test_short_and_symbol_headings_are_understood(self) -> None:
        path = self.workbook(
            {"BBS": [["Member", "Bar Ø", "L", "Q'ty"], ["F1", "T12", "2.35 m", 6]]}
        )
        result = bbs.parse_file(path)
        self.assertEqual(1, result["stats"]["rows"])
        self.assertEqual(12, result["rows"][0]["diameter_mm"])
        self.assertEqual(2350, result["rows"][0]["length_mm"])
        self.assertEqual(6, result["rows"][0]["quantity"])

    def test_every_column_reports_how_it_was_matched(self) -> None:
        path = self.workbook(
            {"BBS": [["Dia", "Cutting Length (mm)", "Bars"], [12, 2350, 4]]}
        )
        columns = bbs.parse_file(path)["columns"]
        self.assertEqual("exact", columns["diameter_mm"]["match"])
        self.assertEqual(
            "exact", columns["length_mm"]["match"], "the heading is the word plus its unit"
        )
        self.assertEqual("mm", columns["length_mm"]["unit"])
        self.assertEqual("Cutting Length (mm)", columns["length_mm"]["header"])

    # --- what must never happen ---------------------------------------------
    def test_a_missing_required_column_is_refused_never_invented(self) -> None:
        path = self.workbook({"BBS": [["Dia", "Cutting Length"], [12, 2350]]})
        with self.assertRaises(bbs.BbsError) as caught:
            bbs.parse_file(path)
        self.assertEqual("missing_columns", caught.exception.code)
        self.assertEqual(["quantity"], caught.exception.detail["missing"])
        self.assertEqual(["diameter_mm", "length_mm"], sorted(caught.exception.detail["found"]))

    def test_titles_and_notes_never_become_rows(self) -> None:
        path = self.workbook(
            {
                "BBS": [
                    ["AXUMATIC — FOOTING REINFORCEMENT SCHEDULE"],
                    ["ALL QUANTITIES PER ONE FOOTING"],
                    ["Dia", "Length", "Qty"],
                    [12, 2350, 4],
                    [],
                    ["Notes: lap lengths to BS 8666"],
                ]
            }
        )
        result = bbs.parse_file(path)
        self.assertEqual(1, result["stats"]["rows"])
        self.assertEqual([12], [row["diameter_mm"] for row in result["rows"]])

    def test_the_real_workbook_needs_no_answers(self) -> None:
        result = bbs.parse_file(str(REAL))
        self.assertEqual(8, result["stats"]["rows"])
        self.assertEqual(104, result["stats"]["pieces"])
        self.assertEqual(0, result["stats"]["questions"], "the customer's own file asks nothing")
        self.assertEqual(0, result["duplicates"]["groups"])
        self.assertEqual("mm", result["units"]["unit"])
        self.assertEqual("header", result["units"]["source"])
        self.assertEqual(
            {"exact"},
            {column["match"] for column in result["columns"].values()},
            "every heading is the standard word",
        )

    def test_an_unmapped_column_still_keeps_rows_apart(self) -> None:
        # F2 in the real file has four lines that agree on diameter, length and
        # quantity and differ only in a column this import does not read. Calling
        # them duplicates would be a false alarm on the operator's own schedule.
        path = self.workbook(
            {
                "BBS": [
                    ["Member", "Layer", "Dia", "Length", "Qty"],
                    ["F2", "Bottom", 12, 2350, 12],
                    ["F2", "Top", 12, 2350, 12],
                ]
            }
        )
        result = bbs.parse_file(path)

        self.assertEqual(2, result["stats"]["rows"])
        self.assertEqual(0, result["duplicates"]["groups"])
        self.assertEqual([], [note for note in result["attention"] if note["kind"] == "duplicate"])


class ValueReadingTests(unittest.TestCase):
    """The verdict of the engineer who owns the workbook.

    His sheet reads

        Item  | Mark | Cutting Length | Remarks
        Ø12   | A1   | 2 350 mm       | 64
        D12   | A2   | 2 950 mm       | 12
        SUB TOTAL                      76

    and the reader took the lengths and threw the diameters and the quantities
    away: "Item" is not a heading it knew, and "Remarks" is not a quantity. The
    fix is not a new alias for "Item" — it is reading the values, which say
    "bar diameter" and "a count of bars" whether or not the heading agrees.
    """

    def setUp(self) -> None:
        self.dir = tempfile.mkdtemp()

    def workbook(self, rows: list[list[object]], name: str = "verdict.xlsx") -> str:
        return make_xlsx(rows, os.path.join(self.dir, name), sheet="BBS")

    def reported(self) -> str:
        """The owner's two-table sheet, reproduced from his verdict."""
        return self.workbook(
            [
                ["FOOTING REINFORCEMENT SCHEDULE"],
                ["Footing F1 — items as listed"],
                [],
                ["Item", "Mark", "Cutting Length", "Remarks"],
                ["Ø12", "A1", "2 350 mm", 64],
                ["D12", "A2", "2 950 mm", 12],
                ["SUB TOTAL", None, None, 76],
                [],
                ["Bar Mark", "Ø (mm)", "Cutting Length (mm)", "Qty"],
                ["B1", 16, 2435, 16],
                ["B2", 16, 3035, 12],
                ["GRAND TOTAL", None, None, 104],
            ]
        )

    # --- the verdict, item by item ------------------------------------------
    def test_the_reported_sheet_reads_both_tables_completely(self) -> None:
        result = bbs.parse_file(self.reported())
        rows = result["rows"]

        # Item 2 of the verdict: Ø12/D12 are diameters.
        self.assertEqual([12, 12, 16, 16], [row["diameter_mm"] for row in rows])
        # Item 3: 64 and 12 are quantities, even under "Remarks".
        self.assertEqual([64, 12, 16, 12], [row["quantity"] for row in rows])
        self.assertEqual([2350, 2950, 2435, 3035], [row["length_mm"] for row in rows])
        # Item 6: 104 pieces, 261.18 m — the owner's own arithmetic.
        self.assertEqual(104, result["stats"]["pieces"])
        self.assertEqual(261_180, result["stats"]["total_length_mm"])

    def test_the_verdict_rows_are_not_errors(self) -> None:
        result = bbs.parse_file(self.reported())
        self.assertEqual(4, result["stats"]["rows"])
        self.assertEqual(4, result["stats"]["clean"])
        self.assertEqual(0, result["stats"]["questions"], "nothing here needs a human")
        self.assertEqual([], result["duplicates"]["details"])

    def test_a_subtotal_row_is_skipped_and_named(self) -> None:
        result = bbs.parse_file(self.reported())
        labels = [entry["label"] for entry in result["skipped"]]
        self.assertEqual(["SUB TOTAL", "GRAND TOTAL"], labels)
        self.assertEqual([7, 12], [entry["source_row"] for entry in result["skipped"]])
        self.assertEqual([76.0, 104.0], [entry["value"] for entry in result["skipped"]])
        # Skipped, not flagged: no row-level error survives.
        self.assertEqual(0, result["stats"]["with_problems"])
        codes = [item["code"] for item in result["attention"]]
        self.assertIn("summary_rows_skipped", codes)

    def test_each_table_is_judged_on_its_own_headings(self) -> None:
        result = bbs.parse_file(self.reported())
        first, second = result["tables"][:2]
        self.assertEqual(["diameter_mm", "quantity"], sorted(first["inferred"]))
        self.assertEqual([], second["inferred"], "the second table has real headings")
        self.assertEqual(2350, result["rows"][0]["length_mm"])
        self.assertEqual(2435, result["rows"][2]["length_mm"])

    def test_an_inferred_column_is_announced_not_hidden(self) -> None:
        result = bbs.parse_file(self.reported())
        self.assertEqual("inferred", result["columns"]["diameter_mm"]["match"])
        self.assertEqual("inferred", result["columns"]["quantity"]["match"])
        interpreted = next(
            item for item in result["attention"] if item["code"] == "columns_interpreted"
        )
        self.assertEqual("info", interpreted["severity"])
        self.assertEqual(["diameter_mm", "quantity"], interpreted["inferred"])

    # --- the spellings engineers actually use -------------------------------
    def test_diameter_spellings(self) -> None:
        path = self.workbook(
            [
                ["Bar Mark", "Ø", "Cutting Length (mm)", "Qty"],
                ["A1", "Ø12", 2350, 4],
                ["A2", "D12", 2350, 4],
                ["A3", "12 mm", 2350, 4],
                ["A4", "D-12", 2350, 4],
                ["A5", "T16", 2350, 4],
                ["A6", 12, 2350, 4],
            ]
        )
        result = bbs.parse_file(path)
        self.assertEqual([12, 12, 12, 12, 16, 12], [row["diameter_mm"] for row in result["rows"]])

    def test_quantity_spellings(self) -> None:
        path = self.workbook(
            [
                ["Bar Mark", "Dia", "Cutting Length", "Qty"],
                ["A1", 12, 2350, "64"],
                ["A2", 12, 2350, "64 pcs"],
                ["A3", 12, 2350, "12 No."],
                ["A4", 12, 2350, "12 each"],
                ["A5", 12, 2350, "16"],
            ]
        )
        result = bbs.parse_file(path)
        self.assertEqual([64, 64, 12, 12, 16], [row["quantity"] for row in result["rows"]])
        self.assertEqual(0, result["stats"]["with_problems"])

    def test_subtotal_spellings_are_all_recognised(self) -> None:
        for label in ("SUB TOTAL", "Sub-Total", "S/Total", "TOTAL:", "GRAND TOTAL", "Σ", "Summary"):
            with self.subTest(label=label):
                path = self.workbook(
                    [
                        ["Bar Mark", "Dia", "Cutting Length", "Qty"],
                        ["A1", 12, 2350, 4],
                        [label, None, None, 4],
                        ["A2", 16, 2950, 6],
                    ]
                )
                result = bbs.parse_file(path)
                self.assertEqual(2, result["stats"]["rows"], label)
                self.assertEqual(1, len(result["skipped"]), label)
                self.assertEqual(0, result["stats"]["with_problems"], label)

    # --- other shapes on the same sheet -------------------------------------
    def test_two_tables_side_by_side_keep_their_own_columns(self) -> None:
        path = self.workbook(
            [
                ["FOOTINGS", None, None, None, "COLUMNS", None, None, None],
                ["Bar Mark", "Ø", "Cutting Length", "Qty", "Mark", "Dia", "Length", "No. of Bars"],
                ["A1", 12, 2350, 4, "C1", 16, 3200, 6],
                ["A2", 16, 1800, 3, "C2", 20, 4100, 2],
            ]
        )
        result = bbs.parse_file(path)
        self.assertEqual(4, result["stats"]["rows"])
        self.assertEqual(
            [(12, 2350, 4), (16, 3200, 6), (16, 1800, 3), (20, 4100, 2)],
            [(row["diameter_mm"], row["length_mm"], row["quantity"]) for row in result["rows"]],
        )
        self.assertEqual([1, 2], [table["segment"][0] for table in result["tables"]])
        self.assertEqual(15, result["stats"]["pieces"])

    def test_a_table_without_a_required_column_is_named_not_guessed(self) -> None:
        path = self.workbook(
            [
                ["Bar Mark", "Dia", "Length", "Qty"],
                ["A1", 12, 2350, 4],
                [],
                ["Bar Mark", "Dia", "Length"],
                ["B1", 16, 1200],
            ]
        )
        result = bbs.parse_file(path)
        self.assertEqual(1, result["stats"]["rows"], "the complete table is still imported")
        self.assertEqual(1, len(result["tables_incomplete"]))
        self.assertEqual(["quantity"], result["tables_incomplete"][0]["missing"])
        self.assertEqual(4, result["tables_incomplete"][0]["header_row"])
        # A block that cannot be read is a question, not a warning: planning the
        # complete table alone produces a plan that looks complete and is not.
        self.assertEqual(1, result["stats"]["questions"])
        question = next(entry for entry in result["attention"] if entry.get("question"))
        self.assertEqual("table_incomplete", question["code"])
        self.assertEqual(["include_rest"], [option["value"] for option in question["options"]])

        answered = bbs.parse_file(path, incomplete_answer="include_rest")
        self.assertEqual(0, answered["stats"]["questions"], "the operator said the rest may be planned")
        self.assertEqual(1, answered["stats"]["rows"])
        self.assertEqual("include_rest", answered["answers"]["incomplete"])
        self.assertEqual(1, answered["stats"]["blocks_unread"])
        # Answered, it is a warning to look at; unanswered, it is the question that
        # stops the plan.
        self.assertEqual(0, result["stats"]["warnings"])
        self.assertEqual(1, answered["stats"]["warnings"])

    def test_a_caption_below_the_headings_is_not_a_bar(self) -> None:
        path = self.workbook(
            [
                ["Bar Mark", "Dia", "Cutting Length", "Qty"],
                ["A1", 12, 2350, 4],
                ["Lap lengths to BS 8666"],
                ["A2", 16, 2950, 6],
            ]
        )
        result = bbs.parse_file(path)
        self.assertEqual(2, result["stats"]["rows"])
        self.assertEqual(0, result["stats"]["with_problems"])

    # --- the evidence itself ------------------------------------------------
    def test_evidence_functions_read_columns_not_labels(self) -> None:
        self.assertGreaterEqual(bbs._diameter_evidence(["Ø12", "D12", "Ø16"]), 1.3)
        self.assertGreaterEqual(bbs._diameter_evidence([12, 16, 12]), 1.3)
        self.assertLess(bbs._diameter_evidence(["B500BWR", "B500BWR"]), 1.3)
        self.assertLess(bbs._diameter_evidence([150, 150, 150]), 1.3, "a spacing is not a bar size")

        self.assertGreaterEqual(bbs._quantity_evidence([64, 12, 16]), 1.3)
        self.assertGreaterEqual(bbs._quantity_evidence(["64 pcs", "12 No.", "12 each"]), 1.3)
        self.assertLess(bbs._quantity_evidence([150, 150, 150]), 1.3, "a constant is a spacing")
        self.assertLess(
            bbs._quantity_evidence(["B500BWR", "B500BWR"]), 1.3, "a grade is not a count"
        )

        self.assertGreaterEqual(bbs._length_evidence(["2 350 mm", "2950", "1.80 m"]), 0.9)
        self.assertLess(
            bbs._length_evidence([37_600, 51_200]), 0.9, "a total is not a cutting length"
        )

    def test_inference_only_fills_and_only_from_evidence(self) -> None:
        rows = [
            ["Item", "Mark", "Length", "Remarks"],
            ["Ø12", "A1", 2350, 64],
            ["D12", "A2", 2950, 12],
        ]
        columns, quality = bbs._match_columns(bbs._cell_text(rows[0]))
        inferred = bbs.infer_columns(rows, 1, 3, columns, quality)

        self.assertEqual(["diameter_mm", "quantity"], sorted(inferred))
        self.assertEqual({"length_mm": 2, "bar_mark": 1, "diameter_mm": 0, "quantity": 3}, columns)
        self.assertEqual("inferred", quality["diameter_mm"])
        self.assertEqual("exact", quality["length_mm"])

    def test_a_heading_the_values_contradict_is_dropped(self) -> None:
        rows = [
            ["Bar Mark", "Qty", "Dia", "Length"],
            ["A1", "2 350 mm", 12, 2350],
            ["A2", "2 950 mm", 16, 3200],
        ]
        columns, quality = bbs._match_columns(bbs._cell_text(rows[0]))
        bbs.infer_columns(rows, 1, 3, columns, quality)
        # "Qty" holds cutting lengths, so it is not the quantity column; the count
        # is nowhere else either, and nothing is invented.
        self.assertNotEqual(1, columns.get("quantity"))
        self.assertEqual(3, columns["length_mm"])


def workbook(sheets: dict[str, list[list[object]]], path: str) -> str:
    """A workbook with several worksheets, written row by row."""
    openpyxl = __import__("openpyxl")
    book = openpyxl.Workbook()
    book.remove(book.active)
    for name, rows in sheets.items():
        sheet = book.create_sheet(name)
        for row in rows:
            sheet.append(list(row))
    book.save(path)
    return path


class AdversarialWorkbookTests(unittest.TestCase):
    """Five workbooks of the kind engineers actually send.

    Every case is checked against the same two promises, because they are the
    point of the reader and not a property of any one file:

    * nothing reaches a plan from a column the reader was not sure about without
      a question that says so; and
    * a row that is missing a required value is counted out loud and left out of
      the plan, never patched up with a guess.

    The fixtures are built here rather than committed, so a fix generalises
    instead of tuning the reader to one binary file.
    """

    REQUIRED = ("diameter_mm", "length_mm", "quantity")

    def setUp(self) -> None:
        self.tmp = tempfile.mkdtemp(prefix="bbs-adversarial-")

    def read(self, sheets: dict[str, list[list[object]]], **kwargs: object) -> dict:
        path = workbook(sheets, os.path.join(self.tmp, "book.xlsx"))
        return bbs.parse_file(path, **kwargs)  # type: ignore[arg-type]

    def assert_nothing_guessed(self, payload: dict, where: str) -> None:
        """No uncertain column without a question; no question without options."""
        columns = payload["columns"]
        asked = {
            entry["field"]
            for entry in payload["attention"]
            if entry.get("kind") == "columns" and entry.get("question")
        }
        for field_name in self.REQUIRED:
            column = columns.get(field_name)
            if not isinstance(column, dict):
                continue
            if column.get("match") == "confirmed":
                continue
            if column.get("confidence") != "high":
                self.assertIn(
                    field_name,
                    asked,
                    f"{where}: {field_name} is {column.get('confidence')} "
                    f"but nothing asked about it",
                )
        for entry in payload["attention"]:
            if not entry.get("question"):
                continue
            self.assertEqual("columns", entry.get("kind"), f"{where}: a non-column question")
            self.assertEqual(entry.get("severity"), "action", f"{where}: a question that does not block")
        for entry in payload["attention"]:
            if entry.get("kind") != "columns" or not entry.get("question"):
                continue
            with self.subTest(code=entry.get("code"), field=entry.get("field"), where=where):
                self.assertTrue(entry.get("question"), "a question has to be a question")
                self.assertTrue(entry.get("options"), "a question needs answers to pick from")
                for option in entry["options"]:
                    self.assertIn("column", option)
                    self.assertIsInstance(option["column"], int)
        # Totals never claim more steel than the clean rows hold.
        stats = payload["stats"]
        self.assertLessEqual(stats["pieces"], sum(row["quantity"] or 0 for row in payload["rows"]))
        self.assertEqual(stats["clean"] + stats["with_problems"], stats["rows"])

    # (a) the professional file: headings, units, a subtotal, nothing to ask.
    def test_a_a_normal_professional_schedule_is_read_without_questions(self) -> None:
        payload = bbs.parse_file(str(REAL))
        self.assert_nothing_guessed(payload, "footing schedule")
        self.assertEqual(8, payload["stats"]["rows"])
        self.assertEqual(104, payload["stats"]["pieces"])
        self.assertEqual(261_180, payload["stats"]["total_length_mm"])
        self.assertEqual(0, payload["stats"]["questions"])
        self.assertEqual(1, payload["stats"]["sheets"])
        self.assertEqual(
            {"diameter_mm": "high", "length_mm": "high", "quantity": "high"},
            {field: payload["columns"][field]["confidence"] for field in self.REQUIRED},
        )

    # (b) a contractor's file: shouted title, a units banner, "NOS", a total line.
    def test_b_a_badly_formatted_file_is_still_read(self) -> None:
        payload = self.read(
            {
                "BBS": [
                    ["REINFORCEMENT SCHEDULE - BLOCK A"],
                    ["All dimensions in mm unless noted otherwise"],
                    [],
                    ["BAR MK", "DIA", "LENGTH OF BAR", "NOS"],
                    ["B1", 12, 2350, 8],
                    [],
                    ["B2", 16, 2950, 4],
                    ["B3", "Ø12", "3.20 m", "6 nos"],
                    ["TOTAL", None, None, None],
                ]
            }
        )
        self.assert_nothing_guessed(payload, "contractor file")
        stats = payload["stats"]
        self.assertEqual(3, stats["rows"])
        self.assertEqual(18, stats["pieces"])
        # 8 x 2 350 + 4 x 2 950 + 6 x 3 200
        self.assertEqual(8 * 2350 + 4 * 2950 + 6 * 3200, stats["total_length_mm"])
        self.assertEqual(0, stats["questions"])
        self.assertEqual(1, stats["skipped"])
        self.assertEqual("summary", payload["skipped"][0]["reason"])

    # (c) three worksheets, two different layouts, one that is not a table.
    def test_c_every_worksheet_with_a_table_is_read(self) -> None:
        payload = self.read(
            {
                "Footings": [
                    ["Bar Mark", "Dia (mm)", "Cutting Length (mm)", "Qty"],
                    ["F1", 12, 2350, 8],
                    ["F2", 16, 2950, 4],
                ],
                "Beams": [
                    ["BEAM SCHEDULE"],
                    ["Mark", "Bar dia", "Total length (mm)", "Number"],
                    ["B1", 20, 4800, 2],
                ],
                "Cover": [["Nominal cover: 40 mm"], ["Concrete: C30/37"]],
            }
        )
        self.assert_nothing_guessed(payload, "three sheets")
        stats = payload["stats"]
        self.assertEqual(3, stats["rows"])
        self.assertEqual(2, stats["sheets"])
        self.assertEqual(2, stats["tables"])
        self.assertEqual(14, stats["pieces"])
        self.assertEqual(8 * 2350 + 4 * 2950 + 2 * 4800, stats["total_length_mm"])
        read_sheets = [sheet["name"] for sheet in payload["sheet"]["sheets"] if sheet["tables_read"]]
        self.assertEqual(["Footings", "Beams"], read_sheets)
        self.assertIn(payload["sheet"]["name"], ("Footings", "Beams"))

    # (d) a missing value and a contested heading in the same table.
    def test_d_missing_and_conflicting_values_are_never_resolved_silently(self) -> None:
        payload = self.read(
            {
                "S": [
                    ["Bar Mark", "Col 3", "Cutting Length (mm)", "Qty"],
                    ["A1", 12, 2350, 8],
                    ["A2", "", 2950, 4],
                    ["A3", 20, None, 2],
                    ["A4", 16, 1800, None],
                ]
            }
        )
        self.assert_nothing_guessed(payload, "missing and conflicting")
        stats = payload["stats"]
        self.assertEqual(4, stats["rows"])
        # Three rows lack a required value; they are counted, named and excluded.
        self.assertEqual(3, stats["with_problems"])
        self.assertEqual(1, stats["clean"])
        self.assertEqual(8, stats["pieces"])
        self.assertEqual(4 + 2, stats["pieces_flagged"])
        flagged = {row["source_row"] for row in payload["rows"] if row["problems"]}
        self.assertEqual({3, 4, 5}, flagged)
        fields = {problem["field"] for row in payload["rows"] for problem in row["problems"]}
        self.assertEqual({"diameter_mm", "length_mm", "quantity"}, fields)
        # The unlabelled column is a question, not an assumption.
        questions = [entry for entry in payload["attention"] if entry.get("question")]
        self.assertEqual({"diameter_mm"}, {entry.get("field") for entry in questions})
        # Missing values are not a question — they are already out of the plan —
        # but they are never silent either.
        warnings = [
            entry
            for entry in payload["attention"]
            if entry["severity"] == "action" and not entry.get("question")
        ]
        self.assertEqual(["rows_need_attention"], [entry["code"] for entry in warnings])
        self.assertEqual(3, warnings[0]["rows"])

    # (e) merged cells, a formula, subtotals, blank rows.
    def test_e_merged_cells_formulas_and_subtotals_do_not_become_bars(self) -> None:
        openpyxl = __import__("openpyxl")
        path = os.path.join(self.tmp, "messy.xlsx")
        book = openpyxl.Workbook()
        sheet = book.active
        sheet.title = "Schedule"
        for row in [
            ["REINFORCEMENT BAR BENDING SCHEDULE", None, None, None],
            [None, None, None, None],
            ["Member", "Bar Mark", "Dia (mm)", "Length (mm)", "Qty"],
            ["Footing F1", "A1", 12, 2350, 8],
            [
                "Footing F1",
                "A2",
                16,
                "=2*1450+50",
                4,
            ],
            [None, None, None, None, None],
            ["SUB TOTAL", None, None, None, "=SUM(E4:E5)"],
            ["Column C1", "B1", 20, 4800, 2],
        ]:
            sheet.append(row)
        sheet.merge_cells("A1:E1")
        book.save(path)

        payload = bbs.parse_file(path)
        self.assert_nothing_guessed(payload, "merged and formulaic")
        stats = payload["stats"]
        # A1, the formula row and B1 are bars; the subtotal is not.
        self.assertEqual(3, stats["rows"])
        self.assertEqual(1, stats["skipped"])
        self.assertEqual("summary", payload["skipped"][0]["reason"])
        # The formula has no cached value, so its row is flagged rather than
        # guessed at — and the other two rows still make a plan.
        formula = next(row for row in payload["rows"] if row["bar_mark"] == "A2")
        self.assertIn("length_mm", {problem["field"] for problem in formula["problems"]})
        self.assertEqual(8 + 2, stats["pieces"])
        self.assertEqual(1, stats["with_problems"])
        self.assertEqual(4, stats["pieces_flagged"])

    # (f) a workbook that explains itself inside the table, and repeats its header.
    def test_f_notes_and_a_short_repeated_header_are_understood(self) -> None:
        payload = self.read(
            {
                "Workshop Register": [
                    ["WORKSHOP REGISTER - MESSY IMPORT TEST"],
                    ["Each numbered line below is a case this file contains."],
                    [],
                    ["Bar mark", "Bar dia", "Length", "Qty"],
                    ["A-01", "16 mm", "2 435", "16 pcs"],
                    ["A-02", "D-16", "3.035 m", "12"],
                    [],
                    # a repeated header that dropped the Qty heading
                    ["Bar mark", "Bar dia", "Length"],
                    [],
                    ["A-03", "16 mm", 2435, 16],
                    ["A-04", "D-16", 3035, 12],
                    ["SUB TOTAL", None, None, 28],
                    ["SUB TOTAL", None, None, 56],
                    ["GRAND TOTAL", None, None, 56],
                    [],
                    ["1) Lengths are not all in the same unit."],
                    ['2) Quantities may contain text such as "pcs".'],
                    ["3) A repeated header appears before the second block."],
                    ["Subtotal and grand-total lines are included so the reader must skip them."],
                ]
            }
        )
        self.assert_nothing_guessed(payload, "self-describing workbook")
        stats = payload["stats"]
        # Four bars. The legend lines are not bars, the totals are not bars, and the
        # prose line about totals is not a total.
        self.assertEqual(4, stats["rows"])
        self.assertEqual(56, stats["pieces"])
        self.assertEqual(0, stats["with_problems"])
        self.assertEqual(0, stats["questions"])
        self.assertEqual(8 * 0 + 16 + 12 + 16 + 12, stats["pieces"])

        reasons = [entry["reason"] for entry in payload["skipped"]]
        self.assertEqual(["summary", "summary", "summary", "note", "note", "note", "note"], reasons)
        # …in spreadsheet order, so the list reads like the sheet.
        self.assertEqual(
            sorted(entry["source_row"] for entry in payload["skipped"]),
            [entry["source_row"] for entry in payload["skipped"]],
        )
        note_labels = [entry["label"] for entry in payload["skipped"] if entry["reason"] == "note"]
        self.assertTrue(any("Lengths are not all in the same unit" in label for label in note_labels))
        self.assertTrue(any(label.startswith("Subtotal and grand-total") for label in note_labels))
        # No bar carries the legend text as a problem: those rows are not bars at all.
        for row in payload["rows"]:
            for problem in row["problems"]:
                self.assertNotIn("unit.", str(problem.get("value") or ""))

        # The short repeated header took its heading from the block above, out
        # loud, and the values had to agree.
        self.assertEqual("Qty", payload["columns"]["quantity"]["header"])
        borrowed = [entry for entry in payload["attention"] if entry["code"] == "columns_borrowed"]
        self.assertEqual(1, len(borrowed))
        self.assertEqual(["quantity"], borrowed[0]["fields"])
        self.assertEqual(4, borrowed[0]["borrowed"][0]["from_row"])
        # One story per column: a borrowed heading is not also "read from values".
        interpreted = [entry for entry in payload["attention"] if entry["code"] == "columns_interpreted"]
        self.assertEqual([], interpreted)

    def test_a_note_line_is_prose_and_a_measurement_is_not(self) -> None:
        self.assertTrue(bbs._prose("1) Lengths are not all in the same unit."))
        self.assertFalse(bbs._prose("SUB TOTAL 76"))
        self.assertFalse(bbs._prose("Cutting Length (mm)"))  # a heading, not a sentence
        self.assertTrue(bbs.heading_names_field("diameter_mm", "Bar dia"))
        self.assertTrue(bbs.heading_names_field("diameter_mm", "Dia (mm)"))
        self.assertFalse(bbs.heading_names_field("diameter_mm", "Col 3"))
        self.assertFalse(bbs.heading_names_field("quantity", "Remarks"))

    def test_a_heading_the_values_contradict_is_a_question_not_a_verdict(self) -> None:
        payload = self.read(
            {
                "S": [
                    ["Bar mark", "Bar dia", "Length", "Qty"],
                    ["A1", "150 c/c", 2350, 8],
                    ["A2", "200 c/c", 2950, 4],
                ]
            }
        )
        self.assert_nothing_guessed(payload, "contradicted heading")
        question = next(
            entry for entry in payload["attention"] if entry.get("question")
        )
        self.assertEqual("diameter_mm", question["field"])
        self.assertNotEqual("high", question["confidence"])
        # The reader says the heading names the column, because it does.
        self.assertTrue(question["heading_known"])
        self.assertIn("Bar dia", question["header"])

    def test_two_columns_that_would_both_do_are_a_question_with_both(self) -> None:
        payload = self.read(
            {
                "S": [
                    ["Footing", "Mark", "Cutting Length", "No. of Bars", "X", "Y"],
                    ["F1", "A1", 2400, 8, "16", "16"],
                    ["F2", "A2", 3000, 4, "12", "12"],
                ]
            }
        )
        self.assert_nothing_guessed(payload, "two diameter columns")
        question = next(entry for entry in payload["attention"] if entry.get("question"))
        self.assertEqual("column_conflict", question["code"])
        self.assertEqual("diameter_mm", question["field"])
        # Both columns are offered, the chosen one first, each with its heading and
        # the values that made it a candidate.
        self.assertEqual([0, 1], [option["column"] - 4 for option in question["options"]])
        self.assertEqual(["X", "Y"], [option["header"] for option in question["options"]])
        self.assertTrue(question["options"][0]["chosen"])
        # And the sheet is not also told the diameter was read — it is not decided.
        codes = [entry["code"] for entry in payload["attention"]]
        self.assertNotIn("columns_interpreted", codes)

    def test_a_legend_below_a_table_is_counted_wherever_it_sits(self) -> None:
        # Same three lines, three layouts: inside the block, one blank row under it,
        # and after a totals row. None of them may vanish, and none may become a bar.
        layouts = {
            "inside": [
                ["Bar mark", "Bar dia", "Length", "Qty"],
                ["A-01", "16 mm", 2435, 16],
                ["A-02", "12 mm", 3035, 12],
                ["1) Lengths are not all in the same unit."],
            ],
            "one_row_below": [
                ["Bar mark", "Bar dia", "Length", "Qty"],
                ["A-01", "16 mm", 2435, 16],
                ["A-02", "12 mm", 3035, 12],
                [],
                ["1) Lengths are not all in the same unit."],
            ],
            "under_a_total": [
                ["Bar mark", "Bar dia", "Length", "Qty"],
                ["A-01", "16 mm", 2435, 16],
                ["A-02", "12 mm", 3035, 12],
                ["SUB TOTAL", None, None, 28],
                ["Mark", "Dia"],
                ["1) Lengths are not all in the same unit."],
            ],
        }
        for name, rows in layouts.items():
            with self.subTest(layout=name):
                payload = self.read({"S": rows})
                self.assert_nothing_guessed(payload, name)
                self.assertEqual(2, payload["stats"]["rows"])
                self.assertEqual(0, payload["stats"]["with_problems"])
                notes = [entry for entry in payload["skipped"] if entry["reason"] == "note"]
                self.assertEqual(1, len(notes), f"{name}: the legend line must be listed")
                self.assertIn("Lengths are not all in the same unit", notes[0]["label"])

    def test_a_total_row_is_not_the_top_half_of_the_next_table_header(self) -> None:
        payload = self.read(
            {
                "S": [
                    ["Bar mark", "Bar dia", "Length", "Qty"],
                    ["A-01", "16 mm", 2435, 16],
                    ["SUB TOTAL", None, None, 16],
                    ["Mark", "Dia"],
                    ["B-1", 12],
                ]
            }
        )
        incomplete = payload["tables_incomplete"]
        self.assertEqual(1, len(incomplete))
        # The table starts on its own heading row, not on the totals row above it —
        # and it is not given a column headed "16".
        self.assertEqual(4, incomplete[0]["header_row"])
        self.assertIn("diameter_mm", incomplete[0]["has"])
        self.assertEqual(["length_mm", "quantity"], incomplete[0]["missing"])

    # The same book read twice with an answer must stop asking and use the answer.
    def test_answering_a_question_removes_it_and_is_carried_forward(self) -> None:
        sheets = {
            "S": [
                ["Bar Mark", "Col 3", "Cutting Length (mm)", "Qty"],
                ["A1", 12, 2350, 8],
                ["A2", 16, 2950, 4],
            ]
        }
        path = workbook(sheets, os.path.join(self.tmp, "ask.xlsx"))
        first = bbs.parse_file(path)
        self.assertTrue(first["stats"]["questions"] >= 1)
        self.assertEqual({}, first["answers"]["mapping"])
        question = next(
            entry
            for entry in first["attention"]
            if entry.get("kind") == "columns" and entry.get("question")
        )
        column = question["options"][0]["column"]

        answered = bbs.parse_file(path, mapping_override={question["field"]: column})
        self.assertEqual(0, answered["stats"]["questions"])
        self.assertEqual("confirmed", answered["columns"][question["field"]]["match"])
        self.assertEqual("high", answered["columns"][question["field"]]["confidence"])
        self.assertEqual({question["field"]: column}, answered["answers"]["mapping"])
        self.assertEqual(12, answered["stats"]["pieces"])


class ReportedWorkbookTests(unittest.TestCase):
    """The workbook behind the "104 pieces vs 28 pieces" report.

    An operator mapped the columns by hand and got 104 pieces / 23 bars; the
    automatic import of the same file gave 28 pieces / 7 bars, because the second
    block repeats its heading with the quantity name lost and was left out
    altogether. A plan over part of a schedule that still says "optimal" is the
    defect this file exists to prevent, so the whole schedule has to come through
    the automatic path — and the plan built from it has to be the manual plan.

    The layout is reproduced from the report (title, two blocks, a repeated short
    header, two subtotals, the legend lines printed under the table), not taken
    from the file itself, so the fix generalises.

    The operator's actual workbook arrived later and is committed as
    ``messy-import-test.xlsx``; ``RealMessyWorkbookTests`` below runs the real one.
    It turned out to be a *different* shape of the same mess — the second block
    keeps its quantity heading but calls it "Required Qty" — so both stay: one
    shape is a heading that lost a column, the other a heading that worded the
    column differently.
    """

    def setUp(self) -> None:
        self.tmp = tempfile.mkdtemp(prefix="bbs-reported-")
        self.path = workbook(
            {
                "Workshop Register": [
                    ["WORKSHOP REGISTER \u00ae"],
                    ["Axumatic-RebarCut-Messy-Import-Test.xlsx"],
                    [],
                    ["Bar mark", "Bar dia", "Length", "Qty"],
                    ["A-01", "16 mm", "2 435", "16"],
                    ["A-02", "D-16", "3 035", "12"],
                    ["SUB TOTAL", None, None, 28],
                    [],
                    # the repeated header, with the quantity name lost
                    ["Bar mark", "Bar dia", "Length"],
                    ["B-01", "12 mm", "2 350", "64"],
                    ["B-02", "D-12", "2 950", "12"],
                    ["SUB TOTAL", None, None, 76],
                    [],
                    ["1) Lengths are not all in the same unit."],
                    ['2) Quantities may contain text such as "pcs".'],
                    ["3) A repeated header appears before the second block."],
                    ["Subtotal and grand-total lines are included so the reader must skip them."],
                ]
            },
            os.path.join(self.tmp, "messy.xlsx"),
        )

    def test_the_whole_schedule_survives_the_automatic_import(self) -> None:
        payload = bbs.parse_file(self.path)

        # The manual-mapping numbers, from the automatic import.
        self.assertEqual(4, payload["stats"]["rows"])
        self.assertEqual(104, payload["stats"]["pieces"])
        self.assertEqual(261_180, payload["stats"]["total_length_mm"])
        self.assertEqual(0, payload["stats"]["questions"])
        self.assertEqual(0, payload["stats"]["blocks_unread"], "no block may be left out of the plan")
        self.assertEqual(0, payload["stats"]["with_problems"])

        # Ø12: 64 × 2 350 and 12 × 2 950; Ø16: 16 × 2 435 and 12 × 3 035.
        pieces: dict[int, int] = {}
        length_mm: dict[int, int] = {}
        for row in payload["rows"]:
            diameter = row["diameter_mm"]
            pieces[diameter] = pieces.get(diameter, 0) + row["quantity"]
            length_mm[diameter] = length_mm.get(diameter, 0) + row["length_mm"] * row["quantity"]
        self.assertEqual({12: 76, 16: 28}, pieces)
        self.assertEqual({12: 185_800, 16: 75_380}, length_mm)

        # The quantity of the second block was not guessed: the heading four rows
        # above it was used, and the preview says so.
        self.assertEqual("Qty", payload["columns"]["quantity"]["header"])
        borrowed = [entry for entry in payload["attention"] if entry["code"] == "columns_borrowed"]
        self.assertEqual(["quantity"], borrowed[0]["fields"])

        # The legend lines are commentary and are listed as such; the two subtotals
        # are arithmetic. Neither is a bar and neither is a question.
        self.assertEqual(
            [(7, "summary"), (12, "summary"), (14, "note"), (15, "note"), (16, "note"), (17, "note")],
            [(entry["source_row"], entry["reason"]) for entry in payload["skipped"]],
        )

    def test_the_plan_from_the_automatic_import_is_the_manual_plan(self) -> None:
        from optimizer.solver import solve_job

        payload = bbs.parse_file(self.path)
        lengths: dict[tuple[int, str], dict[int, int]] = {}
        for row in payload["rows"]:
            if row["problems"]:
                continue
            key = (row["diameter_mm"], row["grade"] or "")
            bucket = lengths.setdefault(key, {})
            bucket[row["length_mm"]] = bucket.get(row["length_mm"], 0) + (row["quantity"] or 0)

        groups = [
            {
                "diameter": diameter,
                "grade": grade,
                "lengths": sorted(bucket),
                "quantities": [bucket[length] for length in sorted(bucket)],
            }
            for (diameter, grade), bucket in sorted(lengths.items())
        ]
        result = solve_job(groups, stock_len=12_000, kerf=5, trim=20, min_reusable=1_000)

        # 23 bars: Ø12 16, Ø16 7 — the manual plan, to the bar.
        self.assertEqual(23, result["totals"]["bars_used"])
        per_diameter = {group["diameter"]: group["bars_used"] for group in result["groups"]}
        self.assertEqual({12: 16, 16: 7}, per_diameter)
        self.assertAlmostEqual(94.63, result["totals"]["utilisation_pct"], places=2)
        for group in result["groups"]:
            self.assertEqual("PROVEN_OPTIMAL", group["optimality"])


MESSY = ROOT / "tests" / "fixtures" / "bbs" / "messy-import-test.xlsx"


class RealMessyWorkbookTests(unittest.TestCase):
    """The workbook the operator sent, not a reconstruction of it.

    ``messy-import-test.xlsx`` is one file out of "thousands of users and more
    thousands of messy files", so what it must prove is the *general* reading, not
    a special case: a title block and a metadata block at the top, two blocks that
    word the same columns differently ("Required Qty" then "Quantity", "Rebar
    Dia." then "Bar dia"), lengths written in three units ("2.35 m", "2,950 mm",
    "243.5 cm"), counts written with their unit in the text ("12 pcs", "16 No."),
    a UOM column that repeats it, two subtotals, a grand total, a merged notes
    heading and four legend lines — one of which is a sentence about subtotals and
    is a note, not arithmetic.

    The answer is the same as the operator's own take-off: 104 pieces, 261.18 m,
    23 bars at 94.63 %. The import may not ask a question here and may not leave a
    block out, because there is nothing in this file a reader could not know.
    """

    def test_every_block_is_read_and_nothing_is_left_over(self) -> None:
        payload = bbs.parse_file(str(MESSY))

        stats = payload["stats"]
        self.assertEqual(4, stats["rows"])
        self.assertEqual(104, stats["pieces"])
        self.assertEqual(261_180, stats["total_length_mm"])
        self.assertEqual(0, stats["questions"])
        self.assertEqual(0, stats["blocks_unread"], "no block may be left out of the plan")
        self.assertEqual(0, stats["with_problems"])

        # Two blocks, both read: the first is named "Required Qty"/"Rebar Dia.",
        # the second "Quantity"/"Bar dia".
        self.assertEqual([6, 10], [table["header_row"] for table in payload["tables"]])
        self.assertEqual(
            [(8, 9), (12, 24)],
            [(table["first_data_row"], table["last_data_row"]) for table in payload["tables"]],
            "the two blocks start on rows 8 and 12; the second runs on to the notes",
        )
        self.assertEqual([], payload["tables_incomplete"])

        pieces: dict[int, int] = {}
        length_mm: dict[int, int] = {}
        for row in payload["rows"]:
            diameter = row["diameter_mm"]
            pieces[diameter] = pieces.get(diameter, 0) + row["quantity"]
            length_mm[diameter] = length_mm.get(diameter, 0) + row["length_mm"] * row["quantity"]
        self.assertEqual({12: 76, 16: 28}, pieces)
        self.assertEqual({12: 185_800, 16: 75_380}, length_mm)

    def test_three_units_and_three_words_for_a_count_are_all_read(self) -> None:
        payload = bbs.parse_file(str(MESSY))

        self.assertEqual(
            [(2350, 64), (2950, 12), (2435, 16), (3035, 12)],
            [(row["length_mm"], row["quantity"]) for row in payload["rows"]],
            "2.35 m, 2,950 mm, 243.5 cm and 3.035 m; 64, '12 pcs', '16 No.' and 12",
        )
        # Every cell said its own unit, so no question about metres against
        # millimetres was needed and none was asked.
        self.assertEqual("cell", payload["units"]["source"])

    def test_the_headings_are_understood_though_they_carry_extra_words(self) -> None:
        columns = bbs.parse_file(str(MESSY))["columns"]

        self.assertEqual(("Required Qty", "contains"), (columns["quantity"]["header"], columns["quantity"]["match"]))
        self.assertEqual(("Rebar Dia.", "contains"), (columns["diameter_mm"]["header"], columns["diameter_mm"]["match"]))
        self.assertEqual("high", columns["quantity"]["confidence"])
        self.assertEqual("high", columns["diameter_mm"]["confidence"])

    def test_subtotals_are_arithmetic_and_the_notes_are_notes(self) -> None:
        payload = bbs.parse_file(str(MESSY))

        # 15, 16 and 18 are the two diameter subtotals and the grand total. 20 is
        # the notes heading and 21–24 are the legend lines — including the one that
        # *starts* with the word "Subtotal" and is a sentence about subtotals, not
        # a subtotal. It must not be listed as the sheet's arithmetic.
        self.assertEqual(
            [
                (15, "summary"),
                (16, "summary"),
                (18, "summary"),
                (20, "note"),
                (21, "note"),
                (22, "note"),
                (23, "note"),
                (24, "note"),
            ],
            [(entry["source_row"], entry["reason"]) for entry in payload["skipped"]],
        )

    def test_the_plan_from_the_import_is_the_operators_own_plan(self) -> None:
        from optimizer.solver import solve_job

        payload = bbs.parse_file(str(MESSY))
        lengths: dict[tuple[int, str], dict[int, int]] = {}
        for row in payload["rows"]:
            key = (row["diameter_mm"], row["grade"] or "")
            bucket = lengths.setdefault(key, {})
            bucket[row["length_mm"]] = bucket.get(row["length_mm"], 0) + (row["quantity"] or 0)

        groups = [
            {
                "diameter": diameter,
                "grade": grade,
                "lengths": sorted(bucket),
                "quantities": [bucket[length] for length in sorted(bucket)],
            }
            for (diameter, grade), bucket in sorted(lengths.items())
        ]
        result = solve_job(groups, stock_len=12_000, kerf=5, trim=20, min_reusable=1_000)

        self.assertEqual(23, result["totals"]["bars_used"])
        self.assertEqual(
            {12: 16, 16: 7},
            {group["diameter"]: group["bars_used"] for group in result["groups"]},
        )
        self.assertAlmostEqual(94.63, result["totals"]["utilisation_pct"], places=2)
        for group in result["groups"]:
            self.assertEqual("PROVEN_OPTIMAL", group["optimality"])


class HeadingWordingTests(unittest.TestCase):
    """A heading may put words in front of the field's name, and only there.

    "Required Qty" is a quantity and "Rebar Dia." is a diameter: the sheet named
    the column, it just did not name it first. The allowance is small on purpose —
    a row of values ("Ø12 … 6 nos") and a merged band over the columns
    ("FOUNDATION WORKS" over "Bar Mark") must not become column names.
    """

    def setUp(self) -> None:
        self.tmp = tempfile.mkdtemp(prefix="bbs-wording-")

    def read(self, rows: list[list[object]]) -> dict:
        path = make_xlsx(rows, os.path.join(self.tmp, "wording.xlsx"), sheet="BBS")
        return bbs.parse_file(path)

    def test_a_qualified_heading_is_still_that_column(self) -> None:
        payload = self.read(
            [
                ["REBAR TAKE-OFF"],
                ["Bar Mark", "Rebar Dia.", "Cut Length / Required Length", "Required Qty", "UOM"],
                ["A-1", "Ø12", "2.35 m", "64", "pcs"],
                ["A-2", "D12", "2,950 mm", "12 pcs", "No."],
            ]
        )

        self.assertEqual(2, payload["stats"]["rows"])
        self.assertEqual(76, payload["stats"]["pieces"])
        self.assertEqual(0, payload["stats"]["questions"])
        self.assertEqual("contains", payload["columns"]["quantity"]["match"])
        self.assertEqual("contains", payload["columns"]["diameter_mm"]["match"])
        self.assertEqual("high", payload["columns"]["quantity"]["confidence"])

    def test_more_ways_of_wording_the_same_column(self) -> None:
        for heading, field in (
            ("Total Qty", "quantity"),
            ("Cumulative No. of Bars", "quantity"),
            ("Total Cutting Length", "length_mm"),
            ("Steel Bar Diameter", "diameter_mm"),
            ("Quant.", "quantity"),
        ):
            with self.subTest(heading=heading):
                columns = bbs._match_columns([bbs._normalise_header(heading)])[0]
                self.assertIn(field, columns, heading)

    def test_a_row_of_values_does_not_become_a_heading(self) -> None:
        # "Ø12 … 6 nos" names a diameter and a count in the same cells, but it is a
        # bar, not a heading: it must be read as the third row, not lose the table.
        payload = self.read(
            [
                ["BAR MK", "DIA", "LENGTH OF BAR", "NOS"],
                ["B1", 12, 2350, 8],
                [],
                ["B2", 16, 2950, 4],
                ["B3", "Ø12", "3.20 m", "6 nos"],
            ]
        )

        self.assertEqual(3, payload["stats"]["rows"])
        self.assertEqual(18, payload["stats"]["pieces"])
        self.assertEqual([8, 4, 6], [row["quantity"] for row in payload["rows"]])

    def test_a_merged_band_above_the_columns_is_not_a_column_name(self) -> None:
        # "FOUNDATION WORKS" forward-fills across the heading row, so the glued
        # reading of the two rows says "foundation works bar mark" — a band, not a
        # bar mark. The headings must still come from the row below.
        payload = self.read(
            [
                ["FOUNDATION WORKS", None, None, None],
                ["Bar Mark", "Dia (mm)", "Cutting Length (mm)", "Qty"],
                ["A-1", 12, 2350, 64],
                ["A-2", 16, 3035, 12],
            ]
        )

        self.assertEqual(2, payload["stats"]["rows"])
        self.assertEqual(76, payload["stats"]["pieces"])
        self.assertEqual("Bar Mark", payload["columns"]["bar_mark"]["header"])
        self.assertEqual("exact", payload["columns"]["bar_mark"]["match"])

    def test_a_sentence_about_subtotals_is_a_note_and_not_a_subtotal(self) -> None:
        payload = self.read(
            [
                ["Bar Mark", "Dia (mm)", "Cutting Length (mm)", "Qty"],
                ["A-1", 12, 2350, 64],
                ["SUB TOTAL", None, None, 64],
                [],
                ["Notes"],
                ["Subtotal and grand-total lines are included."],
            ]
        )

        self.assertEqual(
            [(3, "summary"), (6, "note")],
            [(entry["source_row"], entry["reason"]) for entry in payload["skipped"]],
        )


class FuzzyHeadingTests(unittest.TestCase):
    """A misspelt heading is a heading, not a reason to ask.

    Schedules are typed by hand by people working quickly: "Quanity",
    "Cuting Length", "Daimeter". Refusing those is refusing the operator's own
    language. The allowance is bounded at both ends — a heading two letters away
    is read, two headings that guess equally well are a question, and a cell
    carrying a number is a bar whatever it spells.
    """

    def setUp(self) -> None:
        self.tmp = tempfile.mkdtemp(prefix="bbs-fuzzy-")

    def read(self, rows: list[list[object]]) -> dict:
        return bbs.parse_file(make_xlsx(rows, os.path.join(self.tmp, "fuzzy.xlsx"), sheet="BBS"))

    def test_a_misspelt_heading_is_understood(self) -> None:
        payload = self.read(
            [
                ["BAR BENDING SCHEDULE"],
                ["Bar Mark", "Daimeter", "Cuting Length", "Quanity"],
                ["A-1", 12, 2350, 64],
                ["A-2", 16, 3035, 12],
            ]
        )

        self.assertEqual(2, payload["stats"]["rows"])
        self.assertEqual(76, payload["stats"]["pieces"])
        self.assertEqual(0, payload["stats"]["questions"])
        self.assertEqual("fuzzy", payload["columns"]["diameter_mm"]["match"])
        self.assertEqual("fuzzy", payload["columns"]["quantity"]["match"])
        # "Cuting Length" is a typo in the qualifier, not in the name: the word
        # "length" is there whole, so it is read as a name with extra words.
        self.assertEqual("contains", payload["columns"]["length_mm"]["match"])
        # A misspelling is not a statement: the column earns its confidence from
        # the values, and here they agree.
        self.assertEqual("high", payload["columns"]["quantity"]["confidence"])

    def test_the_typo_test_never_invents_a_column(self) -> None:
        # A sheet of marks under one misspelt heading has no diameter, no length
        # and no count: the reader refuses instead of reading a schedule out of
        # whatever the fuzzy test would like the heading to be.
        with self.assertRaises(bbs.BbsError) as caught:
            self.read([["Bers"], ["AA-1"], ["AA-2"]])

        self.assertEqual("no_header", caught.exception.code)

    def test_the_numbers_stay_out_of_the_typo_test(self) -> None:
        # "Ø12 … 6 nos" is one letter from nothing; it is a bar, and a row of
        # bars must never be read as a heading.
        payload = self.read(
            [
                ["BAR MK", "DIA", "LENGTH OF BAR", "NOS"],
                ["B1", 12, 2350, 8],
                ["B2", "Ø12", "3.20 m", "6 nos"],
            ]
        )

        self.assertEqual(2, payload["stats"]["rows"])
        self.assertEqual(14, payload["stats"]["pieces"])


class MixedUnitWorkbookRegressionTests(unittest.TestCase):
    """BBS-05-style text cells must not change table or unit scope."""

    def setUp(self) -> None:
        self.tmp = tempfile.mkdtemp(prefix="bbs-mixed-units-")

    def test_unit_suffixed_data_rows_are_not_headings(self) -> None:
        path = make_xlsx(
            [
                ["Bar mark", "Rebar Dia.", "Cut Length / Required Length", "Quanity"],
                ["SR-002-C", "Ø16", "5165mm", "142 pcs"],
                ["SR-003-A", "16 mm", "10070", "143"],
            ],
            os.path.join(self.tmp, "unit-rows.xlsx"),
        )
        payload = bbs.parse_file(path, 0)
        self.assertEqual([2, 3], [row["source_row"] for row in payload["rows"]])
        self.assertEqual([5165, 10070], [row["length_mm"] for row in payload["rows"]])
        self.assertEqual([142, 143], [row["quantity"] for row in payload["rows"]])
        self.assertEqual(2, payload["stats"]["rows"])
        self.assertEqual([], [problem for row in payload["rows"] for problem in row["problems"]])

    def test_units_and_totals_are_scoped_to_sheet_and_block(self) -> None:
        path = make_workbook(
            {
                "Register": [
                    ["Bar mark", "Rebar Dia.", "Cut Length / Required Length", "Quanity"],
                    ["SR-001-C", "10 mm", "4555mm", "222 pcs"],
                    ["SR-002-C", "Ø16", "5165mm", "142 pcs"],
                    ["SR-003-A", "16 mm", "10070", "143"],
                    ["SUB TOTAL", None, None, "507 pcs"],
                    [],
                    ["Bar mark", "Bar dia", "Length", "Quantity"],
                    ["SR-004-C", "10 mm", "2340 mm", "11"],
                    ["SUB TOTAL", None, None, "11 pcs"],
                    ["GRAND TOTAL", None, None, "518"],
                ],
                "Annex": [
                    ["Bar mark", "Diameter", "Cuting Length (m)", "Quantity"],
                    ["A-01", "Ø12", 10.07, "4"],
                    ["A-02", "Ø16", 2.35, "6"],
                    ["TOTAL", None, None, "10"],
                ],
            },
            os.path.join(self.tmp, "mixed-sheets.xlsx"),
        )
        payload = bbs.parse_file(path)
        self.assertEqual(6, payload["stats"]["rows"])
        self.assertEqual(528, payload["stats"]["pieces"])
        self.assertIs(True, payload["stats"]["totals_agree"])
        self.assertEqual(4, payload["stats"]["totals_checked"])
        self.assertEqual(
            [10070, 2350],
            [row["length_mm"] for row in payload["rows"] if row["sheet_name"] == "Annex"],
        )
        self.assertEqual(
            [], [problem for row in payload["rows"] for problem in row["problems"]]
        )
        figures = payload["totals"]["figures"]
        self.assertEqual(
            [("Register", 5, "block"), ("Register", 9, "block"),
             ("Register", 10, "sheet"), ("Annex", 4, "sheet")],
            [(figure["sheet"], figure["source_row"], figure["scope"]) for figure in figures],
        )
        self.assertTrue(all(figure["state"] == "agree" for figure in figures))

    def test_reader_problem_keeps_worksheet_and_source_row(self) -> None:
        path = make_xlsx(
            [
                ["Bar mark", "Diameter", "Cut Length (mm)", "Quantity"],
                ["QA-01", "Ø20", "12600", "12"],
                ["QA-02", "Ø20", "3450", "N/A"],
            ],
            os.path.join(self.tmp, "qa.xlsx"),
            sheet="QA Exceptions",
        )
        payload = bbs.parse_file(path, 0)
        flagged = next(row for row in payload["rows"] if row["problems"])
        self.assertEqual("QA Exceptions", flagged["sheet_name"])
        self.assertEqual(3, flagged["source_row"])
        problem = flagged["problems"][0]
        self.assertEqual("reader", problem["source"])
        self.assertEqual("QA Exceptions", problem["sheet_name"])
        self.assertEqual(3, problem["source_row"])


class TotalsChecksumTests(unittest.TestCase):
    """The sheet's own arithmetic is the check that per-row validation cannot do.

    A block the reader never saw is invisible to every row-level rule: there is no
    bad row, there is a missing one. But the sheet printed its total. Comparing
    that total with what was read catches the failure the operator is most afraid
    of, without a single new question.
    """

    def setUp(self) -> None:
        self.tmp = tempfile.mkdtemp(prefix="bbs-totals-")

    def read(self, rows: list[list[object]]) -> dict:
        return bbs.parse_file(make_xlsx(rows, os.path.join(self.tmp, "totals.xlsx"), sheet="BBS"))

    def test_the_operator_workbook_adds_up(self) -> None:
        payload = bbs.parse_file(str(MESSY))

        self.assertIs(True, payload["stats"]["totals_agree"])
        self.assertEqual(3, payload["stats"]["totals_checked"])
        figures = payload["totals"]["figures"]
        self.assertEqual([76.0, 28.0, 104.0], [figure["value"] for figure in figures])
        self.assertEqual(["agree", "agree", "agree"], [figure["state"] for figure in figures])
        self.assertEqual(["totals_agree"], [entry["code"] for entry in payload["attention"] if entry["kind"] == "totals"])

    def test_a_total_that_does_not_add_up_is_said_out_loud(self) -> None:
        # The sheet says 104 pieces; only the Ø16 block is readable, so 28 pieces
        # were imported. Nothing else in the file complains — this is the check
        # that does.
        payload = self.read(
            [
                ["Bar mark", "Bar dia", "Length", "Qty"],
                ["A-01", "16 mm", "2 435", "16"],
                ["A-02", "D-16", "3 035", "12"],
                ["GRAND TOTAL", None, None, "104 pcs"],
            ]
        )

        self.assertEqual(28, payload["stats"]["pieces"])
        self.assertIs(False, payload["stats"]["totals_agree"])
        note = [entry for entry in payload["attention"] if entry["code"] == "totals_disagree"][0]
        self.assertEqual("warn", note["severity"])
        self.assertEqual(28, note["figures"][0]["expected_pieces"])
        self.assertEqual(104.0, note["figures"][0]["value"])

    def test_a_weight_is_not_a_wrong_count(self) -> None:
        # 284.3 kg is the sheet's own weight line. It agrees with nothing that was
        # read, and it is not a complaint: only counts and lengths are checksums.
        payload = self.read(
            [
                ["Bar mark", "Dia (mm)", "Cutting Length (mm)", "Qty"],
                ["A-1", 12, 2350, 64],
                ["SUB TOTAL", None, None, "64"],
                ["TOTAL WEIGHT", None, None, "284.3"],
                ["TOTAL SCRAP", None, None, "2940"],
            ]
        )

        states = [figure["state"] for figure in payload["totals"]["figures"]]
        self.assertEqual(["agree", "unchecked", "unchecked"], states)
        self.assertIs(True, payload["stats"]["totals_agree"])

    def test_a_stale_number_is_not_a_mistake_in_the_import(self) -> None:
        # A total that is neither a count we could hold nor a length we could sum
        # (a price, an area, an old revision's figure) is left alone.
        payload = self.read(
            [
                ["Bar mark", "Dia (mm)", "Cutting Length (mm)", "Qty"],
                ["A-1", 12, 2350, 64],
                ["TOTAL COST", None, None, "18500.5"],
            ]
        )

        self.assertEqual("unchecked", payload["totals"]["figures"][0]["state"])
        self.assertIsNone(payload["stats"]["totals_agree"])


class NotAScheduleTests(unittest.TestCase):
    """Our own cutting plan is not a schedule, and the reader says so."""

    def setUp(self) -> None:
        self.tmp = tempfile.mkdtemp(prefix="bbs-own-plan-")

    def test_the_plan_this_app_writes_is_named_and_refused(self) -> None:
        path = workbook(
            {
                "Summary": [
                    ["Axumatic RebarCut — cutting plan"],
                    ["Schedule", "shop.xlsx"],
                    ["Bars to buy", 23],
                ],
                "Cutting plan": [["Bar", "Cut list"], [1, "2 435 + 2 435"]],
                "Offcuts": [["Length (mm)"], [2220]],
            },
            os.path.join(self.tmp, "cutting-plan.xlsx"),
        )

        with self.assertRaises(bbs.BbsError) as caught:
            bbs.parse_file(path)

        self.assertEqual("not_a_schedule", caught.exception.code)
        self.assertEqual(
            ["Summary", "Cutting plan", "Offcuts"],
            caught.exception.detail["sheets"],
        )

    def test_a_schedule_with_the_word_plan_in_its_title_is_still_a_schedule(self) -> None:
        path = make_xlsx(
            [
                ["CUTTING PLAN FOR BLOCK A"],
                ["Bar mark", "Dia (mm)", "Cutting Length (mm)", "Qty"],
                ["A-1", 12, 2350, 64],
            ],
            os.path.join(self.tmp, "schedule.xlsx"),
            sheet="BBS",
        )

        self.assertEqual(64, bbs.parse_file(path)["stats"]["pieces"])


class ChildProcessTests(unittest.TestCase):
    """The reader as PHP starts it — a real child process, not `main()` in-process.

    The 2026-12-28 upload failure ("The schedule reader did not return usable
    JSON", E1003) was a deleted `if __name__ == "__main__"` guard: every test
    called `main()` directly, so the module ran, printed nothing and exited 0
    only on a real machine. These tests cross that boundary.
    """

    def run_reader(self, *arguments: str, env: dict[str, str] | None = None) -> object:
        import subprocess

        environment = dict(os.environ)
        environment.update(env or {})
        environment.pop("PYTHONIOENCODING", None) if env is None else None
        return subprocess.run(
            [sys.executable, "-m", "optimizer.bbs", *arguments],
            cwd=str(ROOT),
            capture_output=True,
            text=True,
            env=environment,
            timeout=120,
        )

    def test_inspect_prints_json_to_stdout(self) -> None:
        result = self.run_reader("inspect", "--file", str(REAL), "--out", "-")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("", result.stderr.strip(), "a reader run is silent on stderr")
        payload = json.loads(result.stdout)
        self.assertTrue(payload["ok"])
        self.assertEqual("Reinforcement Schedule", payload["sheets"][0]["name"])
        self.assertEqual(2, payload["sheets"][0]["header"]["row_index"])

    def test_parse_prints_json_without_a_sheet_argument(self) -> None:
        result = self.run_reader("parse", "--file", str(REAL), "--out", "-")

        self.assertEqual(0, result.returncode, result.stderr)
        payload = json.loads(result.stdout)
        self.assertTrue(payload["ok"])
        self.assertEqual(104, payload["stats"]["pieces"])
        self.assertTrue(payload["sheet"]["auto_selected"])

    def test_a_refusal_is_json_on_stdout_with_exit_two(self) -> None:
        result = self.run_reader("parse", "--file", "/nonexistent/nothing.xlsx", "--out", "-")

        self.assertEqual(2, result.returncode)
        payload = json.loads(result.stdout)
        self.assertFalse(payload["ok"])
        self.assertEqual("unreadable_workbook", payload["error"]["code"])

    def test_stdout_is_utf8_even_on_a_windows_console_codepage(self) -> None:
        # A piped stdout on Windows is cp1252, where "Ø" is a lone 0xD8 byte and
        # json_decode() fails. The bytes must be UTF-8 whatever the console says.
        directory = tempfile.mkdtemp()
        path = make_xlsx(
            [
                ["Dia", "Cutting Length (mm)", "Qty"],
                ["Ø12", 2350, 4],
                ["Ø16", 3035, 2],
            ],
            os.path.join(directory, "symbols.xlsx"),
        )

        import subprocess

        result = subprocess.run(
            [sys.executable, "-m", "optimizer.bbs", "parse", "--file", path, "--out", "-"],
            cwd=str(ROOT),
            capture_output=True,
            env={**os.environ, "PYTHONIOENCODING": "cp1252"},
            timeout=120,
        )

        self.assertEqual(0, result.returncode, result.stderr.decode("utf-8", "replace"))
        payload = json.loads(result.stdout.decode("utf-8"))
        self.assertEqual([12, 16], [row["diameter_mm"] for row in payload["rows"]])
        self.assertIn("Ø12", result.stdout.decode("utf-8"), "the symbol survives the pipe")

    def test_every_flag_php_sends_is_accepted(self) -> None:
        result = self.run_reader(
            "parse", "--file", str(REAL), "--sheet", "0",
            "--map", "length_mm=6,quantity=5", "--grade", "B500BWR",
            "--length-unit", "mm", "--out", "-",
        )

        self.assertEqual(0, result.returncode, result.stderr)
        payload = json.loads(result.stdout)
        self.assertEqual(8, payload["stats"]["rows"])
        self.assertEqual("B500BWR", payload["rows"][0]["grade"])
        self.assertEqual("answer", payload["units"]["source"], "a named unit is obeyed")

    def test_writing_to_a_file_is_utf8_too(self) -> None:
        out = os.path.join(tempfile.mkdtemp(), "payload.json")
        result = self.run_reader("parse", "--file", str(REAL), "--out", out, "--grade", "B500BWR")

        self.assertEqual(0, result.returncode, result.stderr)
        payload = json.loads(Path(out).read_text(encoding="utf-8"))
        self.assertEqual(104, payload["stats"]["pieces"])


class CliTests(unittest.TestCase):
    def test_cli_writes_json_and_exit_codes(self) -> None:
        out = os.path.join(tempfile.mkdtemp(), "out.json")
        code = bbs.main(["parse", "--file", str(REAL), "--grade", "B500BWR", "--out", out])
        self.assertEqual(0, code)
        payload = json.loads(Path(out).read_text(encoding="utf-8"))
        self.assertTrue(payload["ok"])
        self.assertEqual(104, payload["stats"]["pieces"])

        bad = os.path.join(tempfile.mkdtemp(), "bad.json")
        code = bbs.main(["parse", "--file", "/nonexistent/file.xlsx", "--out", bad])
        self.assertEqual(2, code)
        payload = json.loads(Path(bad).read_text(encoding="utf-8"))
        self.assertFalse(payload["ok"])
        self.assertEqual("unreadable_workbook", payload["error"]["code"])

    def test_inspect_cli(self) -> None:
        out = os.path.join(tempfile.mkdtemp(), "inspect.json")
        self.assertEqual(0, bbs.main(["inspect", "--file", str(REAL), "--out", out]))
        payload = json.loads(Path(out).read_text(encoding="utf-8"))
        self.assertEqual("Reinforcement Schedule", payload["sheets"][0]["name"])


class ScaleTests(unittest.TestCase):
    """A real building is thousands of rows, not eight.

    The customer's fixture proves the layout is read correctly; these prove the
    reader still is at the size a schedule actually reaches, and that the caps in
    `bbs` are enforced rather than hoped for. Timings for the same generated
    files are recorded in `docs/BENCHMARKS.md` §7 (`tools/benchmark_parse.py`);
    nothing here asserts a duration, because a timing assertion fails on a busy
    machine and teaches nobody anything.
    """

    def _write(self, grid: list[list[object]], suffix: str) -> str:
        directory = tempfile.mkdtemp()
        path = os.path.join(directory, "large-schedule" + suffix)
        if suffix == ".csv":
            gen_schedule.write_csv(grid, path)
        else:
            gen_schedule.write_xlsx(grid, path)
        return path

    def test_two_thousand_rows_parse_completely(self) -> None:
        grid = gen_schedule.rows(2000)
        path = self._write(grid, ".csv")

        payload = bbs.parse_file(path)

        self.assertEqual(2, payload["header"]["row_index"], "the header is on row 3")
        self.assertEqual(2000, payload["stats"]["rows"], "the TOTAL footer must not be imported")
        self.assertEqual(2000, payload["stats"]["clean"])
        expected = sum(int(row[5]) for row in grid[3:-1])
        self.assertEqual(expected, payload["stats"]["pieces"])
        self.assertEqual(0, payload["stats"]["pieces_flagged"], "nothing in a clean schedule is flagged")

        # Every row keeps its own numbers: no drift, no off-by-one at the ends.
        first, last = payload["rows"][0], payload["rows"][-1]
        self.assertEqual(4, first["source_row"], "the first data row is sheet row 4, as Excel numbers it")
        self.assertEqual("F1", first["member_ref"])
        self.assertEqual(16, first["diameter_mm"])
        self.assertEqual(int(grid[3][6]), first["length_mm"])
        self.assertEqual(int(grid[3][5]), first["quantity"])
        self.assertEqual(2003, last["source_row"])
        self.assertEqual("F500", last["member_ref"])
        self.assertEqual(int(grid[-2][6]), last["length_mm"])
        self.assertEqual(int(grid[-2][5]), last["quantity"])

    def test_two_thousand_rows_from_a_workbook_match_the_csv(self) -> None:
        grid = gen_schedule.rows(2000)
        from_csv = bbs.parse_file(self._write(grid, ".csv"))
        from_xlsx = bbs.parse_file(self._write(grid, ".xlsx"))

        self.assertEqual(from_csv["stats"], from_xlsx["stats"])
        self.assertEqual(
            [row["length_mm"] for row in from_csv["rows"]],
            [row["length_mm"] for row in from_xlsx["rows"]],
        )

    def test_the_row_cap_is_enforced_not_hoped_for(self) -> None:
        # MAX_ROWS is the guard against a 100 000-row dump. Feed it more than the
        # cap and the reader must stop at the cap, not read the whole thing.
        rows = bbs.MAX_ROWS + 40
        path = self._write(gen_schedule.rows(rows), ".csv")

        name, grid = bbs.read_grid(path)

        self.assertEqual(bbs.MAX_ROWS, len(grid), "read_grid must stop at MAX_ROWS")
        self.assertEqual(0, bbs.parse_file(path)["stats"]["with_problems"])

    def test_the_generator_refuses_a_half_footing(self) -> None:
        # Four bars per footing: a row count that is not a multiple of four would
        # build a schedule no engineer would send, and hide an off-by-one.
        with self.assertRaises(ValueError):
            gen_schedule.rows(2001)
        with self.assertRaises(ValueError):
            gen_schedule.rows(2)


if __name__ == "__main__":
    unittest.main()
