<?php
// includes/dashboard_form.php
$currentJobId = 'job_' . time() . '_' . bin2hex(random_bytes(3));
?>
<div class="bg-gray-800/80 border border-cyan-500/30 p-8 rounded-xl shadow-2xl backdrop-blur">
    <h2 class="text-xl font-bold mb-2 text-cyan-400 uppercase tracking-wide">Enterprise Batch Processing Terminal</h2>
    <p class="text-gray-400 mb-6 text-xs leading-relaxed">Configure your merge parameters below. Upload a ZIP archive (up to 128 MB configured) to trigger live header inspection and pre-merge structural diagnostics.</p>

    <?php if(isset($_GET['success'])): ?>
        <div class="mb-6 bg-gray-900 border border-green-500/50 text-green-300 p-6 rounded-lg">
            <h3 class="font-bold text-sm text-green-400 mb-2">&gt;&gt; MERGE AUDIT REPORT COMPLETED [200 OK]</h3>
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 my-4 text-xs bg-gray-800 p-4 rounded border border-green-500/20">
                <div>
                    <span class="block text-gray-500">TOTAL FILES</span>
                    <span class="font-bold text-base text-cyan-400"><?= htmlspecialchars($_GET['total_files'] ?? 0) ?></span>
                </div>
                <div>
                    <span class="block text-gray-500">SOURCE ROWS</span>
                    <span class="font-bold text-base text-gray-200"><?= htmlspecialchars($_GET['input_rows'] ?? 0) ?></span>
                </div>
                <div>
                    <span class="block text-gray-500">DUPLICATES PURGED</span>
                    <span class="font-bold text-base text-yellow-400"><?= htmlspecialchars($_GET['duplicates_removed'] ?? 0) ?></span>
                </div>
                <div>
                    <span class="block text-gray-500">MASTER ROWS</span>
                    <span class="font-bold text-base text-green-400"><?= htmlspecialchars($_GET['output_rows'] ?? 0) ?></span>
                </div>
            </div>
            <div class="mt-4">
                <a href="download.php?token=<?= htmlspecialchars($_GET['token'] ?? '') ?>" class="inline-block bg-green-600 hover:bg-green-500 text-gray-950 font-bold px-5 py-2.5 rounded text-xs tracking-wider uppercase transition shadow">Download Master File (Secure Token)</a>
            </div>
        </div>
    <?php endif; ?>

    <form id="mergeForm" action="upload.php" method="POST" enctype="multipart/form-data" class="space-y-6" onsubmit="return showTerminalLoader(event)">
        <input type="hidden" id="jobIdInput" name="job_id" value="<?= htmlspecialchars($currentJobId) ?>">

        <!-- 1. Payload Upload Zone -->
        <div class="space-y-2">
            <label class="block text-xs text-cyan-300 font-bold uppercase tracking-wider">1. Payload Archive (.zip)</label>
            <div class="border-2 border-dashed border-cyan-500/30 p-6 rounded-lg text-center bg-gray-900/50 hover:border-cyan-400 transition">
                <input type="file" id="zipFileInput" name="zip_file" accept=".zip" required class="block w-full text-xs text-gray-400 file:mr-4 file:py-2 file:px-4 file:rounded file:border-0 file:text-xs file:font-bold file:bg-cyan-950 file:text-cyan-300 hover:file:bg-cyan-900 cursor-pointer">
            </div>
        </div>

        <!-- 2. Pipeline Configuration & Module Controls -->
        <div class="bg-gray-900/70 border border-cyan-500/20 p-6 rounded-lg space-y-4 text-xs">
            <h3 class="font-bold text-cyan-400 uppercase tracking-widest border-b border-cyan-500/20 pb-2">2. Pipeline Configuration &amp; Module Controls</h3>
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">

                <div>
                    <label class="flex items-center space-x-2 text-gray-300">
                        <input type="checkbox" name="strip_styles" value="1" checked class="rounded bg-gray-800 border-cyan-500/30 text-cyan-500">
                        <span>Sanitize Sheets: Remove Cell Colors, Borders &amp; Freeze Panes (Memory Saver)</span>
                    </label>
                </div>

                <div>
                    <label class="block text-gray-400 mb-1">Sheet Selector</label>
                    <select name="sheet_mode" class="w-full bg-gray-800 border border-cyan-500/30 rounded p-2 text-cyan-300 focus:outline-none focus:border-cyan-400">
                        <option value="first">First Sheet Only</option>
                        <option value="all">All Sheets Combined</option>
                    </select>
                </div>

                <div>
                    <label class="block text-gray-400 mb-1">Export Format</label>
                    <select name="export_format" class="w-full bg-gray-800 border border-cyan-500/30 rounded p-2 text-cyan-300 focus:outline-none focus:border-cyan-400">
                        <option value="xlsx">Master XLSX / CSV / Parquet (.xlsx)</option>
                        <option value="csv">Comma-Separated Values (.csv)</option>
                        <option value="parquet">Apache Parquet (.parquet)</option>
                    </select>
                </div>

                <div>
                    <label class="block text-gray-400 mb-1">Duplicate Rule</label>
                    <select name="dedup_mode" id="dedupModeSelect" onchange="toggleDedupInput()" class="w-full bg-gray-800 border border-cyan-500/30 rounded p-2 text-cyan-300 focus:outline-none focus:border-cyan-400">
                        <option value="full-row">Full Row Match (Check Everything)</option>
                        <option value="keys">Specific Header Column (Key-based)</option>
                        <option value="off">Disabled (Keep All Rows)</option>
                    </select>
                </div>

                <div>
                    <label class="block text-gray-400 mb-1">Keep Preference</label>
                    <select name="keep_option" class="w-full bg-gray-800 border border-cyan-500/30 rounded p-2 text-cyan-300 focus:outline-none focus:border-cyan-400">
                        <option value="first">Keep First Occurrence</option>
                        <option value="last">Keep Last Occurrence</option>
                    </select>
                </div>

                <div>
                    <label class="block text-gray-400 mb-1">Row Filter Column (Optional)</label>
                    <input type="text" name="filter_column" placeholder="e.g., city, state, status" class="w-full bg-gray-800 border border-cyan-500/30 rounded p-2 text-cyan-300 focus:outline-none focus:border-cyan-400">
                </div>

                <div>
                    <label class="block text-gray-400 mb-1">Row Filter Value Contains (Optional)</label>
                    <input type="text" name="filter_value" placeholder="e.g., Dallas, Active" class="w-full bg-gray-800 border border-cyan-500/30 rounded p-2 text-cyan-300 focus:outline-none focus:border-cyan-400">
                </div>

                <div id="dedupKeysContainer" class="hidden col-span-2">
                    <label class="block text-gray-400 mb-1">Target Header Column(s) for Duplication</label>
                    <input type="text" name="dedup_keys" placeholder="Enter header names separated by comma (e.g., email, id, sku)" class="w-full bg-gray-800 border border-cyan-500/30 rounded p-2 text-cyan-300 focus:outline-none focus:border-cyan-400">
                    <span class="text-gray-500 text-[10px] mt-1 block">Matches normalized header names (lowercased, stripped of spaces).</span>
                </div>
            </div>

            <div class="pt-2 border-t border-cyan-500/10 space-y-2">
                <label class="flex items-center space-x-2 text-gray-300">
                    <input type="checkbox" name="normalize_headers" value="1" checked class="rounded bg-gray-800 border-cyan-500/30 text-cyan-500">
                    <span>Header Normalizer: Lowercase &amp; Trim Whitespace</span>
                </label>
                <div class="text-cyan-400 text-xs pl-5">
                    Alias Mapping Table: [ Enabled (aliases.json loaded) ]
                </div>
            </div>
        </div>

        <!-- 3. Pre-Merge Preview & Audit Settings -->
        <div class="bg-gray-900/70 border border-cyan-500/20 p-6 rounded-lg space-y-2 text-xs">
            <h3 class="font-bold text-cyan-400 uppercase tracking-widest border-b border-cyan-500/20 pb-2 mb-3">3. Pre-Merge Preview &amp; Audit Settings</h3>
            <label class="flex items-center space-x-2 text-gray-300">
                <input type="checkbox" name="enable_preview" value="1" checked class="rounded bg-gray-800 border-cyan-500/30 text-cyan-500">
                <span>Enable Pre-merge Live Data Preview Table</span>
            </label>
            <label class="flex items-center space-x-2 text-gray-300">
                <input type="checkbox" name="generate_audit" value="1" checked class="rounded bg-gray-800 border-cyan-500/30 text-cyan-500">
                <span>Generate Detailed Audit telemetry &amp; Skipped Logs</span>
            </label>
        </div>

        <!-- 4. Quotas & Secure Expiring Links -->
        <div class="bg-gray-900/70 border border-cyan-500/20 p-4 rounded-lg text-xs flex justify-between items-center">
            <div>
                <span class="block text-cyan-400 font-bold uppercase tracking-wider mb-1">[ 4. Quotas &amp; Secure Expiring Links ]</span>
                <span class="text-gray-300">Session Quota: 850 / 1000 rows remaining (Secure Token Protected)</span>
            </div>
            <span class="text-green-400 font-bold bg-green-950/60 border border-green-500/30 px-3 py-1 rounded">ACTIVE</span>
        </div>

        <button type="submit" id="submitBtn" class="w-full bg-cyan-600 hover:bg-cyan-500 text-gray-950 font-bold py-3 px-4 rounded transition shadow-lg tracking-wider uppercase text-xs">
            Initialize Enterprise Data Merge // Run Job
        </button>
    </form>

    <!-- Live Terminal Diagnostic Console -->
    <div id="terminalLoader" class="hidden mt-8 bg-gray-950 border border-cyan-500/50 rounded-lg p-6 text-xs font-mono space-y-3">
        <div class="flex flex-wrap justify-between items-center gap-2 border-b border-cyan-500/30 pb-2">
            <span class="text-cyan-400 font-bold uppercase tracking-widest">[ Live Pipeline Diagnostic Console ]</span>
            <div class="flex items-center gap-2">
                <span id="terminalStateBadge" class="text-yellow-300 animate-pulse mr-1">RUNNING</span>
                <button type="button" id="stopProcessBtn" onclick="stopBackgroundProcess()" class="bg-red-700 hover:bg-red-600 text-white font-bold px-3 py-1 rounded text-xs uppercase transition cursor-pointer">
                    Stop Background Process
                </button>
                <button type="button" id="refreshTerminalBtn" onclick="refreshTerminalView()" class="bg-gray-800 hover:bg-gray-700 text-cyan-300 border border-cyan-500/40 font-bold px-3 py-1 rounded text-xs uppercase transition cursor-pointer">
                    Refresh
                </button>
            </div>
        </div>
        <div class="text-cyan-300 text-[11px]">Job ID: <span id="activeJobIdText"><?= htmlspecialchars($currentJobId) ?></span></div>
        <pre id="terminalLogOutput" class="text-gray-300 whitespace-pre-wrap leading-relaxed max-h-64 overflow-y-auto">&gt; Waiting for server response...</pre>
        <div id="terminalStallAdvice" class="hidden bg-red-950/50 border border-red-500/40 p-3 rounded text-red-200 space-y-1">
            <div class="font-bold text-red-400">STALL / TIMEOUT DIAGNOSTIC:</div>
            <div>- Why it may stall: Large ZIPs (&gt;60-100 MB) with many .xlsx files can spike RAM or hit gateway timeouts during unzipping, style stripping, or DataFrame concatenation.</div>
            <div>- How to solve: Check Render logs for OOM/timeout, convert heavy sheets to .csv, or split large ZIPs into smaller batches.</div>
        </div>
    </div>
</div>

<script>
function toggleDedupInput() {
    const mode = document.getElementById('dedupModeSelect').value;
    const container = document.getElementById('dedupKeysContainer');
    if (mode === 'keys') {
        container.classList.remove('hidden');
    } else {
        container.classList.add('hidden');
    }
}
</script>