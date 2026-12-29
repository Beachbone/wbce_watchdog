<?php
/**
 * WBCE Watchdog – lib/WdMinisignVerifier.php
 *
 * Verifies minisign signatures (algorithm ED).
 * Copy of the WBCE Releaser's php/MinisignVerifier.php, class renamed so it can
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

final class WdMinisignVerifier
{
    /** @var string 8 Byte */
    private $keyId;
    /** @var string 32 Byte */
    private $publicKey;

    /**
     * @param string $publicKeyB64 base64( "Ed" || key_id[8] || pk[32] ), auch als
     *                             zweizeilige .pub-Datei mit "untrusted comment"
     */
    public function __construct(string $publicKeyB64)
    {
        $lines = preg_split('/\R/', trim($publicKeyB64));
        $b64   = trim((string) end($lines));
        $raw   = base64_decode($b64, true);
        if ($raw === false || strlen($raw) !== 42 || substr($raw, 0, 2) !== 'Ed') {
            throw new InvalidArgumentException('Ungültiger öffentlicher Schlüssel');
        }
        $this->keyId     = substr($raw, 2, 8);
        $this->publicKey = substr($raw, 10, 32);
    }

    /** Anzeigeform wie bei minisign (16 Hex-Zeichen, little endian) */
    public function keyIdHex(): string
    {
        return strtoupper(bin2hex(strrev($this->keyId)));
    }

    /**
     * Prüft eine Datei. Gibt den trusted comment zurück, bei Fehler null.
     */
    public function verifyFile(string $file, string $sigText): ?string
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $state = sodium_crypto_generichash_init('', SODIUM_CRYPTO_GENERICHASH_BYTES_MAX);
        $fp = fopen($file, 'rb');
        while (!feof($fp)) {
            $chunk = fread($fp, 65536);
            if ($chunk === false) {
                fclose($fp);
                return null;
            }
            sodium_crypto_generichash_update($state, $chunk);
        }
        fclose($fp);
        $hash = sodium_crypto_generichash_final($state, SODIUM_CRYPTO_GENERICHASH_BYTES_MAX);
        return $this->verifyHash($hash, $sigText);
    }

    /** Prüft Daten im Speicher. Gibt den trusted comment zurück, bei Fehler null. */
    public function verifyData(string $data, string $sigText): ?string
    {
        $hash = sodium_crypto_generichash($data, '', SODIUM_CRYPTO_GENERICHASH_BYTES_MAX);
        return $this->verifyHash($hash, $sigText);
    }

    private function verifyHash(string $hash, string $sigText): ?string
    {
        $lines = preg_split('/\r\n|\n|\r/', $sigText);
        if (count($lines) < 4 || strpos($lines[0], 'untrusted comment: ') !== 0) {
            return null;
        }
        $raw = base64_decode(trim($lines[1]), true);
        if ($raw === false || strlen($raw) !== 74 || substr($raw, 0, 2) !== 'ED') {
            return null;   // nur das vorgehashte Verfahren wird akzeptiert
        }
        if (!hash_equals($this->keyId, substr($raw, 2, 8))) {
            return null;   // mit einem anderen Schlüssel signiert
        }
        $sig = substr($raw, 10, 64);

        $prefix = 'trusted comment: ';
        if (strpos($lines[2], $prefix) !== 0) {
            return null;
        }
        $trusted = substr($lines[2], strlen($prefix));
        $global  = base64_decode(trim($lines[3]), true);
        if ($global === false || strlen($global) !== 64) {
            return null;
        }

        if (!sodium_crypto_sign_verify_detached($sig, $hash, $this->publicKey)) {
            return null;
        }
        if (!sodium_crypto_sign_verify_detached($global, $sig . $trusted, $this->publicKey)) {
            return null;
        }
        return $trusted;
    }
}
