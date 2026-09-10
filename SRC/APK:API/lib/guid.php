<?php
/**
 * UUIDv7 <-> BINARY(16), and the rule that this tier never mints one.
 *
 * IDENTITY IS THE CALLER'S. The schema's own header states it: every key is a
 * UUIDv7 generated before the INSERT, because AUTO_INCREMENT/IDENTITY each
 * count on their own and the same delta captured into the MariaDB, PostgreSQL
 * and SQL Server mirrors would carry three different ids. A client-minted GUID
 * is the same value in all three. So this file VALIDATES and PACKS; the only
 * mint here is apk_uuid7() and it exists for tests and the installer's seed
 * rows, never for a delta arriving over HTTP.
 *
 * STORED AS BINARY(16), NOT AS A STRING. BINARY compares left to right, so a
 * UUIDv7 sorts by time and the primary key index is also the timeline index.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

/* Text UUID -> 16 raw bytes, or null when it is not one. Accepts the canonical
   hyphenated form and the bare 32-hex form; rejects everything else rather
   than letting a malformed id become a silently truncated key. */
function apk_guid_pack($text) {
    if (!is_string($text)) return null;
    $hex = strtolower(str_replace('-', '', trim($text)));
    if (!preg_match('/^[0-9a-f]{32}$/', $hex)) return null;
    return pack('H*', $hex);
}

function apk_guid_text($binary) {
    if ($binary === null || $binary === '') return null;
    $hex = bin2hex($binary);
    if (strlen($hex) !== 32) return null;
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
         . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

/* Pack or die with a 400 naming the field. A FK violation on a bad GUID would
   otherwise surface as an anonymous 500 three statements later. */
function apk_guid_require($text, $field) {
    $packed = apk_guid_pack($text);
    if ($packed === null) {
        apk_fail(400, "$field is not a UUID", array('value' => is_string($text) ? $text : gettype($text)));
    }
    return $packed;
}

/* A UUIDv7: 48 bits of Unix milliseconds, then version/variant, then random.
   The leading timestamp is what makes the key monotonic, so inserts land at the
   right-hand edge of the B-tree instead of scattering across it. */
function apk_uuid7() {
    $ms = (int) floor(microtime(true) * 1000);
    $bytes = pack('J', $ms);            // 8 bytes, big-endian
    $bytes = substr($bytes, 2);         // keep the low 48 bits
    $bytes .= random_bytes(10);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);   // version 7
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);   // RFC 4122 variant
    return $bytes;
}

/* The 32-byte hash the schema keys topics and values by. sha256 raw, never hex:
   the columns are BINARY(32) and a hex string would not fit. */
function apk_hash32($text) {
    return hash('sha256', (string) $text, true);
}
