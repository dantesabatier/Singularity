<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace App\Approval;

use Sabatier\CoreData\EntityDescription;

/** The objects of one entity that a write reaches without naming them. */
final readonly class Consequence
{
    /**
     * @param ConsequenceKind $kind What happens to them.
     * @param EntityDescription $entity Their entity.
     * @param int $count How many there are.
     */
    public function __construct(public ConsequenceKind $kind, public EntityDescription $entity, public int $count)
    {
    }
}
