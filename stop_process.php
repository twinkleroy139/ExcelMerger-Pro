<?php
// stop_process.php
require_once __DIR__ . '/includes/auth.php';
header('Content-Type: application/json');

$jobId = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['job_id'] ?? ($_GET['job_id'] ?? ''));

$killedProcesses = 0;
$cleanedDirs = 0;

if (function_exists('exec')) {
    if (stripos(PHP_OS, 'WIN') === 0) {
        $cmd = $jobId !== ''
            ? 'wmic process where "commandline like \'%merger.py%\' and commandline like \'%' . $jobId . '%\'" call terminate 2>NUL'
            : 'taskkill /F /IM python.exe /FI "WINDOWTITLE eq merger.py*" 2>NUL';
        exec($cmd, $out, $code);
        if ($code === 0) {
            $killedProcesses++;
        }
    } else {
        $pattern = $jobId !== '' ? "merger.py.*{$jobId}" : "merger.py";
        exec("pkill -f " . escapeshellarg($pattern) . " 2>/dev/null", $out, $code);
        if ($code === 0) {
            $killedProcesses++;
        }
    }
}

function removeDirRecursive($dir) {
    if (!is_dir($dir)) return false;
    $items = scandir($dir);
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

$outputsDir = __DIR__ . '/outputs';
if (is_dir($outputsDir)) {
    $entries = scandir($outputsDir);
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
    'job_id' => $jobId ?: 'all',
    'processes_signaled' => $killedProcesses,
    'temp_dirs_cleaned' => $cleanedDirs,
    'message' => 'Stop signal sent to background process and temporary extraction folders cleaned.'
]);