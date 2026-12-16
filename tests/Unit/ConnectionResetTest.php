<?php

namespace PHPNomad\SQLite\Integration\Tests\Unit;

use PHPNomad\Di\Interfaces\CanReset;
use PHPNomad\Logger\Interfaces\LoggerStrategy;
use PHPNomad\SQLite\Integration\Connection;
use PHPNomad\SQLite\Integration\Tests\TestCase;

class ConnectionResetTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'sqlreset_');
    }

    protected function tearDown(): void
    {
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function test_it_implements_can_reset(): void
    {
        $this->assertInstanceOf(CanReset::class, new Connection());
    }

    public function test_reset_keeps_a_healthy_connection(): void
    {
        $connection = new Connection('sqlite:' . $this->file);
        $pdo = $connection->pdo();

        $connection->reset();

        $this->assertSame($pdo, $connection->pdo());
    }

    public function test_reset_keeps_in_memory_data(): void
    {
        $connection = new Connection('sqlite::memory:');
        $connection->execute('CREATE TABLE t (id INTEGER)');
        $connection->execute('INSERT INTO t VALUES (1)');

        $connection->reset();

        $this->assertCount(1, $connection->select('SELECT * FROM t'));
    }

    public function test_reset_rolls_back_an_open_transaction_and_logs_it(): void
    {
        $logger = new RecordingLogger();
        $connection = new Connection('sqlite:' . $this->file, $logger);
        $connection->execute('CREATE TABLE t (id INTEGER)');
        $pdo = $connection->pdo();
        $pdo->beginTransaction();
        $connection->execute('INSERT INTO t VALUES (1)');

        $connection->reset();

        $this->assertSame($pdo, $connection->pdo());
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame([], $connection->select('SELECT * FROM t'));
        $this->assertCount(1, $logger->warnings);
    }

    public function test_reset_reopens_a_connection_that_stopped_answering(): void
    {
        $logger = new RecordingLogger();
        $connection = new Connection('sqlite:' . $this->file, $logger);
        $pdo = $connection->pdo();
        $this->breakConnection($connection);

        $connection->reset();

        $this->assertNotSame($pdo, $connection->pdo());
        $this->assertSame(1, (int) $connection->select('SELECT 1 AS v')[0]['v']);
        $this->assertCount(1, $logger->warnings);
    }

    /** Replaces the PDO with one whose query() always fails, as a dead handle does. */
    private function breakConnection(Connection $connection): void
    {
        $dead = new class ('sqlite::memory:') extends \PDO {
            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                throw new \PDOException('database disk image is malformed');
            }
        };
        (function () use ($dead): void {
            $this->pdo = $dead;
        })->call($connection);
    }
}

final class RecordingLogger implements LoggerStrategy
{
    /** @var list<string> */
    public array $warnings = [];

    public function emergency(string $message, array $context = []): void {}
    public function alert(string $message, array $context = []): void {}
    public function critical(string $message, array $context = []): void {}
    public function error(string $message, array $context = []): void {}
    public function warning(string $message, array $context = []): void { $this->warnings[] = $message; }
    public function notice(string $message, array $context = []): void {}
    public function info(string $message, array $context = []): void {}
    public function debug(string $message, array $context = []): void {}
    public function logException(\Exception $e, string $message = '', array $context = [], string $level = null) {}
}
