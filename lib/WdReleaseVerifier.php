<?php
/**
 * WBCE Watchdog – lib/WdReleaseVerifier.php
 *
 * Verifies keys.json, releases.json and manifests of the WBCE Releaser.
 * Copy of the WBCE Releaser's php/ReleaseVerifier.php, class renamed so it can
 * never clash with another module (e.g. the WBCE Updater) that ships the
 * same class in the same request. Keep in sync with the Releaser.
 * Only loaded on WBCE 1.6.11+, needs PHP 7.1+ and the sodium extension.
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.6.11+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

require_once __DIR__ . '/WdMinisignVerifier.php';

final class WdReleaseVerifier
{
    const TRUST_FORMAT    = 'wbce-releaser-keys-1';
    const MANIFEST_FORMAT = 'wbce-manifest-1';
    const INDEX_FORMAT    = 'wbce-releases-1';

    /**
     * Prüft keys.json. Gibt die nutzbaren Arbeitsschlüssel zurück:
     *   [ 'serial' => int, 'keys' => [ KEYIDHEX => ['public_key' => b64, 'status' => 'active'|'retired'] ] ]
     * Widerrufene Schlüssel sind nicht enthalten.
     *
     * @param int $minSerial höchste bisher gesehene Seriennummer (vom Updater gespeichert)
     * @throws RuntimeException bei jedem Fehler
     */
    public static function verifyTrustList(string $json, string $sig, string $masterPublicKey, int $minSerial = 0): array
    {
        $master = new WdMinisignVerifier($masterPublicKey);
        $tc = $master->verifyData($json, $sig);
        if ($tc === null) {
            throw new RuntimeException('Signatur von keys.json ist ungültig');
        }
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['format'] ?? '') !== self::TRUST_FORMAT) {
            throw new RuntimeException('keys.json hat ein unbekanntes Format');
        }
        $serial = $data['serial'] ?? null;
        if (!is_int($serial) || $tc !== "file:keys.json\tserial:" . $serial) {
            throw new RuntimeException('Signaturkommentar passt nicht zu keys.json');
        }
        if ($serial < $minSerial) {
            throw new RuntimeException("Veraltete keys.json (Serie $serial, bekannt ist $minSerial)");
        }
        $mpk = (string) ($data['master']['public_key'] ?? '');
        if (!hash_equals(self::keyBytes($masterPublicKey), self::keyBytes($mpk))) {
            throw new RuntimeException('keys.json nennt einen anderen Masterschlüssel');
        }

        $keys   = [];
        $active = 0;
        foreach ((array) ($data['keys'] ?? []) as $k) {
            $pub    = (string) ($k['public_key'] ?? '');
            $status = (string) ($k['status'] ?? '');
            $raw    = base64_decode($pub, true);
            if ($raw === false || strlen($raw) !== 42 || substr($raw, 0, 2) !== 'Ed') {
                throw new RuntimeException('Ungültiger Arbeitsschlüssel in keys.json');
            }
            // Kennung muss aus dem Schlüssel abgeleitet sein
            $derived = substr(sodium_crypto_generichash(substr($raw, 10, 32), '', 16), 0, 8);
            if (!hash_equals($derived, substr($raw, 2, 8))) {
                throw new RuntimeException('Kennung passt nicht zum Arbeitsschlüssel');
            }
            if (!in_array($status, ['active', 'retired', 'revoked'], true)) {
                throw new RuntimeException('Unbekannter Schlüsselstatus');
            }
            if ($status === 'active') {
                $active++;
            }
            if ($status === 'revoked') {
                continue;
            }
            $keys[strtoupper(bin2hex(strrev(substr($raw, 2, 8))))] = ['public_key' => $pub, 'status' => $status];
        }
        if ($active > 1) {
            throw new RuntimeException('Mehr als ein aktiver Arbeitsschlüssel');
        }
        return ['serial' => $serial, 'keys' => $keys];
    }

    /**
     * Prüft ein Manifest gegen die Vertrauensliste und gibt es dekodiert zurück.
     *
     * @param array  $trust       Ergebnis von verifyTrustList()
     * @param string $expectedTag Tag, der installiert werden soll
     * @throws RuntimeException
     */
    public static function verifyManifest(string $json, string $sig, array $trust, string $expectedTag): array
    {
        $keyId = self::sigKeyIdHex($sig);
        if ($keyId === null || !isset($trust['keys'][$keyId])) {
            throw new RuntimeException('Manifest ist mit einem unbekannten oder widerrufenen Schlüssel signiert');
        }
        $v  = new WdMinisignVerifier($trust['keys'][$keyId]['public_key']);
        $tc = $v->verifyData($json, $sig);
        if ($tc === null) {
            throw new RuntimeException('Signatur des Manifests ist ungültig');
        }
        $m = json_decode($json, true);
        if (!is_array($m) || ($m['format'] ?? '') !== self::MANIFEST_FORMAT) {
            throw new RuntimeException('Manifest hat ein unbekanntes Format');
        }
        $tag    = (string) ($m['tag'] ?? '');
        $commit = (string) ($m['commit'] ?? '');
        if ($tag !== $expectedTag) {
            throw new RuntimeException("Manifest gehört zu $tag, nicht zu $expectedTag");
        }
        if ($tc !== "file:manifest-$tag.json\ttag:$tag\tcommit:$commit") {
            throw new RuntimeException('Signaturkommentar passt nicht zum Manifest');
        }
        if (!preg_match('/^[0-9a-f]{40}$/', $commit)) {
            throw new RuntimeException('Commit-ID im Manifest ungültig');
        }
        $files = $m['files'] ?? null;
        if (!is_array($files) || count($files) !== ($m['file_count'] ?? -1)) {
            throw new RuntimeException('Dateiliste im Manifest unvollständig');
        }
        foreach ($files as $path => $hash) {
            if (!self::isSafeRelPath((string) $path) || !preg_match('/^[0-9a-f]{64}$/', (string) $hash)) {
                throw new RuntimeException('Ungültiger Eintrag im Manifest: ' . $path);
            }
        }
        return $m;
    }

    /**
     * Prüft releases.json (signiert von einem gültigen Arbeitsschlüssel) und gibt sie dekodiert zurück:
     *   [ 'serial' => int, 'current' => tag, 'releases' => [ TAG => ['path' => 'releases/<tag>/', 'commit' => …,
     *     'key_id' => …, 'manifest_sha256' => …, 'wbce_sha256' => …, 'wbceup_sha256' => …, 'published' => …] ] ]
     * 'path' ist relativ zum Ordner von releases.json; leer = derselbe Ordner.
     * Nach dem Laden der Dateien: SHA256 des Manifests mit manifest_sha256 vergleichen, dann verifyManifest().
     *
     * @param array $trust     Ergebnis von verifyTrustList()
     * @param int   $minSerial höchste bisher gesehene Seriennummer (vom Updater gespeichert)
     * @throws RuntimeException
     */
    public static function verifyReleaseIndex(string $json, string $sig, array $trust, int $minSerial = 0): array
    {
        $keyId = self::sigKeyIdHex($sig);
        if ($keyId === null || !isset($trust['keys'][$keyId])) {
            throw new RuntimeException('releases.json ist mit einem unbekannten oder widerrufenen Schlüssel signiert');
        }
        $v  = new WdMinisignVerifier($trust['keys'][$keyId]['public_key']);
        $tc = $v->verifyData($json, $sig);
        if ($tc === null) {
            throw new RuntimeException('Signatur von releases.json ist ungültig');
        }
        $d = json_decode($json, true);
        if (!is_array($d) || ($d['format'] ?? '') !== self::INDEX_FORMAT) {
            throw new RuntimeException('releases.json hat ein unbekanntes Format');
        }
        $serial  = $d['serial'] ?? null;
        $current = (string) ($d['current'] ?? '');
        if (!is_int($serial) || $tc !== "file:releases.json\tserial:$serial\tcurrent:$current") {
            throw new RuntimeException('Signaturkommentar passt nicht zu releases.json');
        }
        if ($serial < $minSerial) {
            throw new RuntimeException("Veraltete releases.json (Serie $serial, bekannt ist $minSerial)");
        }
        $out = [];
        foreach ((array) ($d['releases'] ?? []) as $r) {
            $tag  = (string) ($r['tag'] ?? '');
            $path = (string) ($r['path'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,63}$/', $tag) || strpos($tag, '..') !== false
                || ($path !== '' && (substr($path, -1) !== '/' || !self::isSafeRelPath(substr($path, 0, -1))))
                || !preg_match('/^[0-9a-f]{40}$/', (string) ($r['commit'] ?? ''))) {
                throw new RuntimeException('Ungültiger Eintrag in releases.json: ' . $tag);
            }
            foreach (['manifest_sha256', 'wbce_sha256', 'wbceup_sha256'] as $f) {
                if (!preg_match('/^[0-9a-f]{64}$/', (string) ($r[$f] ?? ''))) {
                    throw new RuntimeException('Ungültige Prüfsumme in releases.json: ' . $tag);
                }
            }
            if (isset($out[$tag])) {
                throw new RuntimeException('Version doppelt in releases.json: ' . $tag);
            }
            $out[$tag] = $r;
        }
        if ($current !== '' && !isset($out[$current])) {
            throw new RuntimeException('Aktuelle Version fehlt in releases.json');
        }
        return ['serial' => $serial, 'current' => $current, 'releases' => $out];
    }

    /**
     * Vergleicht einen Ordner mit dem Manifest.
     *
     * @param string $dir       Ordner, der dem Manifest-Wurzelordner wbce/ entspricht
     * @param array  $manifest  Ergebnis von verifyManifest()
     * @param array  $options   'strict'    => true: auch zusätzliche Dateien melden (für entpackte Pakete)
     *                          'exclude'   => Liste wie im Manifest (Datei oder Ordner mit / am Ende)
     *                          'admin_dir' => tatsächlicher Name des Admin-Ordners (Standard 'admin')
     * @return array ['missing' => [], 'changed' => [], 'extra' => []] mit Manifest-Pfaden
     */
    public static function compareDirectory(string $dir, array $manifest, array $options = []): array
    {
        $strict   = !empty($options['strict']);
        $exclude  = (array) ($options['exclude'] ?? []);
        $adminDir = (string) ($options['admin_dir'] ?? 'admin');
        $dir      = rtrim(str_replace('\\', '/', $dir), '/');
        $result   = ['missing' => [], 'changed' => [], 'extra' => []];

        foreach ($manifest['files'] as $path => $hash) {
            $path = (string) $path;
            if (self::isExcluded($path, $exclude)) {
                continue;
            }
            $file = $dir . '/' . self::toDiskPath($path, $adminDir);
            if (!is_file($file)) {
                $result['missing'][] = $path;
            } elseif (!hash_equals($hash, (string) hash_file('sha256', $file))) {
                $result['changed'][] = $path;
            }
        }

        if ($strict) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                $rel  = str_replace('\\', '/', $it->getSubPathName());
                $path = self::toManifestPath($rel, $adminDir);
                if (!isset($manifest['files'][$path]) || self::isExcluded($path, $exclude)) {
                    $result['extra'][] = $path;
                }
            }
            sort($result['extra'], SORT_STRING);
        }
        return $result;
    }

    // --- Hilfsfunktionen ---

    private static function keyBytes(string $pub): string
    {
        $lines = preg_split('/\R/', trim($pub));
        $raw   = base64_decode(trim((string) end($lines)), true);
        return ($raw === false) ? '' : $raw;
    }

    private static function sigKeyIdHex(string $sig): ?string
    {
        $lines = preg_split('/\r\n|\n|\r/', $sig);
        $raw   = base64_decode(trim($lines[1] ?? ''), true);
        if ($raw === false || strlen($raw) !== 74) {
            return null;
        }
        return strtoupper(bin2hex(strrev(substr($raw, 2, 8))));
    }

    public static function isSafeRelPath(string $p): bool
    {
        if ($p === '' || $p[0] === '/' || strpbrk($p, "\\:\0") !== false) {
            return false;
        }
        foreach (explode('/', $p) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }
        return true;
    }

    public static function isExcluded(string $path, array $exclude): bool
    {
        foreach ($exclude as $e) {
            $e = (string) $e;
            if ($e === '') {
                continue;
            }
            if (substr($e, -1) === '/' ? strncmp($path, $e, strlen($e)) === 0 : $path === $e) {
                return true;
            }
        }
        return false;
    }

    private static function toDiskPath(string $path, string $adminDir): string
    {
        if ($adminDir !== 'admin' && strncmp($path, 'admin/', 6) === 0) {
            return $adminDir . substr($path, 5);
        }
        return $path;
    }

    private static function toManifestPath(string $rel, string $adminDir): string
    {
        if ($adminDir !== 'admin' && strncmp($rel, $adminDir . '/', strlen($adminDir) + 1) === 0) {
            return 'admin' . substr($rel, strlen($adminDir));
        }
        return $rel;
    }
}
