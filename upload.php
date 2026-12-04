<?php
// upload.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/security_tokens.php';
if (session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}
set_time_limit(0);

$userId = getCurrentUserId();
$uploadDir = __DIR__ . '/uploads/';
$outputDir = __DIR__ . '/outputs/';
if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
if (!is_dir($outputDir)) @mkdir($outputDir, 0755, true);

function readLogTail($logFile, $maxChars = 600) {
    if (!is_file($logFile)) return '';
    $txt = trim((string)@file_get_contents($logFile));
    if ($txt === '') return '';
    if (strlen($txt) > $maxChars) {
        $txt = '...' . substr($txt, -$maxChars);
    }
    return $txt;
}

function isPidRunning($pid) {
    $pid = (int)$pid;
    if ($pid <= 0) return false;
    if (function_exists('posix_kill')) {
        if (@posix_kill($pid, 0)) return true;
    }
    if (stripos(PHP_OS, 'WIN') !== 0 && function_exists('exec')) {
        exec("ps -p {$pid} -o pid= 2>/dev/null", $out, $code);
        return ($code === 0 && !empty($out));
    }
    return true;
}

// Endpoint for frontend background job polling
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['poll_job'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $pollId = preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['poll_job']);
    $statusFile = $outputDir . $pollId . '.status';
    $pidFile = $outputDir . $pollId . '.pid';
    $logFile = $outputDir . $pollId . '.log';

    if (!is_file($statusFile)) {
        echo json_encode(['status' => 'running', 'message' => 'Worker starting...']);
        exit;
    }

    $raw = trim((string)@file_get_contents($statusFile));
    $decoded = json_decode($raw, true);

    if (is_array($decoded) && isset($decoded['status'])) {
        if ($decoded['status'] === 'running') {
            $age = time() - (int)@filemtime($statusFile);
            if ($age >= 3 && is_file($pidFile)) {
                $pid = (int)trim((string)@file_get_contents($pidFile));
                if ($pid > 0 && !isPidRunning($pid)) {
                    $tail = readLogTail($logFile);
                    $msg = 'Worker process ended before completing.';
                    if ($tail !== '') {
                        $msg .= ' Log: ' . $tail;
                    }
                    $errPayload = [
                        'status' => 'error',
                        'message' => $msg
                    ];
                    @file_put_contents($statusFile, json_encode($errPayload));
                    echo json_encode($errPayload);
                    exit;
                }
            }
        }

        if ($decoded['status'] === 'success' && !empty($decoded['output_file'])) {
            $outFile = $decoded['output_file'];
            if ($userId) {
                global $pdo;
                $logStmt = $pdo->prepare("INSERT INTO history (user_id, total_files, input_rows, output_rows, output_file) VALUES (?, ?, ?, ?, ?)");
                $logStmt->execute([
                    $userId,
                    $decoded['total_files'] ?? 0,
                    $decoded['input_rows'] ?? 0,
                    $decoded['output_rows'] ?? 0,
                    $outFile
                ]);
            }
            $token = generate_secure_download_token($outFile, $userId);
            $decoded['redirect_url'] = 'index.php?' . http_build_query([
                'success' => 1,
                'token' => $token,
                'total_files' => $decoded['total_files'] ?? 0,
                'input_rows' => $decoded['input_rows'] ?? 0,
                'duplicates_removed' => $decoded['duplicates_removed'] ?? 0,
                'output_rows' => $decoded['output_rows'] ?? 0
            ]);
        }
        echo json_encode($decoded);
        exit;
    }

    echo json_encode(['status' => 'running', 'message' => 'Processing in background...']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['zip_file'])) {
    header('Content-Type: application/json');

    if ($_FILES['zip_file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Upload failed with PHP error code ' . $_FILES['zip_file']['error']
        ]);
        exit;
    }

    $jobId = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['job_id'] ?? ('job_' . time()));
    $fileName = $jobId . '_' . basename($_FILES['zip_file']['name']);
    $zipPath = $uploadDir . $fileName;
    $outputPath = $outputDir . 'Master_Output_' . $jobId;
    $statusFile = $outputDir . $jobId . '.status';
    $pidFile = $outputDir . $jobId . '.pid';
    $logFile = $outputDir . $jobId . '.log';

    if (!move_uploaded_file($_FILES['zip_file']['tmp_name'], $zipPath)) {
        echo json_encode(['status' => 'error', 'message' => 'Could not save uploaded ZIP file.']);
        exit;
    }

    @file_put_contents($statusFile, json_encode([
        'status' => 'running',
        'job_id' => $jobId,
        'message' => 'Processing in background...'
    ]));

    $pythonScript = __DIR__ . '/python_scripts/merger.py';
    $exportFormat = $_POST['export_format'] ?? 'xlsx';
    $sheetMode    = $_POST['sheet_mode'] ?? 'first';
    $dedupMode    = $_POST['dedup_mode'] ?? 'full-row';
    $dedupKeys    = $_POST['dedup_keys'] ?? '';
    $keepOption   = $_POST['keep_option'] ?? 'first';
    $stripStyles  = isset($_POST['strip_styles']) ? '1' : '0';
    $filterCol    = $_POST['filter_column'] ?? '';
    $filterVal    = $_POST['filter_value'] ?? '';

    $args = escapeshellarg($zipPath) . " " .
            escapeshellarg($outputPath) . " " .
            escapeshellarg($exportFormat) . " " .
            escapeshellarg($dedupMode) . " " .
            escapeshellarg($dedupKeys) . " " .
            escapeshellarg($keepOption) . " " .
            escapeshellarg($stripStyles) . " " .
            escapeshellarg($sheetMode) . " " .
            escapeshellarg($jobId) . " " .
            escapeshellarg($filterCol) . " " .
            escapeshellarg($filterVal);

    if (stripos(PHP_OS, 'WIN') === 0) {
        $cmd = "start /B \"\" python -u " . escapeshellarg($pythonScript) . " {$args} > " . escapeshellarg($logFile) . " 2>&1";
        pclose(popen($cmd, "r"));
    } else {
        $pyBin = trim((string)@shell_exec("command -v python3 || command -v python")) ?: 'python3';
        $cmd = "nohup {$pyBin} -u " . escapeshellarg($pythonScript) . " {$args} </dev/null >" . escapeshellarg($logFile) . " 2>&1 & echo $!";
        $pidStr = trim((string)@shell_exec($cmd));
        if (ctype_digit($pidStr)) {
            @file_put_contents($pidFile, $pidStr);
        }
    }

    echo json_encode([
        'status' => 'queued',
        'job_id' => $jobId,
        'message' => 'Job started in background.'
    ]);
    exit;
}