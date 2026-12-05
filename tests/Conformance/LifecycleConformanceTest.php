<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Conformance;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use SiloKit\Communications\MessageQueue;
use SiloKit\Communications\Sealer;
use SiloKit\Communications\Tests\Doubles\Authorizer;
use SiloKit\Communications\Tests\Doubles\Clock;
use SiloKit\Communications\Tests\Doubles\Contexts;
use SiloKit\Communications\Tests\Doubles\InMemoryMessageRecords;
use SiloKit\Communications\Tests\Doubles\ScriptedTransport;
use SiloKit\Communications\Tests\Doubles\Work;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

/**
 * The module against the pinned contracts: Silo migration 0001 allows exactly the transitions of
 * lifecycle `message`; the queue only ever makes those; every message it returns is a valid
 * communications/message and every event it publishes valid MessageSent/MessageClosed data.
 */
final class LifecycleConformanceTest extends ContractsTestCase
{
    /** @return list<array{0: string, 1: string}> */
    private static function machine(): array
    {
        return array_map(static fn (array $t): array => [$t['from'], $t['to']], self::yaml('state-machines/message.v1.yaml')['transitions']);
    }

    public function testTheMigrationTriggerAllowsExactlyTheLifecycle(): void
    {
        $sql = (string) file_get_contents(\dirname(__DIR__, 2) . '/database/migrations/silo/0001_messages.sql');
        self::assertSame(1, preg_match('/\(OLD\.status, NEW\.status\) NOT IN \((.*?)\) THEN/s', $sql, $m));
        preg_match_all("/\\('([a-z_]+)', '([a-z_]+)'\\)/", $m[1], $pairs, PREG_SET_ORDER);
        $trigger = array_map(static fn (array $p): array => [$p[1], $p[2]], $pairs);
        $machine = array_values(array_unique(self::machine(), SORT_REGULAR));
        sort($trigger);
        sort($machine);
        self::assertSame($machine, $trigger);

        preg_match("/status IN \\('sent', 'given_up', 'expired', 'suppressed', 'dropped'\\)\\) = \\(closed_at IS NOT NULL\\)/", $sql, $closed);
        self::assertNotEmpty($closed);
        $terminal = self::yaml('state-machines/message.v1.yaml')['terminal'];
        sort($terminal);
        self::assertSame(['dropped', 'expired', 'given_up', 'sent', 'suppressed'], $terminal, 'closed_at marks exactly the terminal states');
    }

    public function testTheQueueOnlyMovesAlongTheLifecycleAndEmitsValidDocuments(): void
    {
        $records = new InMemoryMessageRecords();
        $records->transitions = self::machine();
        $work = new Work($records);
        $clock = new Clock('2026-12-04T10:00:00Z');
        $sms = new ScriptedTransport('sms', $work);
        $email = new ScriptedTransport('email', $work);
        $queue = new MessageQueue($work, new Authorizer(), $clock, $records, new Sealer(['k1' => str_repeat('s', 32)], 'k1'), str_repeat('f', 32), [$sms, $email]);
        $app = Contexts::service('SILO-CONF');
        $key = static fn (): IdempotencyKey => IdempotencyKey::of('conformance-' . bin2hex(random_bytes(8)));
        $tick = static fn () => $clock->set($clock->now()->value->modify('+1 second')->format('Y-m-d\TH:i:s\Z')); // a fixed order
        $send = static fn (array $over = []): array => [$tick(), $queue->send($app, $over + ['channel' => 'sms', 'category' => 'operational', 'purpose' => 'order_ready',
            'recipient' => '+27821234589', 'content' => ['text' => 'Ready.'], 'subject_ref' => ['ref_type' => 'order', 'ref_id' => '7'], 'expires_at' => null], $key())][1];

        $documents = [];
        $queue->setSettings($app, ['daily_cap' => 3, 'retention_days' => 30, 'reason' => 'Conformance.'], $key());
        $documents[] = $send();                                                        // sent
        $documents[] = $send(['expires_at' => '2026-12-04T10:01:00Z']);                // retrying, then expired
        $documents[] = $send();                                                        // retrying, then sent
        $documents[] = $send();                                                        // suppressed (cap 3)
        $documents[] = $send(['channel' => 'email', 'recipient' => 'a@b.example', 'content' => ['subject' => 's', 'text' => 't', 'html' => null]]);
        $records->rows[$documents[4]['message_id']]['purpose'] = 'tampered';          // dropped
        $sms->failNext = 0;
        $queue->deliverDue($app, 1);
        $sms->failNext = 2;
        $queue->deliverDue($app);
        $clock->set('2026-12-04T10:04:06Z');
        $queue->deliverDue($app);
        $given = $send(['recipient' => '+27820000001']);
        $sms->failNext = 5;
        for ($i = 0; $i < 6; $i++) {
            $queue->deliverDue($app);
            $clock->set($clock->now()->value->modify('+1 hour')->format('Y-m-d\TH:i:s\Z'));
        }
        $documents[] = $given;

        $statuses = array_count_values(array_column($records->rows, 'status'));
        ksort($statuses);
        self::assertSame(['dropped' => 1, 'expired' => 1, 'given_up' => 1, 'sent' => 2, 'suppressed' => 1], $statuses, json_encode($records->moves));
        $moves = array_values(array_unique($records->moves, SORT_REGULAR));
        foreach ($moves as $move) {
            self::assertContains($move, self::machine());
        }

        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', self::dir() . '/');
        $check = function (mixed $doc, string $schema) use ($v): void {
            $r = $v->validate(json_decode(json_encode($doc)), "https://silokit.local/contracts/{$schema}");
            self::assertTrue($r->isValid(), $schema . ' ' . json_encode($r->error() === null ? [] : (new ErrorFormatter())->format($r->error())) . ' ' . json_encode($doc));
        };
        foreach (array_merge($documents, array_map(static fn (array $r): array => array_diff_key($r, array_flip(\SiloKit\Communications\MessageRecords::INTERNAL)), $records->rows)) as $doc) {
            $check($doc, 'schemas/communications/message.schema.json');
        }
        self::assertNotEmpty($work->events);
        foreach ($work->events as $event) {
            $check($event->data, "events/{$event->type}.v{$event->version}.schema.json");
            self::assertSame('message', $event->aggregateType);
        }
        $check(['daily_cap' => 3, 'retention_days' => 30, 'reason' => 'Conformance.'], 'schemas/communications/settings.schema.json');
    }
}
