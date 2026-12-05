<?php
/**
 * offtarget_worker.php <job_id> <genome_accession>
 *
 * Detached CLI worker for the genome-wide off-target search. Spawned by
 * api/offtarget.php exactly the way process_pegrna.php is spawned by
 * submit_design.php, and reporting through the same kind of status file so the
 * browser can poll instead of holding a connection open for minutes.
 *
 * It writes query/<job_id>.offtarget.json, which shares the job-id prefix and
 * is therefore expired alongside the design it belongs to by the group-by-id
 * sweep in tools/cleanup_jobs.php -- no separate retention rule exists, and
 * none should be added.
 *
 * The search itself is Cas-OFFinder (Bae et al. 2014), run once over the whole
 * set of distinct spacers in the job: the pegRNA spacer of every program plus
 * every PE3/PE3b nicking sgRNA. Scoring is tools/offtarget_score.py.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain');
    echo "offtarget_worker.php runs from the command line only.\n";
    exit(1);
}

require_once __DIR__ . '/data/genomes.php';

const PROPEG_OFFTARGET_SLOTS = 1;      // one scan at a time; see acquireSlot()
const PROPEG_OFFTARGET_SLOT_WAIT = 900; // seconds to wait for the slot

$jobId = isset($argv[1]) ? preg_replace('/[^A-Za-z0-9_\-]/', '', $argv[1]) : '';
$accession = isset($argv[2]) ? preg_replace('/[^A-Za-z0-9_.]/', '', $argv[2]) : '';

if ($jobId === '' || $accession === '') {
    fwrite(STDERR, "usage: php offtarget_worker.php <job_id> <genome_accession>\n");
    exit(2);
}

$queryDir = __DIR__ . '/query';
$statusFile = "$queryDir/$jobId.offtarget.json";
$jobFile = "$queryDir/$jobId.json";

/** Overwrite the status file. Every exit path goes through here. */
function otWrite(array $extra): void
{
    global $statusFile, $accession;
    $base = ['genome' => $accession, 'updated' => time()];
    file_put_contents($statusFile, json_encode($base + $extra));
}

/** Record a failure in terms the results page can show the user, and stop. */
function otFail(string $message): void
{
    otWrite(['status' => 'error', 'error' => $message]);
    fwrite(STDERR, $message . "\n");
    exit(1);
}

otWrite(['status' => 'running', 'stage' => 'preparing']);

$genome = propegGenome($accession);
if ($genome === null) {
    otFail('That reference genome is not one PROpeg knows about.');
}

$genomeDir = propegGenomeLocalDir($accession, __DIR__);
if ($genomeDir === null) {
    otFail(sprintf(
        'The %s assembly is not installed on this server yet, so it cannot be searched here.',
        $genome['common']
    ));
}

if (!is_file($jobFile)) {
    otFail('The design this search belongs to is no longer on the server.');
}
$job = json_decode((string) file_get_contents($jobFile), true);
if (!is_array($job) || empty($job['html'])) {
    otFail('The stored design could not be read, so its spacers are unavailable.');
}

// ---------------------------------------------------------------------------
// Which sequences to search for
// ---------------------------------------------------------------------------

/**
 * The PAM pattern the design was run with.
 *
 * Newer jobs carry it in the result payload; older ones only in the stored
 * POST. Falling back keeps the feature usable for every job still inside the
 * retention window, rather than only for designs submitted after this release.
 */
function otPamPattern(array $job, string $queryDir, string $jobId): ?string
{
    if (!empty($job['pam'])) {
        return strtoupper($job['pam']);
    }
    $requestFile = "$queryDir/$jobId.request.json";
    if (!is_file($requestFile)) {
        return null;
    }
    $req = json_decode((string) file_get_contents($requestFile), true);
    if (!is_array($req)) {
        return null;
    }
    $pam = $req['PAM'] ?? 'NGG';
    if ($pam === 'User_Defined') {
        $pam = $req['User_PAM'] ?? '';
    }
    $pam = strtoupper(preg_replace('/[^ACGTRYSWKMBDHVN]/i', '', (string) $pam));
    return $pam !== '' ? $pam : null;
}

/**
 * Every guide sequence in a rendered result, with what it is used for.
 *
 * Read from the stored HTML rather than from the parsed `results.programs`
 * array because the nicking sgRNAs never reach that array -- process_pegrna's
 * parser deliberately skips their rows. The markup is produced by
 * peg_core.render_program_table(), so the two must change together; the
 * attributes and the colour constants below are the contract.
 *
 * @return list<array{spacer:string, pam:string, role:string, program:int}>
 */
function otCollectGuides(string $html): array
{
    $guides = [];
    // One chunk per <table>, which is one chunk per program.
    $chunks = preg_split('/(?=<table\b)/i', $html) ?: [];
    $programNo = 0;

    foreach ($chunks as $chunk) {
        $hasSpacer = preg_match(
            '/data-spacer="([ACGTacgt]+)"\s+data-pam="([A-Za-z]+)"/',
            $chunk,
            $m
        );
        if (!$hasSpacer) {
            continue;
        }
        $programNo++;
        if (preg_match('/No\.\s*(\d+)/', $chunk, $numMatch)) {
            $programNo = (int) $numMatch[1];
        }

        $guides[] = [
            'spacer'  => strtoupper($m[1]),
            'pam'     => strtoupper($m[2]),
            'role'    => 'pegRNA spacer',
            'program' => $programNo,
        ];

        if (preg_match_all(
            '/<span style="color:#006400">(PE3b?) nicking sgRNA:.*?'
            . '<td><span style="color:#006400">([ACGTacgt]+)'
            . '<span style="background-color:#FFD9A0">([ACGTacgt]+)<\/span>/s',
            $chunk,
            $nicks,
            PREG_SET_ORDER
        )) {
            foreach ($nicks as $nick) {
                $guides[] = [
                    'spacer'  => strtoupper($nick[2]),
                    'pam'     => strtoupper($nick[3]),
                    'role'    => $nick[1] . ' nicking sgRNA',
                    'program' => $programNo,
                ];
            }
        }
    }
    return $guides;
}

$pamPattern = otPamPattern($job, $queryDir, $jobId);
if ($pamPattern === null || $pamPattern === '') {
    otFail('The PAM this design used could not be recovered, so no search pattern can be built.');
}

$guides = otCollectGuides((string) $job['html']);
if (!$guides) {
    otFail('No spacer sequences could be read out of this design.');
}

// One query per distinct spacer; several programs often share one.
$queries = [];
foreach ($guides as $g) {
    $spacer = $g['spacer'];
    if (!isset($queries[$spacer])) {
        $queries[$spacer] = [
            'spacer'  => $spacer,
            'pattern' => $spacer . str_repeat('N', strlen($pamPattern)),
            'uses'    => [],
        ];
    }
    $queries[$spacer]['uses'][] = ['program' => $g['program'], 'role' => $g['role'], 'pam' => $g['pam']];
}
$queries = array_values($queries);

// Spacers must all be the same length for one Cas-OFFinder pattern. They are,
// in every design PROpeg produces, but a mixed set would silently search the
// wrong thing, so it is refused instead.
$lengths = array_unique(array_map(static fn($q) => strlen($q['spacer']), $queries));
if (count($lengths) !== 1) {
    otFail('This design mixes spacer lengths, which a single genome search cannot cover.');
}
$spacerLength = (int) reset($lengths);

// Four mismatches is the usual ceiling; on the largest assemblies it produces
// far more sites than anyone reads and takes correspondingly longer, so the
// biggest genomes are searched to three.
$maxMismatches = $genome['approx_mb'] > 5000 ? 3 : 4;

// ---------------------------------------------------------------------------
// Run Cas-OFFinder
// ---------------------------------------------------------------------------

/**
 * Path to the cas-offinder binary.
 *
 * PROPEG_CASOFFINDER wins when set, so an operator can point at a build
 * outside PATH -- including one already installed for a sister tool on the
 * same host -- without editing code. Otherwise a vendored copy under
 * ext_tools/cas-offinder/ is preferred over PATH, matching how the other
 * external tools in this project are kept.
 *
 * Bare 'cas-offinder' only resolves when the web server's own PATH holds it,
 * and PHP-FPM runs with a minimal PATH that excludes the conda prefix a
 * bioconda install lands in. The conventional conda locations are therefore
 * tried by name as well; a per-user prefix is not searched, because executing
 * whatever a home directory happens to contain is not the web server's
 * business. Point PROPEG_CASOFFINDER at those, or link ext_tools/.
 *
 * $searched collects every path tried, for the log line that explains a
 * failure to whoever installs this.
 */
function otLocateCasOffinder(array &$searched = null): ?string
{
    $searched = [];
    $explicit = getenv('PROPEG_CASOFFINDER');
    if ($explicit) {
        $searched[] = $explicit . ' (PROPEG_CASOFFINDER)';
        if (@is_file($explicit)) {
            return $explicit;
        }
    }
    $isWin = DIRECTORY_SEPARATOR === '\\';
    $vendored = __DIR__ . '/ext_tools/cas-offinder/cas-offinder' . ($isWin ? '.exe' : '');
    if ($isWin) {
        $candidates = [$vendored, 'cas-offinder.exe'];
    } else {
        $candidates = [$vendored, '/usr/local/bin/cas-offinder', '/usr/bin/cas-offinder'];
        $condaPrefix = getenv('CONDA_PREFIX');
        if ($condaPrefix) {
            $candidates[] = rtrim($condaPrefix, '/') . '/bin/cas-offinder';
        }
        $candidates[] = '/opt/conda/bin/cas-offinder';
        $candidates[] = 'cas-offinder';
    }
    foreach ($candidates as $c) {
        $searched[] = $c;
        if (@is_file($c)) {
            return $c;
        }
        if (otCasOffinderBanner($c) !== []) {
            return $c;
        }
    }
    return null;
}

/**
 * Make a conda-installed OpenCL runtime visible to the child process.
 *
 * `conda install pocl` writes its ICD to <prefix>/etc/OpenCL/vendors, and the
 * loader only reads that directory when OCL_ICD_VENDORS says so -- which the
 * activate script does and a web server does not. Without this, a perfectly
 * good bioconda install of cas-offinder plus pocl reports no OpenCL device
 * when run from PHP, and the cause is invisible.
 *
 * It is set only when the host has no ICD of its own, because the variable
 * REPLACES the loader's default search path rather than adding to it: on a
 * box where `apt install pocl-opencl-icd` has already put an ICD in
 * /etc/OpenCL/vendors, pointing it at a conda prefix would hide the runtime
 * that works. An operator who has set OCL_ICD_VENDORS keeps their value.
 */
function otPrepareOpenClEnv(string $binary): void
{
    if (DIRECTORY_SEPARATOR === '\\' || getenv('OCL_ICD_VENDORS')) {
        return;
    }
    if (glob('/etc/OpenCL/vendors/*.icd')) {
        return;                      // the system already offers a runtime
    }
    $real = @realpath($binary);
    if ($real === false) {
        return;
    }
    $vendors = dirname(dirname($real)) . '/etc/OpenCL/vendors';
    if (glob($vendors . '/*.icd')) {
        putenv('OCL_ICD_VENDORS=' . $vendors);
    }
}

/**
 * Cas-OFFinder's own output when run with no arguments, or [] if that is not
 * what answered.
 *
 * Matching merely on the string "cas-offinder" is not enough: a Windows shell
 * answers a missing command with "'cas-offinder.exe' is not recognized...",
 * which contains the name and would read as success. The version banner is
 * the thing only the real binary prints.
 */
function otCasOffinderBanner(string $binary, array &$raw = null): array
{
    $out = [];
    $code = 0;
    @exec(escapeshellarg($binary) . ' 2>&1', $out, $code);
    $raw = $out;
    foreach ($out as $line) {
        if (preg_match('/^\s*Cas-OFFinder\s+v/i', $line)) {
            return $out;
        }
    }
    return [];
}

$searched = [];
$binary = otLocateCasOffinder($searched);
if ($binary === null) {
    // The page says only that it is missing: the paths of a public server are
    // not a visitor's business. The detail goes to the error log, where the
    // person who installed it will look.
    error_log('PROpeg off-target: no cas-offinder binary. Tried ' . implode(', ', $searched)
        . '. Set PROPEG_CASOFFINDER, or put the binary (or a wrapper script) at '
        . __DIR__ . '/ext_tools/cas-offinder/cas-offinder'
        . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : ''));
    otFail('Cas-OFFinder is not installed on this server, so no genome search can be run.');
}

otPrepareOpenClEnv($binary);

// Found is not the same as runnable. A wrapper script pointing at a binary
// the web server may not read answers with a shell error, and calling that
// "no OpenCL device" sends whoever installed it after the wrong problem.
$rawBanner = [];
$banner = otCasOffinderBanner($binary, $rawBanner);
if ($banner === []) {
    error_log('PROpeg off-target: ' . $binary . ' did not run. It printed: '
        . ($rawBanner ? trim(implode(' | ', $rawBanner)) : '(nothing)')
        . '. From a wrapper script this usually means the binary it points at'
        . ' is not readable by the user the web server runs as.');
    otFail('Cas-OFFinder is installed on this server but did not run.');
}

$device = otSelectDevice($banner);
if ($device === null) {
    error_log('PROpeg off-target: ' . $binary . ' lists no OpenCL device'
        . ' (OCL_ICD_VENDORS=' . (getenv('OCL_ICD_VENDORS') ?: 'unset') . '). It printed: '
        . trim(implode(' | ', $banner))
        . '. Install an OpenCL runtime such as pocl-opencl-icd.');
    otFail('Cas-OFFinder found no OpenCL device on this server, so it cannot run.');
}

/**
 * Which OpenCL device class to run on: 'G', 'C' or 'A'.
 *
 * Cas-OFFinder needs an OpenCL device and will not run without one, but which
 * kind exists is a property of the host, not of PROpeg: a headless VM with
 * pocl installed offers only CPUs, a workstation offers its GPU, and a box
 * with a GPU driver but no CPU runtime offers only the GPU. Hard-coding 'C'
 * fails outright on that last one, so the fastest class is picked out of the
 * device list the binary prints when invoked with no arguments. The caller
 * has already read that list, and passes it in.
 *
 * PROPEG_CASOFFINDER_DEVICE overrides it, for a host where the automatic
 * choice is wrong -- a shared GPU that should be left alone, say.
 */
function otSelectDevice(array $lines): ?string
{
    $forced = strtoupper(trim((string) getenv('PROPEG_CASOFFINDER_DEVICE')));
    if ($forced !== '' && preg_match('/^[GCA][0-9,:]*$/', $forced)) {
        return $forced;
    }

    $seen = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*Type:\s*(GPU|CPU|ACCELERATOR)/i', $line, $m)) {
            $seen[strtoupper($m[1])] = true;
        }
    }
    // Fastest first: a GPU is typically an order of magnitude quicker here.
    foreach (['GPU' => 'G', 'CPU' => 'C', 'ACCELERATOR' => 'A'] as $type => $flag) {
        if (isset($seen[$type])) {
            return $flag;
        }
    }
    return null;
}

/**
 * Hold one of the off-target slots, or give up.
 *
 * Deliberately a separate lock family from the design worker's
 * .worker_slot_N: a long genome scan must never occupy a slot that pegRNA
 * design is waiting for. The lock file name starts with a dot so the retention
 * sweep skips it -- unlinking a held lock would let the next worker create a
 * fresh inode and take a lock immediately, defeating the limit.
 */
function otAcquireSlot(string $queryDir)
{
    $waited = 0;
    while (true) {
        for ($i = 0; $i < PROPEG_OFFTARGET_SLOTS; $i++) {
            $fh = fopen("$queryDir/.offtarget_slot_$i.lock", 'c');
            if ($fh && flock($fh, LOCK_EX | LOCK_NB)) {
                return $fh;
            }
            if ($fh) {
                fclose($fh);
            }
        }
        if ($waited >= PROPEG_OFFTARGET_SLOT_WAIT) {
            return null;
        }
        sleep(2);
        $waited += 2;
    }
}

$inFile  = "$queryDir/$jobId.offtarget.in";
$rawFile = "$queryDir/$jobId.offtarget.raw";
$specFile = "$queryDir/$jobId.offtarget.spec.json";

$pattern = str_repeat('N', $spacerLength) . $pamPattern;
$lines = [$genomeDir, $pattern];
foreach ($queries as $q) {
    $lines[] = $q['pattern'] . ' ' . $maxMismatches;
}
if (file_put_contents($inFile, implode("\n", $lines) . "\n") === false) {
    otFail('The search could not be written to disk.');
}

otWrite(['status' => 'running', 'stage' => 'waiting for a free slot']);
$slot = otAcquireSlot($queryDir);
if ($slot === null) {
    otFail('The server is busy with other genome searches. Please try again shortly.');
}

otWrite(['status' => 'running', 'stage' => 'searching the genome']);

$timeout = propegGenomeTimeoutSeconds($genome);
$cmd = escapeshellarg($binary) . ' ' . escapeshellarg($inFile) . ' ' . $device . ' ' . escapeshellarg($rawFile);
if (DIRECTORY_SEPARATOR !== '\\') {
    // No PHP-side limit bounds exec(); only an external timeout actually
    // stops a stuck binary, and a stuck binary would hold the slot for ever.
    $cmd = 'timeout ' . (int) $timeout . ' ' . $cmd;
}
$output = [];
$code = 1;
exec($cmd . ' 2>&1', $output, $code);

flock($slot, LOCK_UN);
fclose($slot);

if ($code === 124) {
    @unlink($inFile);
    otFail(sprintf(
        'The %s search did not finish within %d minutes and was stopped.',
        $genome['common'],
        (int) round($timeout / 60)
    ));
}
if ($code !== 0 || !is_file($rawFile)) {
    @unlink($inFile);
    $detail = trim(implode(' ', array_slice($output, 0, 4)));
    otFail('The genome search failed to run.' . ($detail !== '' ? ' ' . $detail : ''));
}

// ---------------------------------------------------------------------------
// Score
// ---------------------------------------------------------------------------

otWrite(['status' => 'running', 'stage' => 'scoring the hits']);

$spec = [
    'genome' => [
        'accession' => $accession,
        'common'    => $genome['common'],
        'species'   => $genome['species'],
    ],
    'pam_pattern'    => $pamPattern,
    'max_mismatches' => $maxMismatches,
    'queries'        => $queries,
];
file_put_contents($specFile, json_encode($spec));

$python = otLocatePython();
if ($python === null) {
    otFail('No Python interpreter is available to score the hits.');
}

$scoredFile = "$queryDir/$jobId.offtarget.scored.json";
$scoreCmd = escapeshellarg($python) . ' '
    . escapeshellarg(__DIR__ . '/tools/offtarget_score.py')
    . ' --spec ' . escapeshellarg($specFile)
    . ' --hits ' . escapeshellarg($rawFile)
    . ' --out ' . escapeshellarg($scoredFile) . ' 2>&1';
$scoreOut = [];
$scoreCode = 1;
exec($scoreCmd, $scoreOut, $scoreCode);

// The raw hit list and the inputs are intermediates: the scored JSON supersedes
// them, and on a big genome the raw file is the largest thing the job produces.
@unlink($inFile);
@unlink($specFile);
@unlink($rawFile);

if ($scoreCode !== 0 || !is_file($scoredFile)) {
    otFail('The hits were found but could not be scored. ' . trim(implode(' ', array_slice($scoreOut, 0, 3))));
}

$scored = json_decode((string) file_get_contents($scoredFile), true);
@unlink($scoredFile);
if (!is_array($scored)) {
    otFail('The scored results could not be read back.');
}

otWrite(['status' => 'done', 'result' => $scored]);
exit(0);

/** Resolve a Python 3 able to run the scorer (stdlib only, so any will do). */
function otLocatePython(): ?string
{
    $candidates = DIRECTORY_SEPARATOR === '\\'
        ? ['python', 'python3']
        : ['python3', 'python'];
    $candidates[] = __DIR__ . '/ext_tools/peglit/venv/bin/python3';
    $candidates[] = __DIR__ . '/ext_tools/PRIDICT2/venv/bin/python3';
    foreach ($candidates as $c) {
        $out = [];
        $code = 1;
        @exec(escapeshellarg($c) . ' --version 2>&1', $out, $code);
        if ($code === 0) {
            return $c;
        }
    }
    return null;
}
