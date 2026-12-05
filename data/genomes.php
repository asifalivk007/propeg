<?php
/**
 * data/genomes.php
 *
 * The reference-assembly registry used by the off-target search.
 *
 * Assemblies are keyed by their versioned INSDC accession, not by a species
 * name or an assembly alias. That is the one identifier that does not drift
 * between Ensembl releases, and it is the identifier the group's sister tool
 * T-GUIDE already publishes for the very same 2bit files, so the two tools can
 * never disagree about which rice (or which wheat) they searched.
 *
 * An assembly is listed whether or not this host holds it: propegGenomeLocalDir()
 * decides that from what is actually on disk, and the ones that are missing are
 * shown greyed out rather than hidden, so the list a user sees is the list the
 * paper describes and a gap is visible instead of silent.
 *
 * 'approx_mb' is the nominal haploid assembly size in megabases. It is used
 * only to choose a wait-time message and a timeout; nothing depends on it being
 * exact.
 *
 * Adding an assembly: add the row here, then install it under
 * genomes/<accession>/ with tools/fetch_genome.sh. Nothing else to wire up.
 */

/**
 * Every assembly PROpeg knows about, in display order within each group.
 *
 * @return array<string, array{
 *     species: string, common: string, group: string,
 *     approx_mb: int, note?: string
 * }>
 */
function propegGenomeRegistry(): array
{
    return [
        'GCA_001433935' => [
            'species'   => 'Oryza sativa',
            'common'    => 'Rice (japonica)',
            'group'     => 'plants',
            'approx_mb' => 380,
        ],
        'GCA_000004655' => [
            'species'   => 'Oryza sativa indica',
            'common'    => 'Rice (indica)',
            'group'     => 'plants',
            'approx_mb' => 420,
        ],
        'GCA_000001735' => [
            'species'   => 'Arabidopsis thaliana',
            'common'    => 'Thale cress',
            'group'     => 'plants',
            'approx_mb' => 135,
        ],
        'GCA_902167145' => [
            'species'   => 'Zea mays',
            'common'    => 'Maize',
            'group'     => 'plants',
            'approx_mb' => 2180,
        ],
        'GCA_900519105' => [
            'species'   => 'Triticum aestivum',
            'common'    => 'Bread wheat',
            'group'     => 'plants',
            'approx_mb' => 14500,
            'note'      => 'Hexaploid: expect the longest search of any assembly here.',
        ],
        'GCA_904849725' => [
            'species'   => 'Hordeum vulgare',
            'common'    => 'Barley',
            'group'     => 'plants',
            'approx_mb' => 4200,
        ],
        'GCA_000003195' => [
            'species'   => 'Sorghum bicolor',
            'common'    => 'Sorghum',
            'group'     => 'plants',
            'approx_mb' => 730,
        ],
        'GCA_000188115' => [
            'species'   => 'Solanum lycopersicum',
            'common'    => 'Tomato',
            'group'     => 'plants',
            'approx_mb' => 820,
        ],
        'GCA_000226075' => [
            'species'   => 'Solanum tuberosum',
            'common'    => 'Potato',
            'group'     => 'plants',
            'approx_mb' => 730,
        ],
        'GCA_000309985' => [
            'species'   => 'Brassica rapa',
            'common'    => 'Field mustard',
            'group'     => 'plants',
            'approx_mb' => 285,
        ],
        'GCA_000741045' => [
            'species'   => 'Vigna radiata',
            'common'    => 'Mung bean',
            'group'     => 'plants',
            'approx_mb' => 460,
        ],
        // T-GUIDE's own pages disagree about which Setaria viridis assembly is
        // served: the tool's dropdown says GCA_005286985, its documentation
        // table says GCA_000347855. Taking the dropdown, which is generated
        // from the running configuration. Re-check against the store before
        // this one is switched to 'local'.
        'GCA_005286985' => [
            'species'   => 'Setaria viridis',
            'common'    => 'Green foxtail',
            'group'     => 'plants',
            'approx_mb' => 395,
        ],
        'GCA_000313855' => [
            'species'   => 'Musa acuminata',
            'common'    => 'Banana',
            'group'     => 'plants',
            'approx_mb' => 470,
        ],
        'GCA_001659605' => [
            'species'   => 'Manihot esculenta',
            'common'    => 'Cassava',
            'group'     => 'plants',
            'approx_mb' => 580,
        ],
    ];
}

/** One assembly by accession, or null when the accession is unknown. */
function propegGenome(string $accession): ?array
{
    $reg = propegGenomeRegistry();
    if (!isset($reg[$accession])) {
        return null;
    }
    return ['accession' => $accession] + $reg[$accession];
}

/**
 * The assemblies of one group ('plants'), each with its accession folded in and
 * an 'available' flag saying whether a backend can actually serve it today.
 */
function propegGenomesForGroup(string $group, string $projectRoot): array
{
    $out = [];
    foreach (propegGenomeRegistry() as $accession => $g) {
        if ($g['group'] !== $group) {
            continue;
        }
        $g['accession'] = $accession;
        $g['local_dir'] = propegGenomeLocalDir($accession, $projectRoot);
        $g['available'] = ($g['local_dir'] !== null);
        $out[$accession] = $g;
    }
    return $out;
}

/**
 * The local directory holding an assembly, or null when it is not on disk.
 *
 * A directory rather than a file because that is what Cas-OFFinder is handed:
 * it reads every sequence in the folder it is pointed at. Accepted contents
 * are one .2bit, or FASTA -- 2bit is a quarter of the size and is what the
 * shared store holds, but FASTA is read just as well, so a store assembled
 * without the UCSC tools still works.
 *
 * Files are found by extension rather than by an exact name, so a copy keeps
 * whatever upstream called it; only the folder has to be named for the
 * accession.
 */
function propegGenomeLocalDir(string $accession, string $projectRoot): ?string
{
    if (!preg_match('/^GC[AF]_\d{9}(\.\d+)?$/', $accession)) {
        return null;
    }
    $dir = rtrim($projectRoot, '/\\') . DIRECTORY_SEPARATOR . 'genomes' . DIRECTORY_SEPARATOR . $accession;
    if (!is_dir($dir)) {
        return null;
    }
    foreach (['*.2bit', '*.fa', '*.fasta', '*.fna'] as $pattern) {
        foreach ((array) glob($dir . DIRECTORY_SEPARATOR . $pattern) as $hit) {
            if (is_file($hit) && is_readable($hit)) {
                return $dir;
            }
        }
    }
    return null;
}

/**
 * Seconds to allow one cas-offinder run on this assembly before killing it.
 *
 * Deliberately generous: a scan that is merely slow should finish, and only a
 * genuinely stuck process should be cut off. Scaled from the nominal assembly
 * size, floored at five minutes and capped at one hour.
 */
function propegGenomeTimeoutSeconds(array $genome): int
{
    $perGb = 420;                       // seconds per gigabase, CPU, worst case
    $secs = (int) round(($genome['approx_mb'] / 1000.0) * $perGb);
    return max(300, min(3600, $secs));
}

/**
 * Short estimate for the waiting message, worded to follow "This ".
 *
 * Bands rather than a formula: the real time depends on the host's OpenCL
 * device as much as on the assembly, so a precise-looking number would be a
 * promise PROpeg cannot keep.
 */
function propegGenomeWaitHint(array $genome): string
{
    $mb = $genome['approx_mb'];
    if ($mb <= 500)  { return 'usually takes about a minute'; }
    if ($mb <= 1500) { return 'usually takes a few minutes'; }
    if ($mb <= 5000) { return 'can take several minutes'; }
    return 'can take fifteen minutes or more';
}
