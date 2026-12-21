<?php

/**
 * This file is part of milpa/webhooks.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/webhooks
 */

declare(strict_types=1);

namespace Milpa\Webhooks;

use Psr\Clock\ClockInterface;

/** Coordinate processes on one host through a private local SQLite file. Opening is lazy. */
final class SqliteReplayStore implements ReplayStoreInterface
{
    private ?\PDO $pdo = null;
    private bool $initialized = false;

    /** Configure an absolute path, a simple unqualified identifier and a bounded lock wait. */
    public function __construct(
        private readonly string $path,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly string $table = 'webhook_replays',
        private readonly int $busyTimeoutMs = 3000,
    ) {
        if (!str_starts_with($path, '/') || trim($path) !== $path || preg_match('~[\x00-\x1f\x7f]|//|/\.{1,2}(?:/|$)|/$~D', $path)) {
            throw new \InvalidArgumentException('Expected an absolute SQLite file path.');
        }
        if (!preg_match('/\A(?!sqlite_)[a-z_][a-z0-9_]{0,62}\z/i', $table)) {
            throw new \InvalidArgumentException('Invalid SQLite table name.');
        }
        if ($busyTimeoutMs < 0 || $busyTimeoutMs > 60000) {
            throw new \InvalidArgumentException('Invalid SQLite busy timeout.');
        }
    }

    /** {@inheritDoc} */
    public function record(string $key, int $ttlSeconds): bool
    {
        ReplayWindow::validate($key, $ttlSeconds);
        $db = $this->connection();
        $db->exec('BEGIN IMMEDIATE');
        try {
            [$now, $expires] = ReplayWindow::interval($this->clock, $ttlSeconds);
            if (!$this->initialized) {
                $this->schema($db);
            }
            $db->prepare("DELETE FROM \"{$this->table}\" WHERE expires_at <= ?")->execute([$now]);
            $insert = $db->prepare(<<<SQL
                INSERT INTO "{$this->table}" (digest, expires_at)
                VALUES (?, ?) ON CONFLICT(digest) DO NOTHING
                SQL);
            $insert->execute([$key, $expires]);
            $first = $insert->rowCount() === 1;
            $db->exec('COMMIT');
            $this->initialized = true;

            return $first;
        } catch (\Throwable $failure) {
            try {
                $db->exec('ROLLBACK');
            } catch (\PDOException) {
                // A trigger can already have rolled back. Reopen before the next attempt.
                $this->pdo = null;
                $this->initialized = false;
            }

            throw $failure;
        }
    }

    /** A second worker may finish creating the directory between the two checks. */
    private function connection(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $parent = \dirname($this->path);
        if (!is_dir($parent) && !@mkdir($parent, 0o700, true) && !is_dir($parent)) {
            throw new \RuntimeException('Cannot create the replay directory.');
        }
        $db = new \PDO('sqlite:' . $this->path, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout = ' . $this->busyTimeoutMs);

        return $this->pdo = $db;
    }

    /** Create the key and expiration indexes under the first write lock. */
    private function schema(\PDO $db): void
    {
        $db->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS "{$this->table}" (
                digest TEXT PRIMARY KEY NOT NULL,
                expires_at INTEGER NOT NULL CHECK (typeof(expires_at) = 'integer')
            ) WITHOUT ROWID
            SQL);
        $db->exec("CREATE INDEX IF NOT EXISTS \"{$this->table}_expiry\" ON \"{$this->table}\"(expires_at)");
    }
}
