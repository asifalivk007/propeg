# Off-target scoring weights

## CFD (Cutting Frequency Determination)

`cfd_mismatch_weights.json` (240 entries) and `cfd_pam_weights.json` (16
entries) are the SpCas9 CFD weight tables published with

> Doench JG, Fusi N, Sullender M, *et al.* Optimized sgRNA design to maximize
> activity and minimize off-target effects of CRISPR-Cas9.
> *Nature Biotechnology* **34**, 184–191 (2016). doi:10.1038/nbt.3437

The reference implementation (`cfd-score-calculator.py`, provided by the Doench
lab) ships them as Python pickles. They were converted here to JSON without
executing anything in the pickle stream — a restricted unpickler that refuses
every global, which a plain `dict[str, float]` never needs. The values are
unchanged; only the container format differs.

Converted from the copies distributed with CRISPOR
(<https://github.com/maximilianh/crisporWebsite>, `CFD_Scoring/`), retrieved
2026-12-05:

| file | SHA-256 of the original `.pkl` |
|---|---|
| `mismatch_score.pkl` | `c58e9c1a85f01e423c35fd02aa5a27a23ab27e95c2e98abdcfc71cf4b2667f4b` |
| `pam_scores.pkl`     | `ae486444a9135e3acc1f1b9a3973f1069e84efe7a1738a87d10d523bfb46b37e` |

Mismatch keys are `r<guide base>:d<complement of the off-target base>,<1-based
position>`, with T written as U on both sides. PAM keys are the last two bases
of the off-target PAM — the `GG` of `NGG` — so the table only means anything
for SpCas9-NGG.

## MIT / Hsu specificity

The 20 position weights are inline in `tools/offtarget_score.py` rather than in
a data file: they are a single published vector, short enough to read in the
code it belongs to.

> Hsu PD, Scott DA, Weinstein JA, *et al.* DNA targeting specificity of
> RNA-guided Cas9 nucleases. *Nature Biotechnology* **31**, 827–832 (2013).
> doi:10.1038/nbt.2647

## Scope

Both scores were calibrated for SpCas9 nuclease in human cells. PROpeg reports
them for the pegRNA spacer and the nicking sgRNAs because they are the standard
currency for comparing candidate guides, not because a prime editor's
off-target rate is expected to match a nuclease's. See the off-target section
of `README.md` for how that limitation is stated to the user.
