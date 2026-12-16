<?php

namespace PHPNomad\SQLite\Integration;

use PDO;
use PDOException;
use PHPNomad\Di\Interfaces\CanReset;
use PHPNomad\Logger\Interfaces\LoggerStrategy;
use RuntimeException;
use Throwable;

/**
 * Single-connection PDO wrapper around a SQLite database file. The DI
 * container binds this as a singleton via factory; tests inject :memory:.
 *
 * SQLite-specific connection tweaks live here so the strategy classes
 * stay focused on query shape, not driver setup.
 */
class Connection implements CanReset
{
    private PDO $pdo;

    /**
     * @param LoggerStrategy|null $logger Receives a warning when reset() rolls back a transaction or reopens the connection.
     */
    public function __construct(private string $dsn = 'sqlite::memory:', private ?LoggerStrategy $logger = null)
    {
        $this->pdo = $this->open();
    }

    /**
     * Prepares the connection for the next request in a long-running worker.
     *
     * A healthy connection stays open. An open transaction is rolled back and
     * logged, because it belongs to a request that has ended. If the
     * connection no longer answers `SELECT 1`, it is reopened from the same
     * DSN. An in-memory database cannot survive a reopen, so a failed
     * in-memory connection comes back empty.
     */
    public function reset(): void
    {
        try {
            $this->pdo->query('SELECT 1')->fetchColumn();

            if ($this->pdo->inTransaction()) {
                $this->warn('A database transaction was still open when the request ended. Rolling it back.');
                $this->pdo->rollBack();
            }

            return;
        } catch (Throwable) {
            // The connection is unusable. Open a new one below.
        }

        $this->warn('Database connection stopped answering between requests. Reopening it.');

        try {
            $this->pdo = $this->open();
        } catch (Throwable $e) {
            // Keep the old handle. The next query fails with its own error.
            $this->warn('Could not reopen the database connection: ' . $e->getMessage());
        }
    }

    private function open(): PDO
    {
        $dsn = $this->dsn;

        try {
            $pdo = new PDO($dsn, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException("Failed to open SQLite database [{$dsn}]: {$e->getMessage()}", 0, $e);
        }

        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');

        return $pdo;
    }

    private function warn(string $message): void
    {
        try {
            $this->logger?->warning($message);
        } catch (Throwable) {
            // Logging must never break the reset.
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function lastInsertId(): string
    {
        return $this->pdo->lastInsertId();
    }
}
