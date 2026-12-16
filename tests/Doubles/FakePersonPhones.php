<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Doubles;

use SiloKit\Contracts\Authentication\PersonPhones;
use SiloKit\Contracts\Communications\Recipient;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Identifier\Id;

/** module-auth as communications sees it (D62): PERSON id => phone, and who holds a PERSONA here. Never called inside a unit of work. */
final class FakePersonPhones implements PersonPhones
{
    /** @var array<string, string> person id => E.164 */
    public array $phones = [];
    /** @var list<string> person ids with a PERSONA in the Silo */
    public array $personas = [];
    public bool $calledInsideWork = false;
    public int $lookups = 0;

    public function __construct(private readonly Work $work)
    {
    }

    public function phoneOf(SiloContext $context, Id $personId, string $channel): ?Recipient
    {
        $this->calledInsideWork = $this->calledInsideWork || $this->work->open;
        $this->lookups++;

        return isset($this->phones[$personId->value]) ? Recipient::of($channel, $this->phones[$personId->value]) : null;
    }

    public function holdsPersona(SiloContext $context, Id $personId): bool
    {
        $this->calledInsideWork = $this->calledInsideWork || $this->work->open;

        return \in_array($personId->value, $this->personas, true);
    }
}
