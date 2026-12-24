<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace App\Approval;

use Exception;
use Sabatier\CoreData\DeleteRule;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Number;
use Sabatier\Foundation\Predicates\CompoundPredicate;
use Sabatier\Foundation\Predicates\Predicate;
use function Sabatier\Foundation\fatal_error;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;

/** Everything that deleting some objects reaches, by the delete rule of each relationship of the model: the cascade is followed to its end, and what each deleted object leaves unlinked is told too. It only counts, so none of them is loaded. */
final class DeletionReachBuilder
{
    /** @var int How many times the same relationship is followed, as with the subentities of a subentity: each one adds a join to the query. */
    private const int recursionLimit = 10;

    /** @var ArrayClass<Consequence> What is deleted with them and what is kept without the relationship, by entity. */
    private(set) ArrayClass $consequences {
        get => $this->consequences ??= new ArrayClass([...Dictionary::grouping($this->routes, fn(DeletionRoute $route): string => "{$route->kind->name}.{$route->relationship->destinationEntity->name}")->values])->map($this->consequence(...))->filter(fn(Consequence $consequence): bool => $consequence->count > 0);
    }
    /** @var ArrayClass<DeletionRoute> */
    private ArrayClass $routes {
        /**
         * @throws Exception
         */
        get => $this->routes ??= $this->objects->isEmpty ? new ArrayClass() : $this->routes($this->entity);
    }

    /**
     * @param ManagedObjectContext $context The context they are counted in.
     * @param EntityDescription $entity The entity of the objects being deleted.
     * @param ArrayClass<ManagedObject> $objects The objects.
     * @param ManagedObject|null $owner The object that loses them when its list changes, which is named elsewhere, or `null` when they are deleted directly.
     */
    public function __construct(private readonly ManagedObjectContext $context, private readonly EntityDescription $entity, private readonly ArrayClass $objects, private readonly ?ManagedObject $owner = null)
    {
    }

    /**
     * @param EntityDescription $entity
     * @param string|null $keyPath The way back from the entity to the objects being deleted, or `null` for the first one.
     * @param ArrayClass<RelationshipDescription> $followed
     * @return ArrayClass<DeletionRoute>
     * @throws Exception
     */
    private function routes(EntityDescription $entity, ?string $keyPath = null, ArrayClass $followed = new ArrayClass()): ArrayClass
    {
        return $this->relationships($entity)->filter(fn(RelationshipDescription $relationship): bool => $followed->filter(fn(RelationshipDescription $other): bool => $other === $relationship)->count < self::recursionLimit)->flatMap(function (RelationshipDescription $relationship) use ($keyPath, $followed): ArrayClass {
            $ownerKeyPath = $keyPath === null ? $relationship->inverseRelationship->name : "{$relationship->inverseRelationship->name}.$keyPath";
            $route = new DeletionRoute($relationship, CompoundPredicate::orPredicateWithSubpredicates($this->objects->compactMap(fn(ManagedObject $object): ?Predicate => Predicate::format("%K = %@", new ArrayClass(["$ownerKeyPath." . ManagedObjectObjectIDKey, $object->objectID])))));
            // Where nothing is left the search goes no further, which is what keeps it short.
            if ($this->count($relationship->destinationEntity, $route->predicate) === 0) {
                return new ArrayClass();
            }
            $routes = new ArrayClass([$route]);
            return $route->kind === ConsequenceKind::deleted ? $routes->appendingContentsOf($this->routes($relationship->destinationEntity, $ownerKeyPath, $followed->appending($relationship))) : $routes;
        });
    }

    /**
     * A hierarchy shares the table and the relationships of all its entities, so those whose inverse leads back to the entity, to its superentities or to its subentities all count.
     *
     * @return ArrayClass<RelationshipDescription>
     */
    private function relationships(EntityDescription $entity): ArrayClass
    {
        return new ArrayClass([...$entity->relationshipsByName->filter(fn(RelationshipDescription $relationship): bool => !$relationship->isTransient && $this->isAffecting($relationship) && $this->isSameHierarchy($entity, $relationship->inverseRelationship->destinationEntity))->values]);
    }

    /** Under the nullify rule, an object that merely belongs to another takes nothing from it by leaving: the entity of a deleted attribute stays as it is. */
    private function isAffecting(RelationshipDescription $relationship): bool
    {
        return match ($relationship->deleteRule) {
            DeleteRule::cascadeDeleteRule => true,
            DeleteRule::nullifyDeleteRule => $relationship->isToMany || !$relationship->inverseRelationship->isToMany,
            default => false
        };
    }

    private function isSameHierarchy(EntityDescription $entity, EntityDescription $other): bool
    {
        return $entity->isKindOf($other) || $other->isKindOf($entity);
    }

    /**
     * Several routes may reach the same object, as an access control does from its entity and from its property: they are counted together so that none is repeated.
     *
     * @param ArrayClass<DeletionRoute> $routes
     * @throws Exception
     */
    private function consequence(ArrayClass $routes): Consequence
    {
        /** @var DeletionRoute $route */
        $route = $routes->first ?? fatal_error();
        $entity = $route->relationship->destinationEntity;
        $predicate = CompoundPredicate::orPredicateWithSubpredicates($routes->map(fn(DeletionRoute $route): Predicate => $route->predicate));
        $count = $this->count($entity, $predicate);
        $removed = $this->namedPredicates($entity)->appendingContentsOf($route->kind === ConsequenceKind::unlinked ? $this->deletedPredicates($entity) : new ArrayClass());
        // The common ones are subtracted rather than excluded by a negated condition: in SQL, negating a comparison with null discards the row as well.
        return new Consequence($route->kind, $entity, $removed->isEmpty ? $count : $count - $this->count($entity, CompoundPredicate::andPredicateWithSubpredicates(new ArrayClass([$predicate, CompoundPredicate::orPredicateWithSubpredicates($removed)]))));
    }

    /**
     * @return ArrayClass<Predicate> The conditions of the objects already named elsewhere.
     */
    private function namedPredicates(EntityDescription $entity): ArrayClass
    {
        $named = $this->objects->appendingContentsOf(new ArrayClass([$this->owner])->compactMap(fn(?ManagedObject $object): ?ManagedObject => $object))->filter(fn(ManagedObject $object): bool => $object->entity->isKindOf($entity));
        return $named->compactMap(fn(ManagedObject $object): ?Predicate => Predicate::format("%K = %@", new ArrayClass([ManagedObjectObjectIDKey, $object->objectID])));
    }

    /**
     * @return ArrayClass<Predicate> The conditions of the objects that are deleted too, and so are not left unlinked.
     */
    private function deletedPredicates(EntityDescription $entity): ArrayClass
    {
        return $this->routes->filter(fn(DeletionRoute $route): bool => $route->kind === ConsequenceKind::deleted && $this->isSameHierarchy($entity, $route->relationship->destinationEntity))->map(fn(DeletionRoute $route): Predicate => $route->predicate);
    }

    /**
     * @throws Exception
     */
    private function count(EntityDescription $entity, Predicate $predicate): int
    {
        /** @var FetchRequest<Number> $request */
        $request = new FetchRequest();
        $request->entity = $entity;
        $request->predicate = $predicate;
        return $this->context->count($request);
    }
}
