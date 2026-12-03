<?php
// index.php
require_once __DIR__ . '/includes/auth.php';

$isLoggedIn = isLoggedIn();
$username = getCurrentUsername();
$userId = getCurrentUserId();

$userHistory = [];
if ($isLoggedIn) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT * FROM history WHERE user_id = ? ORDER BY created_at DESC LIMIT 10");
    $stmt->execute([$userId]);
    $userHistory = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>ExcelMerger Pro - Enterprise Cyberpunk Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="styles.css">
</head>
<body class="bg-gray-900 min-h-screen text-gray-100 font-mono">
    <nav class="bg-gray-800 border-b border-cyan-500/30 text-cyan-400 p-4 shadow flex justify-between items-center px-8">
        <h1 class="text-xl font-bold tracking-wider">EXCEL_MERGER_PRO // v3.1 [MODULAR ENGINE]</h1>
        <div>
            <?php if($isLoggedIn): ?>
                <span class="mr-4 text-xs">USER: <strong><?= htmlspecialchars($username) ?></strong></span>
                <a href="logout.php" class="bg-gray-700 hover:bg-gray-600 text-cyan-300 px-3 py-1 rounded text-xs border border-cyan-500/30">Logout</a>
            <?php else: ?>
                <span class="mr-4 text-xs text-gray-400">GUEST MODE (Session Data Only)</span>
                <a href="login.php" class="bg-cyan-600 hover:bg-cyan-500 text-gray-950 font-bold px-3 py-1 rounded text-xs transition">Admin Login</a>
            <?php endif; ?>
        </div>
    </nav>

    <div class="max-w-4xl mx-auto mt-10 p-4 space-y-8">
        <?php include __DIR__ . '/includes/dashboard_form.php'; ?>
        <?php include __DIR__ . '/includes/preview_modal.php'; ?>
        <?php include __DIR__ . '/includes/history_panel.php'; ?>
    </div>

    <script>
        let terminalPollTimer = null;

        document.getElementById('zipFileInput').addEventListener('change', function(e) {
            const file = e.target.files[0];
            if (!file) return;

            const modal = document.getElementById('previewModal');
            const content = document.getElementById('previewContent');
            modal.classList.remove('hidden');
            content.innerHTML = '<p class="text-cyan-300 animate-pulse">>> Inspecting archive headers and structure...</p>';

            let formData = new FormData();
            formData.append('zip_file', file);

            fetch('preview_ajax.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    let html = `<p class="text-green-400 font-bold mb-2">>> ARCHIVE INSPECTION SUCCESSFUL (${data.files.length} files detected):</p>`;
                    data.files.forEach(f => {
                        html += `
                            <div class="bg-gray-900 border border-cyan-500/30 p-3 rounded mb-2">
                                <div class="text-cyan-300 font-bold mb-1">FILE: ${f.filename}</div>
                        `;
                        if (f.error) {
                            html += `<div class="text-red-400">${f.error}</div>`;
                        } else {
                            html += `<div class="text-gray-400 mb-1">Sample Rows Read: ${f.sample_rows}</div>`;
                            html += `<div class="text-gray-300"><span class="text-cyan-400">Detected Columns:</span> ${f.columns.join(', ')}</div>`;
                        }
                        html += `</div>`;
                    });
                    content.innerHTML = html;
                } else {
                    content.innerHTML = `<p class="text-red-400">>> ERROR: ${data.message || 'Could not parse preview.'}</p>`;
                }
            })
            .catch(err => {
                content.innerHTML = `<p class="text-red-400">>> SYSTEM ERROR: Failed to communicate with preview server.</p>`;
            });
        });

        function closePreviewModal() {
            document.getElementById('previewModal').classList.add('hidden');
        }

        function showTerminalLoader(e) {
            if (e) e.preventDefault();

            const form = document.getElementById('mergeForm');
            const submitBtn = document.getElementById('submitBtn');
            const loader = document.getElementById('terminalLoader');
            const logOut = document.getElementById('terminalLogOutput');
            const adviceBox = document.getElementById('terminalStallAdvice');
            const badge = document.getElementById('terminalStateBadge');
            const jobId = document.getElementById('jobIdInput')?.value || '';
            const fileInput = document.getElementById('zipFileInput');
            const fileObj = fileInput?.files?.[0];

            if (!fileObj) return false;

            const fileLabel = `${fileObj.name} (${(fileObj.size / (1024 * 1024)).toFixed(2)} MB)`;
            submitBtn.disabled = true;
            submitBtn.innerText = 'Processing Pipeline...';
            loader.classList.remove('hidden');
            adviceBox.classList.add('hidden');
            badge.innerText = 'UPLOADING';

            logOut.textContent =
                `> Job ID: ${jobId}\n` +
                `> Payload: ${fileLabel}\n` +
                `> Uploading archive to server...`;

            const formData = new FormData(form);
            const startedAt = Date.now();

            fetch('upload.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(startData => {
                if (startData.status !== 'queued') {
                    badge.innerText = 'ERROR';
                    logOut.textContent += `\n> Failed: ${startData.message || 'Could not start job.'}`;
                    submitBtn.disabled = false;
                    submitBtn.innerText = 'Initialize Enterprise Data Merge // Run Job';
                    return;
                }

                badge.innerText = 'RUNNING IN BG';
                logOut.textContent += `\n> Background job active [${jobId}].`;

                if (terminalPollTimer) clearInterval(terminalPollTimer);
                terminalPollTimer = setInterval(() => {
                    const elapsed = Math.floor((Date.now() - startedAt) / 1000);
                    if (elapsed >= 25) {
                        badge.innerText = 'LONG RUNNING';
                        adviceBox.classList.remove('hidden');
                    }

                    fetch(`upload.php?poll_job=${encodeURIComponent(jobId)}`)
                        .then(r => r.json())
                        .then(st => {
                            if (st.status === 'success' && st.redirect_url) {
                                clearInterval(terminalPollTimer);
                                window.location.href = st.redirect_url;
                            } else if (st.status === 'stopped') {
                                clearInterval(terminalPollTimer);
                                badge.innerText = 'STOPPED';
                                submitBtn.disabled = false;
                                submitBtn.innerText = 'Initialize Enterprise Data Merge // Run Job';
                                logOut.textContent = `> Job [${jobId}] stopped cleanly (${elapsed}s).`;
                            } else if (st.status === 'error') {
                                clearInterval(terminalPollTimer);
                                badge.innerText = 'ERROR';
                                submitBtn.disabled = false;
                                submitBtn.innerText = 'Initialize Enterprise Data Merge // Run Job';
                                logOut.textContent = `> Error [${jobId}]: ${st.message || 'Merge failed.'}`;
                            } else {
                                logOut.textContent =
                                    `> Job ID: ${jobId}\n` +
                                    `> Payload: ${fileLabel}\n` +
                                    `> Elapsed time: ${elapsed}s\n` +
                                    `> Status: ${st.message || 'Processing in background...'}`;
                            }
                        })
                        .catch(() => {});
                }, 1500);
            })
            .catch(() => {
                badge.innerText = 'CONNECTION ERROR';
                submitBtn.disabled = false;
                submitBtn.innerText = 'Initialize Enterprise Data Merge // Run Job';
                logOut.textContent += `\n> Network error while uploading archive.`;
            });

            return false;
        }

        function stopBackgroundProcess() {
            const jobId = document.getElementById('jobIdInput')?.value || '';
            const logOut = document.getElementById('terminalLogOutput');
            const badge = document.getElementById('terminalStateBadge');
            const submitBtn = document.getElementById('submitBtn');

            if (terminalPollTimer) {
                clearInterval(terminalPollTimer);
                terminalPollTimer = null;
            }

            if (badge) badge.innerText = 'STOPPED';
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.innerText = 'Initialize Enterprise Data Merge // Run Job';
            }
            if (logOut) {
                logOut.textContent += `\n> Immediate stop triggered for [${jobId}]...`;
            }

            const params = new URLSearchParams();
            params.append('job_id', jobId);

            fetch('stop_process.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: params.toString(),
                keepalive: true
            })
            .then(res => res.json())
            .then(data => {
                if (logOut) {
                    logOut.textContent += `\n> Killed PID: ${data.pid ?? 'none'} | Temp dirs cleaned: ${data.temp_dirs_cleaned ?? 0}`;
                }
            })
            .catch(() => {});
        }

        function refreshTerminalView() {
            const jobId = document.getElementById('jobIdInput')?.value || '';
            if (terminalPollTimer) {
                clearInterval(terminalPollTimer);
                terminalPollTimer = null;
            }
            if (!jobId) {
                window.location.replace('index.php');
                return;
            }
            const params = new URLSearchParams();
            params.append('job_id', jobId);
            fetch('stop_process.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: params.toString(),
                keepalive: true
            })
            .catch(() => {})
            .finally(() => {
                window.location.replace('index.php');
            });
        }
    </script>
</body>
</html>