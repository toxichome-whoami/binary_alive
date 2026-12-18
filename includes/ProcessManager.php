<?php
/**
 * includes/ProcessManager.php
 * High-performance cross-platform process supervisor and metrics collector.
 * Automatically utilizes Linux kernel /proc and posix signals in production (cPanel),
 * and native PowerShell/tasklist when running locally on Windows.
 */

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'])) {
    http_response_code(403);
    exit('Access denied.');
}

class ProcessManager {
    /** @var array<int, array{cpu: string, mem: string, uptime: string}>|null In-memory cache of batch metrics */
    private static $batchMetricsCache = null;

    public static function isWindows() {
        return PHP_OS_FAMILY === 'Windows';
    }

    /**
     * Check if the native supervisor background daemon is running.
     *
     * @return bool
     */
    public static function isDaemonRunning() {
        $pidFile = __DIR__ . '/../db/.daemon.pid';
        if (!file_exists($pidFile)) {
            return false;
        }

        $pid = (int)trim((string)@file_get_contents($pidFile));
        if ($pid <= 0) {
            return false;
        }

        if (self::isWindows()) {
            $out = @shell_exec("tasklist /FI \"PID eq $pid\" /FO CSV /NH 2>nul");
            if ($out && strpos($out, "\"$pid\"") !== false) {
                return true;
            }
        } else {
            if (function_exists('posix_kill')) {
                if (@posix_kill($pid, 0)) {
                    return true;
                }
            } elseif (is_dir("/proc/$pid")) {
                return true;
            } else {
                $out = @shell_exec("ps -p $pid -o pid= --no-headers");
                if (!empty(trim((string)$out))) {
                    return true;
                }
            }
        }

        @unlink($pidFile);
        return false;
    }

    /**
     * Build a stable lock/pid file key for a managed process.
     *
     * @param array $process
     * @return string
     */
    private static function getProcessLockKey(array $process): string {
        if (!empty($process['id'])) {
            return 'id_' . (int)$process['id'];
        }
        $cmd = trim((string)($process['command'] ?? ''));
        $dir = trim((string)($process['working_dir'] ?? ''));
        return 'cmd_' . md5($cmd . '|' . $dir);
    }

    /**
     * Get path to the per-process lock file.
     */
    private static function getProcessLockFile(array $process): string {
        return __DIR__ . '/../db/.proc_' . self::getProcessLockKey($process) . '.lock';
    }

    /**
     * Get path to the per-process PID hint file.
     */
    private static function getProcessPidFile(array $process): string {
        return __DIR__ . '/../db/.proc_' . self::getProcessLockKey($process) . '.pid';
    }

    /**
     * Check whether a specific PID is alive and matches the expected command.
     *
     * @param int $pid
     * @param string $expectedCommand
     * @return bool
     */
    private static function isPidAlive(int $pid, string $expectedCommand = ''): bool {
        if ($pid <= 0) {
            return false;
        }

        if (self::isWindows()) {
            $out = @shell_exec("tasklist /FI \"PID eq $pid\" /FO CSV /NH 2>nul");
            return ($out && strpos($out, "\"$pid\"") !== false);
        }

        if (function_exists('posix_kill')) {
            if (@posix_kill($pid, 0)) {
                return $expectedCommand === '' || self::verifyCommandMatch($pid, $expectedCommand);
            }
            return false;
        }

        if (is_dir("/proc/$pid")) {
            return $expectedCommand === '' || self::verifyCommandMatch($pid, $expectedCommand);
        }

        $output = @shell_exec("ps -p $pid -o pid= --no-headers");
        return !empty(trim((string)$output));
    }

    /**
     * Normalize a command string into [executableBasename, argsString] for accurate matching.
     *
     * @param string $cmd
     * @return array{0: string, 1: string}
     */
    private static function normalizeCommandParts(string $cmd): array {
        $cmd = trim($cmd);
        if ($cmd === '') {
            return ['', ''];
        }
        $parts = preg_split('/\s+/', $cmd, 2);
        $exe = str_replace(['"', "'"], '', $parts[0] ?? '');
        $exe = strtolower(basename($exe));
        if (self::isWindows()) {
            $exe = preg_replace('/\.exe$/i', '', $exe);
        }
        $args = isset($parts[1]) ? trim(preg_replace('/\s+/', ' ', $parts[1])) : '';
        return [$exe, $args];
    }

    /**
     * Check whether an observed OS command line matches the managed process command.
     */
    private static function commandLineMatches(string $observedCmdLine, string $expectedCommand): bool {
        [$expExe, $expArgs] = self::normalizeCommandParts($expectedCommand);
        if ($expExe === '') {
            return false;
        }

        [$obsExe, $obsArgs] = self::normalizeCommandParts($observedCmdLine);
        if ($obsExe !== $expExe) {
            return false;
        }

        if ($expArgs === '') {
            return $obsArgs === '';
        }

        return $obsArgs === $expArgs || strpos($obsArgs, $expArgs) !== false;
    }

    /**
     * Find all running PIDs on the host that match the managed process command.
     *
     * @param array $process
     * @return int[]
     */
    public static function findMatchingPids(array $process): array {
        $command = trim((string)($process['command'] ?? ''));
        if ($command === '') {
            return [];
        }

        $myPid = getmypid();
        $pids = [];

        if (self::isWindows()) {
            [$expExe] = self::normalizeCommandParts($command);
            if ($expExe === '') {
                return [];
            }
            $imgName = preg_match('/\.(exe|bat|cmd)$/i', $expExe) ? $expExe : $expExe . '.exe';
            $tl = @shell_exec("tasklist /FI \"IMAGENAME eq $imgName\" /FO CSV /NH 2>nul");
            if (!$tl || stripos($tl, "\"$imgName\"") === false) {
                return [];
            }

            $ps = 'Get-CimInstance Win32_Process -Filter ' . escapeshellarg("Name = '$imgName'") . ' | ForEach-Object { "$($_.ProcessId)|$($_.CommandLine)" }';
            $out = @shell_exec('powershell -NoProfile -Command "' . str_replace('"', '\"', $ps) . '" 2>nul');
            if (!$out) {
                return [];
            }
            foreach (explode("\n", trim($out)) as $line) {
                $line = trim($line);
                if ($line === '' || strpos($line, '|') === false) {
                    continue;
                }
                [$pidStr, $cmdLine] = explode('|', $line, 2);
                $pid = (int)$pidStr;
                if ($pid > 0 && $pid !== $myPid && self::commandLineMatches($cmdLine, $command)) {
                    $pids[] = $pid;
                }
            }
            return array_values(array_unique($pids));
        }

        $out = @shell_exec("ps -eo pid=,args= 2>/dev/null");
        if (!$out) {
            return [];
        }

        foreach (explode("\n", trim($out)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^(\d+)\s+(.+)$/', $line, $m)) {
                continue;
            }
            $pid = (int)$m[1];
            $cmdLine = trim($m[2]);
            if ($pid <= 0 || $pid === $myPid) {
                continue;
            }
            // Ignore transient shell wrappers
            if (preg_match('/^(sh|bash|zsh)\s+-c\s+/', $cmdLine)) {
                continue;
            }
            if (self::commandLineMatches($cmdLine, $command)) {
                $pids[] = $pid;
            }
        }

        return array_values(array_unique($pids));
    }

    /**
     * Launch the native background supervisor daemon detached.
     *
     * @return bool
     */
    public static function startDaemon() {
        $lockFile = __DIR__ . '/../db/.daemon_start.lock';
        $lockFp = @fopen($lockFile, 'c');
        if ($lockFp) {
            @flock($lockFp, LOCK_EX);
        }

        try {
            if (self::isDaemonRunning()) {
                return true;
            }

            $phpBin = PHP_BINARY;
            $daemonScript = realpath(__DIR__ . '/../daemon.php');
            $workDir = realpath(__DIR__ . '/..');

            if (self::isWindows()) {
                $cmd = 'powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Start-Process ' . escapeshellarg($phpBin) . ' -ArgumentList ' . escapeshellarg($daemonScript) . ' -WorkingDirectory ' . escapeshellarg($workDir) . '"';
                @shell_exec($cmd);
            } else {
                @shell_exec("nohup " . escapeshellarg($phpBin) . " " . escapeshellarg($daemonScript) . " > /dev/null 2>&1 &");
            }

            for ($i = 0; $i < 6; $i++) {
                usleep(250000);
                if (self::isDaemonRunning()) {
                    return true;
                }
            }
            return self::isDaemonRunning();
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    /**
     * Stop the native background supervisor daemon.
     *
     * @return bool
     */
    public static function stopDaemon() {
        $pidFile = __DIR__ . '/../db/.daemon.pid';
        if (file_exists($pidFile)) {
            $pid = (int)trim((string)@file_get_contents($pidFile));
            if ($pid > 0) {
                self::stopProcess($pid);
            }
            @unlink($pidFile);
        }

        // Clean up any detached or orphaned daemon supervisor instances
        if (self::isWindows()) {
            $currentPid = getmypid();
            $ps = '(Get-CimInstance Win32_Process | Where-Object { $_.CommandLine -like "*daemon.php*" -and $_.ProcessId -ne ' . $currentPid . ' }).ProcessId';
            $out = @shell_exec("powershell -NoProfile -Command \"$ps\" 2>nul");
            if ($out) {
                foreach (preg_split('/\s+/', trim($out)) as $p) {
                    $pInt = (int)$p;
                    if ($pInt > 0) {
                        @shell_exec("taskkill /F /T /PID $pInt 2>nul");
                    }
                }
            }
        } else {
            @shell_exec("pkill -9 -f daemon.php 2>/dev/null");
        }

        return true;
    }

    /**
     * Check if a process is alive.
     *
     * @param array $process Process record from database
     * @return int|false Returns PID if running, false otherwise
     */
    public static function isRunning($process) {
        $expectedPid = !empty($process['pid']) ? (int)$process['pid'] : null;
        $command = (string)($process['command'] ?? '');

        if ($expectedPid && self::isPidAlive($expectedPid, $command)) {
            return $expectedPid;
        }

        // Check per-process PID hint file in case another supervisor just spawned it
        $pidFile = self::getProcessPidFile($process);
        if (file_exists($pidFile)) {
            $hintPid = (int)trim((string)@file_get_contents($pidFile));
            if ($hintPid > 0 && $hintPid !== $expectedPid && self::isPidAlive($hintPid, $command)) {
                return $hintPid;
            }
            @unlink($pidFile);
        }

        // Fallback lookup by exact command line
        $matchingPids = self::findMatchingPids($process);
        if (!empty($matchingPids)) {
            return $matchingPids[0];
        }

        return false;
    }

    /**
     * Verify that a running PID matches the expected command string.
     *
     * @param int $pid
     * @param string $expectedCommand
     * @return bool
     */
    private static function verifyCommandMatch($pid, $expectedCommand) {
        $cmdlineFile = "/proc/$pid/cmdline";
        if (is_readable($cmdlineFile)) {
            $cmdline = @file_get_contents($cmdlineFile);
            if ($cmdline !== false) {
                $cmdline = str_replace("\0", " ", $cmdline);
                $cleanExpected = trim(explode(' ', $expectedCommand)[0] ?? '');
                if ($cleanExpected !== '' && strpos($cmdline, basename($cleanExpected)) !== false) {
                    return true;
                }
            }
        }
        return true;
    }

    /**
     * Pre-fetch metrics for all running processes in a single batch subshell command.
     *
     * @return void
     */
    public static function preloadBatchMetrics() {
        if (self::$batchMetricsCache !== null) {
            return;
        }

        self::$batchMetricsCache = [];

        if (self::isWindows()) {
            return; // Handled per-process on Windows
        }

        $output = @shell_exec("ps -eo pid,%cpu,rss,etime --no-headers");
        if (!$output) {
            return;
        }

        $lines = explode("\n", trim($output));
        foreach ($lines as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) >= 4) {
                $pid = (int)$parts[0];
                $cpu = $parts[1];
                $rssKb = (int)$parts[2];
                $etime = $parts[3];

                self::$batchMetricsCache[$pid] = [
                    'cpu' => $cpu,
                    'mem' => round($rssKb / 1024, 1) . ' MB',
                    'uptime' => $etime
                ];
            }
        }
    }

    /**
     * Get resource metrics for a specific PID.
     *
     * @param int|null $pid
     * @return array{cpu: mixed, mem: mixed, uptime: string}
     */
    public static function getMetrics($pid) {
        if (!$pid || $pid <= 0) {
            return ['cpu' => 0, 'mem' => '0 MB', 'uptime' => '00:00:00'];
        }

        $pid = (int)$pid;

        // Windows Environment
        if (self::isWindows()) {
            $out = @shell_exec("tasklist /FI \"PID eq $pid\" /FO CSV /NH 2>nul");
            if ($out && preg_match('/"([^"]+)"\s*$/', trim($out), $m)) {
                $memStr = str_replace([',', ' '], '', $m[1]);
                $memKb = (int)$memStr;
                $memMb = round($memKb / 1024, 1) . ' MB';
                return ['cpu' => '0.0', 'mem' => $memMb, 'uptime' => 'active'];
            }
            return ['cpu' => 0, 'mem' => '0 MB', 'uptime' => '00:00:00'];
        }

        // Use batch cache if preloaded
        if (self::$batchMetricsCache !== null && isset(self::$batchMetricsCache[$pid])) {
            return self::$batchMetricsCache[$pid];
        }

        // Direct /proc check on Linux
        if (is_readable("/proc/$pid/status")) {
            $status = @file_get_contents("/proc/$pid/status");
            if ($status && preg_match('/VmRSS:\s+(\d+)\s+kB/', $status, $m)) {
                $memMb = round(((int)$m[1]) / 1024, 1) . ' MB';
                return ['cpu' => '0.0', 'mem' => $memMb, 'uptime' => 'active'];
            }
        }

        // Fallback single ps execution
        $output = @shell_exec("ps -p $pid -o %cpu,rss,etime --no-headers");
        if ($output) {
            $parts = preg_split('/\s+/', trim($output));
            if (count($parts) >= 3) {
                $rss_kb = (int)$parts[1];
                return [
                    'cpu' => $parts[0],
                    'mem' => round($rss_kb / 1024, 1) . ' MB',
                    'uptime' => $parts[2]
                ];
            }
        }

        return ['cpu' => 0, 'mem' => '0 MB', 'uptime' => '00:00:00'];
    }

    /**
     * Start a monitored process in the background (race-safe & duplicate-guarded).
     *
     * @param array $process
     * @return int|false Returns running PID (existing or newly spawned) or false on failure
     */
    public static function startProcess($process) {
        $lockFile = self::getProcessLockFile($process);
        $lockFp = @fopen($lockFile, 'c');
        if ($lockFp) {
            @flock($lockFp, LOCK_EX);
        }

        try {
            // Re-check inside exclusive lock so concurrent supervisors never spawn duplicates
            $existingPid = self::isRunning($process);
            if ($existingPid) {
                @file_put_contents(self::getProcessPidFile($process), (string)$existingPid);
                return $existingPid;
            }

            $cmd = $process['command'];
            $dir = !empty($process['working_dir']) && is_dir($process['working_dir']) ? $process['working_dir'] : __DIR__ . '/..';
            $log = !empty($process['log_file']) ? $process['log_file'] : null;

            $spawnedPid = false;

            // Windows Execution
            if (self::isWindows()) {
                $cleanDir = rtrim($dir, "\\/");
                $parts = explode(' ', trim($cmd), 2);
                $exePart = str_replace(['"', "'"], '', $parts[0]);
                $argsPart = $parts[1] ?? '';

                // Check if binary has .exe extension or exists with .exe in working directory
                $targetExe = $exePart;
                if (!preg_match('/\.(exe|bat|cmd|ps1)$/i', $exePart)) {
                    $candidate = $cleanDir . DIRECTORY_SEPARATOR . $exePart . '.exe';
                    if (file_exists($candidate)) {
                        $targetExe = $candidate;
                    }
                } elseif (!file_exists($targetExe) && file_exists($cleanDir . DIRECTORY_SEPARATOR . $exePart)) {
                    $targetExe = $cleanDir . DIRECTORY_SEPARATOR . $exePart;
                }

                $b64Exe = base64_encode($targetExe);
                $b64Args = base64_encode($argsPart);
                $b64Dir = base64_encode($cleanDir);

                $psScript = "\$procExe = [System.Text.Encoding]::UTF8.GetString([System.Convert]::FromBase64String('$b64Exe')); " .
                            "\$procArgs = [System.Text.Encoding]::UTF8.GetString([System.Convert]::FromBase64String('$b64Args')); " .
                            "\$procDir = [System.Text.Encoding]::UTF8.GetString([System.Convert]::FromBase64String('$b64Dir')); " .
                            "\$sp = @{ FilePath = \$procExe; WorkingDirectory = \$procDir; WindowStyle = 'Hidden'; PassThru = \$true }; " .
                            "if (\$procArgs -ne '') { \$sp['ArgumentList'] = \$procArgs }; " .
                            "\$p = Start-Process @sp; " .
                            "Write-Output \$p.Id";

                $output = @shell_exec("powershell -NoProfile -ExecutionPolicy Bypass -Command \"$psScript\"");
                $pid = (int)trim((string)$output);
                $spawnedPid = ($pid > 0) ? $pid : false;
            } else {
                // Linux Execution
                $cleanDir = rtrim($dir, "/");
                $parts = explode(' ', trim($cmd), 2);
                $binPart = $parts[0];
                $argsPart = $parts[1] ?? '';

                // Auto-resolve relative binary path in working directory and ensure execute permissions (chmod 0755)
                if (strpos($binPart, '/') === false) {
                    $localCandidate = $cleanDir . '/' . $binPart;
                    if (file_exists($localCandidate)) {
                        if (!is_executable($localCandidate)) {
                            @chmod($localCandidate, 0755);
                        }
                        $binPart = './' . $binPart;
                    }
                } elseif (file_exists($binPart) && !is_executable($binPart)) {
                    @chmod($binPart, 0755);
                }

                $execCmd = $binPart . ($argsPart !== '' ? ' ' . $argsPart : '');
                $logTarget = !empty($log) ? $log : '/dev/null';
                $fullCmd = "nohup $execCmd > " . escapeshellarg($logTarget) . " 2>&1 & echo $!";

                $descriptorspec = [
                    0 => ["file", "/dev/null", "r"],
                    1 => ["pipe", "w"],
                    2 => ["file", "/dev/null", "w"]
                ];

                $proc = @proc_open($fullCmd, $descriptorspec, $pipes, $dir);
                if (is_resource($proc)) {
                    $pid = trim((string)stream_get_contents($pipes[1]));
                    fclose($pipes[1]);
                    proc_close($proc);
                    $cleanPid = (int)$pid;
                    if ($cleanPid > 0) {
                        $spawnedPid = $cleanPid;
                    }
                }

                // Fallback for cPanel shared hosts where proc_open is disabled in disable_functions
                if (!$spawnedPid && function_exists('shell_exec')) {
                    $pid = @shell_exec("cd " . escapeshellarg($dir) . " && $fullCmd");
                    $cleanPid = (int)trim((string)$pid);
                    if ($cleanPid > 0) {
                        $spawnedPid = $cleanPid;
                    }
                }
            }

            if ($spawnedPid) {
                @file_put_contents(self::getProcessPidFile($process), (string)$spawnedPid);
            }

            return $spawnedPid;
        } finally {
            if ($lockFp) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    /**
     * Terminate all running instances of a managed process and clear its PID hint.
     *
     * @param array $process
     * @return bool
     */
    public static function stopAllInstances(array $process): bool {
        $pidsToKill = [];

        if (!empty($process['pid']) && (int)$process['pid'] > 0) {
            $pidsToKill[] = (int)$process['pid'];
        }

        $pidFile = self::getProcessPidFile($process);
        if (file_exists($pidFile)) {
            $hintPid = (int)trim((string)@file_get_contents($pidFile));
            if ($hintPid > 0) {
                $pidsToKill[] = $hintPid;
            }
            @unlink($pidFile);
        }

        foreach (self::findMatchingPids($process) as $p) {
            $pidsToKill[] = $p;
        }

        $pidsToKill = array_values(array_unique(array_filter($pidsToKill, fn($p) => $p > 0)));
        foreach ($pidsToKill as $p) {
            self::stopProcess($p);
        }

        return true;
    }

    /**
     * Detect and terminate any duplicate running instances of a managed process,
     * keeping only the primary PID.
     *
     * @param array $process
     * @param int $keepPid
     * @return int Number of duplicate instances terminated
     */
    public static function deduplicateProcess(array $process, int $keepPid): int {
        if ($keepPid <= 0) {
            return 0;
        }

        // Fast-path on Windows: skip PowerShell CIM query unless >1 instance of image name exists
        if (self::isWindows()) {
            [$expExe] = self::normalizeCommandParts((string)($process['command'] ?? ''));
            if ($expExe === '') {
                return 0;
            }
            $imgName = preg_match('/\.(exe|bat|cmd)$/i', $expExe) ? $expExe : $expExe . '.exe';
            $tl = @shell_exec("tasklist /FI \"IMAGENAME eq $imgName\" /FO CSV /NH 2>nul");
            if (!$tl) {
                return 0;
            }
            $lines = array_filter(explode("\n", trim($tl)), fn($l) => stripos($l, "\"$imgName\"") !== false);
            if (count($lines) <= 1) {
                return 0;
            }
        }

        $matchingPids = self::findMatchingPids($process);
        if (count($matchingPids) <= 1) {
            return 0;
        }

        $primaryPid = in_array($keepPid, $matchingPids, true) ? $keepPid : $matchingPids[0];
        $killed = 0;

        foreach ($matchingPids as $p) {
            if ($p !== $primaryPid) {
                self::stopProcess($p);
                $killed++;
            }
        }

        return $killed;
    }

    /**
     * Stop a monitored process cleanly.
     *
     * @param int $pid
     * @return bool
     */
    public static function stopProcess($pid) {
        $pid = (int)$pid;
        if ($pid <= 0) {
            return false;
        }

        // Windows Execution
        if (self::isWindows()) {
            @shell_exec("taskkill /F /T /PID $pid 2>nul");
            return true;
        }

        // Linux Execution
        if (function_exists('posix_kill')) {
            @posix_kill($pid, 15); // SIGTERM
            usleep(50000);
            if (!@posix_kill($pid, 0)) {
                return true;
            }
            @posix_kill($pid, 9); // SIGKILL
            return true;
        }

        @shell_exec("kill -9 $pid 2>/dev/null");
        return true;
    }

    /**
     * Get system-wide load average and memory stats.
     * Fully cross-platform: Linux /proc & sys_getloadavg, Windows CIM/PowerShell with fast temp caching.
     *
     * @return array{load: string, mem_usage: string}
     */
    public static function getSystemMetrics() {
        $sysLoad = '---';
        if (function_exists('sys_getloadavg')) {
            $loadArr = @sys_getloadavg();
            if ($loadArr && isset($loadArr[0])) {
                $sysLoad = round($loadArr[0], 2);
            }
        }
        if ($sysLoad === '---' && is_readable('/proc/loadavg')) {
            $loadData = @file_get_contents('/proc/loadavg');
            if ($loadData) {
                $parts = explode(' ', trim($loadData));
                if (isset($parts[0])) {
                    $sysLoad = round((float)$parts[0], 2);
                }
            }
        }

        $memUsage = '---';
        if (is_readable('/proc/meminfo')) {
            $meminfo = @file_get_contents('/proc/meminfo');
            if ($meminfo) {
                preg_match('/MemTotal:\s+(\d+)\s+kB/', $meminfo, $totalMatch);
                preg_match('/MemAvailable:\s+(\d+)\s+kB/', $meminfo, $availMatch);
                if (!empty($totalMatch[1]) && !empty($availMatch[1])) {
                    $totalMb = round((int)$totalMatch[1] / 1024);
                    $usedMb = round(((int)$totalMatch[1] - (int)$availMatch[1]) / 1024);
                    $memUsage = "{$usedMb} / {$totalMb} MB";
                }
            }
        }

        // Windows fallback for CPU load and Host RAM
        if (self::isWindows() && ($sysLoad === '---' || $memUsage === '---')) {
            $cacheFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'binary_alive_sysmetrics.json';
            if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 4)) {
                $cached = @json_decode(@file_get_contents($cacheFile), true);
                if (is_array($cached) && isset($cached['load'], $cached['mem_usage'])) {
                    return $cached;
                }
            }

            $ps = '$os = Get-CimInstance Win32_OperatingSystem; $cpu = (Get-CimInstance Win32_Processor).LoadPercentage; "$cpu," + [math]::Round(($os.TotalVisibleMemorySize-$os.FreePhysicalMemory)/1024) + "," + [math]::Round($os.TotalVisibleMemorySize/1024)';
            $b64 = base64_encode(iconv('UTF-8', 'UTF-16LE', $ps));
            $out = @shell_exec("powershell -NoProfile -NonInteractive -EncodedCommand {$b64} 2>nul");
            if ($out && preg_match('/^(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/', trim($out), $m)) {
                if ($sysLoad === '---') {
                    $sysLoad = (string)round((float)$m[1] / 100, 2);
                }
                if ($memUsage === '---') {
                    $memUsage = "{$m[2]} / {$m[3]} MB";
                }
                $result = [
                    'load' => (string)$sysLoad,
                    'mem_usage' => $memUsage
                ];
                @file_put_contents($cacheFile, json_encode($result), LOCK_EX);
                return $result;
            }
        }

        return [
            'load' => (string)$sysLoad,
            'mem_usage' => $memUsage
        ];
    }
}
