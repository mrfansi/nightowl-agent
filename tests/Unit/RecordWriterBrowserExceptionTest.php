<?php

namespace NightOwl\Tests\Unit;

use NightOwl\Agent\AlertNotifier;
use NightOwl\Agent\RecordWriter;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Exceptions reported by a browser (execution_source = 'browser') still become
 * issues, but tagged subtype 'browser' and never alerted on — a noisy frontend
 * must not page anyone the way a server exception does.
 */
final class RecordWriterBrowserExceptionTest extends TestCase
{
    /** @var list<array{sql: string, params: array<string, mixed>|null}> */
    private array $executed = [];

    private function fakePdo(): PDO
    {
        $log = &$this->executed;

        return new class($log) extends PDO
        {
            public function __construct(private array &$log) {}

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                return new class($query, $this->log) extends PDOStatement
                {
                    public function __construct(private string $sql, private array &$log) {}

                    public function execute(?array $params = null): bool
                    {
                        $this->log[] = ['sql' => $this->sql, 'params' => $params];

                        return true;
                    }

                    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        return false; // snapshot: every group is a new issue
                    }
                };
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                return false; // rollup probes fail closed: rollups skipped
            }

            public function inTransaction(): bool
            {
                return true; // serve cached column limits, no catalog probe
            }
        };
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} issue upserts, queued notifications
     */
    private function write(array $records): array
    {
        $notifier = new AlertNotifier;
        $writer = new RecordWriter('127.0.0.1', 5432, 'x', 'x', 'x', notifier: $notifier, storageV2Config: false);

        $pdo = new \ReflectionProperty($writer, 'pdo');
        $pdo->setValue($writer, $this->fakePdo());

        (new \ReflectionMethod($writer, 'writeExceptions'))->invoke($writer, $records);

        $issues = array_values(array_filter(
            $this->executed,
            fn (array $e): bool => str_contains($e['sql'], 'INSERT INTO nightowl_issues'),
        ));
        $pending = new \ReflectionProperty($notifier, 'pendingNotifications');

        return [$issues, $pending->getValue($notifier)];
    }

    private function record(string $source, string $group): array
    {
        return [
            '_group' => $group,
            'trace_id' => 'trace-'.$group,
            'timestamp' => 1765270000,
            'execution_source' => $source,
            'class' => 'TypeError',
            'message' => 'x is undefined',
            'file' => '/app/page.js',
            'line' => 3,
        ];
    }

    public function testBrowserGroupUpsertsIssueWithBrowserSubtypeAndQueuesNothing(): void
    {
        [$issues, $pending] = $this->write([$this->record('browser', str_repeat('a', 32))]);

        $this->assertCount(1, $issues);
        $this->assertSame('browser', $issues[0]['params']['subtype']);
        $this->assertSame('exception', $issues[0]['params']['type']);
        $this->assertSame([], $pending);
    }

    public function testRequestGroupInSameBatchStillQueuesItsNotification(): void
    {
        $browser = str_repeat('a', 32);
        $request = str_repeat('b', 32);

        [$issues, $pending] = $this->write([
            $this->record('browser', $browser),
            $this->record('request', $request),
        ]);

        $subtypes = array_column(array_column($issues, 'params'), 'subtype', 'group_hash');
        $this->assertSame('browser', $subtypes[$browser]);
        $this->assertNull($subtypes[$request]);

        $this->assertCount(1, $pending);
        $this->assertSame([$request.'|production'], $pending[0]['newHashes']);
        $this->assertSame([$request.'|production'], array_keys($pending[0]['issueGroups']));
    }

    public function testConflictClauseNeverRewritesAnExistingIssueSubtype(): void
    {
        $this->write([$this->record('browser', str_repeat('a', 32))]);

        $sql = $this->executed[array_key_last(array_filter(
            $this->executed,
            fn (array $e): bool => str_contains($e['sql'], 'INSERT INTO nightowl_issues'),
            ARRAY_FILTER_USE_BOTH,
        ))]['sql'];

        $this->assertStringContainsString('ON CONFLICT', $sql);
        $this->assertStringNotContainsString('subtype = ', $sql);
    }
}
