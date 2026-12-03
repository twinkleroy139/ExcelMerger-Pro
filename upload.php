<?php
// upload.php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/security_tokens.php';
set_time_limit(0);

$userId = getCurrentUserId();

function renderMergeError($message, $details = [], $rawOutput = '') {
    http_response_code(500);
    $safeMsg = htmlspecialchars($message);
    $safeRaw = htmlspecialchars($rawOutput);
    echo "<!DOCTYPE html><html lang='en'><head><meta charset='UTF-8'><title>Merge Diagnostic Terminal</title>";
    echo "<script src='https://cdn.tailwindcss.com'></script></head>";
    echo "<body class='bg-gray-950 text-gray-100 font-mono p-6'>";
    echo "<div class='max-w-4xl mx-auto bg-gray-900 border border-red-500/50 rounded-lg p-6 space-y-4'>";
    echo "<div class='flex justify-between items-center'>";
    echo "<div class='text-red-400 font-bold text-sm'>&gt;&gt; PIPELINE DIAGNOSTIC TERMINAL [FAILED]</div>";
    echo "<a href='index.php' class='bg-gray-800 hover:bg-gray-700 text-cyan-300 border border-cyan-500/40 font-bold px-3 py-1 rounded text-xs'>Refresh</a>";
    echo "</div>";
    echo "<div class='bg-black/70 border border-red-500/30 p-4 rounded text-xs space-y-2'>";
    echo "<div><span class='text-red-400 font-bold'>WHY IT FAILED:</span> <span class='text-gray-200'>{$safeMsg}</span></div>";

    if (!empty($details) && is_array($details)) {
        echo "<div class='pt-2 border-t border-gray-800'><div class='text-cyan-400 font-bold mb-1'>FILE &amp; FIX REPORT:</div><ul class='space-y-2'>";
        foreach ($details as $item) {
            $fName = htmlspecialchars($item['file'] ?? 'Archive / Unknown File');
            $fWhy  = htmlspecialchars($item['why'] ?? $item['reason'] ?? 'Processing error');
            $fFix  = htmlspecialchars($item['fix'] ?? 'Check file format, row/column size, or split into smaller ZIP batches.');
            echo "<li class='bg-gray-950 border border-gray-800 p-3 rounded'>";
            echo "<div class='text-yellow-300 font-bold'>File: {$fName}</div>";
            echo "<div class='text-red-300'>Why: {$fWhy}</div>";
            echo "<div class='text-green-300'>How to solve: {$fFix}</div>";
            echo "</li>";
        }
        echo "</ul></div>";
    }

    if ($safeRaw !== '') {
        echo "<div class='pt-2 border-t border-gray-800'>";
        echo "<div class='text-gray-400 font-bold mb-1'>RAW TERMINAL OUTPUT:</div>";
        echo "<pre class='text-[11px] text-gray-300 whitespace-pre-wrap overflow-x-auto'>{$safeRaw}</pre>";
        echo "</div>";
    }

    echo "</div>";
    echo "<div><a href='index.php' class='inline-block bg-cyan-600 hover:bg-cyan-500 text-gray-950 font-bold px-4 py-2 rounded text-xs'>&lt;-- Return to Dashboard</a></div>";
    echo "</div></body></html>";
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_FILES['zip_file']) || $_FILES['zip_file']['error'] !== UPLOAD_ERR_OK) {
        $errCode = $_FILES['zip_file']['error'] ?? -1;
        $why = "Upload failed before reaching merger (PHP upload error code: {$errCode}).";
        if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
            $why = "Uploaded file exceeds upload_max_filesize or post_max_size.";
        }
        renderMergeError($why, [[
            'file' => $_FILES['zip_file']['name'] ?? 'uploaded.zip',
            'why'  => $why,
            'fix'  => 'Ensure uploads.ini has upload_max_filesize and post_max_size set to at least 128M, and verify server/proxy body limits.'
        ]]);
    }

    $uploadDir = __DIR__ . '/uploads/';
    $outputDir = __DIR__ . '/outputs/';

    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
    if (!is_dir($outputDir)) mkdir($outputDir, 0755, true);

    $jobId = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['job_id'] ?? ('job_' . time()));
    $fileName = time() . '_' . basename($_FILES['zip_file']['name']);
    $zipPath = $uploadDir . $fileName;
    $outputFileName = 'Master_Output_' . time();
    $outputPath = $outputDir . $outputFileName;

    $exportFormat = $_POST['export_format'] ?? 'xlsx';
    $sheetMode    = $_POST['sheet_mode'] ?? 'first';
    $dedupMode    = $_POST['dedup_mode'] ?? 'full-row';
    $dedupKeys    = $_POST['dedup_keys'] ?? '';
    $keepOption   = $_POST['keep_option'] ?? 'first';
    $stripStyles  = isset($_POST['strip_styles']) ? '1' : '0';

    if (!move_uploaded_file($_FILES['zip_file']['tmp_name'], $zipPath)) {
        renderMergeError("Could not move uploaded archive into uploads directory.", [[
            'file' => basename($_FILES['zip_file']['name']),
            'why'  => 'move_uploaded_file() failed due to permissions or insufficient temporary disk space.',
            'fix'  => 'Check write permissions on uploads/ and verify available disk space on the host.'
        ]]);
    }

    $pythonScript = __DIR__ . '/python_scripts/merger.py';
    $escapedZipPath = escapeshellarg($zipPath);
    $escapedOutputPath = escapeshellarg($outputPath);
    $escapedExportFormat = escapeshellarg($exportFormat);
    $escapedDedupMode = escapeshellarg($dedupMode);
    $escapedDedupKeys = escapeshellarg($dedupKeys);
    $escapedKeepOption = escapeshellarg($keepOption);
    $escapedStripStyles = escapeshellarg($stripStyles);
    $escapedSheetMode = escapeshellarg($sheetMode);
    $escapedJobId = escapeshellarg($jobId);

    $command = "python3 " . escapeshellarg($pythonScript) .
               " {$escapedZipPath} {$escapedOutputPath} {$escapedExportFormat}" .
               " {$escapedDedupMode} {$escapedDedupKeys} {$escapedKeepOption}" .
               " {$escapedStripStyles} {$escapedSheetMode} {$escapedJobId} 2>&1";

    $output = shell_exec($command);
    if ($output === null) {
        $commandWin = "python " . escapeshellarg($pythonScript) .
                      " {$escapedZipPath} {$escapedOutputPath} {$escapedExportFormat}" .
                      " {$escapedDedupMode} {$escapedDedupKeys} {$escapedKeepOption}" .
                      " {$escapedStripStyles} {$escapedSheetMode} {$escapedJobId} 2>&1";
        $output = shell_exec($commandWin);
    }

    @unlink($zipPath);

    $trimmedOutput = trim((string)$output);
    $data = json_decode($trimmedOutput, true);

    if ($data && isset($data['status']) && $data['status'] === 'success') {
        if ($userId) {
            global $pdo;
            $logStmt = $pdo->prepare("INSERT INTO history (user_id, total_files, input_rows, output_rows, output_file) VALUES (?, ?, ?, ?, ?)");
            $logStmt->execute([
                $userId,
                $data['total_files'],
                $data['input_rows'],
                $data['output_rows'],
                $data['output_file']
            ]);
        }

        $downloadToken = generate_secure_download_token($data['output_file'], $userId);

        $params = http_build_query([
            'success' => 1,
            'token' => $downloadToken,
            'total_files' => $data['total_files'],
            'input_rows' => $data['input_rows'],
            'duplicates_removed' => $data['duplicates_removed'] ?? 0,
            'output_rows' => $data['output_rows']
        ]);

        header("Location: index.php?$params");
        exit;
    }

    $errorMsg = $data['message'] ?? 'Pipeline exited before returning valid JSON (often caused by memory limit/OOM or gateway timeout on large archives).';
    $diagnostics = $data['diagnostics'] ?? [];
    if (empty($diagnostics)) {
        $diagnostics[] = [
            'file' => basename($_FILES['zip_file']['name']),
            'why'  => $errorMsg,
            'fix'  => 'Export large spreadsheets as .csv, disable style sanitization on huge .xlsx files if RAM spikes, or split large ZIPs into smaller batches.'
        ];
    }

    renderMergeError($errorMsg, $diagnostics, $trimmedOutput);
}