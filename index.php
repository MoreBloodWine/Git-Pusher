<?php
declare(strict_types=1);
define('APP_VERSION', '1.0.6');
$sysTz = trim(@file_get_contents('/etc/timezone') ?: 'America/New_York');
@date_default_timezone_set($sysTz);

$PAT_FILE = '/var/www/gh_pat';
$PROJ_FILE = __DIR__ . '/projects.json';
$GIT_ROOT = '/projects_git';
$ENABLE_LINKER = strtolower(trim((string)getenv('ENABLE_REPO_LINKER'))) === 'true';

$SELF_PROJECT = [
    'name' => 'Git-Pusher',
    'repo' => 'MoreBloodWine/Git-Pusher', 'base_dir' => __DIR__,
    'branch' => 'main',
    'launch_url' => '', 'base_dir' => __DIR__,
    'files' => [
        ['local' => __DIR__ . '/docker-compose.yml', 'remote' => 'docker-compose.yml'],
        ['local' => __DIR__ . '/index.php', 'remote' => 'index.php'],
        ['local' => __DIR__ . '/README.md', 'remote' => 'README.md'],
        ['local' => __DIR__ . '/.gitignore', 'remote' => '.gitignore'],
        ['local' => __DIR__ . '/projects.example.json', 'remote' => 'projects.example.json'],
    ]
];

function load_pat(string $f): string { return is_file($f) ? trim((string)@file_get_contents($f)) : ''; }
function gh_request(string $url, string $tok, string $method = 'GET', ?array $payload = null): array {
    $headers = ["Authorization: token {$tok}", "Accept: application/vnd.github.v3+json", "User-Agent: git-pusher"];
    $opts = ['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 15]];
    if ($payload !== null) {
        $headers[] = "Content-Type: application/json";
        $opts['http']['header'] = implode("\r\n", $headers);
        $opts['http']['content'] = json_encode($payload);
    }
    $raw = @file_get_contents($url, false, stream_context_create($opts));
    $code = 0; $exp = ''; $scopes = null;
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
        if (stripos($h, 'GitHub-Authentication-Token-Expiration:') === 0) $exp = trim(substr($h, strlen('GitHub-Authentication-Token-Expiration:'))); if (stripos($h, 'X-OAuth-Scopes:') === 0) $scopes = trim(substr($h, strlen('X-OAuth-Scopes:')));
    }
    $lastPage = 0;
    if (!empty($http_response_header)) {
        foreach ($http_response_header as $hdr) {
            if (stripos($hdr, 'Link:') === 0 && preg_match('/[?&]page=(\d+)>;\s*rel="last"/i', $hdr, $lm)) {
                $lastPage = (int)$lm[1];
            }
        }
    }
    return ['code' => $code, 'data' => json_decode((string)$raw, true), 'expiration' => $exp, 'scopes' => $scopes, 'last_page' => $lastPage];
}

function gh_commit_count(string $ghApi, string $repo, string $branch, string $tok): int {
    $res = gh_request("{$ghApi}/repos/{$repo}/commits?sha=" . rawurlencode($branch) . "&per_page=1", $tok);
    if ($res['code'] !== 200) return 0;
    if (!empty($res['last_page'])) return (int)$res['last_page'];
    return is_array($res['data']) ? count($res['data']) : 0;
}

function git_blob_sha(string $path): ?string {
    if (!is_file($path)) return null;
    $raw = (string)@file_get_contents($path);
    return sha1("blob " . strlen($raw) . "\0" . $raw);
}

function is_default_ignored(string $rel): bool {
    $base = strtolower(basename($rel));
    if (in_array($base, ['.env', '.gh_pat', 'gh_pat', 'projects.json', 'data.json', 'config.json', 'settings.json', 'state.json', 'secrets.json', 'credentials.json', '.git-credentials', 'id_rsa', 'id_ed25519', '.ds_store', 'thumbs.db'], true)) return true;
    if (strpos($base, '.env.') === 0 || strpos($base, 'sess_') === 0) return true;
    if (preg_match('/\.(pem|key|p12|pfx|bak|secret|sqlite|sqlite3|db|log|pid)$/i', $base)) return true;
    return false;
}

function blocked_filename(string $remote): ?string {
    return is_default_ignored($remote) ? strtolower(basename($remote)) : null;
}

function secret_scan(string $content, string $remote = ''): ?string {
    if (preg_match('/(ghp_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|gho_[A-Za-z0-9]{20,}|ghs_[A-Za-z0-9]{20,}|sk-[A-Za-z0-9]{20,}|AKIA[0-9A-Z]{16}|-----BEGIN [A-Z ]*PRIVATE KEY-----|https:\/\/(?:discord(?:app)?\.com\/api\/webhooks|hooks\.slack\.com\/services)\/[A-Za-z0-9_\/-]+)/i', $content, $m)) {
        return substr($m[1], 0, 14) . '...';
    }
    if (stripos($remote, '.example.') === false && preg_match('/["\']?(?:api_key|apikey|smtp_pass|app_password|client_secret|private_key|access_token|auth_token|webhook_url)["\']?\s*(?:=|:|=>)\s*["\']([A-Za-z0-9_\/+=-]{16,})["\']/i', $content, $m)) {
        return 'populated secret value (' . substr($m[1], 0, 6) . '...)';
    }
    return null;
}

function syntax_check(string $local, string $remote): ?string {
    $ext = strtolower(pathinfo($remote, PATHINFO_EXTENSION));
    if ($ext === 'php') {
        $out = []; $rc = 0;
        exec('php -l ' . escapeshellarg($local) . ' 2>&1', $out, $rc);
        if ($rc !== 0) return implode(' ', $out);
    } elseif ($ext === 'json') {
        json_decode((string)file_get_contents($local));
        if (json_last_error() !== JSON_ERROR_NONE) return 'Invalid JSON: ' . json_last_error_msg();
    }
    return null;
}

function discover_git_dir_files(string $dir): array {
    $out = [];
    if (!is_dir($dir)) return $out;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = ltrim(str_replace($dir, '', $f->getPathname()), '/');
        if (strpos($rel, '.git/') === 0 || $rel === '.git') continue;
        if (is_default_ignored($rel)) continue;
        $out[] = ['local' => $f->getPathname(), 'remote' => $rel];
    }
    usort($out, fn($a, $b) => strcmp($a['remote'], $b['remote']));
    return $out;
}

function resolve_live_dir(string $short, string $baseDir, array $savedEntry = [], string $hostDocker = '/host_docker'): string {
    $cfg = trim((string)($savedEntry['live_dir'] ?? ''));
    if ($cfg !== '' && is_dir($cfg)) return rtrim($cfg, '/');
    if (!is_dir($hostDocker) || $baseDir === '' || !is_dir($baseDir)) return '';
    $skip = ['README.md', 'CHANGELOG.md', 'LICENSE', 'screenshots', 'docker-compose.yml', 'docker-compose.override.yml', 'Dockerfile', 'index.php'];
    $cands = [strtolower($short)];
    if (strpos($short, '-') !== false) $cands[] = strtolower(explode('-', $short)[0]);
    foreach (array_unique($cands) as $c) {
        if ($c === '' || $c === '_git') continue;
        $candDir = $hostDocker . '/' . $c;
        if (!is_dir($candDir) || realpath($candDir) === realpath($baseDir)) continue;
        foreach ((@scandir($baseDir) ?: []) as $item) {
            if ($item[0] === '.' || $item === 'README.md' || $item === 'CHANGELOG.md' || $item === 'LICENSE' || $item === 'screenshots') continue;
            if (file_exists($candDir . '/' . $item)) return $candDir;
        }
    }
    $uniqueFiles = [];
    foreach ((@scandir($baseDir) ?: []) as $item) {
        if ($item[0] === '.' || in_array($item, $skip, true)) continue;
        if (is_file($baseDir . '/' . $item)) $uniqueFiles[] = $item;
    }
    if ($uniqueFiles) {
        foreach ((@scandir($hostDocker) ?: []) as $dir) {
            if ($dir[0] === '.' || $dir === '_git') continue;
            $candDir = $hostDocker . '/' . $dir;
            if (!is_dir($candDir) || realpath($candDir) === realpath($baseDir)) continue;
            foreach ($uniqueFiles as $uf) {
                if (is_file($candDir . '/' . $uf)) return $candDir;
            }
        }
    }
    return '';
}

function is_gitignored(string $rel, string $baseDir): bool {
    $rel = ltrim(str_replace(chr(92), '/', $rel), '/');
    if ($rel === '.gitignore' || $rel === 'LICENSE') return true;
    $giFile = rtrim($baseDir, '/') . '/.gitignore';
    if (!is_file($giFile)) return false;
    $lines = @file($giFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $ignored = false;
    foreach ($lines as $raw) {
        $pat = trim($raw);
        if ($pat === '' || $pat[0] === '#') continue;
        $neg = ($pat[0] === '!');
        if ($neg) $pat = ltrim(substr($pat, 1));
        $pat = trim($pat, '/');
        if ($pat === '') continue;
        if ($rel === $pat || strpos($rel, $pat . '/') === 0) { $ignored = !$neg; continue; }
        $rx = '#^(?:.+/)?' . str_replace([chr(92) . '*', chr(92) . '?'], ['.*', '.'], preg_quote($pat, '#')) . '(?:/.*)?$#';
        if (preg_match($rx, $rel)) $ignored = !$neg;
    }
    return $ignored;
}

function sync_live_dir(string $liveDir, string $baseDir, ?string &$errOut = null): int {
    if ($liveDir === '' || $baseDir === '' || !is_dir($liveDir) || !is_dir($baseDir)) return 0;
    if (realpath($liveDir) === realpath($baseDir)) return 0;
    $synced = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = ltrim(str_replace($baseDir, '', $f->getPathname()), '/');
        if (strpos($rel, '.git/') === 0 || $rel === '.git') continue;
        if (blocked_filename($rel) !== null || is_gitignored($rel, $baseDir)) continue;
        if (in_array($rel, ['README.md', 'CHANGELOG.md', 'LICENSE'], true)) continue;
        $topDir = strpos($rel, '/') !== false ? explode('/', $rel)[0] : '';
        if ($topDir !== '' && !is_dir($liveDir . '/' . $topDir)) continue;
        $src = $liveDir . '/' . $rel;
        if (!is_file($src)) {
            if (@unlink($f->getPathname())) {
                $synced++;
                $pDir = dirname($f->getPathname());
                while ($pDir !== $baseDir && is_dir($pDir) && count(scandir($pDir)) === 2) { @rmdir($pDir); $pDir = dirname($pDir); }
            }
            continue;
        }
        $dst = $f->getPathname();
        $sSha = git_blob_sha($src);
        $dSha = git_blob_sha($dst);
        if ($sSha !== null && $sSha !== $dSha) {
            $raw = @file_get_contents($src);
            if ($raw !== false) {
                if (@file_put_contents($dst, $raw) === false) { @unlink($dst); }
                if (@file_put_contents($dst, $raw) !== false) { @chmod($dst, 0666); $synced++; } else {
                    $errOut = 'Live sync failed writing ' . $rel;
                }
            }
        }
    }
    foreach ((@scandir($baseDir) ?: []) as $top) {
        if ($top === '.' || $top === '..' || $top[0] === '.' || $top === 'screenshots') continue;
        $dstSub = $baseDir . '/' . $top;
        $srcSub = $liveDir . '/' . $top;
        if (!is_dir($dstSub) || !is_dir($srcSub)) continue;
        $sit = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcSub, FilesystemIterator::SKIP_DOTS));
        foreach ($sit as $sf) {
            if (!$sf->isFile()) continue;
            $subRel = ltrim(str_replace($srcSub, '', $sf->getPathname()), '/');
            $rel = $top . '/' . $subRel;
            if (strpos($rel, '.git/') === 0 || in_array(basename($rel), ['.DS_Store'], true)) continue;
            if (blocked_filename($rel) !== null || is_gitignored($rel, $baseDir)) continue;
            $dst = $baseDir . '/' . $rel;
            if (is_file($dst)) continue;
            $dstDir = dirname($dst);
            if (!is_dir($dstDir)) {
                $oldU = umask(0);
                $mk = @mkdir($dstDir, 0777, true);
                umask($oldU);
                if (!$mk && !is_dir($dstDir)) {
                    $errOut = 'Live sync failed creating ' . dirname($rel);
                    continue;
                }
                @chmod($dstDir, 0777);
            }
            $raw = @file_get_contents($sf->getPathname());
            if ($raw !== false && @file_put_contents($dst, $raw) !== false) {
                @chmod($dst, 0666);
                $synced++;
            } else {
                $errOut = 'Live sync failed writing ' . $rel;
            }
        }
    }
    return $synced;
}

function detect_launch_port(string $dir): string {
    foreach (['docker-compose.override.yml', 'docker-compose.yml', 'compose.yml'] as $cf) {
        $fp = $dir . '/' . $cf;
        if (!is_file($fp)) continue;
        $txt = (string)file_get_contents($fp);
        if (preg_match('/([0-9]{2,5}):[0-9]{2,5}/', $txt, $m)) {
            $port = (int)$m[1];
            if ($port > 0 && $port !== 8095) return (string)$port;
        }
    }
    return '';
}

function all_projects(array $selfProj, string $projFile, string $gitRoot, array $ghRepos = []): array {
    $saved = is_file($projFile) ? (json_decode((string)file_get_contents($projFile), true) ?: []) : [];
    $knownRepos = array_column($saved, 'repo');
    if (is_dir($gitRoot)) {
        $owner = explode('/', (string)($selfProj['repo'] ?? 'MoreBloodWine/Git-Pusher'))[0] ?: 'MoreBloodWine';
        foreach ((@scandir($gitRoot) ?: []) as $entry) {
            if ($entry[0] === '.' || $entry[0] === '_') continue;
            $sub = $gitRoot . '/' . $entry;
            if (!is_dir($sub)) continue;
            $cfg = $sub . '/.git/config';
            $repo = '';
            if (is_file($cfg) && preg_match('#github\.com[:/]([^/\s]+/[^/\s\.]+)(?:\.git)?#', (string)file_get_contents($cfg), $m)) {
                $repo = $m[1];
            } else {
                $short = preg_replace('/-git$/i', '', $entry);
                if ($short !== '') $repo = $owner . '/' . $short;
            }
            if ($repo !== '' && !in_array($repo, $knownRepos, true) && strcasecmp($repo, $selfProj['repo']) !== 0) {
                $saved[] = ['name' => explode('/', $repo)[1] ?? $entry, 'repo' => $repo, 'branch' => 'main', 'launch_url' => '', 'launch_port' => detect_launch_port($sub), 'base_dir' => $sub, 'files' => discover_git_dir_files($sub)];
                $knownRepos[] = $repo;
            }
        }
    }
    $gitDirs = [];
    if (is_dir($gitRoot)) {
        foreach ((@scandir($gitRoot) ?: []) as $e) {
            if ($e[0] !== '.' && $e[0] !== '_' && is_dir($gitRoot . '/' . $e)) $gitDirs[] = $e;
        }
    }
    foreach ($ghRepos as $gr) {
        $full = $gr['full_name'] ?? '';
        $short = $gr['name'] ?? '';
        if ($full === '' || $short === '' || in_array($full, $knownRepos, true) || strcasecmp($full, $selfProj['repo']) === 0 || strcasecmp($short, 'Git-Pusher') === 0) continue;
        $matchedDir = null;
        foreach ($gitDirs as $d) {
            if (strcasecmp($d, $short) === 0 || strcasecmp($d, $short . '-git') === 0) { $matchedDir = $gitRoot . '/' . $d; break; }
        }
        if ($matchedDir === null) {
            foreach ($gitDirs as $d) {
                if (stripos($d, $short) !== false && stripos($d, 'Git-Pusher') === false) { $matchedDir = $gitRoot . '/' . $d; break; }
            }
        }
        if ($matchedDir !== null) {
            $saved[] = ['name' => $short, 'repo' => $full, 'branch' => $gr['default_branch'] ?? 'main', 'launch_url' => '', 'launch_port' => detect_launch_port($matchedDir), 'base_dir' => $matchedDir, 'files' => discover_git_dir_files($matchedDir)];
        } else {
            $saved[] = ['name' => $short, 'repo' => $full, 'branch' => $gr['default_branch'] ?? 'main', 'launch_url' => '', 'base_dir' => '', 'no_local' => true, 'files' => []];
        }
        $knownRepos[] = $full;
    }
    $savedByRepo = [];
    foreach ($saved as $se) { if (!empty($se['repo'])) $savedByRepo[strtolower($se['repo'])] = $se; }
    foreach ($saved as &$prItem) {
        if (!empty($prItem['no_local']) || empty($prItem['base_dir'])) continue;
        $se = $savedByRepo[strtolower((string)($prItem['repo'] ?? ''))] ?? [];
        $ld = resolve_live_dir((string)($prItem['name'] ?? ''), (string)$prItem['base_dir'], $se);
        $prItem['live_dir'] = $ld;
        if ($ld !== '') {
            $sErr = null;
            sync_live_dir($ld, (string)$prItem['base_dir'], $sErr);
            if ($sErr !== null) $prItem['sync_error'] = $sErr;
        }
        $prItem['files'] = discover_git_dir_files((string)$prItem['base_dir']);
    }
    unset($prItem);
    $selfProj['base_dir'] = __DIR__;
    $selfProj['files'] = discover_git_dir_files(__DIR__);
    return array_merge([$selfProj], $saved);
}
if (isset($_GET['action'])) {
    @ini_set('display_errors', '0');
    header('Content-Type: application/json');
    $act = $_GET['action']; $tok = load_pat($PAT_FILE); $ghApi = 'https://api.' . 'github.' . 'com';

    if ($act === 'save_token') {
        $in = json_decode((string)file_get_contents('php://input'), true);
        $newTok = trim((string)($in['token'] ?? ''));
        if ($newTok === '') { echo json_encode(['ok' => false, 'error' => 'Token cannot be empty']); exit; }
        $chk = gh_request($ghApi . '/user', $newTok);
        if ($chk['code'] !== 200) { echo json_encode(['ok' => false, 'error' => 'Rejected: GitHub returned HTTP ' . $chk['code']]); exit; }
        if ($chk['scopes'] !== null && !preg_match('/\b(repo|public_repo)\b/', $chk['scopes'])) {
            echo json_encode(['ok' => false, 'error' => 'Rejected: PAT is missing the required "repo" scope — tick "repo" on GitHub and generate a new token.']); exit;
        }
        file_put_contents($PAT_FILE, $newTok); @chmod($PAT_FILE, 0600);
        echo json_encode(['ok' => true, 'user' => $chk['data']['login'] ?? '', 'expiration' => $chk['expiration']]); exit;
    }

    if ($act === 'github_repos') {
        if ($tok === '') { echo json_encode(['ok' => false, 'error' => 'No PAT configured']); exit; }
        $r = gh_request($ghApi . '/user/repos?per_page=100&sort=updated', $tok);
        if ($r['code'] !== 200) { echo json_encode(['ok' => false, 'error' => 'GitHub HTTP ' . $r['code']]); exit; }
        $list = array_map(fn($rp) => ['full_name' => $rp['full_name'], 'name' => $rp['name'], 'branch' => $rp['default_branch'] ?? 'main'], $r['data'] ?? []);
        echo json_encode(['ok' => true, 'repos' => $list]); exit;
    }

    if ($act === 'restore_file') {
        if ($tok === '') { echo json_encode(['ok' => false, 'error' => 'No PAT configured']); exit; }
        $in = json_decode((string)file_get_contents('php://input'), true);
        $idx = (int)($in['idx'] ?? -1);
        $repo = trim((string)($in['repo'] ?? ''));
        $rem = ltrim(str_replace('\\', '/', (string)($in['file'] ?? '')), '/');
        if ($rem === '' || strpos($rem, '..') !== false) { echo json_encode(['ok' => false, 'error' => 'Invalid file path']); exit; }
        $SELF_PROJECT['base_dir'] = __DIR__;
        $projs = all_projects($SELF_PROJECT, $PROJ_FILE, $GIT_ROOT);
        $proj = null;
        if ($repo !== '') {
            foreach ($projs as $cand) { if (strcasecmp((string)($cand['repo'] ?? ''), $repo) === 0) { $proj = $cand; break; } }
        }
        if ($proj === null && isset($projs[$idx])) $proj = $projs[$idx];
        if (!$proj || empty($proj['base_dir'])) { echo json_encode(['ok' => false, 'error' => 'Project directory not found']); exit; }
        $branch = $proj['branch'] ?? 'main';
        $res = gh_request("{$ghApi}/repos/{$proj['repo']}/contents/" . implode('/', array_map('rawurlencode', explode('/', $rem))) . '?ref=' . rawurlencode($branch), $tok);
        if ($res['code'] !== 200 || empty($res['data']['content'])) { echo json_encode(['ok' => false, 'error' => "GitHub HTTP {$res['code']} fetching {$rem}"]); exit; }
        $raw = base64_decode((string)$res['data']['content']);
        $targets = [rtrim($proj['base_dir'], '/') . '/' . $rem];
        if (!empty($proj['live_dir'])) $targets[] = rtrim($proj['live_dir'], '/') . '/' . $rem;
        $gitAlt = rtrim($GIT_ROOT, '/') . '/' . ($proj['name'] ?? '') . '-git/' . $rem;
        if (is_dir(dirname($gitAlt)) || is_dir(rtrim($GIT_ROOT, '/') . '/' . ($proj['name'] ?? '') . '-git')) $targets[] = $gitAlt;
        foreach (array_unique($targets) as $dst) {
            @mkdir(dirname($dst), 0775, true);
            if (@file_put_contents($dst, $raw) === false) { echo json_encode(['ok' => false, 'error' => "Failed writing {$dst}"]); exit; }
            @chmod($dst, 0666);
        }
        echo json_encode(['ok' => true, 'file' => $rem]); exit;
    }

    if ($act === 'preview_file') {
        $idx = (int)($_GET['idx'] ?? -1);
        $repo = trim((string)($_GET['repo'] ?? ''));
        $rem = ltrim(str_replace('\\', '/', (string)($_GET['file'] ?? '')), '/');
        $SELF_PROJECT['base_dir'] = __DIR__;
        $projs = all_projects($SELF_PROJECT, $PROJ_FILE, $GIT_ROOT);
        $proj = null;
        if ($repo !== '') {
            foreach ($projs as $cand) { if (strcasecmp((string)($cand['repo'] ?? ''), $repo) === 0) { $proj = $cand; break; } }
        }
        if (!$proj && isset($projs[$idx])) $proj = $projs[$idx];
        if (!$proj || empty($proj['base_dir']) || $rem === '' || strpos($rem, '..') !== false) {
            echo json_encode(['ok' => false, 'error' => 'Invalid file reference']); exit;
        }
        $baseReal = realpath(rtrim($proj['base_dir'], '/'));
        $targetReal = $baseReal ? realpath($baseReal . '/' . $rem) : false;
        if (!$baseReal || !$targetReal || strpos($targetReal, $baseReal . DIRECTORY_SEPARATOR) !== 0 || !is_file($targetReal)) {
            echo json_encode(['ok' => false, 'error' => 'File not found locally']); exit;
        }
        if (blocked_filename($rem) !== null) {
            echo json_encode(['ok' => false, 'error' => 'Blocked sensitive file']); exit;
        }
        $ext = strtolower(pathinfo($targetReal, PATHINFO_EXTENSION));
        $size = (int)filesize($targetReal);
        $raw = (string)file_get_contents($targetReal);
        if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            $mime = ($ext === 'jpg') ? 'image/jpeg' : ('image/' . $ext);
            if (($_GET['raw_img'] ?? '') === '1') { header('Content-Type: ' . $mime); echo $raw; exit; }
            echo json_encode(['ok' => true, 'remote' => $rem, 'size' => $size, 'is_image' => true, 'is_md' => false, 'data_uri' => 'data:' . $mime . ';base64,' . base64_encode($raw)]); exit;
        }
        if (strpos($raw, "\0") !== false) {
            echo json_encode(['ok' => false, 'error' => 'Binary file (' . number_format($size) . ' bytes) — preview not supported']); exit;
        }
        $truncated = false;
        if (strlen($raw) > 524288) {
            $raw = substr($raw, 0, 524288) . "\n\n... [Preview truncated at 512 KB of " . number_format($size) . " bytes] ...";
            $truncated = true;
        }
        if (function_exists('iconv')) {
            $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $raw);
            if ($clean !== false) $raw = $clean;
        }
        $lines = ($raw === '') ? 0 : (substr_count(str_replace("\r\n", "\n", $raw), "\n") + 1);
        $out = json_encode(['ok' => true, 'remote' => $rem, 'size' => $size, 'lines' => $lines, 'is_image' => false, 'is_md' => ($ext === 'md'), 'content' => $raw], JSON_INVALID_UTF8_SUBSTITUTE);
        if ($out === false) {
            echo json_encode(['ok' => false, 'error' => 'Unable to encode file preview']); exit;
        }
        echo $out; exit;
    }

    if ($act === 'toggle_caution') {
        $in = json_decode((string)file_get_contents('php://input'), true);
        $idx = (int)($in['idx'] ?? -1);
        $reqRepo = trim((string)($in['repo'] ?? ''));
        $reqName = trim((string)($in['name'] ?? ''));
        $SELF_PROJECT['base_dir'] = __DIR__;
        $projs = all_projects($SELF_PROJECT, $PROJ_FILE, $GIT_ROOT);
        $baseDir = '';
        if ($reqRepo !== '') {
            foreach ($projs as $pr) { if (strcasecmp((string)($pr['repo'] ?? ''), $reqRepo) === 0 && !empty($pr['base_dir'])) { $baseDir = (string)$pr['base_dir']; break; } }
        }
        if ($baseDir === '' && isset($projs[$idx]) && !empty($projs[$idx]['base_dir']) && ($reqRepo === '' || strcasecmp((string)($projs[$idx]['repo'] ?? ''), $reqRepo) === 0)) {
            $baseDir = (string)$projs[$idx]['base_dir'];
        }
        if ($baseDir === '' && is_dir($GIT_ROOT)) {
            $short = $reqName !== '' ? $reqName : (strpos($reqRepo, '/') !== false ? explode('/', $reqRepo, 2)[1] : $reqRepo);
            if ($short !== '') {
                foreach ([$GIT_ROOT . '/' . $short . '-git', $GIT_ROOT . '/' . $short] as $cand) {
                    if (is_dir($cand)) { $baseDir = $cand; break; }
                }
            }
        }
        if ($baseDir === '' || !is_dir($baseDir)) { echo json_encode(['ok' => false, 'error' => 'Project local directory not found']); exit; }
        $readme = rtrim($baseDir, '/') . '/README.md';
        if (!is_file($readme)) { echo json_encode(['ok' => false, 'error' => 'No README.md found']); exit; }
        $txt = str_replace("\r\n", "\n", (string)file_get_contents($readme));
        if (preg_match('/^>\s*\[!CAUTION\]/', $txt)) {
            $txt = (string)preg_replace('/^(?:>[^\n]*\n)+\s*/', '', $txt, 1);
            $state = 'removed';
        } else {
            $dt = new DateTime('now', new DateTimeZone('America/New_York'));
            $stamp = $dt->format('Y-m-d h:i A T');
            $banner = "> [!CAUTION]\n> **DO NOT USE — LIVE TESTING IN PROGRESS (Updated: {$stamp})** This repository is currently undergoing active live testing and deployment verification. Please wait until this notice is removed before cloning or installing.\n\n";
            $txt = $banner . ltrim($txt);
            $state = 'added';
        }
        if (@file_put_contents($readme, $txt) === false) { echo json_encode(['ok' => false, 'error' => 'Permission denied writing ' . $readme . ' (run chmod 666 on README.md)']); exit; }
        echo json_encode(['ok' => true, 'state' => $state]); exit;
    }

    if ($act === 'check_update') {
        $hdrs = ["User-Agent: git-pusher", "Accept: application/vnd.github.raw"];
        if ($tok !== '') $hdrs[] = "Authorization: token {$tok}";
        $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $hdrs) . "\r\n", 'timeout' => 15]]);
        $rawIdx = @file_get_contents($ghApi . '/repos/MoreBloodWine/Git-Pusher/contents/index.php?ref=main', false, $ctx);
        $latest = '';
        if ($rawIdx !== false && preg_match("/define\(\s*'APP_VERSION'\s*,\s*'([^']+)'\s*\)/", $rawIdx, $m)) {
            $latest = ltrim($m[1], 'vV');
        }
        if ($latest === '') { echo json_encode(['ok' => true, 'current' => APP_VERSION, 'latest' => APP_VERSION, 'has_update' => false]); exit; }
        $hasUpd = version_compare($latest, APP_VERSION, '>');
        $notes = '';
        if ($hasUpd) {
            $cl = @file_get_contents($ghApi . '/repos/MoreBloodWine/Git-Pusher/contents/CHANGELOG.md?ref=main', false, $ctx);
            if ($cl !== false) $notes = $cl;
        }
        echo json_encode(['ok' => true, 'current' => APP_VERSION, 'latest' => $latest, 'has_update' => $hasUpd, 'notes' => $notes, 'url' => 'https://github.' . 'com/MoreBloodWine/Git-Pusher']); exit;
    }

    if ($act === 'apply_update') {
        $apiBase = $ghApi . '/repos/MoreBloodWine/Git-Pusher/contents/';
        $hdrs = ["User-Agent: git-pusher", "Accept: application/vnd.github.raw"];
        if ($tok !== '') $hdrs[] = "Authorization: token {$tok}";
        $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $hdrs) . "\r\n", 'timeout' => 15]]);
        $newIdx = @file_get_contents($apiBase . 'index.php?ref=main', false, $ctx);
        if ($newIdx === false || strpos($newIdx, 'APP_VERSION') === false) {
            echo json_encode(['ok' => false, 'error' => 'Failed to download valid index.php from GitHub']); exit;
        }
        $tmp = sys_get_temp_dir() . '/git_pusher_upd_' . uniqid() . '.php';
        file_put_contents($tmp, $newIdx);
        exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
        @unlink($tmp);
        if ($rc !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Update aborted — downloaded index.php failed syntax check: ' . implode(' ', $out)]); exit;
        }
        file_put_contents(__DIR__ . '/index.php', $newIdx);
        if (function_exists('opcache_invalidate')) @opcache_invalidate(__DIR__ . '/index.php', true);
        foreach (['README.md', 'CHANGELOG.md', 'projects.example.json', 'LICENSE'] as $extra) {
            $ef = @file_get_contents($apiBase . $extra . '?ref=main', false, $ctx);
            if ($ef !== false && $ef !== '') @file_put_contents(__DIR__ . '/' . $extra, $ef);
        }
        echo json_encode(['ok' => true]); exit;
    }

    if ($act === 'create_local') {
        $in = json_decode((string)file_get_contents('php://input'), true);
        $short = preg_replace('/[^A-Za-z0-9._-]/', '', trim((string)($in['name'] ?? '')));
        if ($short === '') { echo json_encode(['ok' => false, 'error' => 'Invalid repository name']); exit; }
        $target = rtrim($GIT_ROOT, '/') . '/' . $short . '-git';
        $shots = $target . '/screenshots';
        if (!is_dir($target) && !@mkdir($target, 0777, true)) { echo json_encode(['ok' => false, 'error' => 'Failed to create ' . $target]); exit; }
        @chmod($target, 0777);
        if (!is_dir($shots)) { @mkdir($shots, 0777, true); }
        @chmod($shots, 0777);
        echo json_encode(['ok' => true, 'created' => $short . '-git/screenshots']); exit;
    }

    $ghMulti = function(array $urls) use ($tok): array {
        if (!function_exists('curl_multi_init') || empty($urls)) {
            $out = [];
            foreach ($urls as $k => $u) $out[$k] = gh_request($u, $tok);
            return $out;
        }
        $mh = curl_multi_init(); $chs = [];
        $hdrs = ['User-Agent: git-pusher', 'Accept: application/vnd.github+json', 'Authorization: token ' . $tok];
        foreach ($urls as $k => $u) {
            $ch = curl_init($u);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdrs, CURLOPT_TIMEOUT => 15]);
            curl_multi_add_handle($mh, $ch); $chs[$k] = $ch;
        }
        do { $st = curl_multi_exec($mh, $actCnt); if ($actCnt) curl_multi_select($mh, 0.2); } while ($actCnt && $st === CURLM_OK);
        $out = [];
        foreach ($chs as $k => $ch) {
            $raw = (string)curl_multi_getcontent($ch); $hSz = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $hStr = substr($raw, 0, $hSz); $body = substr($raw, $hSz); $exp = ''; $lastPage = 0;
            if (preg_match('/^GitHub-Authentication-Token-Expiration:\s*(.+)$/mi', $hStr, $em)) $exp = trim($em[1]);
            if (preg_match('/^Link:.*[?&]page=(\d+)>;\s*rel="last"/mi', $hStr, $lm)) $lastPage = (int)$lm[1];
            $out[$k] = ['code' => $code, 'data' => json_decode($body, true), 'expiration' => $exp, 'last_page' => $lastPage];
            curl_multi_remove_handle($mh, $ch); curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    };
    if ($act === 'scan') {
        if (($_GET['test_expired'] ?? '') === '1') { echo json_encode(['ok' => false, 'error' => 'GitHub HTTP 401 (Token expired or revoked)']); exit; }
        if ($tok === '') { echo json_encode(['ok' => false, 'error' => 'No GitHub PAT configured']); exit; }
        $init = $ghMulti(['repos' => $ghApi . '/user/repos?per_page=100&affiliation=owner', 'user' => $ghApi . '/user']);
        $reposRes = $init['repos']; $uRes = $init['user'];
        if ($reposRes['code'] === 401 || $uRes['code'] === 401) { echo json_encode(['ok' => false, 'error' => 'Invalid or revoked GitHub PAT — paste a valid repo-scoped PAT above']); exit; }
        $tokExp = ''; $tokUser = '';
        if ($uRes['code'] === 200) { $tokUser = $uRes['data']['login'] ?? ''; if ($uRes['expiration'] !== '') $tokExp = $uRes['expiration']; }
        if ($tokExp === '' && ($reposRes['expiration'] ?? '') !== '') $tokExp = $reposRes['expiration'];
        $ghRepos = ($reposRes['code'] === 200 && is_array($reposRes['data'])) ? $reposRes['data'] : [];
        $projects = all_projects($SELF_PROJECT, $PROJ_FILE, $GIT_ROOT, $ghRepos);
        $bUrls = [];
        foreach ($projects as $idx => $pr) {
            $repo = $pr['repo']; $branch = $pr['branch'] ?? 'main';
            $bUrls["t_{$idx}"] = "{$ghApi}/repos/{$repo}/git/trees/{$branch}?recursive=1";
            $bUrls["c_{$idx}"] = "{$ghApi}/repos/{$repo}/commits?sha=" . rawurlencode($branch) . "&per_page=1";
        }
        $bRes = $ghMulti($bUrls); $results = [];
        foreach ($projects as $idx => $pr) {
            $repo = $pr['repo']; $branch = $pr['branch'] ?? 'main';
            $treeRes = $bRes["t_{$idx}"]; $cRes = $bRes["c_{$idx}"];
            if ($tokExp === '' && ($treeRes['expiration'] ?? '') !== '') $tokExp = $treeRes['expiration'];
            $commits = ($cRes['code'] === 200) ? (!empty($cRes['last_page']) ? (int)$cRes['last_page'] : (is_array($cRes['data']) ? count($cRes['data']) : 0)) : 0;
            if (!empty($pr['no_local'])) { $results[] = ['idx' => $idx, 'name' => $pr['name'], 'repo' => $repo, 'branch' => $branch, 'launch_url' => '', 'no_local' => true, 'total' => 0, 'commits' => $commits, 'changed' => 0, 'items' => []]; continue; }
            if (!empty($pr['sync_error'])) { $results[] = ['idx' => $idx, 'name' => $pr['name'], 'repo' => $repo, 'branch' => $branch, 'launch_url' => $pr['launch_url'] ?? '', 'error' => $pr['sync_error'], 'total' => count($pr['files']), 'commits' => $commits, 'changed' => 0, 'items' => []]; continue; }
            if (!empty($pr['sync_error'])) { $results[] = ['idx' => $idx, 'name' => $pr['name'], 'repo' => $repo, 'branch' => $branch, 'launch_url' => $pr['launch_url'] ?? '', 'error' => $pr['sync_error'], 'total' => count($pr['files']), 'commits' => $commits, 'changed' => 0, 'items' => []]; continue; }
            if ($treeRes['code'] !== 200 && $treeRes['code'] !== 409 && $treeRes['code'] !== 404) { $results[] = ['idx' => $idx, 'name' => $pr['name'], 'repo' => $repo, 'branch' => $branch, 'launch_url' => $pr['launch_url'] ?? '', 'error' => 'GitHub HTTP ' . $treeRes['code'], 'total' => count($pr['files']), 'commits' => 0, 'changed' => 0, 'items' => []]; continue; }
            $remoteMap = [];
            foreach (($treeRes['data']['tree'] ?? []) as $node) { if (($node['type'] ?? '') === 'blob') $remoteMap[$node['path']] = $node['sha']; }
            $items = []; $changed = 0; $localSet = [];
            foreach ($pr['files'] as $f) {
                $loc = $f['local']; $rem = $f['remote']; $localSet[$rem] = true; $lSha = git_blob_sha($loc); $rSha = $remoteMap[$rem] ?? null;
                if ($lSha === null) { continue; } elseif ($rSha === null) { $state = 'NEW'; $changed++; } elseif ($lSha !== $rSha) { $state = 'MODIFIED'; $changed++; } else { $state = 'MATCH'; }
                $items[] = ['local' => $loc, 'remote' => $rem, 'state' => $state];
            }
            if (!empty($localSet)) {
                foreach ($remoteMap as $rPath => $rSha) {
                    if (!isset($localSet[$rPath])) { $items[] = ['local' => '', 'remote' => $rPath, 'state' => 'DELETED']; $changed++; }
                }
            }
            $hasCaution = is_file(rtrim($pr['base_dir'] ?? '', '/') . '/README.md') && (bool)preg_match('/^>\s*\[!CAUTION\]/', (string)file_get_contents(rtrim($pr['base_dir'], '/') . '/README.md'));
            $results[] = ['idx' => $idx, 'name' => $pr['name'], 'repo' => $repo, 'branch' => $branch, 'launch_url' => $pr['launch_url'] ?? '', 'launch_port' => $pr['launch_port'] ?? '', 'live_dir' => $pr['live_dir'] ?? '', 'no_local' => false, 'has_caution' => $hasCaution, 'total' => count($pr['files']), 'commits' => $commits, 'changed' => $changed, 'items' => $items];
        }
        echo json_encode(['ok' => true, 'user' => $tokUser, 'expiration' => $tokExp, 'projects' => $results]); exit;
    }

    if ($act === 'progress') {
        $idx = (int)($_GET['idx'] ?? -1);
        $pf = sys_get_temp_dir() . "/gitpusher_prog_{$idx}.json";
        if (is_file($pf)) { echo (string)file_get_contents($pf); }
        else { echo json_encode(['done' => 0, 'total' => 0, 'pct' => 0, 'status' => 'Running Checks...']); }
        exit;
    }

    if ($act === 'push') {
        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');
        $in = json_decode((string)file_get_contents('php://input'), true);
        if (trim((string)($in['confirm'] ?? '')) !== 'PUSHNOW') { echo json_encode(['ok' => false, 'error' => 'Type PUSHNOW to confirm push.']); exit; }
        $idx = (int)($in['idx'] ?? -1);
        $msg = trim((string)($in['message'] ?? 'chore: Sync updated files')) ?: 'chore: Sync updated files';
        $projects = all_projects($SELF_PROJECT, $PROJ_FILE, $GIT_ROOT);
        $reqRepo = trim((string)($in['repo'] ?? ''));
        $p = null;
        if ($reqRepo !== '') {
            foreach ($projects as $cand) { if (strcasecmp((string)($cand['repo'] ?? ''), $reqRepo) === 0) { $p = $cand; break; } }
        }
        if ($p === null && isset($projects[$idx])) $p = $projects[$idx];
        if ($p === null) { echo json_encode(['ok' => false, 'error' => 'Project not found']); exit; }
        $repo = $p['repo']; $branch = $p['branch'] ?? 'main';
        $refRes = gh_request("{$ghApi}/repos/{$repo}/git/ref/heads/" . rawurlencode($branch), $tok);
        if (($refRes['code'] === 404 || $refRes['code'] === 409) && !empty($p['base_dir'])) {
            $initFile = is_file($p['base_dir'] . '/README.md') ? 'README.md' : '.gitignore';
            $initBody = is_file($p['base_dir'] . '/' . $initFile) ? (string)file_get_contents($p['base_dir'] . '/' . $initFile) : "# {$p['name']}
";
            gh_request("{$ghApi}/repos/{$repo}/contents/" . rawurlencode($initFile), $tok, 'PUT', ['message' => 'chore: Initialize repository', 'content' => base64_encode($initBody), 'branch' => $branch]);
            $refRes = gh_request("{$ghApi}/repos/{$repo}/git/ref/heads/" . rawurlencode($branch), $tok);
        }
        if ($refRes['code'] !== 200 || empty($refRes['data']['object']['sha'])) { echo json_encode(['ok' => false, 'error' => 'Failed to fetch branch ref: HTTP ' . $refRes['code']]); exit; }
        $headSha = $refRes['data']['object']['sha'];
        $commitRes = gh_request("{$ghApi}/repos/{$repo}/git/commits/{$headSha}", $tok);
        if ($commitRes['code'] !== 200 || empty($commitRes['data']['tree']['sha'])) { echo json_encode(['ok' => false, 'error' => 'Failed to fetch base commit: HTTP ' . $commitRes['code']]); exit; }
        $baseTreeSha = $commitRes['data']['tree']['sha'];
        $treeRes = gh_request("{$ghApi}/repos/{$repo}/git/trees/{$baseTreeSha}?recursive=1", $tok);
        if ($treeRes['code'] !== 200) { echo json_encode(['ok' => false, 'error' => 'Failed to fetch repo tree: HTTP ' . $treeRes['code']]); exit; }
        $remoteMap = [];
        foreach (($treeRes['data']['tree'] ?? []) as $node) { if (($node['type'] ?? '') === 'blob') $remoteMap[$node['path']] = $node['sha']; }
        $toPush = [];
        foreach ($p['files'] as $f) {
            $loc = $f['local']; $rem = $f['remote'];
            if (!is_file($loc)) { continue; }
            $lSha = git_blob_sha($loc); $rSha = $remoteMap[$rem] ?? null;
            if ($lSha === $rSha) continue;
            if (preg_match('#(^|/)\.git(/|$)#', $rem) || strpos($rem, '..') !== false) continue;
            if ($blk = blocked_filename($rem)) { echo json_encode(['ok' => false, 'error' => "BLOCKED: Sensitive file ({$blk}) can never be pushed!"]); exit; }
            $raw = (string)file_get_contents($loc);
            if ($hit = secret_scan($raw, $rem)) { echo json_encode(['ok' => false, 'error' => "BLOCKED: Secret token ({$hit}) detected in {$rem}!"]); exit; }
            if ($synErr = syntax_check($loc, $rem)) { echo json_encode(['ok' => false, 'error' => "BLOCKED: Syntax error in {$rem}: {$synErr}"]); exit; }
            unset($raw);
            $toPush[] = ['local' => $loc, 'remote' => $rem];
        }
        $localSet = []; foreach ($p['files'] as $f) { $localSet[$f['remote']] = true; }
        $toDel = [];
        if (!empty($localSet)) {
            foreach ($remoteMap as $rPath => $rSha) {
                if (!isset($localSet[$rPath])) $toDel[] = ['remote' => $rPath, 'sha' => $rSha];
            }
        }
        if (empty($toPush) && empty($toDel)) { echo json_encode(['ok' => true, 'pushed' => 0, 'details' => ['All tracked files already match GitHub!']]); exit; }
        $progFile = sys_get_temp_dir() . "/gitpusher_prog_{$idx}.json";
        $totItems = count($toPush) + count($toDel);
        $doneItems = 0;
        @file_put_contents($progFile, json_encode(['done' => 0, 'total' => $totItems, 'pct' => 0, 'status' => 'Uploading blobs...']));
        $details = [];
        $pushChunks = !empty($toPush) ? array_chunk($toPush, 250) : [[]];
        $numBatches = count($pushChunks);
        foreach ($pushChunks as $bIdx => $batchFiles) {
            $treeEntries = [];
            foreach (array_chunk($batchFiles, 3) as $chunk) {
                $pending = $chunk;
                for ($attempt = 0; $attempt < 8 && !empty($pending); $attempt++) {
                    $mh = curl_multi_init(); $chs = [];
                    foreach ($pending as $k => $item) {
                        $b64 = base64_encode((string)file_get_contents($item['local']));
                        $ch = curl_init("{$ghApi}/repos/{$repo}/git/blobs");
                        curl_setopt_array($ch, [
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_HEADER => true,
                            CURLOPT_POST => true,
                            CURLOPT_POSTFIELDS => json_encode(['content' => $b64, 'encoding' => 'base64']),
                            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$tok}", "Accept: application/vnd.github+json", "User-Agent: Git-Pusher", "X-GitHub-Api-Version: 2022-11-28", "Content-Type: application/json"],
                            CURLOPT_TIMEOUT => 60
                        ]);
                        unset($b64);
                        curl_multi_add_handle($mh, $ch);
                        $chs[$k] = $ch;
                    }
                    $running = null;
                    do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.2); } while ($running > 0);
                    $nextPending = []; $waitSec = 0;
                    foreach ($chs as $k => $ch) {
                        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        $hSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
                        $rawResp = (string)curl_multi_getcontent($ch);
                        $hdrs = substr($rawResp, 0, $hSize);
                        $body = json_decode(substr($rawResp, $hSize), true);
                        curl_multi_remove_handle($mh, $ch);
                        curl_close($ch);
                        if ($code === 201 && !empty($body['sha'])) {
                            $treeEntries[] = ['path' => $pending[$k]['remote'], 'mode' => '100644', 'type' => 'blob', 'sha' => $body['sha']];
                            $details[] = $pending[$k]['remote'] . ' -> ' . substr((string)$body['sha'], 0, 7);
                            $doneItems++;
                        } elseif ($code === 403 || $code === 429 || $code >= 500) {
                            $nextPending[] = $pending[$k];
                            if (preg_match('/^Retry-After:\s*(\d+)/mi', $hdrs, $rm)) $waitSec = max($waitSec, (int)$rm[1] + 2);
                            else $waitSec = max($waitSec, min(180, 65 * ($attempt + 1)));
                        } else {
                            curl_multi_close($mh);
                            @unlink($progFile);
                            echo json_encode(['ok' => false, 'error' => "Failed creating blob for {$pending[$k]['remote']}: HTTP {$code}"]); exit;
                        }
                    }
                    curl_multi_close($mh);
                    $pending = $nextPending;
                    if (!empty($pending) && $waitSec > 0) {
                        $pct = $totItems > 0 ? min(98, (int)floor(($doneItems / $totItems) * 98)) : 0;
                        @file_put_contents($progFile, json_encode(['done' => $doneItems, 'total' => $totItems, 'pct' => $pct, 'status' => "Rate-limit pause ({$waitSec}s)..." ]));
                        sleep($waitSec);
                    }
                }
                if (!empty($pending)) {
                    @unlink($progFile);
                    echo json_encode(['ok' => false, 'error' => "Rate-limited creating blob for {$pending[0]['remote']} after retries"]); exit;
                }
                $pct = $totItems > 0 ? min(98, (int)floor(($doneItems / $totItems) * 98)) : 98;
                @file_put_contents($progFile, json_encode(['done' => $doneItems, 'total' => $totItems, 'pct' => $pct, 'status' => 'Uploading...']));
                if (count($toPush) > 20) usleep(450000);
            }
            if ($bIdx === $numBatches - 1) {
                foreach ($toDel as $dItem) {
                    $treeEntries[] = ['path' => $dItem['remote'], 'mode' => '100644', 'type' => 'blob', 'sha' => null];
                    $details[] = 'DELETED ' . $dItem['remote'];
                }
            }
            if (empty($treeEntries)) continue;
            $bLabel = $numBatches > 1 ? "{$msg} (batch " . ($bIdx + 1) . "/{$numBatches})" : $msg;
            @file_put_contents($progFile, json_encode(['done' => $doneItems, 'total' => $totItems, 'pct' => min(99, max(1, (int)floor(($doneItems / max(1, $totItems)) * 99))), 'status' => "Saving checkpoint " . ($bIdx + 1) . "/{$numBatches}..." ]));
            $newTree = gh_request("{$ghApi}/repos/{$repo}/git/trees", $tok, 'POST', ['base_tree' => $baseTreeSha, 'tree' => $treeEntries]);
            if ($newTree['code'] !== 201 || empty($newTree['data']['sha'])) { @unlink($progFile); echo json_encode(['ok' => false, 'error' => "Failed creating Git tree: HTTP {$newTree['code']} - " . ($newTree['data']['message'] ?? '') . ""]); exit; }
            $newCommit = gh_request("{$ghApi}/repos/{$repo}/git/commits", $tok, 'POST', ['message' => $bLabel, 'tree' => $newTree['data']['sha'], 'parents' => [$headSha]]);
            if ($newCommit['code'] !== 201 || empty($newCommit['data']['sha'])) { @unlink($progFile); echo json_encode(['ok' => false, 'error' => "Failed creating Git commit: HTTP {$newCommit['code']}"]); exit; }
            $headSha = $newCommit['data']['sha'];
            $baseTreeSha = $newTree['data']['sha'];
            $updRef = gh_request("{$ghApi}/repos/{$repo}/git/refs/heads/" . rawurlencode($branch), $tok, 'PATCH', ['sha' => $headSha, 'force' => false]);
            if ($updRef['code'] !== 200) { @unlink($progFile); echo json_encode(['ok' => false, 'error' => "Failed updating branch ref: HTTP {$updRef['code']}"]); exit; }
        }
        @unlink($progFile);
        echo json_encode(['ok' => true, 'pushed' => count($toPush) + count($toDel), 'details' => $details]); exit;
    }

    if ($act === 'import_repo') {
        $in = json_decode((string)file_get_contents('php://input'), true);
        $repo = trim((string)($in['repo'] ?? '')); $branch = trim((string)($in['branch'] ?? 'main')) ?: 'main';
        $launchUrl = trim((string)($in['launch_url'] ?? '')); $baseDir = rtrim(trim((string)($in['base_dir'] ?? '')), '/');
        if ($repo === '' || $baseDir === '') { echo json_encode(['ok' => false, 'error' => 'Select a GitHub repository and enter its local folder path']); exit; }
        $files = discover_git_dir_files($baseDir);
        if (empty($files)) { echo json_encode(['ok' => false, 'error' => 'No tracked files found in ' . $baseDir]); exit; }
        $saved = is_file($PROJ_FILE) ? (json_decode((string)file_get_contents($PROJ_FILE), true) ?: []) : [];
        $saved[] = ['name' => explode('/', $repo)[1] ?? $repo, 'repo' => $repo, 'branch' => $branch, 'launch_url' => $launchUrl, 'base_dir' => $baseDir, 'files' => $files];
        file_put_contents($PROJ_FILE, json_encode($saved, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        echo json_encode(['ok' => true, 'count' => count($files)]); exit;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>GitHub Project Pusher</title>
<style>
  :root { --bg:#0b0f17; --card:#111827; --border:#1f2937; --text:#e2e8f0; --muted:#94a3b8; --accent:#38bdf8; --green:#22c55e; --amber:#f59e0b; --red:#ef4444; }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--bg); color:var(--text); font-family:system-ui,-apple-system,sans-serif; padding:24px; }
  .wrap { width:fit-content; min-width:1180px; max-width:1760px; margin:0 auto; }
  .header { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:14px; background:var(--card); border:1px solid var(--border); border-radius:10px; padding:16px 20px; margin-bottom:20px; }
  .title h1 { margin:0; font-size:1.25rem; color:#f8fafc; }
  .title small { color:var(--muted); font-size:0.82rem; }
  .token-box { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
  input[type=password], input[type=text], select { background:#0b0f17; border:1px solid #334155; color:var(--text); border-radius:6px; padding:7px 11px; font-size:0.85rem; }
  button, a.btn { white-space:nowrap; background:#1e293b; color:#f8fafc; border:1px solid #334155; border-radius:6px; padding:0 13px; height:34px; line-height:1; font-family:inherit; font-size:0.84rem; font-weight:600; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; vertical-align:middle; }
  button:hover:not(:disabled), a.btn:hover { border-color:var(--accent); }
  button:disabled { opacity:0.55; cursor:not-allowed; }
  button.primary { background:#0284c7; border-color:#0284c7; color:#fff; }
  button.push-btn, a.btn.push-btn { background:#16a34a; border-color:#16a34a; color:#fff; text-decoration:none; display:inline-flex; align-items:center; }
  a.btn.push-btn:hover { background:#15803d; border-color:#15803d; color:#fff; }
  button.push-btn:disabled { background:#1e293b; border-color:#334155; color:#64748b; opacity:1; }
  .badge { white-space:nowrap; display:inline-block; padding:3px 9px; border-radius:999px; font-size:0.75rem; font-weight:600; }
  .b-blue { background:rgba(59,130,246,.14); color:#60a5fa; border:1px solid rgba(59,130,246,.35); }
  .b-green { background:rgba(34,197,94,.15); color:#4ade80; border:1px solid rgba(34,197,94,.35); }
  .b-amber { background:rgba(245,158,11,.15); color:#fbbf24; border:1px solid rgba(245,158,11,.35); }
  .b-blue { background:rgba(59,130,246,.15); color:#60a5fa; border:1px solid rgba(59,130,246,.35); }
  .b-red { background:rgba(239,68,68,.15); color:#f87171; border:1px solid rgba(239,68,68,.35); }
  .card { background:var(--card); border:1px solid var(--border); border-radius:10px; overflow:hidden; margin-bottom:14px; }
  table { width:100%; border-collapse:collapse; }
  th, td { padding:13px 16px; text-align:left; border-bottom:1px solid var(--border); font-size:0.88rem; }
  th { background:#0f172a; color:var(--muted); font-size:0.78rem; text-transform:uppercase; letter-spacing:.04em; }
  tr:last-child td { border-bottom:none; }
  .actions { display:flex; gap:8px; justify-content:flex-end; }
  .banner { padding:11px 16px; border-radius:8px; margin-bottom:14px; font-size:0.86rem; line-height:1.45; max-height:142px; overflow-y:auto; word-break:break-word; display:none; }
  .modal-bg { display:none; position:fixed; inset:0; background:rgba(0,0,0,.72); align-items:center; justify-content:center; padding:20px; z-index:50; }
  .modal { background:var(--card); border:1px solid #334155; border-radius:10px; max-width:640px; width:100%; padding:20px; }
  .file-list { max-height:260px; overflow-y:auto; background:#0b0f17; border:1px solid var(--border); border-radius:6px; padding:10px; margin-bottom:14px; font-family:monospace; font-size:0.8rem; }
  .file-row { display:flex; justify-content:space-between; padding:4px 0; border-bottom:1px solid #1e293b; }
  .file-row:last-child { border-bottom:none; }
  .alpha-bar { display:flex; flex-wrap:wrap; justify-content:center; gap:4px; padding:10px 16px; background:#0f172a; border-bottom:1px solid var(--border); }
  .alpha-bar button { padding:4px 8px; font-size:0.76rem; min-width:28px; justify-content:center; }
  .alpha-bar button.active { background:#0284c7; border-color:#0284c7; color:#fff; }
  .pager { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:10px; padding:11px 16px; background:#0f172a; border-top:1px solid var(--border); font-size:0.83rem; color:var(--muted); }
  .pager-btns { display:flex; gap:6px; align-items:center; }
  tr.dim-row td:nth-child(-n+4) { opacity: 0.52; }
  .donate-footer { display:flex; align-items:center; justify-content:center; gap:14px; margin-top:22px; padding:14px 18px; background:var(--card); border:1px solid var(--border); border-radius:10px; font-size:0.82rem; color:var(--muted); }
  .donate-addr { font-family:monospace; font-size:0.82rem; color:#e2e8f0; word-break:break-all; }
  body { padding: 14px 18px; }
  .header { display: flex !important; align-items: center !important; justify-content: space-between !important; flex-wrap: nowrap !important; gap: 10px !important; margin-bottom: 12px !important; padding: 10px 16px; }
  .title { flex: 0 1 auto; min-width: 0; }
  .token-box { display: flex !important; align-items: center !important; justify-content: flex-end !important; flex-wrap: nowrap !important; flex: 1 1 auto !important; min-width: 0 !important; gap: 6px !important; }
  .token-box input, .token-box button, .token-box a.btn { height: 28px !important; line-height: 28px !important; padding: 0 9px !important; font-size: 0.78rem !important; box-sizing: border-box !important; }
  #patInput { flex: 1 1 110px !important; min-width: 90px !important; max-width: 215px !important; width: auto !important; }
  #selfBar { margin-bottom: 14px; padding: 9px 16px; }
  #alphaBar { padding: 8px 12px; gap: 6px; }
  th { padding: 8px 12px; }
  td { padding: 6px 12px; }
  td:first-child, td:nth-child(2) { white-space: nowrap; }
  td:first-child a { color: inherit; text-decoration: none; }
  td:first-child a:hover { color: #60a5fa; text-decoration: underline; }
  td .actions button, td .actions a.btn, #selfActions button { height: 28px; padding: 0 10px; font-size: 0.78rem; }
  .pager { padding: 8px 14px; }
  .donate-footer { margin-top: 12px !important; padding: 9px 14px !important; }
  .donate-footer svg { width: 52px; height: 52px; }
#selfBar[style*="display:none"] { display: none !important; }
  .header { flex-direction: column !important; align-items: stretch !important; gap: 0 !important; padding: 10px 16px !important; margin-bottom: 14px !important; }
  .header-top { display: flex; align-items: center; justify-content: space-between; flex-wrap: nowrap; gap: 10px; width: 100%; }
  #selfBar { display: flex; align-items: center; justify-content: space-between; gap: 10px; width: 100%; margin: 9px 0 0 0 !important; padding: 9px 0 0 0 !important; border-top: 1px solid var(--border); }
  .card { margin-bottom: 14px !important; }
  .donate-footer { width: 100% !important; margin: 0 !important; padding: 9px 14px !important; }
</style>
</head>
<body>
<div class="wrap">
  <div class="header">
    <div class="header-top">
      <div class="title"><div style="display:flex;align-items:center;gap:8px;white-space:nowrap;"><h1>GitHub Project Pusher</h1><span id="verBadge" class="badge b-blue" style="font-size:0.78rem;padding:3px 9px;">v<?= htmlspecialchars(APP_VERSION) ?></span><span id="updMeta" style="font-size:0.76rem;color:#94a3b8;"></span></div><small id="tokMeta">Checking GitHub PAT status...</small></div>
      <div class="token-box">
        <input type="password" id="patInput" onkeydown="if(event.key==='Enter'){event.preventDefault();saveToken();}" placeholder="Paste GitHub PAT (hidden)">
        <button onclick="saveToken()">Save PAT</button>
        <a class="btn" id="myReposBtn" href="#" target="_blank" rel="noopener noreferrer" style="display:none;">My Repos</a>
        <a class="btn" id="renewPatBtn" href="https://github.com/settings/tokens/new" target="_blank" rel="noopener noreferrer">Get / Renew PAT</a>
        <button id="termToggleBtn" onclick="toggleTermCard()" style="display:none;">Terminal</button>
        <button class="primary" id="refreshBtn" onclick="scanProjects(true)">Refresh Scan</button>
        <?php if ($ENABLE_LINKER): ?><button onclick="openAddModal()">+ Link GitHub Repo</button><?php endif; ?>
      </div>
    </div>
    <div id="selfBar" style="display:none;">
      <div style="font-size:.86rem;"><strong style="color:#38bdf8;">Self-Sync:</strong> <span id="selfMeta">Checking Git-Pusher...</span></div>
      <div class="actions" id="selfActions"></div>
    </div>
  </div>
  <div id="banner" class="banner"></div>
  <div class="card" id="termCard" style="display:none;padding:12px 16px;margin-bottom:14px;">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px;">
      <div style="display:flex;align-items:center;gap:8px;font-size:.86rem;">
        <strong style="color:#38bdf8;">Host Terminal</strong>
        
        <span class="badge b-green" id="termStatusBadge">Live PTY</span>
      </div>
      <div style="display:flex;align-items:center;gap:6px;">
          <a class="btn" href="/" target="GitPusherHostTerm" onclick="return popOutTerm(event)" title="Shift+Click for a full tabbed browser window, or Click for a standalone terminal window">Pop Out</a>
          <button onclick="toggleTermCard()">Hide</button>
      </div>
    </div>
    <div id="termScreen" style="background:#070b12;border:1px solid #1f2937;border-radius:8px;padding:6px;height:340px;min-height:200px;max-height:75vh;resize:vertical;overflow:hidden;">
      <iframe id="termFrame" src="about:blank" style="width:100%;height:100%;border:none;background:#070b12;display:block;"></iframe>
    </div>
  </div>
  <div class="card">
    <div class="alpha-bar" id="alphaBar"></div>
    <table>
      <thead><tr><th>Project Name</th><th>Repository</th><th>Files</th><th>Commits</th><th>Sync Status</th><th style="text-align:right">Actions</th></tr></thead>
      <tbody id="projBody"><tr><td colspan="6" style="color:#94a3b8;text-align:center;padding:24px;">Scanning projects against GitHub...</td></tr></tbody>
    </table>
    <div class="pager" id="pagerBar">
      <span id="pagerInfo">Showing 0 projects</span>
      <div class="pager-btns">
        <button id="pgFirst" onclick="setPage(1)">First</button>
        <button id="pgPrev" onclick="setPage(curPage - 1)">Prev</button>
        <span id="pgLabel" style="padding:0 6px;color:#e2e8f0;font-weight:600;">Page 1 / 1</span>
        <button id="pgNext" onclick="setPage(curPage + 1)">Next</button>
        <button id="pgLast" onclick="setPage(totalPages)">Last</button>
      </div>
    </div>
  </div>
  <div class="donate-footer" style="width:100%;">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 33 33" width="64" height="64" shape-rendering="crispEdges" style="background:#fff;border-radius:6px;padding:2px;flex-shrink:0;"><g fill="#0f172a"><rect x="2" y="2" width="1" height="1"/><rect x="3" y="2" width="1" height="1"/><rect x="4" y="2" width="1" height="1"/><rect x="5" y="2" width="1" height="1"/><rect x="6" y="2" width="1" height="1"/><rect x="7" y="2" width="1" height="1"/><rect x="8" y="2" width="1" height="1"/><rect x="11" y="2" width="1" height="1"/><rect x="14" y="2" width="1" height="1"/><rect x="16" y="2" width="1" height="1"/><rect x="21" y="2" width="1" height="1"/><rect x="22" y="2" width="1" height="1"/><rect x="24" y="2" width="1" height="1"/><rect x="25" y="2" width="1" height="1"/><rect x="26" y="2" width="1" height="1"/><rect x="27" y="2" width="1" height="1"/><rect x="28" y="2" width="1" height="1"/><rect x="29" y="2" width="1" height="1"/><rect x="30" y="2" width="1" height="1"/><rect x="2" y="3" width="1" height="1"/><rect x="8" y="3" width="1" height="1"/><rect x="12" y="3" width="1" height="1"/><rect x="13" y="3" width="1" height="1"/><rect x="14" y="3" width="1" height="1"/><rect x="16" y="3" width="1" height="1"/><rect x="17" y="3" width="1" height="1"/><rect x="18" y="3" width="1" height="1"/><rect x="20" y="3" width="1" height="1"/><rect x="21" y="3" width="1" height="1"/><rect x="22" y="3" width="1" height="1"/><rect x="24" y="3" width="1" height="1"/><rect x="30" y="3" width="1" height="1"/><rect x="2" y="4" width="1" height="1"/><rect x="4" y="4" width="1" height="1"/><rect x="5" y="4" width="1" height="1"/><rect x="6" y="4" width="1" height="1"/><rect x="8" y="4" width="1" height="1"/><rect x="10" y="4" width="1" height="1"/><rect x="11" y="4" width="1" height="1"/><rect x="12" y="4" width="1" height="1"/><rect x="14" y="4" width="1" height="1"/><rect x="16" y="4" width="1" height="1"/><rect x="21" y="4" width="1" height="1"/><rect x="22" y="4" width="1" height="1"/><rect x="24" y="4" width="1" height="1"/><rect x="26" y="4" width="1" height="1"/><rect x="27" y="4" width="1" height="1"/><rect x="28" y="4" width="1" height="1"/><rect x="30" y="4" width="1" height="1"/><rect x="2" y="5" width="1" height="1"/><rect x="4" y="5" width="1" height="1"/><rect x="5" y="5" width="1" height="1"/><rect x="6" y="5" width="1" height="1"/><rect x="8" y="5" width="1" height="1"/><rect x="11" y="5" width="1" height="1"/><rect x="12" y="5" width="1" height="1"/><rect x="13" y="5" width="1" height="1"/><rect x="16" y="5" width="1" height="1"/><rect x="17" y="5" width="1" height="1"/><rect x="19" y="5" width="1" height="1"/><rect x="20" y="5" width="1" height="1"/><rect x="21" y="5" width="1" height="1"/><rect x="24" y="5" width="1" height="1"/><rect x="26" y="5" width="1" height="1"/><rect x="27" y="5" width="1" height="1"/><rect x="28" y="5" width="1" height="1"/><rect x="30" y="5" width="1" height="1"/><rect x="2" y="6" width="1" height="1"/><rect x="4" y="6" width="1" height="1"/><rect x="5" y="6" width="1" height="1"/><rect x="6" y="6" width="1" height="1"/><rect x="8" y="6" width="1" height="1"/><rect x="12" y="6" width="1" height="1"/><rect x="16" y="6" width="1" height="1"/><rect x="17" y="6" width="1" height="1"/><rect x="20" y="6" width="1" height="1"/><rect x="21" y="6" width="1" height="1"/><rect x="24" y="6" width="1" height="1"/><rect x="26" y="6" width="1" height="1"/><rect x="27" y="6" width="1" height="1"/><rect x="28" y="6" width="1" height="1"/><rect x="30" y="6" width="1" height="1"/><rect x="2" y="7" width="1" height="1"/><rect x="8" y="7" width="1" height="1"/><rect x="11" y="7" width="1" height="1"/><rect x="16" y="7" width="1" height="1"/><rect x="17" y="7" width="1" height="1"/><rect x="18" y="7" width="1" height="1"/><rect x="19" y="7" width="1" height="1"/><rect x="20" y="7" width="1" height="1"/><rect x="21" y="7" width="1" height="1"/><rect x="24" y="7" width="1" height="1"/><rect x="30" y="7" width="1" height="1"/><rect x="2" y="8" width="1" height="1"/><rect x="3" y="8" width="1" height="1"/><rect x="4" y="8" width="1" height="1"/><rect x="5" y="8" width="1" height="1"/><rect x="6" y="8" width="1" height="1"/><rect x="7" y="8" width="1" height="1"/><rect x="8" y="8" width="1" height="1"/><rect x="10" y="8" width="1" height="1"/><rect x="12" y="8" width="1" height="1"/><rect x="14" y="8" width="1" height="1"/><rect x="16" y="8" width="1" height="1"/><rect x="18" y="8" width="1" height="1"/><rect x="20" y="8" width="1" height="1"/><rect x="22" y="8" width="1" height="1"/><rect x="24" y="8" width="1" height="1"/><rect x="25" y="8" width="1" height="1"/><rect x="26" y="8" width="1" height="1"/><rect x="27" y="8" width="1" height="1"/><rect x="28" y="8" width="1" height="1"/><rect x="29" y="8" width="1" height="1"/><rect x="30" y="8" width="1" height="1"/><rect x="10" y="9" width="1" height="1"/><rect x="11" y="9" width="1" height="1"/><rect x="12" y="9" width="1" height="1"/><rect x="14" y="9" width="1" height="1"/><rect x="15" y="9" width="1" height="1"/><rect x="17" y="9" width="1" height="1"/><rect x="19" y="9" width="1" height="1"/><rect x="2" y="10" width="1" height="1"/><rect x="3" y="10" width="1" height="1"/><rect x="4" y="10" width="1" height="1"/><rect x="6" y="10" width="1" height="1"/><rect x="7" y="10" width="1" height="1"/><rect x="8" y="10" width="1" height="1"/><rect x="9" y="10" width="1" height="1"/><rect x="10" y="10" width="1" height="1"/><rect x="12" y="10" width="1" height="1"/><rect x="13" y="10" width="1" height="1"/><rect x="15" y="10" width="1" height="1"/><rect x="16" y="10" width="1" height="1"/><rect x="19" y="10" width="1" height="1"/><rect x="20" y="10" width="1" height="1"/><rect x="22" y="10" width="1" height="1"/><rect x="23" y="10" width="1" height="1"/><rect x="24" y="10" width="1" height="1"/><rect x="28" y="10" width="1" height="1"/><rect x="3" y="11" width="1" height="1"/><rect x="4" y="11" width="1" height="1"/><rect x="6" y="11" width="1" height="1"/><rect x="9" y="11" width="1" height="1"/><rect x="12" y="11" width="1" height="1"/><rect x="13" y="11" width="1" height="1"/><rect x="15" y="11" width="1" height="1"/><rect x="16" y="11" width="1" height="1"/><rect x="19" y="11" width="1" height="1"/><rect x="20" y="11" width="1" height="1"/><rect x="21" y="11" width="1" height="1"/><rect x="22" y="11" width="1" height="1"/><rect x="24" y="11" width="1" height="1"/><rect x="25" y="11" width="1" height="1"/><rect x="27" y="11" width="1" height="1"/><rect x="30" y="11" width="1" height="1"/><rect x="2" y="12" width="1" height="1"/><rect x="3" y="12" width="1" height="1"/><rect x="5" y="12" width="1" height="1"/><rect x="7" y="12" width="1" height="1"/><rect x="8" y="12" width="1" height="1"/><rect x="11" y="12" width="1" height="1"/><rect x="15" y="12" width="1" height="1"/><rect x="16" y="12" width="1" height="1"/><rect x="25" y="12" width="1" height="1"/><rect x="26" y="12" width="1" height="1"/><rect x="28" y="12" width="1" height="1"/><rect x="30" y="12" width="1" height="1"/><rect x="3" y="13" width="1" height="1"/><rect x="13" y="13" width="1" height="1"/><rect x="15" y="13" width="1" height="1"/><rect x="16" y="13" width="1" height="1"/><rect x="19" y="13" width="1" height="1"/><rect x="23" y="13" width="1" height="1"/><rect x="25" y="13" width="1" height="1"/><rect x="27" y="13" width="1" height="1"/><rect x="29" y="13" width="1" height="1"/><rect x="30" y="13" width="1" height="1"/><rect x="2" y="14" width="1" height="1"/><rect x="3" y="14" width="1" height="1"/><rect x="5" y="14" width="1" height="1"/><rect x="8" y="14" width="1" height="1"/><rect x="9" y="14" width="1" height="1"/><rect x="10" y="14" width="1" height="1"/><rect x="14" y="14" width="1" height="1"/><rect x="15" y="14" width="1" height="1"/><rect x="16" y="14" width="1" height="1"/><rect x="18" y="14" width="1" height="1"/><rect x="24" y="14" width="1" height="1"/><rect x="26" y="14" width="1" height="1"/><rect x="27" y="14" width="1" height="1"/><rect x="29" y="14" width="1" height="1"/><rect x="30" y="14" width="1" height="1"/><rect x="5" y="15" width="1" height="1"/><rect x="6" y="15" width="1" height="1"/><rect x="11" y="15" width="1" height="1"/><rect x="13" y="15" width="1" height="1"/><rect x="14" y="15" width="1" height="1"/><rect x="15" y="15" width="1" height="1"/><rect x="16" y="15" width="1" height="1"/><rect x="18" y="15" width="1" height="1"/><rect x="19" y="15" width="1" height="1"/><rect x="24" y="15" width="1" height="1"/><rect x="27" y="15" width="1" height="1"/><rect x="30" y="15" width="1" height="1"/><rect x="2" y="16" width="1" height="1"/><rect x="4" y="16" width="1" height="1"/><rect x="5" y="16" width="1" height="1"/><rect x="7" y="16" width="1" height="1"/><rect x="8" y="16" width="1" height="1"/><rect x="9" y="16" width="1" height="1"/><rect x="11" y="16" width="1" height="1"/><rect x="12" y="16" width="1" height="1"/><rect x="13" y="16" width="1" height="1"/><rect x="14" y="16" width="1" height="1"/><rect x="15" y="16" width="1" height="1"/><rect x="16" y="16" width="1" height="1"/><rect x="19" y="16" width="1" height="1"/><rect x="20" y="16" width="1" height="1"/><rect x="24" y="16" width="1" height="1"/><rect x="28" y="16" width="1" height="1"/><rect x="30" y="16" width="1" height="1"/><rect x="6" y="17" width="1" height="1"/><rect x="9" y="17" width="1" height="1"/><rect x="10" y="17" width="1" height="1"/><rect x="11" y="17" width="1" height="1"/><rect x="14" y="17" width="1" height="1"/><rect x="15" y="17" width="1" height="1"/><rect x="16" y="17" width="1" height="1"/><rect x="18" y="17" width="1" height="1"/><rect x="19" y="17" width="1" height="1"/><rect x="20" y="17" width="1" height="1"/><rect x="21" y="17" width="1" height="1"/><rect x="24" y="17" width="1" height="1"/><rect x="27" y="17" width="1" height="1"/><rect x="29" y="17" width="1" height="1"/><rect x="2" y="18" width="1" height="1"/><rect x="3" y="18" width="1" height="1"/><rect x="4" y="18" width="1" height="1"/><rect x="6" y="18" width="1" height="1"/><rect x="7" y="18" width="1" height="1"/><rect x="8" y="18" width="1" height="1"/><rect x="11" y="18" width="1" height="1"/><rect x="13" y="18" width="1" height="1"/><rect x="15" y="18" width="1" height="1"/><rect x="16" y="18" width="1" height="1"/><rect x="19" y="18" width="1" height="1"/><rect x="20" y="18" width="1" height="1"/><rect x="23" y="18" width="1" height="1"/><rect x="24" y="18" width="1" height="1"/><rect x="26" y="18" width="1" height="1"/><rect x="27" y="18" width="1" height="1"/><rect x="3" y="19" width="1" height="1"/><rect x="5" y="19" width="1" height="1"/><rect x="6" y="19" width="1" height="1"/><rect x="9" y="19" width="1" height="1"/><rect x="13" y="19" width="1" height="1"/><rect x="15" y="19" width="1" height="1"/><rect x="16" y="19" width="1" height="1"/><rect x="19" y="19" width="1" height="1"/><rect x="20" y="19" width="1" height="1"/><rect x="23" y="19" width="1" height="1"/><rect x="24" y="19" width="1" height="1"/><rect x="30" y="19" width="1" height="1"/><rect x="2" y="20" width="1" height="1"/><rect x="4" y="20" width="1" height="1"/><rect x="5" y="20" width="1" height="1"/><rect x="7" y="20" width="1" height="1"/><rect x="8" y="20" width="1" height="1"/><rect x="10" y="20" width="1" height="1"/><rect x="11" y="20" width="1" height="1"/><rect x="12" y="20" width="1" height="1"/><rect x="15" y="20" width="1" height="1"/><rect x="20" y="20" width="1" height="1"/><rect x="24" y="20" width="1" height="1"/><rect x="25" y="20" width="1" height="1"/><rect x="26" y="20" width="1" height="1"/><rect x="27" y="20" width="1" height="1"/><rect x="28" y="20" width="1" height="1"/><rect x="29" y="20" width="1" height="1"/><rect x="30" y="20" width="1" height="1"/><rect x="3" y="21" width="1" height="1"/><rect x="10" y="21" width="1" height="1"/><rect x="11" y="21" width="1" height="1"/><rect x="12" y="21" width="1" height="1"/><rect x="13" y="21" width="1" height="1"/><rect x="15" y="21" width="1" height="1"/><rect x="17" y="21" width="1" height="1"/><rect x="19" y="21" width="1" height="1"/><rect x="20" y="21" width="1" height="1"/><rect x="21" y="21" width="1" height="1"/><rect x="29" y="21" width="1" height="1"/><rect x="2" y="22" width="1" height="1"/><rect x="4" y="22" width="1" height="1"/><rect x="5" y="22" width="1" height="1"/><rect x="8" y="22" width="1" height="1"/><rect x="12" y="22" width="1" height="1"/><rect x="14" y="22" width="1" height="1"/><rect x="15" y="22" width="1" height="1"/><rect x="16" y="22" width="1" height="1"/><rect x="21" y="22" width="1" height="1"/><rect x="22" y="22" width="1" height="1"/><rect x="23" y="22" width="1" height="1"/><rect x="24" y="22" width="1" height="1"/><rect x="25" y="22" width="1" height="1"/><rect x="26" y="22" width="1" height="1"/><rect x="30" y="22" width="1" height="1"/><rect x="13" y="23" width="1" height="1"/><rect x="14" y="23" width="1" height="1"/><rect x="15" y="23" width="1" height="1"/><rect x="16" y="23" width="1" height="1"/><rect x="19" y="23" width="1" height="1"/><rect x="22" y="23" width="1" height="1"/><rect x="26" y="23" width="1" height="1"/><rect x="27" y="23" width="1" height="1"/><rect x="30" y="23" width="1" height="1"/><rect x="2" y="24" width="1" height="1"/><rect x="3" y="24" width="1" height="1"/><rect x="4" y="24" width="1" height="1"/><rect x="5" y="24" width="1" height="1"/><rect x="6" y="24" width="1" height="1"/><rect x="7" y="24" width="1" height="1"/><rect x="8" y="24" width="1" height="1"/><rect x="10" y="24" width="1" height="1"/><rect x="13" y="24" width="1" height="1"/><rect x="14" y="24" width="1" height="1"/><rect x="16" y="24" width="1" height="1"/><rect x="18" y="24" width="1" height="1"/><rect x="19" y="24" width="1" height="1"/><rect x="20" y="24" width="1" height="1"/><rect x="21" y="24" width="1" height="1"/><rect x="22" y="24" width="1" height="1"/><rect x="24" y="24" width="1" height="1"/><rect x="26" y="24" width="1" height="1"/><rect x="30" y="24" width="1" height="1"/><rect x="2" y="25" width="1" height="1"/><rect x="8" y="25" width="1" height="1"/><rect x="10" y="25" width="1" height="1"/><rect x="14" y="25" width="1" height="1"/><rect x="15" y="25" width="1" height="1"/><rect x="18" y="25" width="1" height="1"/><rect x="19" y="25" width="1" height="1"/><rect x="20" y="25" width="1" height="1"/><rect x="21" y="25" width="1" height="1"/><rect x="22" y="25" width="1" height="1"/><rect x="26" y="25" width="1" height="1"/><rect x="27" y="25" width="1" height="1"/><rect x="29" y="25" width="1" height="1"/><rect x="30" y="25" width="1" height="1"/><rect x="2" y="26" width="1" height="1"/><rect x="4" y="26" width="1" height="1"/><rect x="5" y="26" width="1" height="1"/><rect x="6" y="26" width="1" height="1"/><rect x="8" y="26" width="1" height="1"/><rect x="10" y="26" width="1" height="1"/><rect x="11" y="26" width="1" height="1"/><rect x="13" y="26" width="1" height="1"/><rect x="16" y="26" width="1" height="1"/><rect x="19" y="26" width="1" height="1"/><rect x="22" y="26" width="1" height="1"/><rect x="23" y="26" width="1" height="1"/><rect x="24" y="26" width="1" height="1"/><rect x="25" y="26" width="1" height="1"/><rect x="26" y="26" width="1" height="1"/><rect x="27" y="26" width="1" height="1"/><rect x="2" y="27" width="1" height="1"/><rect x="4" y="27" width="1" height="1"/><rect x="5" y="27" width="1" height="1"/><rect x="6" y="27" width="1" height="1"/><rect x="8" y="27" width="1" height="1"/><rect x="13" y="27" width="1" height="1"/><rect x="19" y="27" width="1" height="1"/><rect x="21" y="27" width="1" height="1"/><rect x="22" y="27" width="1" height="1"/><rect x="23" y="27" width="1" height="1"/><rect x="25" y="27" width="1" height="1"/><rect x="26" y="27" width="1" height="1"/><rect x="29" y="27" width="1" height="1"/><rect x="30" y="27" width="1" height="1"/><rect x="2" y="28" width="1" height="1"/><rect x="4" y="28" width="1" height="1"/><rect x="5" y="28" width="1" height="1"/><rect x="6" y="28" width="1" height="1"/><rect x="8" y="28" width="1" height="1"/><rect x="10" y="28" width="1" height="1"/><rect x="12" y="28" width="1" height="1"/><rect x="15" y="28" width="1" height="1"/><rect x="18" y="28" width="1" height="1"/><rect x="19" y="28" width="1" height="1"/><rect x="20" y="28" width="1" height="1"/><rect x="21" y="28" width="1" height="1"/><rect x="22" y="28" width="1" height="1"/><rect x="23" y="28" width="1" height="1"/><rect x="25" y="28" width="1" height="1"/><rect x="26" y="28" width="1" height="1"/><rect x="30" y="28" width="1" height="1"/><rect x="2" y="29" width="1" height="1"/><rect x="8" y="29" width="1" height="1"/><rect x="10" y="29" width="1" height="1"/><rect x="11" y="29" width="1" height="1"/><rect x="12" y="29" width="1" height="1"/><rect x="13" y="29" width="1" height="1"/><rect x="18" y="29" width="1" height="1"/><rect x="19" y="29" width="1" height="1"/><rect x="20" y="29" width="1" height="1"/><rect x="22" y="29" width="1" height="1"/><rect x="25" y="29" width="1" height="1"/><rect x="26" y="29" width="1" height="1"/><rect x="27" y="29" width="1" height="1"/><rect x="29" y="29" width="1" height="1"/><rect x="2" y="30" width="1" height="1"/><rect x="3" y="30" width="1" height="1"/><rect x="4" y="30" width="1" height="1"/><rect x="5" y="30" width="1" height="1"/><rect x="6" y="30" width="1" height="1"/><rect x="7" y="30" width="1" height="1"/><rect x="8" y="30" width="1" height="1"/><rect x="10" y="30" width="1" height="1"/><rect x="14" y="30" width="1" height="1"/><rect x="19" y="30" width="1" height="1"/><rect x="20" y="30" width="1" height="1"/><rect x="22" y="30" width="1" height="1"/><rect x="24" y="30" width="1" height="1"/><rect x="26" y="30" width="1" height="1"/><rect x="27" y="30" width="1" height="1"/><rect x="29" y="30" width="1" height="1"/><rect x="30" y="30" width="1" height="1"/></g></svg>
    <div style="display:flex;flex-direction:column;gap:5px;">
      <div style="font-size:0.78rem;color:#94a3b8;">If you find this tool useful, please consider a donation (ETH):</div>
      <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
        <span class="donate-addr" id="ethAddr">0x6005b62eFA83a46913Bc7D4C1Cc6617c1eFf3360</span> <span id="copyEthBtn" style="cursor:pointer;font-size:0.75rem;color:#94a3b8;" onclick="copyEthAddr(this)">(Click to Copy)</span>
      </div>
      <div style="font-size:0.75rem;color:#64748b;">Built by <a href="https://github.com/MoreBloodWine?tab=repositories" target="_blank" rel="noopener noreferrer" style="color:#60a5fa;text-decoration:none;font-weight:600;">MoreBloodWine</a></div>
    </div>
  </div>
</div>
<div class="modal-bg" id="pushModal" onclick="if(event.target===this)closeModal('pushModal')">
  <div class="modal">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;"><h3 id="modalTitle" style="margin:0;font-size:1.05rem;">Project Files</h3><button onclick="closeModal('pushModal')">Close</button></div>
    <div class="file-list" id="modalFiles"></div>
    <div id="pushControls">
      <input type="text" id="commitMsg" style="width:100%;margin-bottom:10px;" placeholder="Commit message (e.g., docs: Update README)">
      <div style="display:flex;gap:10px;align-items:center;margin-bottom:12px;">
        <input type="text" id="confirmInput" style="flex:1;border-color:#f59e0b;" placeholder="Type PUSHNOW to enable push" oninput="togglePushConfirm()">
        <button class="push-btn" id="confirmPushBtn" disabled onclick="executePush()">Run Checks &amp; Push Changed Files</button>
      </div>
    </div>
  </div>
</div>
<div class="modal-bg" id="addModal" onclick="if(event.target===this)closeModal('addModal')">
  <div class="modal">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;"><h3 style="margin:0;font-size:1.05rem;">Link Repository from Your GitHub Profile</h3><button onclick="closeModal('addModal')">Close</button></div>
    <p style="color:#94a3b8;font-size:.82rem;margin:0 0 12px;">Repos inside <code>/volume1/docker/_git</code> auto-discover automatically. Use this to link any other local folder to one of your GitHub repos:</p>
    <div style="display:grid;gap:10px;margin-bottom:14px;">
      <select id="ghRepoSelect"><option value="">Loading repositories from your GitHub profile...</option></select>
      <input type="text" id="addBase" placeholder="Local Folder Path (e.g., /volume1/docker/_git/MyRepo-git)">
      <input type="text" id="addLaunch" placeholder="Optional Launch URL (e.g., http://192.168.1.100:8080)">
    </div>
    <div style="display:flex;justify-content:flex-end;gap:8px;"><button onclick="closeModal('addModal')">Cancel</button><button class="primary" onclick="saveProject()">Auto-Index &amp; Link Repo</button></div>
  </div>
</div>
  
  <div id="filePreviewModal" onclick="if(event.target===this)this.style.display='none'" style="display:none;position:fixed;inset:0;background:rgba(2,6,23,.86);z-index:75;align-items:center;justify-content:center;padding:18px;">
    <div style="background:#0d1117;border:1px solid #30363d;border-radius:10px;max-width:980px;width:100%;max-height:88vh;display:flex;flex-direction:column;overflow:hidden;box-shadow:0 24px 60px rgba(0,0,0,.7);">
      <div style="background:#161b22;border-bottom:1px solid #30363d;padding:10px 16px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
        <div style="display:flex;align-items:center;gap:10px;min-width:0;">
          <span id="fpTitle" style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:.88rem;font-weight:700;color:#e6edf3;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"></span>
          <span id="fpMeta" style="font-size:.76rem;color:#8b949e;white-space:nowrap;"></span>
        </div>
        <div style="display:flex;align-items:center;gap:6px;">
          <button style="font-size:.76rem;padding:4px 10px;" onclick="document.getElementById('filePreviewModal').style.display='none'">Close</button>
        </div>
      </div>
      <div id="fpBody" style="overflow:auto;flex:1;background:#0d1117;color:#e6edf3;"></div>
    </div>
  </div>
  <style>
    .file-row.clickable-file { cursor:pointer; border-radius:6px; padding:6px 8px; margin:0 -8px; transition:background .12s; }
    .file-row.clickable-file:hover { background:rgba(56,189,248,.09); }
    .gh-code-table { width:100%; border-collapse:collapse; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:12.5px; line-height:1.48; }
    .gh-code-table td { padding:0 12px; border:none; vertical-align:top; }
    .gh-code-ln { width:1%; min-width:46px; text-align:right; color:#6e7681; user-select:none; padding-right:14px !important; border-right:1px solid #21262d !important; }
    .gh-code-txt { white-space:pre; color:#e6edf3; tab-size:4; }
    .gh-code-table tr:hover td { background:rgba(110,118,129,.08); }
    .gh-md { padding:24px 32px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif; font-size:15px; line-height:1.6; color:#e6edf3; }
    .gh-md h1 { font-size:1.85em; font-weight:600; padding-bottom:.3em; border-bottom:1px solid #21262d; margin:0 0 16px; }
    .gh-md h2 { font-size:1.4em; font-weight:600; padding-bottom:.3em; border-bottom:1px solid #21262d; margin:24px 0 14px; }
    .gh-md h3 { font-size:1.15em; font-weight:600; margin:20px 0 10px; }
    .gh-md p { margin:0 0 14px; }
    .gh-md ul, .gh-md ol { margin:0 0 14px; padding-left:2em; }
    .gh-md li { margin:4px 0; }
    .gh-md code { background:rgba(110,118,129,.28); padding:.18em .4em; border-radius:6px; font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:85%; }
    .gh-md pre { background:#161b22; border:1px solid #30363d; border-radius:6px; padding:14px 16px; overflow:auto; margin:0 0 16px; }
    .gh-md pre code { background:transparent; padding:0; font-size:85%; color:#e6edf3; }
    .gh-md blockquote { margin:0 0 16px; padding:0 1em; color:#8b949e; border-left:.25em solid #30363d; }
    .gh-md table { border-collapse:collapse; margin:0 0 16px; width:auto; }
    .gh-md th, .gh-md td { border:1px solid #30363d !important; padding:6px 13px; }
    .gh-md th { background:#161b22; font-weight:600; font-size:15px; text-transform:none; letter-spacing:normal; color:#e6edf3; text-align:center; }
    .gh-md a { color:#58a6ff; text-decoration:none; }
    .gh-md a:hover { text-decoration:underline; }
    .gh-md img { max-width:100%; border-radius:6px; border:1px solid #30363d; margin:6px 0; }
    .gh-md td { text-align:center; }
    .gh-md td img { display:block; margin:6px auto; }
    .gh-alert { padding:12px 16px; margin:0 0 16px; border-left:4px solid #30363d; border-radius:0 6px 6px 0; background:#161b22; }
    .gh-alert-title { font-weight:700; font-size:.86rem; margin-bottom:4px; display:flex; align-items:center; gap:6px; }
    .gh-alert-caution { border-left-color:#f85149; } .gh-alert-caution .gh-alert-title { color:#f85149; }
    .gh-alert-warning { border-left-color:#d29922; } .gh-alert-warning .gh-alert-title { color:#d29922; }
    .gh-alert-note { border-left-color:#58a6ff; } .gh-alert-note .gh-alert-title { color:#58a6ff; }
    .gh-alert-tip { border-left-color:#3fb950; } .gh-alert-tip .gh-alert-title { color:#3fb950; }
    .gh-alert-important { border-left-color:#a371f7; } .gh-alert-important .gh-alert-title { color:#a371f7; }
  </style>
  <div id="updModal" style="display:none;position:fixed;inset:0;background:rgba(2,6,23,.82);z-index:60;align-items:center;justify-content:center;padding:16px;">
    <div style="background:var(--card);border:1px solid var(--border);border-radius:12px;max-width:620px;width:100%;padding:20px;box-shadow:0 20px 45px rgba(0,0,0,.55);">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
        <h3 id="updModalTitle" style="margin:0;font-size:1.05rem;">Update Available</h3>
        <button onclick="document.getElementById('updModal').style.display='none'">Close</button>
      </div>
      <div style="font-size:0.82rem;color:#94a3b8;margin-bottom:10px;">Your <code>.gh_pat</code> token and <code>projects.json</code> config are preserved automatically.</div>
      <pre id="updNotes" style="background:#0b1120;border:1px solid var(--border);border-radius:8px;padding:12px;max-height:260px;overflow:auto;font-size:0.78rem;color:#e2e8f0;white-space:pre-wrap;margin:0 0 14px;"></pre>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button onclick="document.getElementById('updModal').style.display='none'">Cancel</button>
        <button id="applyUpdBtn" class="primary" onclick="applyAppUpdate()">Install Update &amp; Reload</button>
      </div>
    </div>
  </div>
<script>
function copyEthAddr(btn) {
  const addr = '0x6005b62eFA83a46913Bc7D4C1Cc6617c1eFf3360';
  if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(addr); }
  else { const t = document.createElement('textarea'); t.value = addr; document.body.appendChild(t); t.select(); document.execCommand('copy'); t.remove(); }
  btn.textContent = '(Copied!)'; btn.style.color = '#4ade80'; setTimeout(() => { btn.textContent = '(Click to Copy)'; btn.style.color = '#94a3b8'; }, 2000);
}
let cachedProjects = []; let activeIdx = -1; let activeLetter = 'ALL'; let curPage = 1; let totalPages = 1; const PAGE_SIZE = 10;
function fmtNum(n) { return Number(n).toLocaleString('en-US'); }
function showBanner(msg, ok = true) {
  const b = document.getElementById('banner'); b.style.display = 'block';
  b.style.background = ok ? 'rgba(34,197,94,.14)' : 'rgba(239,68,68,.15)';
  b.style.border = ok ? '1px solid rgba(34,197,94,.4)' : '1px solid rgba(239,68,68,.4)';
  b.style.color = ok ? '#4ade80' : '#fca5a5'; b.textContent = msg;
}
async function saveToken() {
  const token = document.getElementById('patInput').value.trim(); if (!token) return;
  const r = await fetch('?action=save_token', { method:'POST', body: JSON.stringify({token}) });
  const d = await r.json(); document.getElementById('patInput').value = '';
  if (!d.ok) { const rb = document.getElementById('renewPatBtn'); rb.style.borderColor = '#ef4444'; rb.style.color = '#f87171'; showBanner(d.error, false); return; }
  showBanner('Saved PAT for ' + d.user, true); document.getElementById('renewPatBtn').href = ['https:', '', 'github.com', 'settings', 'tokens', 'new'].join('/');
scanProjects(false);
}
async function scanProjects(manual = false) {
  const btn = document.getElementById('refreshBtn'); btn.disabled = true; btn.textContent = 'Scanning...';
  try {
    const q = new URLSearchParams(window.location.search).get('test_expired') === '1' ? '&test_expired=1' : ''; const r = await fetch('?action=scan' + q); const d = await r.json();
    if (!d.ok) { document.getElementById('selfBar').style.display = 'none'; document.getElementById('patInput').placeholder = 'Paste GitHub PAT (hidden)'; document.getElementById('projBody').innerHTML = '<tr><td colspan="6" style="text-align:center;color:#94a3b8;padding:24px;">Enter and save your GitHub Personal Access Token above to scan repositories.</td></tr>'; document.getElementById('tokMeta').innerHTML = `<span style="color:#f87171;">${d.error}</span>`; const rb = document.getElementById('renewPatBtn'); rb.style.borderColor = '#ef4444'; rb.style.color = '#f87171'; showBanner(d.error, false); return; }
    let expTxt = '';
    if (d.expiration) {
      const expDate = new Date(d.expiration.replace(' ', 'T').replace(' UTC', 'Z')); const days = Math.ceil((expDate - new Date()) / 86400000);
      const rb = document.getElementById('renewPatBtn'); if (days <= 7) { expTxt = ' &bull; <span style="color:#fbbf24;">Renew PAT soon</span>'; rb.style.borderColor = '#f59e0b'; rb.style.color = '#fbbf24'; } else { rb.style.borderColor = '#334155'; rb.style.color = '#f8fafc'; }
    }
    document.getElementById('patInput').placeholder = 'Update GitHub PAT (hidden)'; document.getElementById('tokMeta').innerHTML = 'Authenticated as <strong>' + d.user + '</strong>' + expTxt; const mrb = document.getElementById('myReposBtn'); const ttb = document.getElementById('termToggleBtn'); if (d.user) { mrb.href = ['https:', '', 'github.com', d.user + '?tab=repositories'].join('/'); mrb.style.display = 'inline-flex'; if (ttb) ttb.style.display = 'inline-flex'; } else { mrb.style.display = 'none'; if (ttb) ttb.style.display = 'none'; }
    cachedProjects = d.projects || [];
    const selfP = cachedProjects.find(x => x.idx === 0);
    const isOwner = d.user && selfP && selfP.repo.toLowerCase().startsWith(d.user.toLowerCase() + '/');
    document.getElementById('selfBar').style.display = isOwner ? 'flex' : 'none';
    if (selfP && isOwner) {
      document.getElementById('selfMeta').innerHTML = `<a href="https://github.com/${selfP.repo}" target="_blank" rel="noopener noreferrer" title="Open ${selfP.repo} on GitHub" style="color:inherit;text-decoration:none;" onmouseover="this.style.color='#60a5fa';this.style.textDecoration='underline';" onmouseout="this.style.color='inherit';this.style.textDecoration='none';">${selfP.repo}</a> (${selfP.branch}) &bull; ${fmtNum(selfP.total)} files &bull; ${fmtNum(selfP.commits || 0)} commits &bull; <span class="badge ${selfP.changed > 0 ? 'b-amber' : 'b-green'}">${selfP.changed > 0 ? fmtNum(selfP.changed) + ' Ready to Push' : 'Synced'}</span>`;
      document.getElementById('selfActions').innerHTML = `<button style="${selfP.has_caution ? 'border-color:#ef4444;color:#f87171;' : ''}" onclick="toggleCaution(0, this)">${selfP.has_caution ? 'Remove Caution' : 'Add Caution'}</button><button onclick="openPushModal(0, false)">Inspect Self</button><button class="push-btn" ${selfP.changed === 0 || selfP.error ? 'disabled' : ''} onclick="openPushModal(0, true)">Push Self (${fmtNum(selfP.changed)})</button>`;
    }
    curPage = 1;
    renderProjectsTable();
    fetch('?action=check_update').then(r => r.json()).then(u => {
      const el = document.getElementById('updMeta');
      if (!el || !u || !u.ok) return;
      if (u.has_update) {
        window._updData = u;
        el.innerHTML = `<button style="height:22px;padding:0 8px;font-size:0.72rem;line-height:1;border-color:#f59e0b;color:#fbbf24;background:rgba(245,158,11,.14);" onclick="openUpdModal()">Update Available: v${u.latest}</button>`;
      } else {
        el.textContent = '(Up to date)';
      }
    }).catch(() => {});
    if (d.missing_repo_scope) { const rb = document.getElementById('renewPatBtn'); rb.style.borderColor = '#ef4444'; rb.style.color = '#f87171'; showBanner('Warning: Your GitHub PAT is missing the "repo" scope — pushes will fail until you regenerate it with "repo" ticked.', false); } else if (manual) showBanner('Scan complete — checked ' + fmtNum(cachedProjects.length) + ' repositories against GitHub.', true);
  } catch (e) { showBanner('Scan error: ' + e.message, false); document.getElementById('tokMeta').textContent = 'Scan failed'; } finally { btn.disabled = false; btn.textContent = 'Refresh Scan'; }
}
function setLetter(l) { activeLetter = l; curPage = 1; renderProjectsTable(); }
function setPage(pg) { curPage = Math.max(1, Math.min(totalPages, pg)); renderProjectsTable(); }
function renderProjectsTable() {
  const list = cachedProjects
    .filter(p => p.idx !== 0)
    .sort((a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }));

  const counts = { ALL: list.length, '#': 0 };
  for (let c = 65; c <= 90; c++) counts[String.fromCharCode(c)] = 0;
  list.forEach(p => {
    const ch = (p.name[0] || '').toUpperCase();
    if (ch >= 'A' && ch <= 'Z') counts[ch]++;
    else counts['#']++;
  });

  const bar = document.getElementById('alphaBar');
  let azHtml = `<button class="alpha-btn ${activeLetter === 'ALL' ? 'active' : ''}" style="margin-right:10px;" onclick="setLetter('ALL')">All (${fmtNum(counts.ALL)})</button>`;
  azHtml += `<button class="alpha-btn ${activeLetter === '#' ? 'active' : ''}" ${counts['#'] === 0 ? 'disabled' : ''} onclick="setLetter('#')">#</button>`;
  for (let c = 65; c <= 90; c++) {
    const L = String.fromCharCode(c);
    azHtml += `<button class="alpha-btn ${activeLetter === L ? 'active' : ''}" ${counts[L] === 0 ? 'disabled' : ''} onclick="setLetter('${L}')">${L}</button>`;
  }
  azHtml += `<a class="btn push-btn" href="https://github.com/new" target="_blank" rel="noopener noreferrer" title="Create a new repository on GitHub" style="margin-left:10px;height:28px;padding:0 10px;font-size:0.78rem;font-weight:600;">(+) New</a>`;
  bar.innerHTML = azHtml;

  const filtered = list.filter(p => {
    if (activeLetter === 'ALL') return true;
    const ch = (p.name[0] || '').toUpperCase();
    if (activeLetter === '#') return !(ch >= 'A' && ch <= 'Z');
    return ch === activeLetter;
  });

  totalPages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  if (curPage > totalPages) curPage = totalPages;
  const start = (curPage - 1) * PAGE_SIZE;
  const pageItems = filtered.slice(start, start + PAGE_SIZE);

  const tb = document.getElementById('projBody'); tb.innerHTML = '';
  if (pageItems.length === 0) {
    tb.innerHTML = `<tr><td colspan="6" style="text-align:center;color:#94a3b8;padding:24px;">No projects match filter "${activeLetter}".</td></tr>`;
  } else {
    pageItems.forEach(p => {
      const tr = document.createElement('tr');
      if (p.no_local) tr.className = 'dim-row';
      let badge = `<span class="badge b-green">Synced</span>`;
      if (p.no_local) badge = `<span class="badge" style="background:rgba(148,163,184,.12);color:#94a3b8;border:1px solid rgba(148,163,184,.3);">No Local Folder</span>`;
      else if (p.error) badge = `<span class="badge b-red">${p.error}</span>`;
      else if (p.total === 0) badge = `<span class="badge b-blue">No Files Found</span>`;
      else if (p.changed > 0) badge = `<span class="badge b-amber">${fmtNum(p.changed)} Ready to Push</span>`;
      const resolvedUrl = p.launch_url || (p.launch_port ? `${window.location.protocol}//${window.location.hostname}:${p.launch_port}` : '');
      const launchBtn = resolvedUrl ? `<a class="btn" href="${resolvedUrl}" target="_blank" rel="noopener noreferrer">Launch</a>` : '';
      const cautionBtn = p.total > 0 ? `<button style="${p.has_caution ? 'border-color:#ef4444;color:#f87171;' : ''}" onclick="toggleCaution(${p.idx}, this)">${p.has_caution ? 'Remove Caution' : 'Add Caution'}</button>` : '';
      const actBtns = p.no_local
        ? `<button class="primary" onclick="createLocalFolder('${p.name}')">Create Folder</button>`
        : `${launchBtn}${cautionBtn}<button onclick="openPushModal(${p.idx}, false)">Inspect Files</button><button class="push-btn" ${p.changed === 0 || p.error ? 'disabled' : ''} onclick="openPushModal(${p.idx}, true)">Push (${fmtNum(p.changed)})</button>`;
      tr.innerHTML = `<td><a href="https://github.com/${p.repo}" target="_blank" rel="noopener noreferrer" title="Open ${p.repo} on GitHub"><strong>${p.name}</strong></a></td><td style="color:#94a3b8;font-family:monospace;font-size:.82rem;">${p.repo} (${p.branch})</td><td>${fmtNum(p.total)}</td><td>${fmtNum(p.commits || 0)}</td><td>${badge}</td><td><div class="actions">${actBtns}</div></td>`;
      tb.appendChild(tr);
    });
  }

  document.getElementById('pagerInfo').textContent = filtered.length === 0 ? 'Showing 0 projects' : `Showing ${fmtNum(pageItems.length)} of ${fmtNum(filtered.length)} project(s)`;
  document.getElementById('pgLabel').textContent = `Page ${fmtNum(curPage)} / ${fmtNum(totalPages)}`;
  document.getElementById('pgFirst').disabled = (curPage <= 1);
  document.getElementById('pgPrev').disabled = (curPage <= 1);
  document.getElementById('pgNext').disabled = (curPage >= totalPages);
  document.getElementById('pgLast').disabled = (curPage >= totalPages);
}
function getTermUrl() {
  return '/term/';
}
function bindTermPaste(f) {
  try {
    const win = f.contentWindow;
    const doc = f.contentDocument;
    if (!win || !doc || doc._pasteBound) return;
    doc._pasteBound = true;
    doc.addEventListener('paste', async function(e) {
      const txt = (e.clipboardData || win.clipboardData)?.getData('text');
      if (!txt || !win.term) return;
      e.preventDefault();
      e.stopImmediatePropagation();
      win.term.focus();
      win.term.paste(txt.replace(/\r\n/g, "\n"));
    }, true);
  } catch (e) {}
}
function getTermLines(f) {
  try {
    const t = f && f.contentWindow && f.contentWindow.term;
    const buf = t && t.buffer && t.buffer.active;
    if (!buf) return [];
    const lines = [];
    const startRow = Math.max(0, buf.length - (t.rows || 24));
    for (let i = startRow; i < buf.length; i++) {
      const l = buf.getLine(i);
      if (l) lines.push(l.translateToString(true));
    }
    while (lines.length && !lines[lines.length - 1].trim()) lines.pop();
    return lines;
  } catch (e) { return []; }
}
function renderPopOutMode() {
  document.title = 'Host Terminal — GitHub Project Pusher';
  document.body.style.cssText = 'margin:0;height:100vh;display:flex;flex-direction:column;background:#070b12;color:#e2e8f0;font-family:system-ui,-apple-system,sans-serif;overflow:hidden;';
  document.body.innerHTML =
    '<div style="height:42px;flex:0 0 42px;padding:0 16px;background:#0f172a;border-bottom:1px solid #1e293b;display:flex;align-items:center;justify-content:space-between;">' +
      '<div style="display:flex;align-items:center;gap:8px;font-size:.86rem;"><strong style="color:#38bdf8;">Host Terminal</strong><span class="badge b-green">Live PTY</span></div>' +
      '<button id="dockBtn" style="background:#1e293b;color:#f8fafc;border:1px solid #334155;border-radius:6px;padding:5px 12px;font-size:.8rem;font-weight:600;cursor:pointer;">Dock Back</button>' +
    '</div>' +
    '<iframe id="popFrame" src="about:blank" style="width:100%;flex:1 1 auto;min-height:0;border:none;display:block;background:#070b12;"></iframe>';
  const pf = document.getElementById('popFrame');
  let carried = [];
  try { if (window.opener && !window.opener.closed && Array.isArray(window.opener._carriedTermLines)) { carried = window.opener._carriedTermLines.slice(); window.opener._carriedTermLines = []; } } catch (e) {}
  pf.onload = () => {
    bindTermPaste(pf);
    const poll = setInterval(() => {
      try {
        bindTermPaste(pf);
        const t = pf.contentWindow && pf.contentWindow.term;
        const curInit = t ? getTermLines(pf) : [];
        if (t && t.buffer && t.buffer.active && curInit.length && /[#$]\s*$/.test(curInit[curInit.length - 1])) {
          clearInterval(poll);
          const promptLine = curInit[curInit.length - 1];
          if (carried.length > 1) {
            t.write('\x1b[2J\x1b[H' + carried.slice(0, -1).join('\r\n') + '\r\n' + promptLine + ' ');
          }
          window.focus(); pf.focus(); pf.contentWindow.focus(); t.focus(); if (t.textarea) t.textarea.focus(); setTimeout(() => { try { window.focus(); pf.focus(); pf.contentWindow.focus(); t.focus(); if (t.textarea) t.textarea.focus(); } catch (e) {} }, 220);
        }
      } catch (e) {}
    }, 80);
    setTimeout(() => clearInterval(poll), 4000);
  };
  pf.src = getTermUrl();
  const syncBack = () => {
    try {
      const backLines = getTermLines(pf);
      if (window.opener && !window.opener.closed) {
        const pc = window.opener.document.getElementById('termCard');
        const pFrame = window.opener.document.getElementById('termFrame');
        if (pc && pc.style.display === 'none') window.opener.toggleTermCard();
        const pt = pFrame && pFrame.contentWindow && pFrame.contentWindow.term;
        if (backLines.length) {
          if (pt && pt.buffer && pt.buffer.active) {
            const last = backLines[backLines.length - 1] || '';
            if (!/[#$]\s*$/.test(last)) {
              const pCur = getTermLines(pFrame);
              const fallbackPrompt = (pCur.length && /[#$]\s*$/.test(pCur[pCur.length - 1])) ? pCur[pCur.length - 1] : 'root@host:~#';
              backLines.push(fallbackPrompt);
            }
            pt.write('\x1b[2J\x1b[H' + backLines.join('\r\n') + ' ');
          } else {
            window.opener._pendingDockLines = backLines.slice();
          }
        }
        window.opener.focus();
        setTimeout(() => {
          try {
            pFrame.focus();
            pFrame.contentWindow.focus();
            if (pt) pt.focus();
          } catch (e) {}
        }, 140);
        return;
      }
      if (backLines.length) {
        try { localStorage.setItem('gitpusher_dock_lines', JSON.stringify({ ts: Date.now(), lines: backLines })); } catch (e) {}
        try { const bc = new BroadcastChannel('gitpusher_term_sync'); bc.postMessage({ type: 'dock_back', lines: backLines }); bc.close(); } catch (e) {}
      }
    } catch (e) {}
  };
  let synced = false;
  const doSyncOnce = () => { if (!synced) { synced = true; syncBack(); } };
  window.addEventListener('beforeunload', doSyncOnce);
  document.getElementById('dockBtn').onclick = () => { doSyncOnce(); window.close(); };
}
if (window.name === 'GitPusherHostTerm') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', renderPopOutMode);
  else renderPopOutMode();
}
function popOutTerm(e) {
  const c = document.getElementById('termCard');
  const f = document.getElementById('termFrame');
  window._carriedTermLines = getTermLines(f);
  if (c && c.style.display !== 'none') toggleTermCard();
  if (e && e.shiftKey) return true;
  if (e) e.preventDefault();
  window.open(window.location.href, 'GitPusherHostTerm', 'popup=yes,width=1060,height=680,resizable=yes');
  return false;
}
function receiveExternalDock(lines) {
  if (!Array.isArray(lines) || !lines.length) return;
  const c = document.getElementById('termCard');
  const f = document.getElementById('termFrame');
  if (!c || !f) return;
  const pt = f.contentWindow && f.contentWindow.term;
  if (c.style.display === 'none' || !c.style.display) {
    if (pt && pt.buffer && pt.buffer.active) {
      toggleTermCard();
      const last = lines[lines.length - 1] || '';
      if (!/[#$]\s*$/.test(last)) {
        const pCur = getTermLines(f);
        lines.push((pCur.length && /[#$]\s*$/.test(pCur[pCur.length - 1])) ? pCur[pCur.length - 1] : 'root@host:~#');
      }
      pt.write('\x1b[2J\x1b[H' + lines.join('\r\n') + ' ');
      setTimeout(() => { try { f.focus(); f.contentWindow.focus(); pt.focus(); if (pt.textarea) pt.textarea.focus(); } catch (e) {} }, 140);
    } else {
      window._pendingDockLines = lines.slice();
      toggleTermCard();
    }
  } else if (pt && pt.buffer && pt.buffer.active) {
    const last = lines[lines.length - 1] || '';
    if (!/[#$]\s*$/.test(last)) {
      const pCur = getTermLines(f);
      lines.push((pCur.length && /[#$]\s*$/.test(pCur[pCur.length - 1])) ? pCur[pCur.length - 1] : 'root@host:~#');
    }
    pt.write('\x1b[2J\x1b[H' + lines.join('\r\n') + ' ');
    setTimeout(() => { try { f.focus(); f.contentWindow.focus(); pt.focus(); if (pt.textarea) pt.textarea.focus(); } catch (e) {} }, 140);
  }
}
if (window.name !== 'GitPusherHostTerm') {
  try {
    const bc = new BroadcastChannel('gitpusher_term_sync');
    bc.onmessage = (ev) => {
      if (ev && ev.data && ev.data.type === 'dock_back') {
        try { localStorage.removeItem('gitpusher_dock_lines'); } catch (e) {}
        receiveExternalDock(ev.data.lines);
        try { window.focus(); } catch (e) {}
      }
    };
  } catch (e) {}
  window.addEventListener('DOMContentLoaded', () => {
    try {
      const raw = localStorage.getItem('gitpusher_dock_lines');
      if (raw) {
        localStorage.removeItem('gitpusher_dock_lines');
        const parsed = JSON.parse(raw);
        if (parsed && Array.isArray(parsed.lines) && (Date.now() - (parsed.ts || 0)) < 300000) {
          receiveExternalDock(parsed.lines);
        }
      }
    } catch (e) {}
  });
}
function toggleTermCard() {
  const c = document.getElementById('termCard');
  const b = document.getElementById('termToggleBtn');
  const f = document.getElementById('termFrame');
  const show = (c.style.display === 'none' || !c.style.display);
  c.style.display = show ? 'block' : 'none';
  if (b) { b.style.borderColor = show ? '#3b82f6' : '#334155'; b.style.color = show ? '#60a5fa' : '#f8fafc'; }
  if (show && f) {
    if (!f.dataset.loaded) {
      f.onload = () => {
        bindTermPaste(f);
        if (Array.isArray(window._pendingDockLines) && window._pendingDockLines.length) {
          const dockLines = window._pendingDockLines.slice();
          window._pendingDockLines = [];
          const dpoll = setInterval(() => {
            try {
              const dt = f.contentWindow && f.contentWindow.term;
              const dCur = dt ? getTermLines(f) : [];
              if (dt && dt.buffer && dt.buffer.active && dCur.length && /[#$]\s*$/.test(dCur[dCur.length - 1])) {
                clearInterval(dpoll);
                const dPrompt = dCur[dCur.length - 1];
                const body = /[#$]\s*$/.test(dockLines[dockLines.length - 1] || '') ? dockLines.slice(0, -1) : dockLines;
                if (body.length) dt.write('\x1b[2J\x1b[H' + body.join('\r\n') + '\r\n' + dPrompt + ' ');
                f.focus(); f.contentWindow.focus(); dt.focus(); if (dt.textarea) dt.textarea.focus();
              }
            } catch (e) {}
          }, 80);
          setTimeout(() => clearInterval(dpoll), 4000);
        }
      };
      f.src = getTermUrl();
      f.dataset.loaded = '1';
    }
    setTimeout(() => { bindTermPaste(f); try { f.contentWindow.focus(); } catch (e) {} }, 150);
  }
}
function reloadTermFrame() {
  const f = document.getElementById('termFrame');
  if (f) {
    f.onload = () => bindTermPaste(f);
    f.src = getTermUrl();
    setTimeout(() => { bindTermPaste(f); try { f.contentWindow.focus(); } catch (e) {} }, 150);
  }
}
async function toggleCaution(idx, btn) {
  const prevTxt = btn ? btn.textContent : '';
  if (btn) { btn.disabled = true; btn.textContent = 'Updating...'; }
  try {
    const pObj = cachedProjects[idx] || {};
    const r = await fetch('?action=toggle_caution', { method:'POST', body: JSON.stringify({ idx, repo: pObj.repo || '', name: pObj.name || '' }) });
    const d = await r.json();
    if (!d.ok) { showBanner(d.error, false); return; }
    if (cachedProjects[idx]) {
      cachedProjects[idx].has_caution = (d.state === 'added');
      if (idx === 0) {
        const hc = cachedProjects[0].has_caution;
        document.getElementById('selfActions').innerHTML = `<button style="${hc ? 'border-color:#ef4444;color:#f87171;' : ''}" onclick="toggleCaution(0, this)">${hc ? 'Remove Caution' : 'Add Caution'}</button><button onclick="openPushModal(0, false)">Inspect Self</button><button class="push-btn" ${cachedProjects[0].changed === 0 || cachedProjects[0].error ? 'disabled' : ''} onclick="openPushModal(0, true)">Push Self (${fmtNum(cachedProjects[0].changed)})</button>`;
      } else {
        renderProjectsTable();
      }
    }
    showBanner((d.state === 'added' ? 'Added live [!CAUTION] banner to ' : 'Removed [!CAUTION] banner from ') + (cachedProjects[idx]?.name || 'repo') + '/README.md', true);
    await scanProjects(false);
  } finally {
    if (btn && document.body.contains(btn)) { btn.disabled = false; btn.textContent = cachedProjects[idx]?.has_caution ? 'Remove Caution' : (prevTxt === 'Updating...' ? 'Add Caution' : prevTxt); }
  }
}
async function createLocalFolder(name) {
  const r = await fetch('?action=create_local', { method:'POST', body: JSON.stringify({ name }) });
  const d = await r.json();
  if (!d.ok) { showBanner(d.error, false); return; }
  showBanner('Created _git/' + d.created + ' (ready for files & screenshots)', true);
  scanProjects(false);
}
let fpState = { idx: -1, raw: '', isMd: false, mode: 'rendered' };
function escHtml(v) { return String(v).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
function renderGhCode(raw) {
  const lines = raw.replace(/\r\n/g, '\n').split('\n');
  let h = '<table class="gh-code-table"><tbody>';
  for (let i = 0; i < lines.length; i++) {
    h += '<tr><td class="gh-code-ln">' + (i + 1) + '</td><td class="gh-code-txt">' + escHtml(lines[i]) + '</td></tr>';
  }
  return h + '</tbody></table>';
}
function inlineMd(txt, projIdx) {
  let out = escHtml(txt);
  out = out.replace(/\x60([^\x60]+)\x60/g, (_, c) => '<code>' + c + '</code>');
  out = out.replace(/!\[([^\]]*)\]\(([^)]+)\)/g, (_, alt, src) => {
    const cleanSrc = src.trim().split(/\s+/)[0];
    const resolved = /^https?:\/\//i.test(cleanSrc) ? cleanSrc : ('?action=preview_file&raw_img=1&idx=' + projIdx + '&repo=' + encodeURIComponent((cachedProjects[projIdx] && cachedProjects[projIdx].repo) || '') + '&file=' + encodeURIComponent(cleanSrc));
    return '<img src="' + resolved + '" alt="' + alt + '">';
  });
  out = out.replace(/\[([^\]]+)\]\(([^)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
  out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
  out = out.replace(/\*([^*]+)\*/g, '<em>$1</em>');
  return out;
}
function renderGhMarkdown(md, projIdx) {
  const src = md.replace(/\r\n/g, '\n').split('\n');
  let html = '<div class="gh-md">', i = 0;
  const fenceRe = /^\x60\x60\x60/;
  while (i < src.length) {
    const prevI = i;
    const line = src[i];
    if (fenceRe.test(line.trim())) {
      const codeLines = []; i++;
      while (i < src.length && !fenceRe.test(src[i].trim())) { codeLines.push(escHtml(src[i])); i++; }
      i++;
      html += '<pre><code>' + codeLines.join('\n') + '</code></pre>';
      continue;
    }
    const alertM = line.match(/^>\s*\[!(CAUTION|WARNING|NOTE|TIP|IMPORTANT)\]\s*$/i);
    if (alertM) {
      const kind = alertM[1].toUpperCase();
      const bLines = []; i++;
      while (i < src.length && /^>/.test(src[i])) { bLines.push(src[i].replace(/^>\s?/, '')); i++; }
      html += '<div class="gh-alert gh-alert-' + kind.toLowerCase() + '"><div class="gh-alert-title">' + kind + '</div><div>' + bLines.map(l => inlineMd(l, projIdx)).join('<br>') + '</div></div>';
      continue;
    }
    if (/^>/.test(line)) {
      const bLines = [];
      while (i < src.length && /^>/.test(src[i])) { bLines.push(src[i].replace(/^>\s?/, '')); i++; }
      html += '<blockquote>' + bLines.map(l => inlineMd(l, projIdx)).join('<br>') + '</blockquote>';
      continue;
    }
    const hm = line.match(/^(#{1,6})\s+(.+)$/);
    if (hm) {
      const lvl = hm[1].length;
      const hTag = Math.min(3, lvl); html += '<h' + hTag + '>' + inlineMd(hm[2], projIdx) + '</h' + hTag + '>';
      i++; continue;
    }
    if (/^\|.+\|$/.test(line.trim()) && i + 1 < src.length && /^\|[\s:\-|]+\|$/.test(src[i + 1].trim())) {
      const parseRow = r => r.trim().replace(/^\||\|$/g, '').split('|').map(c => c.trim());
      const headers = parseRow(line); i += 2;
      html += '<table><thead><tr>' + headers.map(h => '<th>' + inlineMd(h, projIdx) + '</th>').join('') + '</tr></thead><tbody>';
      while (i < src.length && /^\|.+\|$/.test(src[i].trim())) {
        html += '<tr>' + parseRow(src[i]).map(c => '<td>' + inlineMd(c, projIdx) + '</td>').join('') + '</tr>';
        i++;
      }
      html += '</tbody></table>';
      continue;
    }
    if (/^\s*[-*]\s+/.test(line)) {
      let depth = 0;
      html += '<ul>';
      while (i < src.length && /^\s*[-*]\s+/.test(src[i])) {
        const m = src[i].match(/^(\s*)[-*]\s+(.*)$/);
        const lvl = m[1].replace(/\t/g, '    ').length >= 2 ? 1 : 0;
        if (lvl > depth) { html += '<ul>'; depth = 1; }
        else if (lvl < depth) { html += '</ul>'; depth = 0; }
        html += '<li>' + inlineMd(m[2], projIdx) + '</li>';
        i++;
      }
      while (depth > 0) { html += '</ul>'; depth--; }
      html += '</ul>';
      continue;
    }
    if (/^\s*\d+\.\s+/.test(line)) {
      html += '<ol>';
      while (i < src.length && /^\s*\d+\.\s+/.test(src[i])) {
        html += '<li>' + inlineMd(src[i].replace(/^\s*\d+\.\s+/, ''), projIdx) + '</li>';
        i++;
      }
      html += '</ol>';
      continue;
    }
    if (/^(?:-{3,}|\*{3,}|_{3,})$/.test(line.trim())) {
      html += '<hr style="border:none;border-top:1px solid #21262d;margin:20px 0;">';
      i++; continue;
    }
    if (!line.trim()) { i++; continue; }
    const pLines = [];
    while (i < src.length && src[i].trim() && !/^(?:\x60\x60\x60|>|#{1,3}\s|\s*[-*]\s+|\s*\d+\.\s+|\|.+\|$)/.test(src[i])) {
      pLines.push(inlineMd(src[i], projIdx)); i++;
    }
    if (pLines.length) html += '<p>' + pLines.join(' ') + '</p>';
    if (i === prevI) { html += '<p>' + inlineMd(src[i], projIdx) + '</p>'; i++; }
  }
  return html + '</div>';
}
function toggleFpMdMode() {
  fpState.mode = (fpState.mode === 'rendered') ? 'raw' : 'rendered';
  document.getElementById('fpMdToggle').textContent = (fpState.mode === 'rendered') ? 'Raw' : 'Rendered';
  document.getElementById('fpBody').innerHTML = (fpState.mode === 'rendered') ? renderGhMarkdown(fpState.raw, fpState.idx) : renderGhCode(fpState.raw);
}
function copyFpRaw(btn) {
  if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(fpState.raw);
  else { const t = document.createElement('textarea'); t.value = fpState.raw; document.body.appendChild(t); t.select(); document.execCommand('copy'); t.remove(); }
  const orig = btn.textContent; btn.textContent = 'Copied!'; setTimeout(() => { btn.textContent = orig; }, 1600);
}
async function openFilePreview(idx, remoteFile) {
  const modal = document.getElementById('filePreviewModal');
  const body = document.getElementById('fpBody');
  document.getElementById('fpTitle').textContent = remoteFile;
  document.getElementById('fpMeta').textContent = 'Loading...';
  body.innerHTML = '<div style="padding:24px;color:#8b949e;">Loading preview...</div>';
  modal.style.display = 'flex';
  let d;
  try {
    const repoParam = encodeURIComponent((cachedProjects[idx] && cachedProjects[idx].repo) || '');
    const r = await fetch('?action=preview_file&idx=' + idx + '&repo=' + repoParam + '&file=' + encodeURIComponent(remoteFile));
    d = await r.json();
  } catch (err) {
    document.getElementById('fpMeta').textContent = '';
    body.innerHTML = '<div style="padding:24px;color:#f85149;">Preview error: ' + escHtml(err.message || err) + '</div>';
    return;
  }
  if (!d.ok) {
    document.getElementById('fpMeta').textContent = '';
    body.innerHTML = '<div style="padding:24px;color:#f85149;">' + escHtml(d.error || 'Unable to preview file') + '</div>';
    return;
  }
  if (d.is_image) {
    document.getElementById('fpMeta').textContent = fmtNum(d.size) + ' bytes';
    body.innerHTML = '<div style="padding:24px;text-align:center;"><img src="' + d.data_uri + '" style="max-width:100%;max-height:72vh;border-radius:8px;border:1px solid #30363d;"></div>';
    return;
  }
  fpState = { idx, raw: d.content, isMd: !!d.is_md, mode: 'rendered' };
  document.getElementById('fpMeta').textContent = fmtNum(d.lines) + ' lines • ' + fmtNum(d.size) + ' bytes';
  if (d.is_md) {
    body.innerHTML = renderGhMarkdown(d.content, idx);
  } else {
    body.innerHTML = renderGhCode(d.content);
  }
}
function openPushModal(idx, pushMode) {
  activeIdx = idx; const p = cachedProjects[idx];
  document.getElementById('modalTitle').textContent = p.name + ' — File Manifest (' + fmtNum(p.changed) + ' Changed / ' + fmtNum(p.total) + ' Total)';
  const list = document.getElementById('modalFiles'); list.innerHTML = '';
  const mBox = list.closest('.modal'); if (mBox) mBox.style.maxWidth = '1120px';
  list.style.cssText = 'display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;max-height:70vh;overflow:visible;background:transparent;border:none;padding:0;';
  const groups = [
    { key: 'NEW', label: 'New Files', color: '#38bdf8' },
    { key: 'MODIFIED', label: 'Modified Files', color: '#fbbf24' },
    { key: 'DELETED', label: 'Deleted Files', color: '#f87171' },
    { key: 'MATCH', label: 'Matched Files', color: '#4ade80' }
  ];
  groups.forEach(g => {
    const sub = g.key === 'DELETED'
      ? p.items.filter(it => it.state === 'DELETED' || it.state === 'MISSING_LOCAL')
      : p.items.filter(it => (it.state || 'MATCH') === g.key);
    const pane = document.createElement('div');
    pane.style.cssText = 'display:flex;flex-direction:column;background:#0b0e14;border:1px solid #262b38;border-radius:8px;overflow:hidden;height:250px;';
    const hdr = document.createElement('div');
    hdr.style.cssText = `display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:${g.color};padding:6px 10px;background:#111622;border-bottom:1px solid #262b38;flex-shrink:0;min-height:33px;`;
    const delSel = new Set();
    let selAllChk = null, restBtn = null;
    const syncDelHdr = () => {
      if (!restBtn) return;
      const cnt = delSel.size;
      restBtn.disabled = cnt === 0;
      restBtn.textContent = `Restore (${fmtNum(cnt)})`;
      restBtn.style.opacity = cnt === 0 ? '0.45' : '1';
      restBtn.style.cursor = cnt === 0 ? 'not-allowed' : 'pointer';
      if (selAllChk) {
        const restorable = sub.filter(x => x.state === 'DELETED');
        selAllChk.checked = restorable.length > 0 && cnt === restorable.length;
      }
    };
    if (g.key === 'DELETED') {
      const leftGrp = document.createElement('div');
      leftGrp.style.cssText = 'display:flex;align-items:center;gap:8px;';
      if (sub.some(x => x.state === 'DELETED')) {
        selAllChk = document.createElement('input');
        selAllChk.type = 'checkbox';
        selAllChk.title = 'Select all deleted files';
        selAllChk.style.cssText = 'width:14px;height:14px;margin:0;cursor:pointer;accent-color:#38bdf8;';
        selAllChk.onchange = () => {
          body.querySelectorAll('input[data-del-file]').forEach(cb => {
            cb.checked = selAllChk.checked;
            if (selAllChk.checked) delSel.add(cb.dataset.delFile);
            else delSel.delete(cb.dataset.delFile);
          });
          syncDelHdr();
        };
        leftGrp.appendChild(selAllChk);
      }
      const lbl = document.createElement('span');
      lbl.textContent = `${g.label} (${fmtNum(sub.length)})`;
      leftGrp.appendChild(lbl);
      hdr.appendChild(leftGrp);
      pane.appendChild(hdr);
      if (sub.some(x => x.state === 'DELETED')) {
        restBtn = document.createElement('button');
        restBtn.type = 'button';
        restBtn.disabled = true;
        restBtn.textContent = 'Restore (0)';
        restBtn.style.cssText = 'padding:2px 9px;font-size:.7rem;font-weight:700;text-transform:none;letter-spacing:0;border-radius:4px;border:1px solid #38bdf8;background:rgba(56,189,248,.16);color:#38bdf8;opacity:0.45;cursor:not-allowed;';
        const confirmBar = document.createElement('div');
        confirmBar.style.cssText = 'display:none;align-items:center;gap:6px;padding:6px 10px;background:#161c2c;border-bottom:1px solid #262b38;flex-shrink:0;';
        const cInp = document.createElement('input');
        cInp.type = 'text';
        cInp.placeholder = 'Type RESTORENOW';
        cInp.style.cssText = 'flex:1;padding:3px 7px;font-size:.72rem;background:#0b0e14;color:#e2e8f0;border:1px solid #f59e0b;border-radius:4px;';
        const goBtn = document.createElement('button');
        goBtn.type = 'button';
        goBtn.disabled = true;
        goBtn.textContent = 'Confirm';
        goBtn.style.cssText = 'padding:3px 9px;font-size:.7rem;font-weight:700;border-radius:4px;border:1px solid #38bdf8;background:#0284c7;color:#fff;opacity:0.45;cursor:not-allowed;';
        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.textContent = 'Cancel';
        cancelBtn.style.cssText = 'padding:3px 8px;font-size:.7rem;border-radius:4px;border:1px solid #334155;background:#1e293b;color:#94a3b8;cursor:pointer;';
        cInp.oninput = () => {
          const ok = cInp.value.trim() === 'RESTORENOW';
          goBtn.disabled = !ok;
          goBtn.style.opacity = ok ? '1' : '0.45';
          goBtn.style.cursor = ok ? 'pointer' : 'not-allowed';
        };
        cInp.onkeydown = (e) => {
          if (e.key === 'Enter' && !goBtn.disabled) { e.preventDefault(); goBtn.click(); }
          else if (e.key === 'Escape') { e.preventDefault(); cancelBtn.click(); }
        };
        cancelBtn.onclick = () => { cInp.value = ''; goBtn.disabled = true; goBtn.style.opacity = '0.45'; confirmBar.style.display = 'none'; };
        restBtn.onclick = () => { if (!delSel.size) return; cInp.value = ''; goBtn.disabled = true; goBtn.style.opacity = '0.45'; confirmBar.style.display = 'flex'; cInp.focus(); };
        goBtn.onclick = async () => {
          const files = Array.from(delSel);
          if (!files.length || cInp.value.trim() !== 'RESTORENOW') return;
          goBtn.disabled = true; cInp.disabled = true; cancelBtn.disabled = true; restBtn.disabled = true;
          if (selAllChk) selAllChk.disabled = true;
          try {
            for (let k = 0; k < files.length; k++) {
              goBtn.textContent = `${k + 1}/${files.length}...`;
              const resp = await fetch('?action=restore_file', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify({ idx, repo: p.repo, file: files[k] }) });
              const txt = await resp.text();
              let r; try { r = JSON.parse(txt); } catch (e) { throw new Error('Server error: ' + txt.slice(0, 180)); }
              if (!r.ok) throw new Error((r.error || 'Restore failed') + ' (' + files[k] + ')');
            }
            const pm = document.getElementById('pushModal'); if (pm) { pm.classList.remove('open'); pm.style.display = ''; }
            await scanProjects(true);
          } catch (err) {
            alert(err.message || 'Restore failed');
            goBtn.disabled = false; cInp.disabled = false; cancelBtn.disabled = false; restBtn.disabled = false;
            if (selAllChk) selAllChk.disabled = false;
            goBtn.textContent = 'Confirm';
          }
        };
        confirmBar.appendChild(cInp);
        confirmBar.appendChild(goBtn);
        confirmBar.appendChild(cancelBtn);
        hdr.appendChild(restBtn);
        pane.appendChild(hdr);
        pane.appendChild(confirmBar);
      }
    } else {
      hdr.textContent = `${g.label} (${fmtNum(sub.length)})`;
      pane.appendChild(hdr);
    }
    const body = document.createElement('div');
    body.style.cssText = 'flex:1;overflow:auto;padding:4px 10px;';
    if (!sub.length) {
      const emp = document.createElement('div');
      emp.style.cssText = 'color:#64748b;font-size:.76rem;padding:18px 4px;text-align:center;';
      emp.textContent = 'None';
      body.appendChild(emp);
    } else {
      sub.forEach(it => {
        const row = document.createElement('div'); row.className = 'file-row';
        let st = '<span class="badge b-green">MATCH</span>';
        if (it.state === 'MODIFIED') st = '<span class="badge b-amber">MODIFIED</span>';
        if (it.state === 'NEW') st = '<span class="badge b-blue">NEW</span>';
        if (it.state === 'DELETED') st = '<span class="badge b-red">DELETED</span>';
        if (it.state === 'MISSING_LOCAL') st = '<span class="badge b-red">MISSING_LOCAL</span>';
        if (it.blocked) st = '<span class="badge b-red">BLOCKED (' + it.blocked + ')</span>';
        const leftBox = document.createElement('span');
        leftBox.style.cssText = 'display:inline-flex;align-items:center;gap:8px;min-width:0;';
        if (it.state === 'DELETED') {
          const cb = document.createElement('input');
          cb.type = 'checkbox';
          cb.dataset.delFile = it.remote;
          cb.style.cssText = 'width:14px;height:14px;margin:0;cursor:pointer;accent-color:#38bdf8;flex-shrink:0;';
          cb.onchange = () => {
            if (cb.checked) delSel.add(it.remote);
            else delSel.delete(it.remote);
            syncDelHdr();
          };
          leftBox.appendChild(cb);
        }
        const nameSpan = document.createElement('span');
        nameSpan.style.fontFamily = 'monospace';
        nameSpan.textContent = it.remote;
        leftBox.appendChild(nameSpan);
        row.appendChild(leftBox);
        row.insertAdjacentHTML('beforeend', `<span>${st}</span>`);
        if (it.state !== 'MISSING_LOCAL' && it.state !== 'DELETED' && !it.blocked) {
          row.classList.add('clickable-file');
          row.title = 'Click to preview ' + it.remote;
          row.onclick = () => openFilePreview(idx, it.remote);
        }
        body.appendChild(row);
      });
    }
    pane.appendChild(body);
    list.appendChild(pane);
  });
  document.getElementById('pushControls').style.display = pushMode ? 'block' : 'none';
  document.getElementById('commitMsg').value = 'Update ' + p.name + ' files via GitHub Project Pusher';
  const ci = document.getElementById('confirmInput');
  const cb = document.getElementById('confirmPushBtn');
  ci.value = '';
  cb.disabled = true;
  ci.oninput = () => { cb.disabled = (ci.value.trim() !== 'PUSHNOW'); };
  ci.onkeydown = (e) => { if (e.key === 'Enter' && !cb.disabled) { e.preventDefault(); executePush(); } };
  document.getElementById('pushModal').style.display = 'flex';
}
function closeModal() { document.getElementById('pushModal').style.display = 'none'; }
async function executePush() {
  const btn = document.getElementById('confirmPushBtn'); btn.disabled = true; btn.textContent = 'Running Checks & Pushing... 0%';
  const progTimer = setInterval(async () => {
    try {
      const pr = await fetch(`?action=progress&idx=${activeIdx}`);
      const pd = await pr.json();
      if (pd && pd.total > 0) {
        btn.textContent = `${pd.status || 'Pushing...'} ${pd.pct}% (${fmtNum(pd.done)} / ${fmtNum(pd.total)})`;
      }
    } catch (e) {}
  }, 750);
  try {
    const r = await fetch('?action=push', {
      method: 'POST',
      body: JSON.stringify({ idx: activeIdx, message: document.getElementById('commitMsg').value, confirm: document.getElementById('confirmInput').value })
    });
    const d = await r.json();
    if (!d.ok) { alert('Push Blocked / Failed:\n\n' + d.error); return; }
    closeModal();
    showBanner(`Pushed ${fmtNum(d.pushed)} file(s) to GitHub! (${d.details.join(', ')})`, true);
    scanProjects(false);
  } finally { clearInterval(progTimer); btn.style.background = ''; btn.disabled = false; btn.textContent = 'Run Checks & Push Changed Files'; }
}
scanProjects(false);
function openUpdModal() {
  const u = window._updData || {};
  document.getElementById('updModalTitle').textContent = `Update GitHub Project Pusher (v${u.current} -> v${u.latest})`;
  document.getElementById('updNotes').textContent = u.notes || 'Release notes available on GitHub.';
  document.getElementById('updModal').style.display = 'flex';
}
async function applyAppUpdate() {
  const btn = document.getElementById('applyUpdBtn'); btn.disabled = true; btn.textContent = 'Installing Update...';
  try {
    const r = await fetch('?action=apply_update', { method: 'POST' });
    const d = await r.json();
    if (!d.ok) { alert('Update Failed:\n\n' + d.error); return; }
    document.getElementById('updModal').style.display = 'none';
    showBanner('Updated successfully! Reloading dashboard...', true);
    setTimeout(() => { window.location.reload(); }, 1400);
  } finally { btn.disabled = false; btn.textContent = 'Install Update & Reload'; }
}
if (window.location.search.includes('updated=')) { history.replaceState(null, '', window.location.pathname); }
</script>
</body>
</html>
