<?php

declare(strict_types=1);

namespace SiloKit\Communications;

use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Identity\ErasureReport;
use SiloKit\Contracts\Identity\ErasureSubject;
use SiloKit\Contracts\Identity\PersonEraser;

/** Rule communications.erasure (D68), Silo scope: see MessageQueue::erasePerson(). */
final class CommunicationsPersonEraser implements PersonEraser
{
    public function __construct(private readonly MessageQueue $queue)
    {
    }

    public function name(): string
    {
        return 'module:communications';
    }

    public function scope(): string
    {
        return self::SILO;
    }

    public function erase(WorkTransaction $tx, ErasureSubject $subject): ErasureReport
    {
        return $this->queue->erasePerson($tx, $subject, $this->name());
    }
}
