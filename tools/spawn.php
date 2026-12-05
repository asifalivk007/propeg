<?php
/**
 * tools/spawn.php
 *
 * Launching a detached CLI worker, in one place.
 *
 * Both submit_design.php and api/offtarget.php hand long work to a background
 * PHP process and return at once, and both have to find a PHP CLI binary and
 * detach the child the same way on both platforms. Keeping one copy means a
 * fix to either -- a new interpreter location, a change in how the child is
 * detached -- cannot reach one caller and miss the other.
 *
 * Included, never requested: tools/.htaccess denies the directory, and nothing
 * here runs at include time.
 */

/** Locate a PHP CLI binary usable for a background worker. */
function propegLocatePhpCli(): string
{
    $cands = [];
    if (defined('PHP_BINDIR') && PHP_BINDIR) {
        $cands[] = PHP_BINDIR . (DIRECTORY_SEPARATOR === '\\' ? '\\php.exe' : '/php');
    }
    if (DIRECTORY_SEPARATOR === '\\') {
        $cands[] = 'C:\\xampp\\php\\php.exe';
    } else {
        $cands[] = '/usr/bin/php';
        $cands[] = '/usr/local/bin/php';
    }
    foreach ($cands as $c) {
        if (@is_file($c)) {
            return $c;
        }
    }
    return 'php'; // fall back to PATH
}

/** Launch a command fully detached so the web request can return at once. */
function propegSpawnDetached(string $cmd, string $logfile): void
{
    if (DIRECTORY_SEPARATOR === '\\') {
        // Windows (dev): start in a detached, hidden process.
        pclose(popen('start /B "" ' . $cmd . ' > ' . escapeshellarg($logfile) . ' 2>&1', 'r'));
    } else {
        // Linux (prod): setsid so the child survives after PHP-FPM returns.
        exec('setsid ' . $cmd . ' > ' . escapeshellarg($logfile) . ' 2>&1 &');
    }
}
