<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace App\Approval;

use Exception;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\DeleteRule;
use Sabatier\CoreData\DerivedAttributeDescription;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\Number;
use Sabatier\Foundation\Predicates\CompoundPredicate;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Service\BadRequestException;
use Sabatier\Service\MCP\Schema\ModelSchema;
use const Sabatier\CoreData\ManagedObjectEntityNameKey;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;
use const Sabatier\Service\MCPValuesArgumentKey;

/** Turns the arguments of a create, an update or a delete into what it would change in the stored model: which objects, from what value to what value, and what is lost along the way. */
final class ObjectWritePreviewBuilder
{
    private(set) WritePreview $writePreview {
        /**
         * @throws Exception
         */
        get => $this->writePreview ??= new WritePreview(ucfirst($this->action), $this->title($this->entity, $this->object, $this->objectID, $this->values), $this->object ? $this->ownerName($this->object) : null, $this->sections, match (true) {
            $this->objectID !== null && $this->object === null => "That object does not exist, so nothing would change.",
            $this->action === "update" && $this->sections->isEmpty => "The proposed values are the ones it already has.",
            default => null
        });
    }
    private EntityDescription $entity {
        get => $this->entity ??= $this->entityNamed((string)$this->arguments[ManagedObjectEntityNameKey]);
    }
    private ?int $objectID {
        get => $this->action === "create" ? null : $this->identifier($this->arguments);
    }
    private ?ManagedObject $object {
        /**
         * @throws Exception
         */
        get => $this->objectID === null ? null : $this->object ??= $this->objects($this->entity, new ArrayClass([$this->objectID]))->first;
    }
    /** @var Dictionary<mixed> */
    private Dictionary $values {
        get => $this->values ??= $this->arguments[MCPValuesArgumentKey] instanceof Dictionary ? $this->arguments[MCPValuesArgumentKey] : new Dictionary();
    }
    /** @var ArrayClass<WritePreviewSection> */
    private ArrayClass $sections {
        /**
         * @throws Exception
         */
        get => $this->sections ??= ($this->action === "delete" ? new ArrayClass() : $this->valueSections($this->entity, $this->objectID, $this->values, $this->action === "create" ? "Values" : "Changes"))->appendingContentsOf($this->consequenceSections);
    }
    /** @var ArrayClass<WritePreviewSection> What is reached without being named, added up by entity: several lists of one write may lose objects of the same one. */
    private ArrayClass $consequenceSections {
        /**
         * The entity is the object's rather than the one the model named, which may be a superentity that does not know its relationships.
         *
         * @throws Exception
         */
        get {
            $consequences = match (true) {
                $this->action !== "delete" => $this->replacementConsequences($this->entity, $this->objectID, $this->values),
                $this->object !== null => new DeletionReachBuilder($this->context, $this->object->entity, new ArrayClass([$this->object]))->consequences,
                default => new ArrayClass()
            };
            return new ArrayClass(ConsequenceKind::cases())->map(function (ConsequenceKind $kind) use ($consequences): WritePreviewSection {
                $grouped = Dictionary::grouping($consequences->filter(fn(Consequence $consequence): bool => $consequence->kind === $kind), fn(Consequence $consequence): string => $consequence->entity->localizedName);
                return new WritePreviewSection(match ($kind) {
                    ConsequenceKind::deleted => $this->action === "delete" ? "Also deleted" : "Deleted, because the list leaves them out",
                    ConsequenceKind::unlinked => "Kept, but no longer linked to it",
                    ConsequenceKind::moved => "Taken from the object they belong to"
                }, $grouped->map(fn(ArrayClass $consequences, string $name): WritePreviewRow => new WritePreviewRow($name, (string)$consequences->map(fn(Consequence $consequence): int => $consequence->count)->sum())));
            })->filter(fn(WritePreviewSection $section): bool => !$section->rows->isEmpty);
        }
    }

    /**
     * @param ManagedObjectContext $context The context the objects are read in.
     * @param ModelSchema $schema The schema, which knows the attributes that hold an enum.
     * @param string $action The name of the tool: `create`, `update` or `delete`.
     * @param Dictionary<mixed> $arguments Its arguments, as the model wrote them.
     */
    public function __construct(private readonly ManagedObjectContext $context, private readonly ModelSchema $schema, private readonly string $action, private readonly Dictionary $arguments)
    {
    }

    /**
     * @param EntityDescription $entity
     * @param int|null $objectID
     * @param Dictionary<mixed> $values
     * @param string|null $title The title of the object's own section, or `null` to say what is done to it and which one it is.
     * @return ArrayClass<WritePreviewSection> The object's and, after it, those of the ones created or changed through its relationships.
     * @throws Exception
     */
    private function valueSections(EntityDescription $entity, ?int $objectID, Dictionary $values, ?string $title = null): ArrayClass
    {
        $object = $objectID === null ? null : $this->objects($entity, new ArrayClass([$objectID]))->first;
        $relationships = $this->relationships($entity, $values);
        $rows = $this->attributeRows($entity, $object, $values)->appendingContentsOf($relationships->map(fn(RelationshipDescription $relationship): ?WritePreviewRow => $this->relationshipRow($relationship, $object, $values))->compactMap(fn(?WritePreviewRow $row): ?WritePreviewRow => $row));
        $title ??= ($objectID === null ? "Create " : "Update ") . $this->title($entity, $object, $objectID, $values);
        $children = $relationships->map(fn(RelationshipDescription $relationship): ArrayClass => $this->children($values[$relationship->name])->filter($this->isWritten(...))->flatMap(fn(Dictionary $child): ArrayClass => $this->valueSections($this->childEntity($relationship, $child), $this->identifier($child), $child)))->flatMap(fn(ArrayClass $sections): ArrayClass => $sections);
        return ($rows->isEmpty ? new ArrayClass() : new ArrayClass([new WritePreviewSection($title, $rows)]))->appendingContentsOf($children);
    }

    /**
     * A derived attribute is not written even when it comes, because the store works it out. A new object left empty in an attribute says nothing worth reading, and the model must spell several of them out.
     *
     * @param EntityDescription $entity
     * @param ManagedObject|null $object
     * @param Dictionary<mixed> $values
     * @return ArrayClass<WritePreviewRow>
     * @throws Exception
     */
    private function attributeRows(EntityDescription $entity, ?ManagedObject $object, Dictionary $values): ArrayClass
    {
        $currentValues = $object?->jsonSerialize();
        return $entity->attributesByName->filter(fn(AttributeDescription $attribute, string $key): bool => $key !== ManagedObjectObjectIDKey && $values->offsetExists($key) && !$attribute instanceof DerivedAttributeDescription)->map(function (AttributeDescription $attribute) use ($entity, $currentValues, $values): ?WritePreviewRow {
            $value = $this->text($entity, $attribute, $values[$attribute->name]);
            if ($currentValues === null) {
                return $value === null ? null : new WritePreviewRow($attribute->localizedName, $value);
            }
            $previousValue = $this->text($entity, $attribute, $currentValues[$attribute->name] ?? null);
            return $value === $previousValue ? null : new WritePreviewRow($attribute->localizedName, $value ?? "Empty", $previousValue ?? "Empty");
        })->compactMap(fn(?WritePreviewRow $row): ?WritePreviewRow => $row);
    }

    /** Returns a value as the user reads it, or `null` when it is empty. */
    private function text(EntityDescription $entity, AttributeDescription $attribute, mixed $value): ?string
    {
        $value = $value instanceof Number ? $value->value : $value;
        if ($value === null || $value === "" || $value instanceof Nil) {
            return null;
        }
        // The model may write a case by its value or by its name.
        $cases = $this->schema->entities[$entity->name]?->attributes[$attribute->name]?->enum?->cases;
        if ($cases !== null && is_scalar($value)) {
            return $cases->offsetExists((string)$value) ? (string)$value : $cases->filter(fn(string|int $case): bool => (string)$case === (string)$value)->keys->first ?? (string)$value;
        }
        return match (true) {
            $attribute->type->name === "boolean" => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? "Yes" : "No",
            is_scalar($value) => (string)$value,
            default => (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        };
    }

    /**
     * @param RelationshipDescription $relationship
     * @param ManagedObject|null $object
     * @param Dictionary<mixed> $values
     * @return WritePreviewRow|null The objects it is left with, or `null` when it stays the same or only gains new ones, which have a section of their own.
     * @throws Exception
     */
    private function relationshipRow(RelationshipDescription $relationship, ?ManagedObject $object, Dictionary $values): ?WritePreviewRow
    {
        $children = $this->children($values[$relationship->name]);
        $objectIDs = $children->compactMap($this->identifier(...));
        $createdCount = $children->count - $objectIDs->count;
        if ($objectIDs->isEmpty && ($createdCount > 0 || $object === null)) {
            return null;
        }
        $targets = $this->objects($relationship->destinationEntity, $objectIDs);
        $names = $objectIDs->map(fn(int $objectID): string => $this->name($targets->first(fn(ManagedObject $target): bool => (int)$target->objectID->referenceObject === $objectID)) ?? "objectID $objectID");
        $value = ($createdCount > 0 ? $names->appending("$createdCount new") : $names)->join(", ") ?: "None";
        if ($relationship->isToMany || $object === null) {
            return new WritePreviewRow($relationship->localizedName, $value);
        }
        $current = $object->valueForKey($relationship->name);
        $previousValue = $current instanceof ManagedObject ? $this->name($current) ?? "objectID {$current->objectID->referenceObject}" : "None";
        return $value === $previousValue ? null : new WritePreviewRow($relationship->localizedName, $value, $previousValue);
    }

    /**
     * A list replaces the stored one: what it leaves out is deleted when the relationship cascades, and only unlinked otherwise. What it brings from another object is taken from it.
     *
     * @param EntityDescription $entity
     * @param int|null $objectID
     * @param Dictionary<mixed> $values
     * @return ArrayClass<Consequence>
     * @throws Exception
     */
    private function replacementConsequences(EntityDescription $entity, ?int $objectID, Dictionary $values): ArrayClass
    {
        $owner = $objectID === null ? null : $this->objects($entity, new ArrayClass([$objectID]))->first;
        return $this->relationships($entity, $values)->map(function (RelationshipDescription $relationship) use ($owner, $values): ArrayClass {
            $children = $this->children($values[$relationship->name]);
            $keptIDs = $children->compactMap($this->identifier(...));
            $destination = $relationship->destinationEntity;
            $consequences = $children->filter($this->isWritten(...))->flatMap(fn(Dictionary $child): ArrayClass => $this->replacementConsequences($this->childEntity($relationship, $child), $this->identifier($child), $child));
            if (($movedCount = $this->movedCount($relationship, $owner, $keptIDs)) > 0) {
                $consequences->append(new Consequence(ConsequenceKind::moved, $destination, $movedCount));
            }
            $missing = $owner && $relationship->isToMany ? $this->missing($relationship, $owner, $keptIDs) : new ArrayClass();
            if ($missing->isEmpty) {
                return $consequences;
            }
            $isDeleted = $relationship->deleteRule === DeleteRule::cascadeDeleteRule;
            $consequences->append(new Consequence($isDeleted ? ConsequenceKind::deleted : ConsequenceKind::unlinked, $destination, $missing->count));
            return $isDeleted ? $consequences->appendingContentsOf(new DeletionReachBuilder($this->context, $destination, $missing, $owner)->consequences) : $consequences;
        })->flatMap(fn(ArrayClass $consequences): ArrayClass => $consequences);
    }

    /**
     * @param RelationshipDescription $relationship
     * @param ManagedObject|null $owner
     * @param ArrayClass<int> $objectIDs
     * @throws Exception
     */
    private function movedCount(RelationshipDescription $relationship, ?ManagedObject $owner, ArrayClass $objectIDs): int
    {
        $inverseRelationship = $relationship->inverseRelationship;
        if (!$relationship->isToMany || $inverseRelationship->isToMany || $objectIDs->isEmpty) {
            return 0;
        }
        /** @var FetchRequest<Number> $request */
        $request = new FetchRequest();
        $request->entity = $relationship->destinationEntity;
        $request->predicate = CompoundPredicate::andPredicateWithSubpredicates(new ArrayClass([
            $this->identifierPredicate($objectIDs),
            Predicate::format("%K != nil", new ArrayClass([$inverseRelationship->name])),
            $owner ? Predicate::format("%K != %@", new ArrayClass([$inverseRelationship->name . "." . ManagedObjectObjectIDKey, $owner->objectID])) : null
        ])->compactMap(fn(?Predicate $predicate): ?Predicate => $predicate));
        return $this->context->count($request);
    }

    /**
     * @param RelationshipDescription $relationship
     * @param ManagedObject $owner
     * @param ArrayClass<int> $keptIDs
     * @return ArrayClass<ManagedObject>
     * @throws Exception
     */
    private function missing(RelationshipDescription $relationship, ManagedObject $owner, ArrayClass $keptIDs): ArrayClass
    {
        /** @var FetchRequest<ManagedObject> $request */
        $request = new FetchRequest();
        $request->entity = $relationship->destinationEntity;
        $request->predicate = Predicate::format("%K = %@", new ArrayClass([$relationship->inverseRelationship->name . "." . ManagedObjectObjectIDKey, $owner->objectID]));
        return $this->context->fetch($request)->filter(fn(ManagedObject $object): bool => !$keptIDs->containsElement((int)$object->objectID->referenceObject));
    }

    /**
     * @param EntityDescription $entity
     * @param ArrayClass<int> $objectIDs
     * @return ArrayClass<ManagedObject>
     * @throws Exception
     */
    private function objects(EntityDescription $entity, ArrayClass $objectIDs): ArrayClass
    {
        if ($objectIDs->isEmpty) {
            return new ArrayClass();
        }
        /** @var FetchRequest<ManagedObject> $request */
        $request = new FetchRequest();
        $request->entity = $entity;
        $request->predicate = $this->identifierPredicate($objectIDs);
        return $this->context->fetch($request);
    }

    /**
     * @param ArrayClass<int> $objectIDs
     */
    private function identifierPredicate(ArrayClass $objectIDs): Predicate
    {
        return CompoundPredicate::orPredicateWithSubpredicates($objectIDs->compactMap(fn(int $objectID): ?Predicate => Predicate::format("%K = %d", new ArrayClass([ManagedObjectObjectIDKey, $objectID]))));
    }

    /**
     * @param EntityDescription $entity
     * @param ManagedObject|null $object
     * @param int|null $objectID
     * @param Dictionary<mixed> $values
     */
    private function title(EntityDescription $entity, ?ManagedObject $object, ?int $objectID, Dictionary $values): string
    {
        $name = $objectID === null ? $values["name"] : $this->name($object) ?? "objectID $objectID";
        return trim(($object->entity ?? $entity)->localizedName . " " . (is_scalar($name) ? (string)$name : ""));
    }

    private function name(?ManagedObject $object): ?string
    {
        $name = $object?->entity->attributesByName->offsetExists("name") ? $object->valueForKey("name") : null;
        return is_string($name) && $name !== "" ? $name : null;
    }

    /** Names what the object belongs to, because two entities may each have an attribute called the same. */
    private function ownerName(ManagedObject $object): ?string
    {
        $owner = $object->entity->relationshipsByName->filter(fn(RelationshipDescription $relationship): bool => !$relationship->isToMany && $relationship->inverseRelationship->deleteRule === DeleteRule::cascadeDeleteRule)->map(fn(RelationshipDescription $relationship): mixed => $object->valueForKey($relationship->name))->first(fn(mixed $owner): bool => $owner instanceof ManagedObject);
        return $owner instanceof ManagedObject && ($name = $this->name($owner)) !== null ? "in {$owner->entity->localizedName} $name" : null;
    }

    /**
     * @param EntityDescription $entity
     * @param Dictionary<mixed> $values
     * @return Dictionary<RelationshipDescription>
     */
    private function relationships(EntityDescription $entity, Dictionary $values): Dictionary
    {
        return $entity->relationshipsByName->filter(fn(RelationshipDescription $relationship, string $key): bool => $values->offsetExists($key));
    }

    /**
     * @return ArrayClass<Dictionary<mixed>>
     */
    private function children(mixed $value): ArrayClass
    {
        return ($value instanceof ArrayClass ? $value : new ArrayClass([$value]))->filter(fn(mixed $child): bool => $child instanceof Dictionary);
    }

    /**
     * One that only brings its identifier is linked but does not change.
     *
     * @param Dictionary<mixed> $child
     */
    private function isWritten(Dictionary $child): bool
    {
        return $this->identifier($child) === null || !$child->filter(fn(mixed $value, string $key): bool => $key !== ManagedObjectObjectIDKey && $key !== ManagedObjectEntityNameKey)->isEmpty;
    }

    /**
     * @param Dictionary<mixed> $values
     */
    private function identifier(Dictionary $values): ?int
    {
        return (int)$values[ManagedObjectObjectIDKey] ?: null;
    }

    /**
     * @param RelationshipDescription $relationship
     * @param Dictionary<mixed> $child
     */
    private function childEntity(RelationshipDescription $relationship, Dictionary $child): EntityDescription
    {
        return is_string($name = $child[ManagedObjectEntityNameKey]) ? $this->entityNamed($name) : $relationship->destinationEntity;
    }

    private function entityNamed(string $name): EntityDescription
    {
        return $this->context->persistentStoreCoordinator?->managedObjectModel?->entitiesByName[$name] ?? throw new BadRequestException("There is no entity named \"$name\".");
    }
}
