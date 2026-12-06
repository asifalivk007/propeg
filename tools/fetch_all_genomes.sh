#!/usr/bin/env bash
#
# tools/fetch_all_genomes.sh [--list] [--force] [<accession> ...]
#
# Install every reference assembly in tools/genome-sources.tsv under genomes/,
# by handing each row to tools/fetch_genome.sh. With accessions given, only
# those are considered.
#
# An assembly already on disk is skipped, so an interrupted run resumes instead
# of downloading 7 GB again. Pass --force to fetch regardless. A row that fails
# does not stop the rest: the failures are listed at the end and the exit
# status is non-zero.
#
#   --list   show what would be fetched and stop.
#
# Before the first run, put UCSC's faToTwoBit on PATH:
#
#     conda install -c bioconda ucsc-fatotwobit
#
# Without it every assembly stays as FASTA, which is four times the disk and
# slower for Cas-OFFinder to read. With it, the full set is ~13.8 GB installed
# from ~15.2 GB downloaded -- but bread wheat alone needs about 18 GB free
# while it converts, since its FASTA and its 2bit exist side by side for a
# moment.

set -uo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
sources="$root/tools/genome-sources.tsv"
fetch="$root/tools/fetch_genome.sh"

list_only=0
force=0
wanted=()

for arg in "$@"; do
    case "$arg" in
        --list)  list_only=1 ;;
        --force) force=1 ;;
        -h|--help)
            sed -n '2,25p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        -*)
            echo "error: unknown option '$arg'" >&2
            exit 2
            ;;
        *) wanted+=("$arg") ;;
    esac
done

if [ ! -f "$sources" ]; then
    echo "error: $sources not found" >&2
    exit 1
fi
if [ ! -f "$fetch" ]; then
    echo "error: $fetch not found" >&2
    exit 1
fi

# An assembly counts as installed when its folder holds something Cas-OFFinder
# can read -- the same test propegGenomeLocalDir() makes in data/genomes.php.
installed() {
    local dir="$root/genomes/$1"
    [ -d "$dir" ] || return 1
    compgen -G "$dir/*.2bit" >/dev/null && return 0
    compgen -G "$dir/*.fa" >/dev/null && return 0
    compgen -G "$dir/*.fasta" >/dev/null && return 0
    compgen -G "$dir/*.fna" >/dev/null && return 0
    return 1
}

chosen() {
    [ "${#wanted[@]}" -eq 0 ] && return 0
    local a
    for a in "${wanted[@]}"; do
        [ "$a" = "$1" ] && return 0
    done
    return 1
}

if ! command -v faToTwoBit >/dev/null 2>&1; then
    echo "note: faToTwoBit is not on PATH. Assemblies will be left as FASTA,"
    echo "      about four times the disk. conda install -c bioconda ucsc-fatotwobit"
    echo
fi

todo_acc=()
todo_url=()
skipped=()
unknown=("${wanted[@]+"${wanted[@]}"}")

while IFS=$'\t' read -r accession assembly url; do
    case "$accession" in ''|'#'*) continue ;; esac
    if [ -z "${url:-}" ]; then
        echo "warning: malformed row for '$accession' (expected three tab-separated fields)" >&2
        continue
    fi
    chosen "$accession" || continue

    # Drop it from the unknown list: it is a real accession after all.
    if [ "${#unknown[@]}" -gt 0 ]; then
        remaining=()
        for a in "${unknown[@]}"; do
            [ "$a" = "$accession" ] || remaining+=("$a")
        done
        unknown=("${remaining[@]+"${remaining[@]}"}")
    fi

    if [ "$force" -eq 0 ] && installed "$accession"; then
        skipped+=("$accession ($assembly)")
        continue
    fi
    todo_acc+=("$accession")
    todo_url+=("$url")
done < "$sources"

if [ "${#unknown[@]}" -gt 0 ]; then
    echo "error: not in $sources: ${unknown[*]}" >&2
    exit 2
fi

if [ "${#skipped[@]}" -gt 0 ]; then
    echo "Already installed, skipping:"
    printf '  %s\n' "${skipped[@]}"
    echo
fi

if [ "${#todo_acc[@]}" -eq 0 ]; then
    echo "Nothing to fetch."
    exit 0
fi

echo "To fetch (${#todo_acc[@]}):"
for i in "${!todo_acc[@]}"; do
    printf '  %-15s %s\n' "${todo_acc[$i]}" "${todo_url[$i]}"
done
echo

if [ "$list_only" -eq 1 ]; then
    exit 0
fi

failed=()
for i in "${!todo_acc[@]}"; do
    accession="${todo_acc[$i]}"
    echo "=============================================================="
    echo "[$((i + 1))/${#todo_acc[@]}] $accession"
    echo "=============================================================="
    if bash "$fetch" "$accession" "${todo_url[$i]}"; then
        echo
    else
        echo "FAILED: $accession" >&2
        failed+=("$accession")
        # A half-written folder would read as installed next time, and
        # Cas-OFFinder would search a truncated assembly without complaint.
        rm -rf "$root/genomes/$accession"
    fi
done

echo "=============================================================="
if [ "${#failed[@]}" -gt 0 ]; then
    echo "Finished with failures: ${failed[*]}"
    echo "Their folders were removed. Re-run to retry just those:"
    echo "  tools/fetch_all_genomes.sh ${failed[*]}"
    exit 1
fi

echo "All ${#todo_acc[@]} assemblies installed."
du -sh "$root/genomes"/* 2>/dev/null || true
