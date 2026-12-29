<?php
/**
 * WBCE Watchdog – dev/make_legacy_hashes.php (not shipped)
 *
 * Builds data/legacy_hashes.json: files that earlier WBCE releases shipped
 * and the current release no longer has, each with its SHA256 and the last
 * release that had exactly this content. The integrity check uses it to tell
 * an unchanged leftover of an old version from an unknown file.
 *
 * Source is the WBCE_CMS git clone: release packages are git archives of the
 * tags (checked against the signed 1.6.11 manifest and the 1.6.4 ZIP).
 *
 * Also lists, under "eol", every release file (all tags up to the current
 * one) that has CRLF itself: raw SHA256 => SHA256 with LF. The check ignores
 * line endings and needs it to compare such files.
 *
 * Usage: php make_legacy_hashes.php <path to WBCE_CMS clone> <current tag>
 * Run again with the new tag whenever a new release gets a signed manifest.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$repo    = isset($argv[1]) ? $argv[1] : '';
$current = isset($argv[2]) ? $argv[2] : '';
if (!is_dir($repo . '/.git') || $current === '') {
    fwrite(STDERR, "Usage: php make_legacy_hashes.php <WBCE_CMS clone> <current tag>\n");
    exit(1);
}
chdir($repo);

/** Files the integrity check would report when unknown (see wd_int_file_kind()). */
function relevant($path)
{
    if (strncmp($path, 'install/', 8) === 0) {
        return false;                       // removed after installation, never scanned
    }
    $b = strtolower(basename($path));
    return preg_match('/\.(php\d?|phtml|phar|pht|phps|inc|m?js|html?|zip|tar|gz|tgz|bz2|xz|7z|rar|sql|bak|dump)$/i', $path) === 1
        || in_array($b, array('.htaccess', '.user.ini', 'php.ini'), true);
}

function tree($tag)
{
    $out = array();
    foreach (explode("\n", trim((string) shell_exec('git ls-tree -r ' . escapeshellarg($tag) . ' wbce'))) as $l) {
        if (preg_match('/^\d+ blob ([0-9a-f]+)\t(.+)$/', $l, $m) && strncmp($m[2], 'wbce/', 5) === 0) {
            $out[substr($m[2], 5)] = $m[1];
        }
    }
    return $out;
}

$tags = array();
foreach (explode("\n", trim((string) shell_exec('git tag --list'))) as $t) {
    if (preg_match('/^\d+\.\d+\.\d+$/', $t) && version_compare($t, $current, '<')) {
        $tags[] = $t;
    }
}
usort($tags, 'version_compare');
$now = tree($current);
if (!$now) {
    fwrite(STDERR, "Tag $current not found\n");
    exit(1);
}

// path => blob => index of the newest release with that content
$found = array();
foreach ($tags as $i => $t) {
    foreach (tree($t) as $path => $blob) {
        if (!isset($now[$path]) && relevant($path)) {
            $found[$path][$blob] = $i;
        }
    }
}

$p = proc_open('git cat-file --batch', array(0 => array('pipe', 'r'), 1 => array('pipe', 'w')), $pipes);
$files = array();
$n = 0;
foreach ($found as $path => $blobs) {
    foreach ($blobs as $blob => $i) {
        fwrite($pipes[0], $blob . "\n");
        fflush($pipes[0]);
        $size = (int) explode(' ', trim(fgets($pipes[1])))[2];
        $data = '';
        while (strlen($data) < $size) {
            $data .= fread($pipes[1], $size - strlen($data));
        }
        fgets($pipes[1]);
        $files[$path][hash('sha256', $data)] = $i;
        $n++;
    }
}
// Release files with CRLF: raw => LF checksum (same rule as wd_int_hash_pair()).
$blobs = array();
foreach (array_merge($tags, array($current)) as $t) {
    foreach ($t === $current ? $now : tree($t) as $blob) {
        $blobs[$blob] = true;
    }
}
$eol = array();
foreach (array_keys($blobs) as $blob) {
    fwrite($pipes[0], $blob . "\n");
    fflush($pipes[0]);
    $size = (int) explode(' ', trim(fgets($pipes[1])))[2];
    $data = '';
    while (strlen($data) < $size) {
        $data .= fread($pipes[1], $size - strlen($data));
    }
    fgets($pipes[1]);
    if (strpos($data, "\0") === false && strpos($data, "\r\n") !== false) {
        $eol[hash('sha256', $data)] = hash('sha256', str_replace("\r\n", "\n", $data));
    }
}
ksort($eol);
fclose($pipes[0]);
proc_close($p);
ksort($files);

$out = __DIR__ . '/../data/legacy_hashes.json';
file_put_contents($out, json_encode(array(
    'format'    => 1,
    'current'   => $current,
    'generated' => gmdate('Y-m-d'),
    'releases'  => $tags,
    'files'     => $files,
    'eol'       => $eol,
), JSON_UNESCAPED_SLASHES));
echo count($tags) . ' releases (' . $tags[0] . ' – ' . end($tags) . '), ' . count($files) . ' paths, ' . $n . ' versions, ' . count($eol) . ' CRLF files, ' . filesize($out) . " bytes\n";
