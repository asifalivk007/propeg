<?php
/**
 * tools/cleanup_jobs.php
 *
 * Retention for PROpeg's on-disk artefacts. Two entry points share one policy:
 *
 *   - submit_design.php includes this file and calls propegSweepAll(), so an
 *     install with no scheduled task still bounds its own disk use;
 *   - operators run `php tools/cleanup_jobs.php` from cron or Task Scheduler,
 *     with --dry-run and --days=N available.
 *
 * What it sweeps
 *   query/                            one job = <id>.fa .json .log
 *                                     .request.json .result, deleted as a set
 *   ext_tools/PRIDICT2/predictions/   *.csv left behind by a crashed run.
 *                                     A healthy run deletes its own CSV as soon
 *                                     as the scores are parsed
 *                                     (process_pegrna.php), because nothing
 *                                     reads it afterwards and each one is
 *                                     ~1.5 MB. This is the backstop.
 *
 * What it never touches: any dot-file. That covers query/.htaccess,
 * .gitkeep, and above all query/.worker_slot_N.lock — process_pegrna.php holds
 * those open under flock for bounded concurrency, and unlinking one while a
 * worker holds it lets the next worker create a fresh inode and take the lock
 * straight away, silently defeating the limit.
 *
 * Results links stay valid for exactly this long; results.php reads the same
 * constant so the "expired" page and the sweep can never disagree.
 */

// Keep a design's results reachable for this long. results.php tells the user
// this number, so change it here and nowhere else.
const PROPEG_JOB_RETENTION_DAYS = 30;

/** Retention window in seconds. */
function propegRetentionSeconds(): int
{
    return PROPEG_JOB_RETENTION_DAYS * 86400;
}

/**
 * Is this job id older than the retention window?
 *
 * Job ids are minted as date('Y-m-d_H-i-s') . '_' . 8 hex chars
 * (submit_design.php), so the creation time is readable from the id alone --
 * no index, and still answerable after the files are gone.
 *
 * @return array{valid:bool, created:?int, expired:bool}
 */
function propegInspectJobId(string $jobId, ?int $maxAge = null): array
{
    $maxAge = $maxAge ?? propegRetentionSeconds();
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})_(\d{2})-(\d{2})-(\d{2})_[0-9a-f]{8}$/', $jobId, $m)) {
        return ['valid' => false, 'created' => null, 'expired' => false];
    }
    $created = mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
    if ($created === false) {
        return ['valid' => false, 'created' => null, 'expired' => false];
    }
    return [
        'valid'   => true,
        'created' => $created,
        'expired' => (time() - $created) > $maxAge,
    ];
}

/**
 * Delete whole job artefact sets older than $maxAge from query/.
 *
 * Grouped by job id and judged on the newest file in the group: the worker
 * rewrites <id>.json on completion while <id>.request.json keeps the submit
 * time, and a half-deleted job would render as a broken result rather than an
 * honest "expired".
 *
 * @return array{groups:int, files:int, bytes:int}
 */
function propegSweepJobs(string $queryDir, ?int $maxAge = null, bool $dryRun = false): array
{
    $maxAge = $maxAge ?? propegRetentionSeconds();
    $stats = ['groups' => 0, 'files' => 0, 'bytes' => 0];
    if (!is_dir($queryDir)) {
        return $stats;
    }

    $groups = [];
    foreach (glob($queryDir . '/*') as $path) {
        if (!is_file($path)) {
            continue;
        }
        $base = basename($path);
        if ($base === '' || $base[0] === '.') {
            continue;                       // .htaccess, .gitkeep, worker locks
        }
        $dot = strpos($base, '.');
        $id = $dot === false ? $base : substr($base, 0, $dot);
        $groups[$id]['files'][] = $path;
        $mtime = @filemtime($path) ?: 0;
        $groups[$id]['newest'] = max($groups[$id]['newest'] ?? 0, $mtime);
    }

    $cutoff = time() - $maxAge;
    foreach ($groups as $group) {
        if ($group['newest'] > $cutoff) {
            continue;
        }
        $stats['groups']++;
        foreach ($group['files'] as $path) {
            $stats['bytes'] += (int) @filesize($path);
            $stats['files']++;
            if (!$dryRun) {
                @unlink($path);
            }
        }
    }
    return $stats;
}

/**
 * Delete PRIDICT2 prediction CSVs older than $maxAge.
 *
 * Only *.csv, so PRIDICT's own predictions_in_this_folder.txt survives.
 *
 * @return array{files:int, bytes:int}
 */
function propegSweepPridict(string $predictionsDir, ?int $maxAge = null, bool $dryRun = false): array
{
    $maxAge = $maxAge ?? propegRetentionSeconds();
    $stats = ['files' => 0, 'bytes' => 0];
    if (!is_dir($predictionsDir)) {
        return $stats;
    }

    $cutoff = time() - $maxAge;
    foreach (glob($predictionsDir . '/*.csv') as $path) {
        if (!is_file($path)) {
            continue;
        }
        if (basename($path)[0] === '.') {
            continue;
        }
        if ((@filemtime($path) ?: 0) > $cutoff) {
            continue;
        }
        $stats['bytes'] += (int) @filesize($path);
        $stats['files']++;
        if (!$dryRun) {
            @unlink($path);
        }
    }
    return $stats;
}

/**
 * Sweep every artefact directory under $root.
 *
 * @return array{jobs:array, pridict:array}
 */
function propegSweepAll(string $root, ?int $maxAge = null, bool $dryRun = false): array
{
    return [
        'jobs'    => propegSweepJobs($root . '/query', $maxAge, $dryRun),
        'pridict' => propegSweepPridict($root . '/ext_tools/PRIDICT2/predictions', $maxAge, $dryRun),
    ];
}

/** Human-readable byte count for the CLI report. */
function propegFormatBytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return sprintf('%.1f MB', $bytes / 1048576);
    }
    if ($bytes >= 1024) {
        return sprintf('%.1f KB', $bytes / 1024);
    }
    return $bytes . ' B';
}

// ---------------------------------------------------------------------------
// Entry points
// ---------------------------------------------------------------------------

// Never serve this over HTTP. tools/.htaccess denies the directory on Apache,
// but Caddy ignores .htaccess entirely, so the guard lives here too.
if (PHP_SAPI !== 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

// Run only when invoked directly, not when submit_design.php includes us.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $dryRun = false;
    $quiet  = false;
    $days   = PROPEG_JOB_RETENTION_DAYS;

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--dry-run' || $arg === '-n') {
            $dryRun = true;
        } elseif ($arg === '--quiet' || $arg === '-q') {
            $quiet = true;
        } elseif (preg_match('/^--days=(\d+)$/', $arg, $m)) {
            $days = (int) $m[1];
        } elseif ($arg === '--help' || $arg === '-h') {
            fwrite(STDOUT, "Usage: php tools/cleanup_jobs.php [--dry-run] [--days=N] [--quiet]\n"
                . "Deletes job artefacts in query/ and leftover PRIDICT2 prediction CSVs\n"
                . "older than N days (default " . PROPEG_JOB_RETENTION_DAYS . ").\n");
            exit(0);
        } else {
            fwrite(STDERR, "Unknown option: $arg (try --help)\n");
            exit(2);
        }
    }

    if ($days < 1) {
        fwrite(STDERR, "--days must be at least 1.\n");
        exit(2);
    }

    $root = dirname(__DIR__);
    $result = propegSweepAll($root, $days * 86400, $dryRun);

    if (!$quiet) {
        $tag = $dryRun ? 'would delete' : 'deleted';
        fwrite(STDOUT, sprintf(
            "[%s] PROpeg cleanup (older than %d days)\n"
            . "  query/      %s %d job(s), %d file(s), %s\n"
            . "  predictions %s %d CSV(s), %s\n",
            date('Y-m-d H:i:s'), $days,
            $tag, $result['jobs']['groups'], $result['jobs']['files'],
            propegFormatBytes($result['jobs']['bytes']),
            $tag, $result['pridict']['files'],
            propegFormatBytes($result['pridict']['bytes'])
        ));
    }
    exit(0);
}
