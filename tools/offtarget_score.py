#!/usr/bin/env python3
"""Score Cas-OFFinder hits for PROpeg.

Reads a job spec written by the PHP worker and the raw Cas-OFFinder output,
and emits one JSON document with per-site and per-guide specificity scores.

    python3 tools/offtarget_score.py --spec spec.json --hits raw.tsv --out scored.json

Two published scores are reported, both calibrated for SpCas9 in human cells:

  CFD  Cutting Frequency Determination, Doench et al. 2016. A product of
       per-mismatch weights and a PAM weight, 0-1 per site. Meaningful only
       for a 20 nt spacer with an NGG PAM, because the weight tables are
       indexed by spacer position 1-20 and by the GG dinucleotide; for any
       other geometry it is withheld rather than approximated.

  MIT  The Hsu et al. 2013 "hit score", 0-100 per site, combining
       position weights, the mean spacing of mismatches and their number.
       Tolerant of other spacer lengths (the reference implementation pads or
       trims), so it is reported with an 'approximate' flag instead.

Guide-level specificity uses the familiar 100/(100 + sum of hit scores) for
both, which is what CRISPOR reports by default, so a PROpeg number can be
compared with a CRISPOR one for the same guide. Perfect matches are left out
of both sums and counted separately: one of them is normally the intended
target, and a prime editor is not "unspecific" for editing the site it was
designed against.

Nothing here talks to the network or to a genome; it is pure arithmetic over
the two inputs, which keeps it unit-testable without Cas-OFFinder installed.
"""

from __future__ import annotations

import argparse
import json
import os
import sys
from typing import Dict, Iterable, List, Optional, Sequence, Tuple

DATA_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), "offtarget_data")

# Hsu et al. 2013, position weights 1-20 (5' to 3'). See offtarget_data/SOURCE.md.
MIT_POSITION_WEIGHTS = [
    0.0, 0.0, 0.014, 0.0, 0.0, 0.395, 0.317, 0.0, 0.389, 0.079,
    0.445, 0.508, 0.613, 0.851, 0.732, 0.828, 0.615, 0.804, 0.685, 0.583,
]

# PAM-proximal window treated as the seed. A mismatch inside it is far more
# likely to abolish binding, so it is counted separately for the user rather
# than folded into a single number.
SEED_LENGTH = 12

#: Most sites kept per guide in the output. A guide with more than this many
#: hits is already disqualified; the counts stay exact, only the listing is cut.
MAX_SITES_PER_GUIDE = 1000

COMPLEMENT = {"A": "T", "C": "G", "G": "C", "T": "A", "U": "A"}


def revcomp(seq: str) -> str:
    return "".join(COMPLEMENT[b] for b in reversed(seq))


# --------------------------------------------------------------------------
# CFD
# --------------------------------------------------------------------------

_cfd_cache: Optional[Tuple[Dict[str, float], Dict[str, float]]] = None


def load_cfd_weights(data_dir: str = DATA_DIR) -> Tuple[Dict[str, float], Dict[str, float]]:
    """Mismatch and PAM weight tables, read once and memoised."""
    global _cfd_cache
    if _cfd_cache is None:
        with open(os.path.join(data_dir, "cfd_mismatch_weights.json"), encoding="utf-8") as fh:
            mm = json.load(fh)
        with open(os.path.join(data_dir, "cfd_pam_weights.json"), encoding="utf-8") as fh:
            pam = json.load(fh)
        _cfd_cache = (mm, pam)
    return _cfd_cache


def cfd_score(guide23: str, offtarget23: str, data_dir: str = DATA_DIR) -> Optional[float]:
    """CFD for a 23 nt guide+NGG against a 23 nt genomic site, or None.

    None means "not computable here", not "zero": a non-ACGT base anywhere, or
    a length other than 23, leaves the weight tables undefined.
    """
    guide = guide23.upper()
    off = offtarget23.upper()
    if len(guide) != 23 or len(off) != 23:
        return None
    if any(b not in "ACGT" for b in guide) or any(b not in "ACGT" for b in off):
        return None

    mm_scores, pam_scores = load_cfd_weights(data_dir)
    wt = guide.replace("T", "U")
    sg = off[:20].replace("T", "U")
    pam = off[-2:]

    score = 1.0
    for i, base in enumerate(sg):
        if wt[i] == base:
            continue
        key = "r" + wt[i] + ":d" + revcomp(base.replace("U", "T")) + "," + str(i + 1)
        score *= mm_scores[key]
    return score * pam_scores[pam]


# --------------------------------------------------------------------------
# MIT / Hsu
# --------------------------------------------------------------------------


def mit_hit_score(guide: str, offtarget: str) -> float:
    """Hsu et al. 2013 single-hit score, 0-100, for spacers only (no PAM).

    Mirrors the reference implementation's handling of non-20 nt guides: a
    longer guide keeps its last 20 nt, a 19 nt guide is padded at the 5' end
    (position 1 carries no weight anyway), and anything shorter starts partway
    into the weight vector.
    """
    g = guide.upper()
    o = offtarget.upper()
    if len(g) != len(o):
        raise ValueError("guide and off-target must be the same length")

    matrix_start = 0
    max_dist = 19
    if len(g) > 20:
        g, o = g[-20:], o[-20:]
    elif len(g) == 19:
        g, o = "A" + g, "A" + o
    elif len(g) < 19:
        matrix_start = 20 - len(g)
        max_dist = len(g) - 1

    dists: List[int] = []
    mm_count = 0
    last_mm: Optional[int] = None
    score1 = 1.0
    for pos in range(matrix_start, len(g)):
        if g[pos] != o[pos]:
            mm_count += 1
            if last_mm is not None:
                dists.append(pos - last_mm)
            score1 *= 1 - MIT_POSITION_WEIGHTS[pos]
            last_mm = pos

    if mm_count < 2:
        score2 = 1.0
    else:
        avg_dist = sum(dists) / len(dists)
        score2 = 1.0 / (((max_dist - avg_dist) / float(max_dist)) * 4 + 1)

    score3 = 1.0 if mm_count == 0 else 1.0 / (mm_count ** 2)
    return score1 * score2 * score3 * 100


def aggregate_specificity(hit_sum: float) -> int:
    """100/(100 + sum of hit scores), as a whole percentage."""
    return int(round((100.0 / (100.0 + hit_sum)) * 100))


# --------------------------------------------------------------------------
# Cas-OFFinder output
# --------------------------------------------------------------------------


class Hit:
    __slots__ = ("pattern", "chrom", "position", "sequence", "strand", "mismatches")

    def __init__(self, pattern, chrom, position, sequence, strand, mismatches):
        self.pattern = pattern
        self.chrom = chrom
        self.position = position
        self.sequence = sequence
        self.strand = strand
        self.mismatches = mismatches


def parse_casoffinder(lines: Iterable[str]) -> List[Hit]:
    """Parse Cas-OFFinder output, tolerating both layouts it emits.

    Cas-OFFinder 2.x writes six columns:
        pattern, chromosome, 0-based position, matched sequence, strand, mismatches
    Cas-OFFinder 3.x writes nine, and not merely by adding to the ends -- it
    also swaps the middle pair:
        id, bulge type, crRNA, matched sequence, chromosome, position, strand,
        mismatches, bulge size

    Rather than pin a version, both are read relative to the strand column (the
    one holding a bare + or -) and told apart by which neighbour parses as an
    integer position. A chromosome name never does.
    """
    hits: List[Hit] = []
    for raw in lines:
        line = raw.rstrip("\n")
        if not line.strip() or line.startswith("#"):
            continue
        cols = line.split("\t")
        if len(cols) < 6:
            cols = line.split()
        if len(cols) < 6:
            continue
        strand_idx = None
        for i, c in enumerate(cols):
            if c in ("+", "-"):
                strand_idx = i
                break
        if strand_idx is None or strand_idx < 4 or strand_idx + 1 >= len(cols):
            continue
        try:
            mismatches = int(cols[strand_idx + 1])
        except ValueError:
            continue

        # (position, chromosome, sequence) offsets from the strand column, for
        # the 2.x layout first and the 3.x layout second.
        for pos_off, chrom_off, seq_off in ((-2, -3, -1), (-1, -2, -3)):
            try:
                position = int(cols[strand_idx + pos_off])
            except ValueError:
                continue
            # Cas-OFFinder echoes the whole FASTA header as the sequence
            # name, and Ensembl's headers carry a description -- "1
            # dna:chromosome chromosome:TAIR10:1:1:30427671:1 REF". Everything
            # downstream wants the name alone, which by the usual convention
            # is the text up to the first space.
            chrom = cols[strand_idx + chrom_off].split()[0] if cols[strand_idx + chrom_off].strip() else ""
            hits.append(Hit(
                pattern=cols[strand_idx - 4].upper(),
                chrom=chrom,
                position=position,
                sequence=cols[strand_idx + seq_off].upper(),
                strand=cols[strand_idx],
                mismatches=mismatches,
            ))
            break
    return hits


def mismatch_positions(spacer: str, site_spacer: str) -> List[int]:
    """1-based positions, 5' to 3', where the site differs from the spacer."""
    return [i + 1 for i, (a, b) in enumerate(zip(spacer.upper(), site_spacer.upper())) if a != b]


# --------------------------------------------------------------------------
# Driver
# --------------------------------------------------------------------------


def score_job(spec: dict, hits: Sequence[Hit], data_dir: str = DATA_DIR) -> dict:
    pam_pattern = (spec.get("pam_pattern") or "").upper()
    queries = spec.get("queries") or []

    by_pattern: Dict[str, List[Hit]] = {}
    for hit in hits:
        by_pattern.setdefault(hit.pattern, []).append(hit)

    out_queries = []
    cfd_usable_anywhere = False

    for q in queries:
        spacer = (q.get("spacer") or "").upper()
        pattern = (q.get("pattern") or "").upper()
        raw_hits = by_pattern.get(pattern, [])
        slen = len(spacer)

        # CFD needs exactly the geometry its weight tables were built on.
        cfd_ok = slen == 20 and pam_pattern == "NGG"
        if cfd_ok:
            cfd_usable_anywhere = True

        counts: Dict[str, int] = {}
        perfect = 0
        mit_sum = 0.0
        cfd_sum = 0.0
        sites = []

        for hit in raw_hits:
            site_spacer = hit.sequence[:slen]
            positions = mismatch_positions(spacer, site_spacer)
            key = str(hit.mismatches)
            counts[key] = counts.get(key, 0) + 1

            site = {
                "chrom": hit.chrom,
                # Cas-OFFinder reports 0-based starts; everything the user sees
                # is 1-based, like a genome browser.
                "position": hit.position + 1,
                "strand": hit.strand,
                "sequence": hit.sequence,
                "mismatches": hit.mismatches,
                "mismatch_positions": positions,
                "seed_mismatches": sum(1 for p in positions if p > slen - SEED_LENGTH),
            }

            if hit.mismatches == 0:
                perfect += 1
            else:
                mit = mit_hit_score(spacer, site_spacer)
                site["mit"] = round(mit, 4)
                mit_sum += mit
                if cfd_ok:
                    # The guide's own PAM never enters the CFD product -- only
                    # the site's does -- so reusing the site's PAM to build a
                    # 23-mer is exact, and saves threading an on-target PAM
                    # through a query that several programs may share.
                    value = cfd_score(spacer + hit.sequence[slen:], hit.sequence, data_dir)
                    if value is not None:
                        site["cfd"] = round(value, 6)
                        cfd_sum += value
            sites.append(site)

        sites.sort(key=lambda s: (s["mismatches"], -s.get("cfd", s.get("mit", 0.0) / 100.0)))
        truncated = max(0, len(sites) - MAX_SITES_PER_GUIDE)

        out_queries.append({
            "spacer": spacer,
            "pattern": pattern,
            "uses": q.get("uses") or [],
            "counts": counts,
            "total_sites": len(sites),
            "perfect_matches": perfect,
            "mit_specificity": aggregate_specificity(mit_sum),
            "mit_approximate": slen != 20,
            "cfd_specificity": aggregate_specificity(cfd_sum) if cfd_ok else None,
            "sites": sites[:MAX_SITES_PER_GUIDE],
            "sites_truncated": truncated,
        })

    return {
        "genome": spec.get("genome"),
        "pam_pattern": pam_pattern,
        "max_mismatches": spec.get("max_mismatches"),
        "scoring": {
            "cfd": cfd_usable_anywhere,
            "cfd_withheld_because": None if cfd_usable_anywhere else
                "CFD weights are defined only for a 20 nt spacer with an NGG PAM.",
            "seed_length": SEED_LENGTH,
        },
        "queries": out_queries,
    }


def main(argv: Sequence[str]) -> int:
    ap = argparse.ArgumentParser(description="Score Cas-OFFinder hits for PROpeg.")
    ap.add_argument("--spec", required=True, help="job spec JSON written by the worker")
    ap.add_argument("--hits", required=True, help="raw Cas-OFFinder output")
    ap.add_argument("--out", required=True, help="where to write the scored JSON")
    args = ap.parse_args(argv[1:])

    with open(args.spec, encoding="utf-8") as fh:
        spec = json.load(fh)
    with open(args.hits, encoding="utf-8") as fh:
        hits = parse_casoffinder(fh)

    result = score_job(spec, hits)
    with open(args.out, "w", encoding="utf-8") as fh:
        json.dump(result, fh)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
