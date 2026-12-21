<?php
/*
 * Learn English with Oscar - website updater
 *
 * Lives in htdocs. An outside scheduler (cron-job.org) opens its web address
 * every few minutes. The script asks GitHub whether the site has changed and,
 * if so, downloads the new files and copies them into htdocs.
 * The server connects OUT to GitHub, so Tophost's block on GitHub's IP
 * addresses does not matter.
 *
 * Safety rules built in:
 *  - only runs when the address contains the secret key set below
 *  - only copies files from the "site/" folder of the repository
 *  - only copies plain website file types (never .php or .htaccess)
 *  - never touches WordPress files or anything it did not put there itself
 */

// Secret key: the personal copy sent to the site owner has a real key here.
$secret = 'PUT_YOUR_SECRET_KEY_HERE';
$isCli = (PHP_SAPI === 'cli');
if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    $given = isset($_GET['key']) ? (string) $_GET['key'] : '';
    if ($secret === 'PUT_YOUR_SECRET_KEY_HERE' || !hash_equals($secret, $given)) { http_response_code(404); exit; }
}

$owner  = 'learnenglishwithoscar1-site';
$repo   = 'websiteClaude';
$branch = 'main';
$subdir = 'site/';

$docroot = realpath(__DIR__);                 // this file sits in htdocs
// Where the script keeps its notes (state, log, temporary download).
// First choice: the "deploy" folder next to htdocs. Many shared hosts stop PHP from reaching
// outside htdocs, so the fallback is a private folder inside htdocs (closed to visitors).
$dataDir = null;
$tried = [];
foreach ([__DIR__ . '/../deploy', __DIR__ . '/_sync-data'] as $cand) {
    $tried[] = $cand;
    if (!@is_dir($cand)) { @mkdir($cand, 0755, true); }
    if (@is_dir($cand) && @is_writable($cand)) { $dataDir = $cand; break; }
}
if ($dataDir !== null && strpos($dataDir, '_sync-data') !== false && !is_file($dataDir . '/.htaccess')) {
    @file_put_contents($dataDir . '/.htaccess',
        "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
}
if ($dataDir === null) { echo "ERROR: no writable folder for the updater's notes. Tried: " . implode(', ', $tried) . "\n"; exit(1); }
$stateFile = $dataDir . '/state.json';
$logFile   = $dataDir . '/sync.log';
$tmpZip    = $dataDir . '/download.zip';
$lockFile  = $dataDir . '/sync.lock';

$allowed = ['html','css','js','png','jpg','jpeg','webp','svg','ico','gif','woff','woff2','txt','json','xml','webmanifest','pdf'];

function logmsg($m) {
    global $logFile;
    $line = date('Y-m-d H:i:s') . '  ' . $m . "\n";
    @file_put_contents($logFile, $line, FILE_APPEND);
    // keep the log short
    if (@filesize($logFile) > 100000) {
        $lines = file($logFile);
        @file_put_contents($logFile, implode('', array_slice($lines, -200)));
    }
    echo $line;
}

function http_get($url, $headers = [], $saveTo = null) {
    $ch = curl_init($url);
    $respHeaders = [];
    $fp = null;
    $headers[] = 'User-Agent: oscar-site-sync';
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$respHeaders) {
            $p = explode(':', $h, 2);
            if (count($p) === 2) { $respHeaders[strtolower(trim($p[0]))] = trim($p[1]); }
            return strlen($h);
        },
    ]);
    if ($saveTo) {
        $fp = fopen($saveTo, 'wb');
        curl_setopt($ch, CURLOPT_FILE, $fp);
    } else {
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    }
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($fp) { fclose($fp); }
    return [$status, $respHeaders, $body, $err];
}

$lock = fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo "Another update is running.\n"; exit(0); }
foreach (['curl', 'zip'] as $ext) {
    if (!extension_loaded($ext)) { logmsg("ERROR: PHP extension '$ext' is not available on this server."); exit(1); }
}

$state = is_file($stateFile) ? (json_decode(file_get_contents($stateFile), true) ?: []) : [];

// 1) has anything changed? (a 304 answer is free and means "no")
$h = ['Accept: application/vnd.github.sha'];
if (!empty($state['etag'])) { $h[] = 'If-None-Match: ' . $state['etag']; }
list($status, $rh, $body, $err) = http_get("https://api.github.com/repos/$owner/$repo/commits/$branch", $h);
if ($status === 304) { echo "No change.\n"; exit(0); }
if ($status !== 200) { logmsg("ERROR: could not reach GitHub (HTTP $status $err)."); exit(1); }
$sha = trim($body);
if (!preg_match('/^[0-9a-f]{40}$/', $sha)) { logmsg('ERROR: unexpected answer from GitHub.'); exit(1); }
if (($state['sha'] ?? '') === $sha) {
    $state['etag'] = $rh['etag'] ?? ($state['etag'] ?? '');
    file_put_contents($stateFile, json_encode($state));
    echo "No change.\n";
    exit(0);
}

// 2) download exactly that version
list($status, , , $err) = http_get("https://codeload.github.com/$owner/$repo/zip/$sha", [], $tmpZip);
if ($status !== 200 || !is_file($tmpZip) || filesize($tmpZip) < 100) {
    @unlink($tmpZip);
    logmsg("ERROR: download failed (HTTP $status $err).");
    exit(1);
}
$zip = new ZipArchive();
if ($zip->open($tmpZip) !== true) { @unlink($tmpZip); logmsg('ERROR: the downloaded file is not a valid zip.'); exit(1); }

// 3) collect the files from site/
$wanted = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    if (substr($name, -1) === '/') { continue; }
    $pos = strpos($name, '/');
    if ($pos === false) { continue; }
    $inner = substr($name, $pos + 1);                 // strip "repo-<sha>/"
    if (strpos($inner, $subdir) !== 0) { continue; }  // only the site/ folder
    $rel = substr($inner, strlen($subdir));
    if ($rel === '' || strpos($rel, '..') !== false || $rel[0] === '/') { continue; }
    $parts = explode('/', $rel);
    $bad = false;
    foreach ($parts as $p) { if ($p === '' || $p[0] === '.') { $bad = true; } }
    if ($bad) { continue; }
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) { continue; }
    $wanted[$rel] = $i;
}
if (!isset($wanted['index.html'])) { $zip->close(); @unlink($tmpZip); logmsg('ERROR: index.html missing in the download, nothing was changed.'); exit(1); }

// 4) copy (index.html last, so the page never points at files that are not there yet)
uksort($wanted, function ($a, $b) {
    if ($a === 'index.html') { return 1; }
    if ($b === 'index.html') { return -1; }
    return strcmp($a, $b);
});
$count = 0;
foreach ($wanted as $rel => $idx) {
    $data = $zip->getFromIndex($idx);
    if ($data === false) { logmsg("ERROR: could not read $rel from the download."); $zip->close(); @unlink($tmpZip); exit(1); }
    $dest = $docroot . '/' . $rel;
    $dir = dirname($dest);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { logmsg("ERROR: cannot create folder for $rel."); exit(1); }
    $tmp = $dest . '.tmp-sync';
    if (@file_put_contents($tmp, $data) === false || !@rename($tmp, $dest)) {
        @unlink($tmp);
        logmsg("ERROR: cannot write $rel.");
        exit(1);
    }
    @chmod($dest, 0644);
    $count++;
}
$zip->close();
@unlink($tmpZip);

// 5) remove files that an earlier run put there and that no longer exist in the repository
$removed = 0;
foreach (($state['files'] ?? []) as $old) {
    if (!isset($wanted[$old]) && strpos($old, '..') === false && $old !== '' && $old[0] !== '/') {
        $p = $docroot . '/' . $old;
        if (is_file($p) && @unlink($p)) { $removed++; }
    }
}

file_put_contents($stateFile, json_encode([
    'sha' => $sha,
    'etag' => $rh['etag'] ?? '',
    'files' => array_keys($wanted),
    'time' => date('c'),
]));
logmsg("OK: site updated to " . substr($sha, 0, 7) . " ($count files copied, $removed removed).");
