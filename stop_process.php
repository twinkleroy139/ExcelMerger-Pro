<?php
// stop_process.php
require_once __DIR__ . '/includes/auth.php';
header('Content-Type: application/json');

$jobId = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['job_id'] ?? ($_GET['job_id'] ?? ''));
$safeJob = $jobId !== '' ? $jobId : 'all';

$outputsDir = __DIR__ . '/outputs';
$uploadsDir = __DIR__ . '/uploads';
if (!is_dir($outputsDir)) @mkdir($outputsDir, 0755, true);
if (!is_dir($uploadsDir)) @mkdir($uploadsDir, 0755, true);

// 1. Write immediate stop flags
$flagPayload = json_encode([
    'status' => 'stopped',
    'stopped_at' => date('c'),
    'job_id' => $safeJob
]);
@file_put_contents($outputsDir . DIRECTORY_SEPARATOR . "stop_{$safeJob}.flag", $flagPayload);
@file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . "stop_{$safeJob}.flag", $flagPayload);
@file_put_contents($outputsDir . DIRECTORY_SEPARATOR . "{$safeJob}.status", $flagPayload);

$killedPid = null;
$processKilled = false;

// 2. Kill tracked PID immediately
if ($jobId !== '') {
    $pidFile = $outputsDir . DIRECTORY_SEPARATOR . "{$jobId}.pid";
    if (is_file($pidFile)) {
        $pid = (int)trim((string)@file_get_contents($pidFile));
        if ($pid > 0) {
            $killedPid = $pid;
            if (stripos(PHP_OS, 'WIN') === 0 && function_exists('exec')) {
                exec("taskkill /F /T /PID {$pid} >NUL 2>&1", $out, $code);
                $processKilled = ($code === 0);
            } else {
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, SIGTERM);
                    usleep(100000);
                    $processKilled = @posix_kill($pid, SIGKILL);
                }
                if (!$processKilled && function_exists('exec')) {
                    exec("kill -9 -{$pid} >/dev/null 2>&1 || kill -9 {$pid} >/dev/null 2>&1", $out, $code);
                    $processKilled = ($code === 0);
                }
            }
        }
        @unlink($pidFile);
    }
}

// Fallback process kill by pattern match
if (!$processKilled && function_exists('exec')) {
    if (stripos(PHP_OS, 'WIN') === 0) {
        if ($jobId !== '') {
            $psCmd = 'powershell -NoProfile -Command "Get-CimInstance Win32_Process | Where-Object { $_.CommandLine -like \'*merger.py*\' -and $_.CommandLine -like \'*' . $jobId . '*\' } | Invoke-CimMethod -MethodName Terminate" >NUL 2>&1';
            exec($psCmd, $out, $code);
            if ($code === 0) $processKilled = true;
        }
    } else {
        $pattern = $jobId !== '' ? "merger.py.*{$jobId}" : "merger.py";
        exec("pkill -9 -f " . escapeshellarg($pattern) . " >/dev/null 2>&1", $out, $code);
        if ($code === 0) $processKilled = true;
    }
}

function removeDirNow($dir) {
    if (!is_dir($dir)) return false;
    $items = @scandir($dir);
    if ($items === false) return false;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $target = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($target)) {
            removeDirNow($target);
        } else {
            @unlink($target);
        }
    }
    return @rmdir($dir);
}

// 3. Purge temporary extraction directories
$cleanedDirs = 0;
if (is_dir($outputsDir)) {
    $entries = @scandir($outputsDir);
    if ($entries !== false) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $full = $outputsDir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($full) && strpos($entry, 'extracted_files') === 0) {
                if ($jobId === '' || strpos($entry, $jobId) !== false) {
                    if (removeDirNow($full)) {
                        $cleanedDirs++;
                    }
                }
            }
        }
    }
}

echo json_encode([
    'status' => 'stopped',
    'job_id' => $safeJob,
    'pid' => $killedPid,
    'process_killed' => $processKilled,
    'temp_dirs_cleaned' => $cleanedDirs,
    'message' => 'Immediate stop executed, process killed, and temp folders cleaned.'
]);