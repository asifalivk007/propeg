<?php
/**
 * submit_design.php
 * Async entry point for pegRNA design. Enqueues the job, spawns a detached
 * CLI worker (process_pegrna.php <job_id>), and returns the job id immediately
 * so the browser can poll job_status.php instead of holding the connection
 * open for minutes (which any proxy/CDN would time out).
 */

header('Content-Type: application/json');

$inputSequence = $_POST['inputSequence'] ?? '';
if (trim($inputSequence) === '') {
    echo json_encode(['success' => false, 'error' => 'Input sequence is required']);
    exit;
}

$query_dir = __DIR__ . '/query';
if (!is_dir($query_dir)) {
    mkdir($query_dir, 0777, true);
}

// Opportunistic retention sweep, so an install with no scheduled task still
// bounds its own disk use. The window, the rules and the operator CLI all
// live in tools/cleanup_jobs.php, which results.php also reads so the
// "expired" page can never disagree with what was actually deleted.
require_once __DIR__ . '/tools/cleanup_jobs.php';
propegSweepAll(__DIR__);

// locatePhpCli() / spawnDetached() used to live at the foot of this file.
// api/offtarget.php needs the same two, so they moved to tools/spawn.php
// rather than being copied into a second caller.
require_once __DIR__ . '/tools/spawn.php';

$job_id = date('Y-m-d_H-i-s') . '_' . bin2hex(random_bytes(4));

// Persist the exact POST params for the worker, and the initial status.
if (file_put_contents("$query_dir/$job_id.request.json", json_encode($_POST)) === false) {
    echo json_encode(['success' => false, 'error' => 'Could not queue the job (write failed).']);
    exit;
}
file_put_contents("$query_dir/$job_id.json", json_encode(['status' => 'queued']));

// Spawn the detached worker.
$php = propegLocatePhpCli();
$worker = escapeshellarg($php) . ' '
        . escapeshellarg(__DIR__ . '/process_pegrna.php') . ' '
        . escapeshellarg($job_id);
propegSpawnDetached($worker, "$query_dir/$job_id.log");

echo json_encode(['success' => true, 'job_id' => $job_id, 'status' => 'queued']);
