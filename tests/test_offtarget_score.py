"""Tests for tools/offtarget_score.py.

The CFD cases are the reference implementation's own doctest vectors
(cfd-score-calculator.py as distributed with CRISPOR), so a drift in the weight
tables or in the key construction shows up here rather than in a results page.

The MIT cases are hand-derived from the published formula, small enough to
check by eye, which is the point: they test the transcription rather than
restate it.

Run from the repository root:

    python -m unittest discover -s tests
"""

import json
import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "tools"))

import offtarget_score as ots  # noqa: E402


class CfdScoreTests(unittest.TestCase):
    """Vectors from the Doench-lab reference implementation."""

    CASES = [
        ("GGGGGGGGGGGGGGGGGGGGGGG", "GGGGGGGGGGGGGGGGGGGGGGG", 1.0),
        ("GGGGGGGGGGGGGGGGGGGGGGG", "GGGGGGGGGGGGGGGGGAAAGGG", 0.4635989007074176),
        ("GGGGGGGGGGGGGGGGGGGGGGG", "AAAAGAGAGGGGGGGGGGGGGGG", 0.5140384614450001),
        ("ATGGTCGGACTCCCTGCCAGAGG", "ATGGTGGGACTCCCTGCCAGAGG", 0.5),
        ("ATGGTCGGACTCCCTGCCAGAGG", "ATGATCCAAATCCCTGCCAGAGG", 0.53625000020625),
        ("ATGTGGAGATTGCCACCTACCGG", "ATCTGGAGATTGCCACCTACAGG", 0.384615385),
    ]

    def test_reference_vectors(self):
        for guide, off, expected in self.CASES:
            with self.subTest(off=off):
                self.assertAlmostEqual(ots.cfd_score(guide, off), expected, places=9)

    def test_weight_tables_are_complete(self):
        mm, pam = ots.load_cfd_weights()
        # 12 mismatch pairs (4 guide bases x 4 genome bases, minus the 4
        # matches) across 20 spacer positions, and every NN PAM dinucleotide.
        self.assertEqual(len(mm), 240)
        self.assertEqual(len(pam), 16)
        self.assertEqual(pam["GG"], 1.0)

    def test_withheld_rather_than_guessed(self):
        # Wrong length, and a non-ACGT base, are both "not computable" -- never
        # silently zero, which would read as a safe guide.
        self.assertIsNone(ots.cfd_score("GGGGGGGGGGGGGGGGGGGG", "GGGGGGGGGGGGGGGGGGGG"))
        self.assertIsNone(ots.cfd_score("GGGGGGGGGGGGGGGGGGGGGGG", "GGGGGGGGGGGGGGGGNGGGGGG"))


class MitScoreTests(unittest.TestCase):

    GUIDE = "ACGTACGTACGTACGTACGT"

    def _with_mismatch_at(self, *positions):
        """Copy of GUIDE differing at the given 1-based positions."""
        bases = list(self.GUIDE)
        for p in positions:
            bases[p - 1] = "T" if bases[p - 1] != "T" else "A"
        return "".join(bases)

    def test_perfect_match_is_100(self):
        self.assertAlmostEqual(ots.mit_hit_score(self.GUIDE, self.GUIDE), 100.0)

    def test_zero_weight_position_does_not_penalise(self):
        # Position 1 carries weight 0 in the Hsu matrix.
        off = self._with_mismatch_at(1)
        self.assertAlmostEqual(ots.mit_hit_score(self.GUIDE, off), 100.0)

    def test_single_mismatch_uses_its_position_weight(self):
        # Position 3, weight 0.014 -> (1 - 0.014) * 1 * 1 * 100
        off = self._with_mismatch_at(3)
        self.assertAlmostEqual(ots.mit_hit_score(self.GUIDE, off), 98.6, places=10)

    def test_two_adjacent_mismatches(self):
        # Positions 6 and 7, weights 0.395 and 0.317.
        #   score1 = 0.605 * 0.683
        #   score2 = 1 / (((19 - 1) / 19) * 4 + 1)
        #   score3 = 1 / 2**2
        off = self._with_mismatch_at(6, 7)
        expected = 0.605 * 0.683 * (1.0 / (((19 - 1) / 19.0) * 4 + 1)) * 0.25 * 100
        self.assertAlmostEqual(ots.mit_hit_score(self.GUIDE, off), expected, places=10)

    def test_aggregate_specificity(self):
        self.assertEqual(ots.aggregate_specificity(0.0), 100)
        self.assertEqual(ots.aggregate_specificity(100.0), 50)


class ParseCasOffinderTests(unittest.TestCase):

    SIX_COLUMN = (
        "GGCCGACCTGTCGCTGACGCNNN\tchr8\t49679\tGGgCatCCTGTCGCaGACaCAGG\t+\t5\n"
        "GGCCGACCTGTCGCTGACGCNNN\tchr8\t599935\ttGCCGtCtTcTCcCTGACGCCAG\t-\t5\n"
    )

    NINE_COLUMN = (
        "q1\tX\tGGCCGACCTGTCGCTGACGCNNN\tGGgCatCCTGTCGCaGACaCAGG\tchr8\t49679\t+\t5\t0\n"
    )

    def test_six_column_layout(self):
        hits = ots.parse_casoffinder(self.SIX_COLUMN.splitlines(True))
        self.assertEqual(len(hits), 2)
        self.assertEqual(hits[0].chrom, "chr8")
        self.assertEqual(hits[0].position, 49679)
        self.assertEqual(hits[0].strand, "+")
        self.assertEqual(hits[0].mismatches, 5)
        self.assertEqual(hits[0].sequence, "GGGCATCCTGTCGCAGACACAGG")
        self.assertEqual(hits[1].strand, "-")

    def test_nine_column_layout(self):
        hits = ots.parse_casoffinder(self.NINE_COLUMN.splitlines(True))
        self.assertEqual(len(hits), 1)
        self.assertEqual(hits[0].chrom, "chr8")
        self.assertEqual(hits[0].position, 49679)
        self.assertEqual(hits[0].mismatches, 5)

    def test_blank_and_comment_lines_ignored(self):
        hits = ots.parse_casoffinder(["\n", "# a comment\n", "garbage\n"])
        self.assertEqual(hits, [])


class ScoreJobTests(unittest.TestCase):

    SPACER = "ATGGTCGGACTCCCTGCCAG"
    PATTERN = SPACER + "NNN"

    def _spec(self, pam="NGG"):
        return {
            "genome": {"accession": "GCA_001433935", "common": "Rice (japonica)"},
            "pam_pattern": pam,
            "max_mismatches": 4,
            "queries": [{
                "spacer": self.SPACER,
                "pattern": self.PATTERN,
                "uses": [{"program": 1, "role": "pegRNA spacer"}],
            }],
        }

    def _hits(self):
        return ots.parse_casoffinder([
            # the intended site: a perfect match
            "%s\tchr1\t999\t%sAGG\t+\t0\n" % (self.PATTERN, self.SPACER),
            # one real off-target, two mismatches
            "%s\tchr3\t5000\tATGATCCAAATCCCTGCCAGAGG\t-\t4\n" % self.PATTERN,
        ])

    def test_perfect_match_excluded_from_the_sums(self):
        out = ots.score_job(self._spec(), self._hits())
        q = out["queries"][0]
        self.assertEqual(q["perfect_matches"], 1)
        self.assertEqual(q["total_sites"], 2)
        self.assertEqual(q["counts"], {"0": 1, "4": 1})
        # The perfect match carries no score of its own.
        perfect = [s for s in q["sites"] if s["mismatches"] == 0][0]
        self.assertNotIn("cfd", perfect)
        self.assertNotIn("mit", perfect)

    def test_positions_are_one_based(self):
        out = ots.score_job(self._spec(), self._hits())
        positions = sorted(s["position"] for s in out["queries"][0]["sites"])
        self.assertEqual(positions, [1000, 5001])

    def test_cfd_reported_for_ngg_twenty_mer(self):
        out = ots.score_job(self._spec(), self._hits())
        q = out["queries"][0]
        self.assertTrue(out["scoring"]["cfd"])
        self.assertIsNotNone(q["cfd_specificity"])
        offsite = [s for s in q["sites"] if s["mismatches"] == 4][0]
        self.assertAlmostEqual(offsite["cfd"], 0.53625, places=5)
        self.assertEqual(offsite["mismatch_positions"], [4, 7, 8, 10])

    def test_cfd_withheld_for_a_non_ngg_pam(self):
        out = ots.score_job(self._spec(pam="NG"), self._hits())
        self.assertFalse(out["scoring"]["cfd"])
        self.assertIsNone(out["queries"][0]["cfd_specificity"])
        self.assertIn("20 nt spacer", out["scoring"]["cfd_withheld_because"])

    def test_seed_mismatches_counted_pam_proximal(self):
        out = ots.score_job(self._spec(), self._hits())
        offsite = [s for s in out["queries"][0]["sites"] if s["mismatches"] == 4][0]
        # Mismatches at 4, 7, 8, 10; the PAM-proximal seed is positions 9-20,
        # so only the one at 10 counts -- 8 sits just outside it.
        self.assertEqual(offsite["seed_mismatches"], 1)


if __name__ == "__main__":
    unittest.main()
