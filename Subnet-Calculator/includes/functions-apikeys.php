<?php

declare(strict_types=1);

// coerce_int()/coerce_string() (functions-util.php) narrow SQLite row reads
// here; load them so this module works from every entry point, not only those
// that happen to require functions-util.php first (e.g. bin/sc-audit-purge.php).
// phpcs:disable PSR1.Files.SideEffects -- dependency load for coerce_* helpers.
require_once __DIR__ . '/functions-util.php';
// phpcs:enable PSR1.Files.SideEffects

// SQLite-backed API key management (v2.12.0, #297).
//
// Tokens are minted as `sk_live_` + 32 hex characters and stored only as a
// bcrypt hash (PASSWORD_BCRYPT). The first 8 hex chars are also stored in a
// non-secret `prefix` column so the admin UI can identify keys without
// touching the hash. The plaintext token is shown to the operator exactly
// once at creation.
//
// The verify path looks the prefix up first to keep the bcrypt cost bounded
// regardless of how many keys exist.

const APIKEY_TOKEN_PREFIX  = 'sk_live_';
const APIKEY_RAND_HEX_LEN  = 32; // 16 random bytes, hex-encoded
const APIKEY_PUBLIC_PREFIX = 8;  // first 8 of the hex tail shown in the UI
const APIKEY_NAME_MAX      = 128;

/**
 * Open (and migrate) the SQLite database used for API keys.
 *
 * @throws \RuntimeException if the schema cannot be applied
 */
function apikey_db_open(string $path): \SQLite3
{
    $db = new \SQLite3($path);
    $db->enableExceptions(true);
    $db->busyTimeout(3000);

    $db->exec(
        'CREATE TABLE IF NOT EXISTS api_keys (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            name         TEXT    NOT NULL,
            prefix       TEXT    NOT NULL,
            token_hash   TEXT    NOT NULL,
            created_at   INTEGER NOT NULL,
            last_used_at INTEGER,
            revoked_at   INTEGER
        );
        CREATE INDEX IF NOT EXISTS idx_api_keys_prefix ON api_keys(prefix);'
    );

    // v3.0.0 (#312) — per-key rate-limit override. Backfilled NULL on
    // existing rows so they continue to inherit the global setting.
    apikey_migrate_add_rate_limit($db);

    return $db;
}

/**
 * Idempotent migration: add the `rate_limit_rpm` column if it is missing.
 * Safe to call on every open — costs a single PRAGMA query when present.
 */
function apikey_migrate_add_rate_limit(\SQLite3 $db): void
{
    $res = $db->query("PRAGMA table_info('api_keys')");
    if ($res === false) {
        // Hard-fail rather than continue: silently returning here would let
        // a partially-applied migration ship and crash later when other
        // code reads rate_limit_rpm. The caller (apikey_db_open) wraps
        // open + migrate, so a thrown exception surfaces deterministically.
        throw new \RuntimeException('apikey migration failed: ' . $db->lastErrorMsg());
    }
    $hasColumn = false;
    while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
        if (coerce_string($row['name'] ?? '') === 'rate_limit_rpm') {
            $hasColumn = true;
            break;
        }
    }
    if (!$hasColumn) {
        // ALTER TABLE ... ADD COLUMN is fully supported on SQLite >= 3.2.
        $db->exec('ALTER TABLE api_keys ADD COLUMN rate_limit_rpm INTEGER');
    }
}

/**
 * Mint a new API key.
 *
 * Returns ['id' => int, 'token' => string, 'prefix' => string]. The plaintext
 * token is only ever returned from this function — it is never readable from
 * the database after this point.
 *
 * @return array{id:int, token:string, prefix:string, name:string, created_at:int, rate_limit_rpm:?int}
 * @throws InvalidArgumentException on empty / oversized name
 * @throws \RuntimeException        on prepare failure
 *
 * Note: PHP 8.0+ password_hash() always returns a string for valid inputs
 * (the historical `false` return was removed); we therefore do not guard
 * against a hash failure on the happy path.
 */
function apikey_create(\SQLite3 $db, string $name, ?int $rateLimitRpm = null): array
{
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('API key name is required.');
    }
    if (strlen($name) > APIKEY_NAME_MAX) {
        throw new InvalidArgumentException('API key name exceeds ' . APIKEY_NAME_MAX . ' characters.');
    }
    if ($rateLimitRpm !== null && $rateLimitRpm < 0) {
        throw new InvalidArgumentException('Rate limit (RPM) must be 0 (unlimited) or a positive integer.');
    }

    $hex    = bin2hex(random_bytes(APIKEY_RAND_HEX_LEN / 2));
    $token  = APIKEY_TOKEN_PREFIX . $hex;
    $prefix = substr($hex, 0, APIKEY_PUBLIC_PREFIX);
    $hash = password_hash($token, PASSWORD_BCRYPT);
    $now  = time();
    $stmt = $db->prepare(
        'INSERT INTO api_keys (name, prefix, token_hash, created_at, rate_limit_rpm)
         VALUES (:name, :prefix, :hash, :ts, :rpm)'
    );
    if ($stmt === false) {
        throw new \RuntimeException('Failed to prepare insert.');
    }
    $stmt->bindValue(':name', $name, SQLITE3_TEXT);
    $stmt->bindValue(':prefix', $prefix, SQLITE3_TEXT);
    $stmt->bindValue(':hash', $hash, SQLITE3_TEXT);
    $stmt->bindValue(':ts', $now, SQLITE3_INTEGER);
    $stmt->bindValue(
        ':rpm',
        $rateLimitRpm,
        $rateLimitRpm === null ? SQLITE3_NULL : SQLITE3_INTEGER
    );
    $stmt->execute();

    return [
        'id'             => (int)$db->lastInsertRowID(),
        'token'          => $token,
        'prefix'         => $prefix,
        'name'           => $name,
        'created_at'     => $now,
        'rate_limit_rpm' => $rateLimitRpm,
    ];
}

/**
 * Verify a presented Bearer token against the api_keys table.
 *
 * Returns the matching row's safe fields when the token is valid and active;
 * null otherwise. Implementation intentionally probes every active key with
 * a matching prefix so that prefix collisions (extremely unlikely but
 * possible after manual edits) still resolve correctly.
 *
 * @return array{id:int, name:string, prefix:string, created_at:int, last_used_at:?int, rate_limit_rpm:?int}|null
 */
function apikey_verify(\SQLite3 $db, string $token): ?array
{
    if (!str_starts_with($token, APIKEY_TOKEN_PREFIX)) {
        return null;
    }
    $hex = substr($token, strlen(APIKEY_TOKEN_PREFIX));
    if (!preg_match('/^[a-f0-9]{' . APIKEY_RAND_HEX_LEN . '}$/', $hex)) {
        return null;
    }
    $prefix = substr($hex, 0, APIKEY_PUBLIC_PREFIX);

    $stmt = $db->prepare(
        'SELECT id, name, prefix, token_hash, created_at, last_used_at, rate_limit_rpm
         FROM api_keys
         WHERE prefix = :p AND revoked_at IS NULL'
    );
    if ($stmt === false) {
        return null;
    }
    $stmt->bindValue(':p', $prefix, SQLITE3_TEXT);
    $res = $stmt->execute();
    if ($res === false) {
        return null;
    }
    while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
        if (password_verify($token, coerce_string($row['token_hash']))) {
            return [
                'id'             => coerce_int($row['id']),
                'name'           => coerce_string($row['name']),
                'prefix'         => coerce_string($row['prefix']),
                'created_at'     => coerce_int($row['created_at']),
                'last_used_at'   => $row['last_used_at'] !== null ? coerce_int($row['last_used_at']) : null,
                'rate_limit_rpm' => $row['rate_limit_rpm'] !== null ? coerce_int($row['rate_limit_rpm']) : null,
            ];
        }
    }
    return null;
}

/**
 * List API keys (newest first) without ever returning the hash.
 *
 * @return array<int, array{
 *     id:int, name:string, prefix:string,
 *     created_at:int, last_used_at:?int, revoked_at:?int,
 *     rate_limit_rpm:?int
 * }>
 */
function apikey_list(\SQLite3 $db): array
{
    // Throws \SQLite3Exception on prepare/execute failure (db has
    // enableExceptions(true) set in apikey_db_open). Callers must
    // surface errors — silently returning [] would mask DB failures.
    $res = $db->query(
        'SELECT id, name, prefix, created_at, last_used_at, revoked_at, rate_limit_rpm
         FROM api_keys
         ORDER BY id DESC'
    );
    if ($res === false) {
        throw new \RuntimeException('Failed to list API keys.');
    }
    $rows = [];
    while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
        $rows[] = [
            'id'             => coerce_int($r['id']),
            'name'           => coerce_string($r['name']),
            'prefix'         => coerce_string($r['prefix']),
            'created_at'     => coerce_int($r['created_at']),
            'last_used_at'   => $r['last_used_at']   !== null ? coerce_int($r['last_used_at'])   : null,
            'revoked_at'     => $r['revoked_at']     !== null ? coerce_int($r['revoked_at'])     : null,
            'rate_limit_rpm' => $r['rate_limit_rpm'] !== null ? coerce_int($r['rate_limit_rpm']) : null,
        ];
    }
    return $rows;
}

/**
 * Return true when an active (non-revoked) API key with the given id exists.
 * Distinguishes "missing" (404) from "no-op" (200) on idempotent PATCH paths.
 *
 * @throws \RuntimeException on prepare/execute failure
 */
function apikey_exists(\SQLite3 $db, int $id): bool
{
    // Throw on prepare/execute failure so callers can surface a 500 instead
    // of treating a DB error as "key not found" (which would mask real
    // failures behind a 404 on idempotent PATCH paths).
    $stmt = $db->prepare('SELECT 1 FROM api_keys WHERE id = :id AND revoked_at IS NULL LIMIT 1');
    if ($stmt === false) {
        throw new \RuntimeException('Failed to prepare apikey_exists statement.');
    }
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $res = $stmt->execute();
    if ($res === false) {
        throw new \RuntimeException('Failed to execute apikey_exists statement.');
    }
    return $res->fetchArray(SQLITE3_NUM) !== false;
}

/**
 * Set or clear the per-key RPM override. Pass null to revert to the
 * global default. Returns true if the row existed and was active, false
 * otherwise — matches apikey_revoke()'s convention so the admin UI can
 * distinguish "no such key" from "DB error" (the latter throws).
 *
 * @throws InvalidArgumentException for negative RPM
 * @throws \RuntimeException        on prepare failure
 */
function apikey_set_rate_limit(\SQLite3 $db, int $id, ?int $rpm): bool
{
    if ($rpm !== null && $rpm < 0) {
        throw new InvalidArgumentException('Rate limit (RPM) must be 0 (unlimited) or a positive integer.');
    }
    $stmt = $db->prepare(
        'UPDATE api_keys SET rate_limit_rpm = :rpm
         WHERE id = :id AND revoked_at IS NULL'
    );
    if ($stmt === false) {
        throw new \RuntimeException('Failed to prepare rate-limit update.');
    }
    $stmt->bindValue(':rpm', $rpm, $rpm === null ? SQLITE3_NULL : SQLITE3_INTEGER);
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $stmt->execute();
    return $db->changes() > 0;
}

/**
 * Mark an API key as revoked. Returns true if the row existed and was active,
 * false if it did not exist or was already revoked. Throws \RuntimeException
 * on DB error so callers can distinguish "no such key" (false) from
 * "DB failure" (exception) — important on a security-sensitive admin screen.
 */
function apikey_revoke(\SQLite3 $db, int $id): bool
{
    $stmt = $db->prepare(
        'UPDATE api_keys
         SET revoked_at = :ts
         WHERE id = :id AND revoked_at IS NULL'
    );
    if ($stmt === false) {
        throw new \RuntimeException('Failed to prepare revoke statement.');
    }
    $stmt->bindValue(':ts', time(), SQLITE3_INTEGER);
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $stmt->execute();
    return $db->changes() > 0;
}

/**
 * Update last_used_at to the current time. Best-effort — silently no-op
 * if the row no longer exists.
 */
function apikey_record_use(\SQLite3 $db, int $id): void
{
    $stmt = $db->prepare('UPDATE api_keys SET last_used_at = :ts WHERE id = :id');
    if ($stmt === false) {
        return;
    }
    $stmt->bindValue(':ts', time(), SQLITE3_INTEGER);
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $stmt->execute();
}
