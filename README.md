# PROpeg - Advanced Plant Prime Editing Guide RNA Design & Structure Visualization Tool

## Overview

**PROpeg** designs prime editing guide RNAs for plant genome editing. You provide one wild-type sequence and the desired edited sequence; PROpeg infers the edit, scans both strands for spacer–PAM candidates, and enumerates viable PBS and RT-template combinations — ranking them by a thermodynamic model and, where the sequence context allows, by a deep-learning efficiency prediction. It outputs ready-to-order sequences (including cloning primers), an optional secondary nicking sgRNA, and an interactive secondary-structure diagram of the final guide.

One target per run. The design engine is pure Python; the ML and linker tools run as separate services.

## Key Features

### 🧬 Prime editing architectures
- **pegRNA** — spacer, 86-nt scaffold, RT template and PBS for the standard design.
- **g-pegRNA** — substitutes the **terminal three nucleotides of the 86-nt scaffold** (and their pairing partners in the scaffold stem) with bases complementary to the RT template, extending the scaffold–template duplex by 3 bp. The scaffold length stays fixed at 86 nt: the bases are *replaced*, not appended.
- **epegRNA** — appends a 3′ structured motif (**tevopreQ₁**) to the RT template through a computationally optimised linker, on the standard unmodified scaffold, to slow exonucleolytic degradation.
- **g-epegRNA** — combines both: the g-pegRNA scaffold substitution *and* the 3′ tevopreQ₁ motif with its optimised linker.
- **PE3 / PE3b nicking** *(optional)* — designs a secondary nicking sgRNA on the non-edited strand, preferring an edit-specific **PE3b** nick when one exists. **PE3** candidates are confined to your chosen nick-to-nick distance range and the one nearest ~50 nt (Anzalone 2019) is reported. **PE3b** requires the edit inside the nicking protospacer, so only the *upper* bound applies and the most widely separated candidate is reported (no PE3b distance optimum has been published, so none is assumed) — such nicks sit close to the pegRNA nick by construction, and one closer than your chosen minimum is still reported but flagged as carrying elevated indel risk. Both models reject a 0 nt offset, which would be a blunt double-strand break rather than a pair of nicks.

### 🤖 Integrated prediction and optimisation
- **PRIDICT2.0 scoring** — reports the deep-learning `deep_HEK` editing-efficiency score per candidate. Requires **≥99 bp of flanking sequence on both sides** of the edit; shorter targets are designed without scores.
- **pegLIT linker optimisation** — runs simulated annealing over RNA folds to pick a linker that keeps the tevopreQ₁ motif from base-pairing with the rest of the guide. Served by a local Flask/gunicorn process.
- **Genome-wide off-target screening** — searches a reference assembly with Cas-OFFinder for sites resembling the pegRNA spacer and each PE3/PE3b nicking sgRNA, and scores every hit with the CFD and MIT specificity models. Switched on, with its assembly, on the design form's **Off-Target** tab; run from the results page; see [Off-target screening](#off-target-screening).

### 🔬 Secondary-structure visualisation
- **Per-architecture diagrams** — React-rendered schematics for pegRNA, g-pegRNA, epegRNA and g-epegRNA, drawn from the actual designed sequence rather than a template.
- **Annotated regions** — spacer–PAM, scaffold (with the g-modified bases highlighted), PBS, RT template, linker and motif are colour-coded, with the sense/antisense target strands aligned to the guide.
- **Exportable** — diagrams and result tables can be downloaded (SVG/PDF/CSV/JSON).

### 🌱 Plant-specific defaults
- **Cloning primer presets** for common monocot expression systems — `pOsU3`, `pTaU3`, `pTaU6` and `pH-nCas9-PPE-V2` — or fully custom primers.
- **Tm target defaulted to 30 °C** for PBS selection, reflecting typical plant growth temperatures.

## Project Structure

The platform is built on a lightweight PHP frontend with a Python core engine and PyTorch-backed ML toolings.

```text
propeg/
├── index.php                        # Landing page
├── design.php                       # Sequence input and parameter configuration
├── results.php                      # Results tables, PRIDICT2 scores, and visualizations
├── submit_design.php                # Async entry point: queues a job, returns a job id
├── process_pegrna.php               # Design orchestrator; also the CLI job worker
├── job_status.php                   # Poll endpoint for async job status
├── tutorial.php                     # User documentation
├── peg_core.py                      # Core design engine (PAM scanning, PBS/RT, primers, PE3/PE3b nicks)
├── propeg.py                        # CLI entry point for the design engine
├── globe-data.php                   # Visitor-globe data feed (needs umami_config.php)
├── umami_config.example.php         # Template for the analytics credentials
├── .htaccess                        # Apache hardening, HTTPS redirect, caching
├── robots.txt / sitemap.xml         # Search-engine directives
├── query/                           # Runtime job artifacts (auto-created, gitignored)
├── ext_tools/                       # Third-party ML integrations
│   ├── PRIDICT2/                    # PRIDICT2.0 deep-learning efficiency predictor
│   └── peglit/                      # pegLIT linker optimization (simulated annealing)
├── offtarget_worker.php             # CLI job worker for the genome-wide off-target search
├── genomes/                         # Reference assemblies (gitignored; see fetch_genome.sh)
├── data/                            # Static tables read by PHP
│   └── genomes.php                  # Registry of the assemblies offered for off-target search
├── api/                             # Internal micro-service endpoints
│   ├── generate_linker.php          # Linker computation API (calls the pegLIT server)
│   └── offtarget.php                # Queue/poll endpoint for the off-target search
├── js/                              # Client-side logic and visualization bundles
│   ├── script.js                    # Main UI logic (async submit + poll)
│   ├── offtarget.js                 # Off-target modal + export block on the results page
│   ├── pegrna-visualization.min.js  # React 18 IIFE – pegRNA structure schematic
│   ├── gpegrna-visualization.min.js # React 18 IIFE – g-pegRNA structure schematic
│   └── gepegrna-visualization.min.js# React 18 IIFE – g-epegRNA / epegRNA structure schematic
├── visualization-react/             # React source for the visualization bundles
│   └── src/                         # JSX components compiled via Vite
├── css/                             # Responsive styling and animations
├── deploy/                          # Server deployment scripts and service files
├── tools/                           # Operator scripts (CLI only, denied over HTTP)
│   ├── cleanup_jobs.php             # Retention sweep for query/ and PRIDICT2 CSVs
│   ├── spawn.php                    # Shared helper for launching detached CLI workers
│   ├── fetch_genome.sh              # Installs a reference assembly under genomes/
│   ├── fetch_all_genomes.sh         # Installs every assembly in genome-sources.tsv
│   ├── genome-sources.tsv           # Verified download URL per registry accession
│   ├── offtarget_score.py           # CFD and MIT scoring of Cas-OFFinder hits
│   └── offtarget_data/              # Published CFD weight tables, with provenance
└── img/                             # UI assets and institutional logos
```

### How a design runs

Long jobs never hold an HTTP connection open (any proxy/CDN would time them out):

1. The browser POSTs to `submit_design.php`, which queues the request and returns a **job id** immediately.
2. A **detached CLI worker** (`php process_pegrna.php <job_id>`) runs `propeg.py` and, when the edit has ≥99 bp flanks on both sides, PRIDICT2.0. A file-lock semaphore bounds concurrent heavy jobs.
3. The browser polls `job_status.php?job=<id>` every few seconds and loads `results.php?job=<id>` once the status is `done`.

### Result retention

Results live under `query/`, keyed by job id, and stay reachable for **30 days**.
After that `results.php?job=<id>` shows an *expired* notice rather than a bare
error: the job id embeds its own creation time (`date('Y-m-d_H-i-s')` plus 8 hex
characters), so a link that outlived the window can be told apart from a mistyped
one long after the files themselves are gone.

The window and the sweep rules live in one place, `tools/cleanup_jobs.php`:

| Location | What is swept |
|---|---|
| `query/` | whole job sets (`.fa` `.json` `.log` `.request.json` `.result`, and the `.offtarget.*` files when an off-target search was run) past the window, judged on the newest file so a job is never half-deleted. Grouping is by the job id before the first dot, so a new per-job artifact needs no new rule. Dot-files are never touched, which protects `.htaccess` and the `.worker_slot_N.lock` / `.offtarget_slot_N.lock` semaphore files |
| `ext_tools/PRIDICT2/predictions/` | leftover `*.csv`. A healthy run deletes its own CSV as soon as the scores are parsed, since nothing reads it afterwards and each is ~1.5 MB; this is the backstop for a crashed run |

`submit_design.php` runs the sweep on every submission, so an install with no
scheduler still bounds its own disk use. For a predictable nightly sweep, add a
cron entry:

```cron
17 3 * * * /usr/bin/php /var/www/propeg/tools/cleanup_jobs.php --quiet
```

Check first with `php tools/cleanup_jobs.php --dry-run`, which reports what it
would remove and deletes nothing. `--days=N` overrides the window for a one-off
run; to change it permanently, edit `PROPEG_JOB_RETENTION_DAYS` in
`tools/cleanup_jobs.php` — `results.php` reads the same constant, so the notice
the user sees can never disagree with what was actually deleted.

## Setup & Deployment

### Server Requirements
- **Web Server**: Apache with PHP 8.0+ (mod_proxy_fcgi → PHP-FPM is the tested setup).
- **PHP CLI**: required — the async worker is spawned as `php process_pegrna.php <job_id>`. `setsid` (util-linux) is used to detach it on Linux.
- **Backend Environment**: Python 3.9+ for the ML tooling.
- **OS**: Linux (the tested deployment is CentOS Stream / Apache 2.4). Windows + XAMPP works for development.
- **HTTPS strongly recommended**: some networks transparently proxy plain HTTP (port 80) with a short read timeout, which can cut off the synchronous linker call. Serving over HTTPS avoids this entirely.

> The Python virtual environments are **not** committed — they are platform-specific and large. Build them from the `requirements.txt` files below. The PRIDICT2 **trained model weights (`trained_models/`) are included** in the repository, since they are not installable via pip.

### External Tools Initialization
PROpeg relies on two specialized Python tools under `ext_tools/`.

**1. pegLIT** (linker optimization)
```bash
cd ext_tools/peglit
python3 -m venv venv
source venv/bin/activate
pip install -r requirements.txt          # includes gunicorn for production
```

**2. PRIDICT2.0** (efficiency prediction)
```bash
cd ext_tools/PRIDICT2
python3 -m venv venv
source venv/bin/activate

# Core dependencies
pip install tensorflow==2.13.1 biopython==1.81 joblib==1.3.1 matplotlib==3.7.2 \
            pandas==2.0.3 prettytable==3.8.0 primer3-py==2.3.0 scikit-learn==1.3.0 \
            scipy==1.11.1 seaborn==0.12.2 tqdm==4.65.0

# PyTorch — CPU build (use --index-url to force the CPU wheel; the CUDA wheel
# from PyPI is ~10x larger and unnecessary on a web server)
pip install torch==2.0.1 --index-url https://download.pytorch.org/whl/cpu
```
`requirements.txt` lists the same pinned set and can be used instead (`pip install -r requirements.txt`), but it relies on `--extra-index-url`, which does not *guarantee* pip picks the CPU wheel. The two-step command above is the verified install.

### Running the pegLIT linker server
The linker API is a separate Flask service that **must be running** — `api/generate_linker.php` POSTs to it on `127.0.0.1:5013`. If it is down, linker computation fails.

**Production (Linux, systemd + gunicorn):** edit `deploy/propeg-linker.service` to match your install path, then:
```bash
sudo cp deploy/propeg-linker.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now propeg-linker
sudo systemctl status propeg-linker        # expect: 1 master + N workers
```
Sizing: `--workers` ≈ CPU cores (each linker job pins one core for minutes) and `--timeout 600` is **mandatory** — gunicorn's 30 s default would kill the job.

**Development (Windows):** run `deploy/run_linker_server.bat` (visible console) or `deploy/run_linker_server_background.vbs` (hidden). These use the Flask dev server — gunicorn is Unix-only.

If you change the port, update **both** the server bind and `$flask_url` in `api/generate_linker.php`.

### Off-target screening

Switched on, together with its reference assembly, on the design form's
**Off-Target** tab — off by default. The assembly is then fixed for that job:
`api/offtarget.php` reads it from the stored design rather than from the
request, so a design can only ever be screened against the genome it was set
up for.

The search itself is **not** part of the design pipeline — a design takes
seconds, a genome scan can take minutes. Each program on the results page gets
an **Off-Target Analysis** button beside its *View pegRNA* button; the first
click starts the search and the rest open the stored result. One search covers
the whole job: every program's spacer and nicking guides go in at once, shared
spacers are deduplicated, and each hit is tagged with the program numbers that
use it. The scored result is kept beside the design for as long as the design
itself is kept.

What a program's button opens is a modal holding only that program's guides.
A separate copy of the whole job's results is written into a container at the
foot of `#printable-results`, hidden on screen: **Print Results** and
**Export CSV** both scrape that element for `<table>`s, and it sits after every
program table so the positional table index the rest of the page relies on
stays valid. Every off-target table opens with a row naming the assembly and
the guide, because the CSV export reads nothing outside a table.

The caveats — perfect matches excluded from both scores, what *in seed* means,
and that CFD and MIT were calibrated for SpCas9 in human cells — are stated on
the Off-Target tab, where the feature is switched on. They are not repeated on
the results page.

Two things have to be installed before the tab offers anything. Until they are,
every assembly shows as *not installed on this server* and the checkbox is
refused, which is the intended failure: a missing genome is visible rather than
silent.

**1. Cas-OFFinder.** Needs an OpenCL device; on a headless VM that means a CPU
runtime such as pocl.

```bash
sudo apt install pocl-opencl-icd            # Debian/Ubuntu: CPU OpenCL
# then either
conda install -c bioconda cas-offinder      # pulls pocl itself
# or unzip the upstream release into ext_tools/cas-offinder/
```

PROpeg looks for the binary in this order: `$PROPEG_CASOFFINDER`,
`ext_tools/cas-offinder/cas-offinder`, `/usr/local/bin`, `/usr/bin`,
`$CONDA_PREFIX/bin`, `/opt/conda/bin`, then PATH. Device choice is automatic —
GPU if the host offers one, otherwise CPU — and `$PROPEG_CASOFFINDER_DEVICE`
(`G`, `C`, `A`, optionally with device ids) overrides it.

Check what the binary can see, as the user PHP-FPM runs as:

```bash
cas-offinder        # prints its version and an "Available device list"
```

**If `which cas-offinder` finds it but a search still reports it missing**,
the web server cannot see it. A per-user conda prefix such as
`~/miniconda3/bin` is the usual reason: it is on your login PATH and not on
PHP-FPM's, and PROpeg deliberately does not go hunting through home
directories for something to execute. The web server also has to be able to
walk the whole path to the binary, and Ubuntu creates home directories mode
750, so a copy under `~` is usually unreachable even once it is named.

The tidiest answer is therefore to install the tool where the web server can
already reach it, rather than wrapping one that lives in a home directory:

```bash
# recent conda refuses to run until the default channels' terms are accepted
sudo conda tos accept --override-channels --channel https://repo.anaconda.com/pkgs/main
sudo conda tos accept --override-channels --channel https://repo.anaconda.com/pkgs/r
sudo conda create -y -p /opt/conda -c conda-forge -c bioconda cas-offinder pocl
```

`/opt/conda/bin` is in the search order above and is world-readable, so
nothing further is needed — and on a host with no GPU the `pocl` in that line
is what gives Cas-OFFinder a device at all.

To keep a per-user install instead, add a wrapper. Mind that a wrapper at
`ext_tools/cas-offinder/cas-offinder` comes **first** in the search order, so
one left pointing at an unreachable binary shadows a perfectly good
`/opt/conda` install: repoint it or delete it, do not leave it.
Note that `sudo` applies to `tee`, not to a shell redirect — `sudo ... > file`
runs the redirect as *you*, which is why it answers *Permission denied*:

```bash
sudo mkdir -p /var/www/propeg/ext_tools/cas-offinder
sudo tee /var/www/propeg/ext_tools/cas-offinder/cas-offinder >/dev/null <<'EOF'
#!/bin/sh
exec /home/ubuntu/miniconda3/bin/cas-offinder "$@"
EOF
sudo chmod 755 /var/www/propeg/ext_tools/cas-offinder/cas-offinder
sudo -u www-data /var/www/propeg/ext_tools/cas-offinder/cas-offinder | head
```

That last line is the test that matters: it has to print a version banner and
a non-empty *Available device list*.

**OpenCL.** Cas-OFFinder needs a device, and the usual reason it has none
under the web server when it has one in your shell is the ICD. `conda install
pocl` writes its ICD to `<prefix>/etc/OpenCL/vendors`, which the loader reads
only when `OCL_ICD_VENDORS` points there — conda's activate script sets it,
a web server does not.

PROpeg resolves this by asking rather than guessing: it lists devices on the
default search path, and if that finds none and the binary sits in a conda
prefix with its own ICD, it sets `OCL_ICD_VENDORS` there and asks again. It
has to be this way round. The variable *replaces* the default search path
instead of adding to it, so a host with a working `apt install
pocl-opencl-icd` must keep using it — but a host can equally have an ICD in
`/etc/OpenCL/vendors` whose library yields no device, and then only the conda
one works. Which of the two applies cannot be read off the filesystem.

An operator who sets `OCL_ICD_VENDORS` keeps their value and neither step
runs. (There is no `pocl` executable to look for; it is a library.
`ls /etc/OpenCL/vendors` and `ls <conda prefix>/etc/OpenCL/vendors` show what
is installed, and the test that settles it is running cas-offinder **as the
web server user**:
`sudo -u www-data /opt/conda/bin/cas-offinder | tail -3`.)

PROpeg also points `POCL_CACHE_DIR` at a writable directory when the web
server user has no writable `$HOME`, since pocl compiles its kernels at run
time and caches them under it.

The message shown in the browser stays short on purpose. The paths PROpeg
tried, and whatever Cas-OFFinder printed, go to
`query/<job-id>.offtarget.log`, which is where to look first.

**2. At least one reference assembly**, under `genomes/<accession>/`:

```bash
tools/fetch_genome.sh GCA_001433935   https://ftp.ensemblgenomes.ebi.ac.uk/pub/plants/release-63/fasta/oryza_sativa/dna/Oryza_sativa.IRGSP-1.0.dna.toplevel.fa.gz
```

The script downloads, unpacks, converts to `.2bit` if UCSC's `faToTwoBit` is on
PATH (a quarter of the size; Cas-OFFinder reads plain FASTA just as well), and
writes a `SOURCE.md` recording the URL and SHA-256. Assemblies are **not** in
the repository — one runs from tens of megabytes to several gigabytes, deploys
are a `git pull`, and this repository is public.

To install every assembly in the registry at once, rather than one URL at a
time:

```bash
conda install -c bioconda ucsc-fatotwobit     # before the first run
tools/fetch_all_genomes.sh --list             # what would be fetched
tools/fetch_all_genomes.sh                    # fetch it
```

`tools/fetch_all_genomes.sh` reads `tools/genome-sources.tsv`, one verified
download URL per registry row, and hands each to `fetch_genome.sh`. An
assembly already on disk is skipped, so an interrupted run resumes; a row that
fails has its half-written folder removed and is reported at the end rather
than stopping the rest. Give accessions as arguments to fetch only those.

The whole set is 33 assemblies: ~15.2 GB downloaded and ~13.8 GB installed as
`.2bit`, or ~55 GB left as FASTA. Bread wheat is a quarter of that on its own
and needs about 18 GB free while it converts, since its FASTA and its `.2bit`
coexist briefly.

The `assembly` column in the TSV is there to be audited by eye: **nothing in
PROpeg checks that the file inside `genomes/<accession>/` really is that
accession**, and a folder named for one assembly holding another would make
every reported coordinate wrong in a way nothing detects. Rows come from Ensembl
Plants release-63, pinned rather than `current`, and from the NCBI GenBank
assembly FTP for the crops that release does not carry -- chickpea, brinjal,
pearl millet, finger millet, and the cultivated genomes of cotton and
sugarcane. NCBI rows name the assembly NCBI designates the reference for that
species and pin the version in the path, so both sources are equally fixed.
Moving to a newer Ensembl release means re-checking every accession against
that release's `species_EnsemblPlants.txt`.

Which assemblies are offered is `data/genomes.php`, keyed by versioned INSDC
accession so there is never a question of which rice or which wheat was
searched. Add a row there, install the assembly, and it appears on the design
form's Off-Target tab. An assembly that is in the registry but not on disk is
listed and disabled rather than hidden.

**Serving rules.** `genomes/` must not be reachable over HTTP. Apache is
covered by `genomes/.htaccess`; **Caddy ignores `.htaccess`**, so a Caddy host
also needs `/genomes/*` and `*.2bit` in its deny matcher. The two have to be
changed together.

**Scoring.** Each hit gets a CFD score (Doench *et al.* 2016) and an MIT/Hsu
score (Hsu *et al.* 2013); per guide, both are aggregated as
`100 / (100 + Σ hit scores)`, which is what CRISPOR reports by default, so a
PROpeg number is comparable with a CRISPOR one. Perfect matches are counted
separately and left out of both sums — one of them is normally the intended
target. CFD is withheld, rather than approximated, for anything other than a
20 nt spacer with an NGG PAM, because its weight tables are not defined there.
The weight tables and their provenance are in `tools/offtarget_data/`.

Both models were calibrated for SpCas9 nuclease in human cells, and productive
prime editing additionally requires the PBS to anneal at the nicked site, so
the sites reported are an upper bound on risk rather than predicted edits. The
results page says so to the user.

### Analytics (optional)
The footer visitor globe reads credentials from `umami_config.php`, which is gitignored:
```bash
cp umami_config.example.php umami_config.php   # then fill in real values
```
If you skip this, the globe simply fails to load; nothing else is affected.

### Permissions
The web server user (e.g. `www-data` / `apache`) needs read/write on:
- `query/` — **required**; async job artifacts live here (auto-created)
- `ext_tools/PRIDICT2/predictions/` — **required**; PRIDICT writes its CSV output here
- `ext_tools/PRIDICT2/log/`

PRIDICT2 (PyTorch) may also need a writable `$HOME`/cache when run as the web user; if predictions fail with cache-permission errors, set `HOME` to a writable path for the PHP-FPM process.

### Timeouts
The design flow is async and needs no special timeouts. The **linker call is still synchronous** and can run for minutes, so if you serve it over a path with a proxy, raise `Timeout` / `ProxyTimeout` (Apache), `request_terminate_timeout` (PHP-FPM) and any reverse-proxy read timeout to comfortably exceed the longest linker run.

## Support and Documentation

- **Tutorial**: Step-by-step guides for sequence input, parameter configuration, and result interpretation are available natively via `tutorial.php`.
- **Source Code**: [github.com/asifalivk007/propeg](https://github.com/asifalivk007/propeg)

## Copyright and Attribution

Copyright &copy; 2026 ICAR-Central Rice Research Institute (CRRI), Cuttack and ICAR-Indian Agricultural Statistics Research Institute (IASRI), New Delhi — see [copyright & attribution](LICENSE).

**Algorithmic basis:**
The pegRNA design procedure implements the approach described in Lin, Q., Jin, S., Zong, Y. *et al.* **High-efficiency prime editing with optimized extended pegRNAs in rice and wheat.** *Nature Biotechnology* **39**, 923–927 (2021). https://doi.org/10.1038/s41587-021-00868-w

**Third-Party Tooling** (retains its own original license):
- [pegLIT](ext_tools/peglit/LICENSE) (BSD 3-Clause) — *Broad Institute & Harvard* — Nelson et al., *Nat. Biotechnol.* **40**, 402–410 (2022)
- [PRIDICT2.0](ext_tools/PRIDICT2/LICENSE) (MIT) — *Krauthammer Lab & Schwank Lab* — Mathis et al., *Nat. Biotechnol.* (2024)
- [pegFinder](https://github.com/rdchow/pegfinder) (MIT) — *Chow et al., Nat. Biomed. Eng.* **5**, 190–194 (2021) — its PE3/PE3b nick-finding logic is ported into `peg_core.py`, where the upstream MIT notice is retained inline. PROpeg's PE3b candidate *selection* rule differs from upstream (see `build_nick_entries`).

---

*PROpeg is developed for the scientific community to advance plant genome editing research. We encourage responsible use and adherence to appropriate biosafety guidelines.*