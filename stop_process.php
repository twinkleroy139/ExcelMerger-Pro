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

// Immediate stop flag picked up by merger.py
$flagContent = json_encode([
    'stopped_at' => date('c'),
    'job_id' => $safeJob
]);
@file_put_contents($outputsDir . DIRECTORY_SEPARATOR . "stop_{$safeJob}.flag", $flagContent);
@file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . "stop_{$safeJob}.flag", $flagContent);
if ($jobId === '') {
    @file_put_contents($outputsDir . DIRECTORY_SEPARATOR . "stop_all.flag", $flagContent);
}

$killedProcesses = 0;
$cleanedDirs = 0;

if (function_exists('exec')) {
    if (stripos(PHP_OS, 'WIN') === 0) {
        if ($jobId !== '') {
            $psCmd = 'powershell -NoProfile -Command "Get-CimInstance Win32_Process | Where-Object { $_.CommandLine -like \'*merger.py*\' -and $_.CommandLine -like \'*' . $jobId . '*\' } | Invoke-CimMethod -MethodName Terminate" >NUL 2>&1';
            exec($psCmd, $out, $code);
            if ($code === 0) $killedProcesses++;
        }
    } else {
        $pattern = $jobId !== '' ? "merger.py.*{$jobId}" : "merger.py";
        exec("pkill -f " . escapeshellarg($pattern) . " >/dev/null 2>&1", $out, $code);
        if ($code === 0) $killedProcesses++;
    }
}

function removeDirRecursive($dir) {
    if (!is_dir($dir)) return false;
    $items = @scandir($dir);
    if ($items === false) return false;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            removeDirRecursive($path);
        } else {
            @unlink($path);
        }
    }
    return @rmdir($dir);
}

if (is_dir($outputsDir)) {
    $entries = @scandir($outputsDir);
    if ($entries !== false) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $fullPath = $outputsDir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($fullPath) && strpos($entry, 'extracted_files') === 0) {
                if ($jobId === '' || strpos($entry, $jobId) !== false) {
                    if (removeDirRecursive($fullPath)) {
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
    'stop_flag_written' => true,
    'processes_signaled' => $killedProcesses,
    'temp_dirs_cleaned' => $cleanedDirs,
    'message' => 'Immediate stop flag set, background signal sent, and temp folders cleaned.'
]);