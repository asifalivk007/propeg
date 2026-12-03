"""Regression tests for PE3/PE3b nicking-sgRNA selection (peg_core.build_nick_entries).

Pins the behaviour fixed after a real run returned a PE3b nick at +0 nt from the
pegRNA nick -- two opposed nicks at the same position, i.e. a blunt double-strand
break rather than a pair of nicks.

Run from the repository root:

    python -m unittest discover -s tests
"""

import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import peg_core as pc  # noqa: E402


# A target built so that one forward program (cut_position 37) has exactly three
# reachable nicking candidates: PE3 at +50, and edit-specific PE3b candidates at
# 0 nt (the blunt-DSB case) and -5 nt (the correct pick).
NOTATION = (
    "atcatcatcatcatcatcatcatcatcctcaccatcat(G/T)aaggtcatcatcatcatcatcat"
    "catcatcatcatcatcatccccatcatcatcatcatcatcatcatcat"
)

BASE_PARAMS = {
    "Input_Sequence": NOTATION,
    "PAM": "NGG",
    "CutToPAM": "-3",
    "OnTargetLength": "20",
    "PE_Window": "1-20",
    "PBS_Length": "7-16",
    "PBS_CG_Content": "0-100",
    "TM_Best": "30",
    "RT_Length": "7-16",
    "Tm_model": "True",
    "Exclude_LastG_in_RT": "True",
    "OnTarget_CG_Content": "0-100",
    "CCNNGG_model": "True",
    "Nick_Model": "Both",
    "Nick_Distance": "40-100",
    "UpstreamPrimer5": "TTGTGCAGATGATCCGTGGCG",
    "UpstreamPrimer3": "GTTTAAGAGCTATGCTGG",
    "DownstreamPrimer5": "CTATGACCATGATTACGCCAAGCTTAAAAAAA",
    "DownstreamPrimer3": "GCACCGACTCGGTGCCAC",
}


def design(**overrides):
    """Run the forward-strand pipeline and return its single program."""
    params_dict = dict(BASE_PARAMS, **overrides)
    parsed = pc.parse_target(params_dict["Input_Sequence"])
    params = pc.DesignParams.from_param_dict(params_dict)
    run = pc.run_one_strand(parsed, params, "Forward Strand")
    assert len(run.programs) == 1, "fixture should yield exactly one program"
    return run.programs[0]


class TestNickSelection(unittest.TestCase):

    def test_pe3_is_unchanged(self):
        """PE3 still targets ~50 nt and still honours both bounds."""
        nick = design().pe3_nick
        self.assertIsNotNone(nick)
        self.assertEqual(nick.distance, 50)
        self.assertFalse(nick.edit_specific)
        self.assertFalse(nick.elevated_indel_risk)

    def test_pe3b_does_not_return_a_coincident_nick(self):
        """The regression: a 0-nt offset is a blunt DSB and must never be picked."""
        nick = design().pe3b_nick
        self.assertIsNotNone(nick)
        self.assertNotEqual(nick.distance, 0)
        self.assertGreaterEqual(abs(nick.distance), pc.MIN_NICK_SEPARATION)

    def test_pe3b_prefers_the_larger_separation(self):
        """Candidates exist at 0 and -5 nt; the farther one must win."""
        nick = design().pe3b_nick
        self.assertEqual(nick.distance, -5)
        self.assertTrue(nick.edit_specific)

    def test_pe3b_below_nick_min_is_flagged(self):
        """nick_min is not applied to PE3b, so a close nick must carry a warning."""
        self.assertTrue(design().pe3b_nick.elevated_indel_risk)

    def test_pe3b_not_flagged_when_user_sets_no_minimum(self):
        """With nick_min = 0 nothing is below the minimum, but 0 nt is still rejected."""
        nick = design(Nick_Distance="0-100").pe3b_nick
        self.assertEqual(nick.distance, -5)
        self.assertFalse(nick.elevated_indel_risk)

    def test_nick_model_off_returns_nothing(self):
        program = design(Nick_Model="Off")
        self.assertIsNone(program.pe3_nick)
        self.assertIsNone(program.pe3b_nick)


class TestNickDistanceParsing(unittest.TestCase):

    def parse(self, value):
        return pc.DesignParams.from_param_dict(dict(BASE_PARAMS, Nick_Distance=value))

    def test_valid_range(self):
        params = self.parse("40-100")
        self.assertEqual((params.nick_min, params.nick_max), (40, 100))

    def test_zero_minimum_is_allowed(self):
        params = self.parse("0-100")
        self.assertEqual((params.nick_min, params.nick_max), (0, 100))

    def test_missing_key_falls_back(self):
        d = dict(BASE_PARAMS)
        del d["Nick_Distance"]
        params = pc.DesignParams.from_param_dict(d)
        self.assertEqual((params.nick_min, params.nick_max), pc.NICK_RANGE_DEFAULT)

    def test_inverted_range_is_rejected(self):
        # Previously accepted, which silently made PE3 unsatisfiable.
        with self.assertRaises(pc.DesignError):
            self.parse("100-40")

    def test_negative_bound_is_rejected(self):
        with self.assertRaises(pc.DesignError):
            self.parse("-5-100")

    def test_malformed_values_are_rejected(self):
        for bad in ("40-", "abc-100", "40"):
            with self.subTest(value=bad), self.assertRaises(pc.DesignError):
                self.parse(bad)


if __name__ == "__main__":
    unittest.main()
