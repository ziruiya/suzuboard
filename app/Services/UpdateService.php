<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\File;

class UpdateService
{
    // R2-P2-071 (F-P-33-07): the update source is THIS product's own
    // repository, derived from the checkout's git origin at runtime
    // (see remoteCommitsUrl()). The previously hardcoded third-party
    // repository URL both fingerprinted this fork and made
    // has_update/target_sha describe another product's history,
    // contradicting executeUpdate()'s own-origin FETCH_HEAD check.
    // R2-P2-071 (F-P-33-08): remote history is paged at this size
    // until the current commit is found or history is exhausted,
    // so a checkout more than one window behind is never misjudged
    // as "local newer".
    private const REMOTE_PAGE_SIZE = 100;
    private const REMOTE_MAX_PAGES = 10;
    const CACHE_UPDATE_INFO = 'UPDATE_INFO';
    const CACHE_LAST_CHECK = 'LAST_UPDATE_CHECK';
    const CACHE_VERSION = 'CURRENT_VERSION';
    const CACHE_VERSION_DATE = 'CURRENT_VERSION_DATE';
    
    /**
     * Get current version from cache or generate new one
     */
    public function getCurrentVersion(): string
    {
        // F-P-33-12: the version string must be a truth, not a value
        // derived from today's date or frozen on 'unknown'. Only
        // cache a resolved hash forever; an unresolved one is
        // recomputed next call, and without a cached commit date
        // there is no date-hash string to report, so fall through
        // to the config version below.
        $hash = Cache::get(self::CACHE_VERSION);
        if ($hash === null) {
            $hash = $this->getCurrentCommit();
            if ($hash !== null && $hash !== '' && $hash !== 'unknown') {
                Cache::forever(self::CACHE_VERSION, $hash);
            }
        }
        $date = Cache::get(self::CACHE_VERSION_DATE);
        if ($date === null || $date === '') {
            return (string) config('app.version', (string) $hash);
        }
        if ($hash === null || $hash === '' || $hash === 'unknown') {
            // SuzuBoard production images ship without a .git directory, so
            // the git-derived stamp can never resolve there (it used to pin
            // the admin footer to a frozen "YYYYMMDD-unknown" string). The
            // release version in config/app.php — bumped in every release
            // commit, see docs/RELEASE-PROCESS.md — is the version truth.
            return (string) config('app.version', $date . '-' . $hash);
        }
        return $date . '-' . $hash;
    }

    /**
     * Update version cache
     */
    public function updateVersionCache(): void
    {
        try {
            $result = Process::path(base_path())->run('git log -1 --format=%cd:%H --date=format:%Y%m%d');
            if ($result->successful()) {
                list($date, $hash) = explode(':', trim($result->output()));
                Cache::forever(self::CACHE_VERSION_DATE, $date);
                Cache::forever(self::CACHE_VERSION, substr($hash, 0, 7));
                return;
            }
        } catch (\Throwable $e) {
            Log::error('Failed to get version with date: ' . $e->getMessage());
        }

        // Fallback
        Cache::forever(self::CACHE_VERSION_DATE, date('Ymd'));
        $fallbackHash = $this->getCurrentCommit();
        Cache::forever(self::CACHE_VERSION, $fallbackHash);
        Log::info('Version cache updated (fallback): ' . date('Ymd') . '-' . $fallbackHash);
    }

    public function checkForUpdates(): array
    {
        return $this->readUpdateInfo(true);
    }

    private function readUpdateInfo(bool $cache): array
    {
        try {
            // Get current version commit
            $currentCommit = $this->getCurrentCommit();
            if ($currentCommit === 'unknown') {
                // If unable to get current commit, try to get the first commit
                $currentCommit = $this->getFirstCommit();
            }
            // Get local git logs
            $localLogs = $this->getLocalGitLogs();
            if (empty($localLogs)) {
                Log::error('Failed to get local git logs');
                return $cache ? $this->getCachedUpdateInfo() : throw new \RuntimeException('Fresh update check failed');
            }

            // Get remote latest commits from this checkout's own
            // origin repository (F-P-33-07).
            $commitsUrl = $this->remoteCommitsUrl();
            if ($commitsUrl === null) {
                Log::error('Update check has no usable GitHub origin remote');
                return $cache ? $this->getCachedUpdateInfo() : throw new \RuntimeException('Fresh update check failed');
            }
            // F-P-33-08: page through the remote history until the
            // current commit is found, the history is exhausted, or
            // the page budget runs out - a single fixed window can
            // not distinguish "local ahead" from "local far behind".
            $commits = [];
            $fetchFailed = false;
            for ($page = 1; $page <= self::REMOTE_MAX_PAGES; $page++) {
                $response = Http::withHeaders([
                    'Accept' => 'application/vnd.github.v3+json',
                    'User-Agent' => 'Suzu-Update-Checker'
                ])->get($commitsUrl . '?per_page=' . self::REMOTE_PAGE_SIZE . '&page=' . $page);
                if (!$response->successful()) {
                    $fetchFailed = true;
                    break;
                }
                $pageCommits = $response->json();
                if (!is_array($pageCommits)) {
                    $fetchFailed = true;
                    break;
                }
                if (empty($pageCommits)) {
                    break;
                }
                $commits = array_merge($commits, $pageCommits);
                $foundCurrent = false;
                foreach ($pageCommits as $commit) {
                    if (isset($commit['sha']) && is_string($commit['sha'])
                        && $this->formatCommitHash($commit['sha']) === $currentCommit) {
                        $foundCurrent = true;
                        break;
                    }
                }
                if ($foundCurrent || count($pageCommits) < self::REMOTE_PAGE_SIZE) {
                    break;
                }
            }
            if (!$fetchFailed && !empty($commits)) {
                
                $latestCommit = $this->formatCommitHash((string) ($commits[0]['sha'] ?? ''));
                $currentIndex = -1;
                $updateLogs = [];
                
                // First, find the current version position in remote commit history
                foreach ($commits as $index => $commit) {
                    if (!is_array($commit) || !isset($commit['sha']) || !is_string($commit['sha'])) {
                        continue;
                    }
                    $shortSha = $this->formatCommitHash($commit['sha']);
                    if ($shortSha === $currentCommit) {
                        $currentIndex = $index;
                        break;
                    }
                }
                
                // Check local version status. F-P-33-08 rework:
                // "local newer" is a positive fact - the local
                // history must actually CONTAIN the remote latest
                // commit, with local-only commits on top of it. The
                // old loop marked every local commit "newer" until
                // it happened to meet the remote latest, so a
                // checkout that was simply far BEHIND (its history
                // never meets the remote latest inside the window)
                // was permanently misjudged as local-newer and never
                // offered an update again.
                $isLocalNewer = false;
                if ($currentIndex === -1) {
                    $latestInLocal = false;
                    $localOnlyLogs = [];
                    foreach ($localLogs as $localCommit) {
                        $localHash = $this->formatCommitHash($localCommit['hash']);
                        if ($localHash === $latestCommit) {
                            $latestInLocal = true;
                            break;
                        }
                        $localOnlyLogs[] = [
                            'version' => $localHash,
                            'message' => $localCommit['message'],
                            'author' => $localCommit['author'],
                            'date' => $localCommit['date'],
                            'is_local' => true
                        ];
                    }
                    if ($latestInLocal) {
                        // Local contains the remote latest: no update.
                        // It is strictly "newer" only when it also
                        // carries commits on top of that latest.
                        $isLocalNewer = $latestCommit !== $currentCommit;
                        $updateLogs = $isLocalNewer ? $localOnlyLogs : [];
                    } else {
                        // Current commit absent from the (paginated)
                        // remote history AND the remote latest absent
                        // from local history: far behind beyond the
                        // window, or diverged. Never "local newer":
                        // report an update toward the remote latest;
                        // executeUpdate() still verifies ancestry
                        // (merge-base --is-ancestor) and the exact
                        // target SHA before applying anything, so a
                        // diverged checkout fails closed there.
                        $latest = $commits[0];
                        $updateLogs = [[
                            'version' => $latestCommit,
                            'message' => $latest['commit']['message'] ?? '',
                            'author' => $latest['commit']['author']['name'] ?? '',
                            'date' => $latest['commit']['author']['date'] ?? '',
                            'is_local' => false,
                        ]];
                    }
                }

                // If local is not newer, collect commits that need to be updated
                if (!$isLocalNewer && $currentIndex > 0) {
                    $updateLogs = [];
                    // Collect all commits between current version and latest version
                    for ($i = 0; $i < $currentIndex; $i++) {
                        $commit = $commits[$i];
                        $updateLogs[] = [
                            'version' => $this->formatCommitHash($commit['sha']),
                            'message' => $commit['commit']['message'] ?? '',
                            'author' => $commit['commit']['author']['name'] ?? '',
                            'date' => $commit['commit']['author']['date'] ?? '',
                            'is_local' => false
                        ];
                    }
                }

                $hasUpdate = !$isLocalNewer && $currentIndex !== 0;
                
                $updateInfo = [
                    'has_update' => $hasUpdate,
                    'target_sha' => $commits[0]['sha'] ?? '',
                    'base_sha' => $localLogs[0]['hash'],
                    'is_local_newer' => $isLocalNewer,
                    'latest_version' => $isLocalNewer ? $currentCommit : $latestCommit,
                    'current_version' => $currentCommit,
                    'update_logs' => $updateLogs,
                    'download_url' => $commits[0]['html_url'] ?? '',
                    'published_at' => $commits[0]['commit']['author']['date'] ?? '',
                    'author' => $commits[0]['commit']['author']['name'] ?? '',
                ];

                if ($cache) {
                    $this->setLastCheckTime();
                    Cache::put(self::CACHE_UPDATE_INFO, $updateInfo, now()->addHours(24));
                }

                return $updateInfo;
            }

            return $cache ? $this->getCachedUpdateInfo() : throw new \RuntimeException('Fresh update check failed');
        } catch (\Throwable $e) {
            Log::error('Update check failed: ' . $e->getMessage());
            return $cache ? $this->getCachedUpdateInfo() : throw new \RuntimeException('Fresh update check failed');
        }
    }

    public function executeUpdate(): array
    {
        // A cache flush must not release the lock. Never unlink a live lock inode.
        // F-P-33-11: the backup directory may not exist yet (fresh
        // install / cleaned storage); create it like the snapshot
        // directory below instead of failing the lock open forever.
        File::ensureDirectoryExists(storage_path('backup'));
        $lock = @fopen(storage_path('backup/update.lock'), 'c');
        if (!$lock) {
            return ['success' => false, 'message' => __('update.failed', ['error' => 'Cannot open update lock'])];
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return ['success' => false, 'message' => __('update.process_running')];
        }

        $undo = [];
        $snapshot = null;
        $keep = false;
        try {
            $previous = [];
            foreach ([self::CACHE_VERSION, self::CACHE_VERSION_DATE, self::CACHE_UPDATE_INFO, self::CACHE_LAST_CHECK] as $key) {
                $previous[$key] = Cache::get($key);
            }
            $restoreCache = function () use ($previous) {
                foreach ($previous as $key => $value) {
                    if ($value === null) {
                        Cache::forget($key);
                    } elseif (!match ($key) {
                        self::CACHE_UPDATE_INFO => Cache::put($key, $value, now()->addHours(24)),
                        self::CACHE_LAST_CHECK => Cache::put($key, $value, now()->addDays(30)),
                        default => Cache::forever($key, $value),
                    }) {
                        throw new \RuntimeException("Cannot restore $key");
                    }
                    if (Cache::get($key) !== $value) {
                        throw new \RuntimeException("Cache mismatch: $key");
                    }
                }
            };

            $updateInfo = $this->readUpdateInfo(false);
            $checked = $previous[self::CACHE_UPDATE_INFO];
            if (!empty($checked['has_update']) && (($checked['target_sha'] ?? null) !== $updateInfo['target_sha']
                || ($checked['base_sha'] ?? null) !== $updateInfo['base_sha'])) {
                throw new \RuntimeException('Update target changed since last check');
            }
            if (!empty($updateInfo['is_local_newer']) || !$updateInfo['has_update']) {
                return ['success' => false, 'message' => __(!empty($updateInfo['is_local_newer'])
                    ? 'update.local_newer' : 'update.already_latest')];
            }

            $target = $updateInfo['target_sha'] ?? '';
            $head = $this->run(['git', 'rev-parse', 'HEAD']);
            if (!preg_match('/^[0-9a-f]{40}$/D', $target) || $head !== ($updateInfo['base_sha'] ?? null)
                || $this->run(['git', 'status', '--porcelain']) !== '') {
                throw new \RuntimeException('Missing commit pin or local tree changed');
            }

            $octane = $this->runningOctane();
            if ($octane && !empty($_SERVER['LARAVEL_OCTANE'])) {
                throw new \RuntimeException('Cannot stop the Octane process executing this update');
            }
            $backup = $this->backupDatabase();
            $this->run(['git', 'fetch', 'origin', 'HEAD']);
            if ($this->run(['git', 'rev-parse', 'FETCH_HEAD']) !== $target) {
                throw new \RuntimeException('Fetched commit differs from checked SHA');
            }
            $this->run(['git', 'merge-base', '--is-ancestor', $head, $target]);

            $snapshot = storage_path('backup/update-' . bin2hex(random_bytes(12)));
            File::makeDirectory($snapshot, 0700);
            foreach (['vendor', 'bootstrap/cache'] as $path) {
                $copy = $snapshot . '/' . basename($path);
                $exists = is_dir(base_path($path));
                if ($exists) {
                    $this->run(['cp', '-a', '--', $path, $copy]);
                }
                $undo[$path] = function () use ($path, $exists, $copy) {
                    if (is_dir(base_path($path)) && !File::deleteDirectory(base_path($path))) {
                        throw new \RuntimeException("Cannot clear $path");
                    }
                    if ($exists) {
                        $this->run(['cp', '-a', '--', $copy, $path]);
                    }
                };
            }
            $undo = ['cache' => $restoreCache] + $undo;
            $undo['code'] = function () use ($head) {
                $this->resetCode($head);
                if ($this->run(['git', 'diff', '--name-only', 'HEAD']) !== '') {
                    throw new \RuntimeException('Restored tree differs from original commit');
                }
            };
            $this->resetCode($target);
            $undo['database'] = fn () => $this->restoreDatabase($backup);
            $this->run(['composer', 'install', '--no-dev', '--optimize-autoloader', '--no-interaction']);
            if ($this->run(['git', 'rev-parse', 'HEAD']) !== $target
                || $this->run(['git', 'diff', '--name-only', 'HEAD']) !== '') {
                throw new \RuntimeException('Installed tree differs from checked commit');
            }
            $this->run(['php', 'artisan', 'migrate', '--force']);
            foreach (['config', 'cache', 'view', 'route'] as $cache) {
                $this->run(['php', 'artisan', "$cache:clear"]);
            }
            $date = $this->run(['git', 'log', '-1', '--format=%cd', '--date=format:%Y%m%d', $target]);
            if (!preg_match('/^[0-9]{8}$/D', $date) || !Cache::forever(self::CACHE_VERSION_DATE, $date)
                || !Cache::forever(self::CACHE_VERSION, $updateInfo['latest_version'])) {
                throw new \RuntimeException('Version cache write failed');
            }

            if ($octane) {
                // Recover the old service only after restoring code, dependencies and DB.
                $undo = ['octane' => fn () => $this->recoverOctane($octane)] + $undo;
                $this->restartOctane($octane);
            }
            $flag = storage_path('update_pending');
            $oldFlag = is_file($flag) ? File::get($flag) : null;
            $undo['flag'] = function () use ($flag, $oldFlag) {
                if ($oldFlag !== null) {
                    File::put($flag, $oldFlag);
                } elseif (is_file($flag)) {
                    unlink($flag);
                }
            };
            $stamp = date('Y-m-d H:i:s');
            if (File::put($flag, $stamp) !== strlen($stamp)) {
                throw new \RuntimeException('Update flag write failed');
            }

            if (isset($backup['sql_file'])) {
                @unlink($backup['sql_file']);
            }

            // Format update logs
            $logMessages = array_map(function($log) {
                return sprintf("- %s (%s): %s", 
                    $log['version'],
                    date('Y-m-d H:i', strtotime($log['date'])),
                    $log['message']
                );
            }, $updateInfo['update_logs']);

            return [
                'success' => true,
                'message' => __('update.success', [
                    'from' => $updateInfo['current_version'],
                    'to' => $updateInfo['latest_version']
                ]),
                'version' => $updateInfo['latest_version'],
                'update_info' => [
                    'from_version' => $updateInfo['current_version'],
                    'to_version' => $updateInfo['latest_version'],
                    'update_logs' => $logMessages,
                    'author' => $updateInfo['author'],
                    'published_at' => $updateInfo['published_at']
                ]
            ];

        } catch (\Throwable $e) {
            $errors = [];
            foreach (array_reverse($undo, true) as $stage => $restore) {
                try {
                    $restore();
                } catch (\Throwable $failure) {
                    $errors[] = "$stage: " . $failure->getMessage();
                }
            }
            $keep = (bool) $errors;
            $error = $e->getMessage() . ($keep ? ' | Rollback failed: ' . implode(', ', $errors) : '');
            Log::error($error, ['snapshot' => $snapshot]);
            return ['success' => false, 'message' => __('update.failed', ['error' => $error])];
        } finally {
            try {
                if ($snapshot && !$keep) {
                    File::deleteDirectory($snapshot);
                }
            } catch (\Throwable $cleanup) {
                Log::warning('Update snapshot cleanup failed', ['snapshot' => $snapshot]);
            } finally {
                fclose($lock);
            }
        }
    }

    private function run(array $command): string
    {
        $result = Process::path(base_path())->timeout(600)->run($command);
        if (!$result->successful()) {
            throw new \RuntimeException(implode(' ', $command) . ' failed (' . $result->exitCode() . ')');
        }
        return trim($result->output());
    }

    private function resetCode(string $sha): void
    {
        $this->run(['git', 'reset', '--hard', $sha]);
        if ($this->run(['git', 'rev-parse', 'HEAD']) !== $sha) {
            throw new \RuntimeException('Checkout SHA mismatch');
        }
    }

    /**
     * R2-P2-071 (F-P-33-07): map a git remote URL to the GitHub
     * commits API URL of the SAME repository. Returns null for
     * non-GitHub or unparseable remotes - the update check then
     * fails closed instead of consulting another product's repo.
     */
    public static function githubApiUrlForRemote(?string $remoteUrl): ?string
    {
        if (!is_string($remoteUrl) || trim($remoteUrl) === '') {
            return null;
        }
        $remoteUrl = trim($remoteUrl);
        $repo = null;
        if (preg_match('#^https://github\.com/([^/]+)/([^/]+?)(?:\.git)?$#', $remoteUrl, $m)
            || preg_match('#^git@github\.com:([^/]+)/([^/]+?)(?:\.git)?$#', $remoteUrl, $m)
            || preg_match('#^ssh://git@github\.com/([^/]+)/([^/]+?)(?:\.git)?$#', $remoteUrl, $m)) {
            $repo = $m[1] . '/' . $m[2];
        }
        return $repo === null ? null : 'https://api.github.com/repos/' . $repo . '/commits';
    }

    private function remoteCommitsUrl(): ?string
    {
        try {
            $result = Process::path(base_path())->run('git remote get-url origin');
            if (!$result->successful()) {
                return null;
            }
            return self::githubApiUrlForRemote(trim($result->output()));
        } catch (\Throwable $e) {
            Log::error('Failed to resolve origin remote: ' . $e->getMessage());
            return null;
        }
    }

    protected function getCurrentCommit(): string
    {
        try {
            $result = Process::path(base_path())->run('git rev-parse HEAD');
            $fullHash = trim($result->output());
            return $fullHash ? $this->formatCommitHash($fullHash) : 'unknown';
        } catch (\Throwable $e) {
            Log::error('Failed to get current commit: ' . $e->getMessage());
            return 'unknown';
        }
    }

    protected function getFirstCommit(): string
    {
        try {
            // Get first commit hash
            $result = Process::path(base_path())->run('git rev-list --max-parents=0 HEAD');
            $fullHash = trim($result->output());
            return $fullHash ? $this->formatCommitHash($fullHash) : 'unknown';
        } catch (\Throwable $e) {
            Log::error('Failed to get first commit: ' . $e->getMessage());
            return 'unknown';
        }
    }

    protected function formatCommitHash(string $hash): string
    {
        // Use 7 characters for commit hash
        return substr($hash, 0, 7);
    }

    private function backupDatabase(): array
    {
        $dir = storage_path('backup');
        File::ensureDirectoryExists($dir);
        $before = [];
        foreach (glob($dir . '/*_database_backup.sql.gz') ?: [] as $file) {
            $before[$file] = filemtime($file);
        }
        $this->run(['php', 'artisan', 'backup:database', '--no-ansi']);
        // F-P-33-13: locate the artifact through the command's own
        // naming contract (BackupDatabase writes
        // *_database_backup.sql.gz into this directory) instead of
        // parsing its localized console text, whose wording and
        // language can change without notice.
        $artifact = null;
        $artifactMtime = -1;
        foreach (glob($dir . '/*_database_backup.sql.gz') ?: [] as $file) {
            $mtime = (int) filemtime($file);
            if (isset($before[$file]) && $before[$file] === $mtime) {
                continue;
            }
            if ($mtime > $artifactMtime) {
                $artifact = $file;
                $artifactMtime = $mtime;
            }
        }
        $realDir = realpath($dir);
        if (!$artifact || is_link($artifact) || !$realDir
            || dirname(realpath($artifact) ?: '') !== $realDir) {
            throw new \RuntimeException('Missing database backup artifact');
        }
        $driver = config('database.default');
        $config = config("database.connections.$driver");
        // Stream-decompress into a temp file in bounded chunks
        // instead of gzdecode(File::get(...)) loading the whole
        // dump into memory; validation below reads the stream, and
        // the MySQL restore streams the file back out.
        $sqlFile = tempnam($dir, 'upd-sql-');
        if ($sqlFile === false) {
            throw new \RuntimeException('Cannot stage database backup');
        }
        try {
            $gz = gzopen($artifact, 'rb');
            if ($gz === false) {
                throw new \RuntimeException('Empty database backup');
            }
            $out = fopen($sqlFile, 'wb');
            $source = null;
            if ($driver === 'sqlite') {
                $source = new \SQLite3(':memory:');
                $source->enableExceptions(true);
            }
            $hasCreateTable = false;
            $carry = '';
            $pending = '';
            $sawBytes = false;
            while (!gzeof($gz)) {
                $chunk = gzread($gz, 262144);
                if ($chunk === false) {
                    throw new \RuntimeException('Invalid database backup');
                }
                if ($chunk === '') {
                    break;
                }
                $sawBytes = true;
                fwrite($out, $chunk);
                if (!$hasCreateTable) {
                    $scan = $carry . $chunk;
                    $hasCreateTable = (bool) preg_match('/^CREATE TABLE /m', $scan);
                    $carry = substr($scan, -32);
                }
                if ($source !== null) {
                    $pending .= $chunk;
                    while (($pos = strpos($pending, ";\n")) !== false) {
                        $statement = substr($pending, 0, $pos + 1);
                        $pending = substr($pending, $pos + 2);
                        if (trim($statement) !== '') {
                            $source->exec($statement);
                        }
                    }
                }
            }
            gzclose($gz);
            fclose($out);
            if (!$sawBytes) {
                throw new \RuntimeException('Empty database backup');
            }
            if ($driver === 'sqlite') {
                if (trim($pending) !== '') {
                    $source->exec($pending);
                }
                if ($source->querySingle('PRAGMA integrity_check') !== 'ok') {
                    throw new \RuntimeException('Invalid SQLite backup');
                }
                @unlink($sqlFile);
                return compact('driver', 'source', 'config');
            }
            // Spatie uses --skip-comments, so there is no mysqldump completion comment.
            if ($driver !== 'mysql' || !$hasCreateTable) {
                throw new \RuntimeException('Unsupported or incomplete database dump');
            }
            $tables = $this->mysqlTables();
            $this->run(['mysql', '--version']);
            return ['driver' => $driver, 'sql_file' => $sqlFile, 'config' => $config, 'tables' => $tables];
        } catch (\Throwable $e) {
            @unlink($sqlFile);
            throw $e;
        }
    }

    private function mysqlTables(): array
    {
        return DB::select("SELECT TABLE_NAME AS name, TABLE_TYPE AS kind FROM information_schema.tables WHERE table_schema = DATABASE()");
    }

    private function restoreDatabase(array $backup): void
    {
        $config = $backup['config'];
        DB::purge($backup['driver']);
        if ($backup['driver'] === 'sqlite') {
            $db = new \SQLite3($config['database'], SQLITE3_OPEN_READWRITE);
            $db->busyTimeout(30000);
            if (!$backup['source']->backup($db) || $db->querySingle('PRAGMA integrity_check') !== 'ok') {
                throw new \RuntimeException('SQLite restore failed');
            }
            $db->close();
            return;
        }

        // mysqldump replaces existing tables but cannot know about tables added later.
        $drop = "SET FOREIGN_KEY_CHECKS=0;\n";
        foreach ($this->mysqlTables() as $table) {
            if (!in_array($table, $backup['tables'])) {
                $type = $table->kind === 'VIEW' ? 'VIEW' : 'TABLE';
                $drop .= "DROP $type `" . str_replace('`', '``', $table->name) . "`;\n";
            }
        }
        $input = fopen('php://temp', 'r+b');
        fwrite($input, $drop);
        if (isset($backup['sql_file'])) {
            $src = fopen($backup['sql_file'], 'rb');
            stream_copy_to_stream($src, $input);
            fclose($src);
        } else {
            fwrite($input, $backup['sql']);
        }
        rewind($input);
        $result = Process::path(base_path())->timeout(600)->env(['MYSQL_PWD' => $config['password']])
            ->input($input)->run([
                'mysql', '--binary-mode', '--host=' . $config['host'], '--port=' . $config['port'],
                '--user=' . $config['username'], '--database=' . $config['database'],
            ]);
        fclose($input);
        if (isset($backup['sql_file'])) {
            @unlink($backup['sql_file']);
        }
        if (!$result->successful()) {
            throw new \RuntimeException('MySQL restore failed');
        }
    }

    private function octaneState(): array
    {
        $path = config('octane.state_file', storage_path('logs/octane-server-state.json'));
        return is_file($path) ? json_decode(File::get($path), true) ?? [] : [];
    }

    private function runningOctane(): ?array
    {
        if (!config('octane.server')) {
            return null;
        }
        $status = Process::path(base_path())->run(['php', 'artisan', 'octane:status', '--no-ansi']);
        if ($status->exitCode() === 1 && str_contains($status->output(), 'Octane server is not running')) {
            return null;
        }
        $state = $this->octaneState();
        if (!$status->successful() || !str_contains($status->output(), 'Octane server is running')
            || empty($state['masterProcessId']) || empty($state['state']['port'])) {
            throw new \RuntimeException('Cannot determine Octane status');
        }
        return $state;
    }

    private function restartOctane(array $old): void
    {
        // Require a new master and HTTP response. Supervisor-managed
        // deployments (autorestart=true) bring the master back on
        // their own; F-P-33-14: where nothing restarts it (systemd /
        // docker direct hosting), fall back to starting Octane
        // directly instead of timing out unconditionally.
        $this->run(['php', 'artisan', 'octane:stop']);
        try {
            $this->awaitOctane($old);
        } catch (\RuntimeException $e) {
            Process::path(base_path())->start([
                'php', 'artisan', 'octane:start',
                '--server=' . (string) config('octane.server'),
                '--port=' . (int) $old['state']['port'],
            ]);
            $this->awaitOctane($old);
        }
    }

    private function recoverOctane(array $old): void
    {
        $running = $this->runningOctane();
        if ($running) {
            $this->restartOctane($running);
        } else {
            $this->awaitOctane($old);
        }
    }

    private function awaitOctane(array $old): void
    {
        $port = (int) $old['state']['port'];
        $host = parse_url((string) (admin_setting('app_url') ?: config('app.url')), PHP_URL_HOST);
        $deadline = microtime(true) + 30;
        do {
            usleep(250000);
            $state = $this->octaneState();
            if (empty($state['masterProcessId']) || (int) $state['masterProcessId'] === (int) $old['masterProcessId']
                || (int) ($state['state']['port'] ?? 0) !== $port) {
                continue;
            }
            try {
                $response = Http::withHeaders(['Host' => $host ?: 'localhost'])
                    ->withoutRedirecting()->timeout(2)->get("http://127.0.0.1:$port/");
                if (($response->successful() || $response->redirect())
                    && ($this->runningOctane()['masterProcessId'] ?? null) === $state['masterProcessId']) {
                    return;
                }
            } catch (\Illuminate\Http\Client\ConnectionException) {
                // The process manager has started the master but workers are not accepting requests yet.
            }
        } while (microtime(true) < $deadline);
        throw new \RuntimeException('Octane restart did not restore HTTP service');
    }

    public function getLastCheckTime()
    {
        return Cache::get(self::CACHE_LAST_CHECK, null);
    }

    protected function setLastCheckTime(): void
    {
        Cache::put(self::CACHE_LAST_CHECK, now()->timestamp, now()->addDays(30));
    }

    public function getCachedUpdateInfo(): array
    {
        return Cache::get(self::CACHE_UPDATE_INFO, [
            'has_update' => false,
            'latest_version' => $this->getCurrentCommit(),
            'current_version' => $this->getCurrentCommit(),
            'update_logs' => [],
            'download_url' => '',
            'published_at' => '',
            'author' => '',
        ]);
    }

    protected function getLocalGitLogs(int $limit = 50): array
    {
        try {
            // 获取本地git log
            $result = Process::path(base_path())->run(
                sprintf('git log -%d --pretty=format:"%%H||%%s||%%an||%%ai"', $limit)
            );

            if (!$result->successful()) {
                return [];
            }

            $logs = [];
            $lines = explode("\n", trim($result->output()));
            foreach ($lines as $line) {
                $parts = explode('||', $line);
                if (count($parts) === 4) {
                    $logs[] = [
                        'hash' => $parts[0],
                        'message' => $parts[1],
                        'author' => $parts[2],
                        'date' => $parts[3]
                    ];
                }
            }
            return $logs;
        } catch (\Throwable $e) {
            Log::error('Failed to get local git logs: ' . $e->getMessage());
            return [];
        }
    }
} 