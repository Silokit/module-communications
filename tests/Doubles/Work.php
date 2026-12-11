<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Doubles;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Audit\AuditWriter;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Event\Outbox;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Policy\Effect;

/**
 * Core's unit of work, in memory: the records, audit and outbox written inside run() commit together,
 * or are all rolled back when the work throws. Counts how many units of work ran, so tests can show no
 * provider call happens inside one.
 */
final class Work implements SiloWork
{
    /** @var list<array{action: string, resource_id: ?string, result: AuditResult, reason: ?string, before: ?array, after: ?array}> */
    public array $audit = [];
    /** @var list<EventEnvelope> */
    public array $events = [];
    public bool $open = false;

    public function __construct(private readonly InMemoryMessageRecords $records)
    {
    }

    public function run(SiloContext $context, callable $work): mixed
    {
        $snapshot = $this->records->snapshot();
        $tx = new class ($this) implements WorkTransaction, AuditWriter, Outbox {
            public array $audit = [];
            public array $events = [];

            public function __construct(private readonly Work $work)
            {
            }

            public function connection(): \PDO
            {
                throw new \LogicException('No database in unit tests.');
            }

            public function audit(): AuditWriter
            {
                return $this;
            }

            public function outbox(): Outbox
            {
                return $this;
            }

            public function record(SiloContext $context, string $action, string $resourceType, ?string $resourceId, AuditResult $result,
                ?string $reason = null, ?array $before = null, ?array $after = null, ?Effect $decision = null, ?string $policyVersion = null): string
            {
                $this->audit[] = ['action' => $action, 'resource_type' => $resourceType, 'resource_id' => $resourceId, 'result' => $result,
                    'reason' => $reason, 'before' => $before, 'after' => $after];

                return 'aud_' . str_pad((string) \count($this->audit), 26, '0', STR_PAD_LEFT);
            }

            public function add(EventEnvelope $event): void
            {
                $this->events[] = $event;
            }
        };
        $this->open = true;
        try {
            $result = $work($tx);
        } catch (\Throwable $e) {
            $this->records->restore($snapshot);

            throw $e;
        } finally {
            $this->open = false;
        }
        array_push($this->audit, ...$tx->audit);
        array_push($this->events, ...$tx->events);

        return $result;
    }

    /** @return list<string> */
    public function eventTypes(): array
    {
        return array_map(static fn (EventEnvelope $e): string => $e->type, $this->events);
    }

    public function runIdempotent(SiloContext $context, string $operation, IdempotencyKey $key, array|\stdClass $request, callable $work): array
    {
        throw new \LogicException('Not used by this module (D55).');
    }
}
