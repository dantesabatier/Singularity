<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace App\Approval;

use Sabatier\CoreData\DeleteRule;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\Predicates\Predicate;

/** One way a deletion reaches other objects. */
final readonly class DeletionRoute
{
    /** @var ConsequenceKind What happens to the objects it reaches. */
    public ConsequenceKind $kind;

    /**
     * @param RelationshipDescription $relationship The relationship that reaches them.
     * @param Predicate $predicate The condition that tells them apart.
     */
    public function __construct(public RelationshipDescription $relationship, public Predicate $predicate)
    {
        $this->kind = $relationship->deleteRule === DeleteRule::cascadeDeleteRule ? ConsequenceKind::deleted : ConsequenceKind::unlinked;
    }
}
