<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

/**
 * SQLite database connection and automatic schema initialization.
 *
 * Using SQLite via PDO means:
 * - Zero external DB setup for anyone cloning the repo (database auto-creates on first run).
 * - All queries use parameterized prepared statements to prevent SQL injection.
 */
final class Database
{
    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        if ($dbPath !== ':memory:') {
            $dir = dirname($dbPath);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException("Could not create data directory: {$dir}");
            }
        }

        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Disable emulated prepares so SQLite binds parameters natively
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        // Enforce foreign key cascades (deleting a note deletes its child action items)
        $this->pdo->exec('PRAGMA foreign_keys = ON;');
        $this->migrate();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Create required tables and indexes if they do not exist yet.
     */
    private function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS notes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                source_type TEXT NOT NULL DEFAULT 'meeting',
                raw_text TEXT NOT NULL,
                summary TEXT NOT NULL,
                key_decisions TEXT NOT NULL DEFAULT '[]',
                created_at TEXT NOT NULL
            );

            CREATE TABLE IF NOT EXISTS action_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                note_id INTEGER NOT NULL,
                task TEXT NOT NULL,
                owner TEXT NULL,
                due_date TEXT NULL,
                due_date_raw TEXT NULL,
                priority TEXT NOT NULL DEFAULT 'medium',
                priority_reason TEXT NULL,
                category TEXT NOT NULL DEFAULT 'General',
                status TEXT NOT NULL DEFAULT 'open',
                needs_triage INTEGER NOT NULL DEFAULT 0,
                triage_reason TEXT NULL,
                created_at TEXT NOT NULL,
                completed_at TEXT NULL,
                FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE
            );

            -- Tracks recent AI extraction requests per client IP to protect free-tier API quota
            CREATE TABLE IF NOT EXISTS rate_limits (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                client_key TEXT NOT NULL,
                created_at INTEGER NOT NULL
            );

            CREATE INDEX IF NOT EXISTS idx_action_items_status ON action_items(status);
            CREATE INDEX IF NOT EXISTS idx_action_items_due_date ON action_items(due_date);
            CREATE INDEX IF NOT EXISTS idx_action_items_triage ON action_items(needs_triage);
            CREATE INDEX IF NOT EXISTS idx_rate_limits_lookup ON rate_limits(client_key, created_at);
        SQL);
    }
}
