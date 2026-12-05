<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Doubles;

use SiloKit\Contracts\Change\ApprovedChanges;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Identifier\Id;

/** Core's approved_change guard: approves exactly the (change, type, digest) triples a test registers. */
final class Approvals implements ApprovedChanges
{
    /** @var list<array{0: string, 1: string, 2: string}> */
    public array $approved = [];
    /** @var list<array{0: string, 1: string, 2: string}> */
    public array $asked = [];

    public function approved(SiloContext $context, Id $changeId, string $type, string $proposalDigest): bool
    {
        $this->asked[] = [$changeId->value, $type, $proposalDigest];

        return \in_array([$changeId->value, $type, $proposalDigest], $this->approved, true);
    }
}
