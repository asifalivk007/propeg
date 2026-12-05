#!/usr/bin/env bash
#
# tools/fetch_genome.sh <accession> <url> [<url> ...]
#
# Put a reference assembly where the off-target search expects it:
#
#     genomes/<accession>/
#
# Assemblies are not in the repository. One .2bit runs from tens of megabytes
# to several gigabytes, deploys are a git pull, and the repository is public,
# so each install fetches what it needs and records where it came from.
#
# Give the accession and one or more download URLs -- a whole-genome FASTA, or
# per-chromosome FASTAs, gzipped or not. Everything is written into the
# assembly folder, gzip files are expanded, and if UCSC's faToTwoBit is on PATH
# the FASTA is converted to .2bit (a quarter of the size) and removed.
# Cas-OFFinder reads either, so the conversion is an optimisation, not a
# requirement.
#
# Example (rice, Ensembl Plants):
#
#   tools/fetch_genome.sh GCA_001433935 #     https://ftp.ensemblgenomes.ebi.ac.uk/pub/plants/release-63/fasta/oryza_sativa/dna/Oryza_sativa.IRGSP-1.0.dna.toplevel.fa.gz
#
# Check the accession on the source page before trusting it: PROpeg reports the
# assembly it searched by accession, and a folder named for one assembly
# holding another would make every coordinate wrong in a way nothing detects.

set -euo pipefail

if [ "$#" -lt 2 ]; then
    sed -n '2,27p' "$0" | sed 's/^# \{0,1\}//'
    exit 2
fi

accession="$1"
shift

case "$accession" in
    GCA_*|GCF_*) ;;
    *)
        echo "error: expected an INSDC accession such as GCA_001433935, got '$accession'" >&2
        exit 2
        ;;
esac

root="$(cd "$(dirname "$0")/.." && pwd)"
dest="$root/genomes/$accession"
mkdir -p "$dest"

for url in "$@"; do
    name="$(basename "${url%%\?*}")"
    echo "==> $name"
    curl -fSL --retry 3 -o "$dest/$name" "$url"
    if [ "${name##*.}" = "gz" ]; then
        gunzip -f "$dest/$name"
        name="${name%.gz}"
    fi
    {
        printf '%s
' "$name"
        printf '  source: %s
' "$url"
        printf '  sha256: %s
' "$(sha256sum "$dest/$name" | cut -d" " -f1)"
        printf '  fetched: %s
' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    } >> "$dest/SOURCE.md.part"
done

if command -v faToTwoBit >/dev/null 2>&1; then
    shopt -s nullglob
    fastas=("$dest"/*.fa "$dest"/*.fasta "$dest"/*.fna)
    if [ "${#fastas[@]}" -gt 0 ]; then
        echo "==> converting to 2bit"
        faToTwoBit "${fastas[@]}" "$dest/$accession.2bit"
        rm -f "${fastas[@]}"
    fi
else
    echo "note: faToTwoBit not found; leaving FASTA in place (Cas-OFFinder reads it too)"
fi

{
    printf '# %s

' "$accession"
    printf 'Fetched by tools/fetch_genome.sh. Do not edit by hand.

'
    cat "$dest/SOURCE.md.part"
} > "$dest/SOURCE.md"
rm -f "$dest/SOURCE.md.part"

echo
echo "Installed in $dest:"
ls -lh "$dest"
echo
echo "Add 'local' to this accession's backends in data/genomes.php if it is not there yet."
