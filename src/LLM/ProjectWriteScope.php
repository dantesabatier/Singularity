<?php

declare(strict_types=1);

namespace App\LLM;

use App\Model\AccessControl;
use App\Model\Attribute;
use App\Model\CompositeType;
use App\Model\Configuration;
use App\Model\Entity;
use App\Model\EntityMap;
use App\Model\FetchIndex;
use App\Model\FetchIndexElement;
use App\Model\FetchRequestTemplate;
use App\Model\Model;
use App\Model\ModelMap;
use App\Model\Project;
use App\Model\Property;
use App\Model\PropertyMap;
use App\Model\Role;
use App\Model\UniquenessConstraint;
use Exception;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\Predicates\ComparisonPredicate;
use Sabatier\Foundation\Predicates\Expression;
use Sabatier\Service\LLM\LLMToolCall;
use const Sabatier\CoreData\ManagedObjectEntityNameKey;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;
use const Sabatier\Service\MCPValuesArgumentKey;

/**
 * Confines the Assistant's writes to the design of the project it was opened in.
 *
 * What the agent reads is untrusted — a description imported with a model can carry instructions — so the project is checked here, against the rows a call names, and not left to the prompt. Every object of the graph is checked, not only the one the call targets: a nested object carrying an `objectID` updates that row too.
 *
 * The entities are listed rather than excluded, so one added to Singularity's own model stays out of reach until it is admitted, as a new tool does.
 */
final readonly class ProjectWriteScope
{
    /**
     * @param ManagedObjectContext $context The context the call will write through.
     * @param int $projectID The object ID of the project the Assistant was opened in.
     */
    public function __construct(private ManagedObjectContext $context, private int $projectID)
    {
    }

    /**
     * Returns why a write may not run, worded for the model, or `null` when it stays inside the project.
     *
     * @throws Exception
     */
    public function refusal(LLMToolCall $call): ?string
    {
        $arguments = $call->arguments;
        $objectID = $arguments[ManagedObjectObjectIDKey];
        if ($call->name === "save_project" || $call->name === "generate_subclasses") {
            return is_numeric($objectID) && (int)$objectID === $this->projectID ? null : $this->outsideProject();
        }
        $entityName = $arguments[ManagedObjectEntityNameKey];
        $entity = is_string($entityName) ? $this->entity($entityName) : null;
        if ($entity === null) {
            return null;
        }
        if ($call->name === "delete" && $entity->name === "Project") {
            return "A project cannot be deleted from the Assistant. Do not retry this call.";
        }
        $values = $arguments[MCPValuesArgumentKey];
        return $this->rowRefusal($entity, $objectID) ?? $this->graphRefusal($this->storedObject($entity, $objectID)?->entity ?? $entity, $values instanceof Dictionary ? $values : new Dictionary(), $objectID !== null);
    }

    /**
     * @param EntityDescription $entity
     * @param Dictionary<mixed> $values
     * @param bool $isStored Whether the call already names the row these values are for.
     * @throws Exception
     */
    private function graphRefusal(EntityDescription $entity, Dictionary $values, bool $isStored = false): ?string
    {
        $objectID = $values[ManagedObjectObjectIDKey];
        $refusal = $this->rowRefusal($entity, $objectID);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($entity->name === "Project") {
            if (!$isStored && $this->isAbsent($objectID)) {
                return "The Assistant cannot create projects. Do not retry this call.";
            }
            if ($values->offsetExists("url")) {
                return "The folder of a project cannot be changed from the Assistant. Do not retry this call.";
            }
        }
        foreach (($this->storedObject($entity, $objectID)?->entity ?? $entity)->relationshipsByName as $name => $relationship) {
            $destination = $relationship->destinationEntity;
            if ($values->offsetExists($name)) {
                $refusal = $this->entityRefusal($destination) ?? $this->relatedRefusal($destination, $values[$name]);
            }
            // The SQL store also links a row by the column of its foreign key, which the schema does not mention.
            if ($refusal === null && !$relationship->isToMany) {
                $refusal = $this->rowRefusal($destination, $values["{$name}ID"]);
            }
            if ($refusal !== null) {
                return $refusal;
            }
        }
        return null;
    }

    /** @throws Exception */
    private function relatedRefusal(EntityDescription $destination, mixed $value): ?string
    {
        if ($this->isAbsent($value)) {
            return null;
        }
        foreach ($value instanceof ArrayClass ? $value : new ArrayClass([$value]) as $related) {
            if (!$related instanceof Dictionary) {
                return "A relationship takes the related object, such as {\"objectID\": 42}, never a bare value.";
            }
            $entityName = $related[ManagedObjectEntityNameKey];
            $entity = is_string($entityName) ? $this->entity($entityName) ?? $destination : $destination;
            if (!$entity->isKindOf($destination)) {
                return "A relationship to $destination->name does not hold $entity->name objects.";
            }
            $refusal = $this->graphRefusal($entity, $related);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        return null;
    }

    /** @throws Exception */
    private function rowRefusal(EntityDescription $entity, mixed $objectID): ?string
    {
        if ($this->isAbsent($objectID)) {
            return $this->entityRefusal($entity);
        }
        if (filter_var($objectID, FILTER_VALIDATE_INT) === false) {
            return "objectID must be an integer.";
        }
        $object = $this->storedObject($entity, $objectID);
        if ($object === null) {
            return $this->entityRefusal($entity);
        }
        if (!$object->entity->isKindOf($entity)) {
            return "objectID $objectID is not a row of $entity->name but of {$object->entity->name}.";
        }
        $project = $this->project($object);
        // A row that belongs to no project yet is one the agent is still building: it creates an entity in one call and links it in the next.
        return $this->entityRefusal($object->entity) ?? ($project === null || (int)$project->objectID->referenceObject === $this->projectID ? null : $this->outsideProject());
    }

    /**
     * Returns the row an object ID names, whatever the entity it turns out to be: the entities of a hierarchy share one table, so a call that names a sibling reaches the same row.
     * @throws Exception
     */
    private function storedObject(EntityDescription $entity, mixed $objectID): ?ManagedObject
    {
        if (!is_numeric($objectID)) {
            return null;
        }
        $root = $entity;
        while ($root->superentity !== null) {
            $root = $root->superentity;
        }
        /** @var FetchRequest<ManagedObject> $fetchRequest */
        $fetchRequest = new FetchRequest();
        $fetchRequest->entity = $root;
        $fetchRequest->predicate = new ComparisonPredicate(Expression::expressionForKeyPath(ManagedObjectObjectIDKey), Expression::expressionForConstantValue((int)$objectID));
        return $this->context->fetch($fetchRequest)->first;
    }

    private function entityRefusal(EntityDescription $entity): ?string
    {
        return match ($entity->name) {
            "AccessControl", "Attribute", "CompositeType", "Configuration", "Entity", "EntityMap", "FetchIndex", "FetchIndexElement", "FetchRequestTemplate", "FetchedProperty", "Model", "ModelMap", "Project", "Property", "PropertyMap", "Relationship", "Role", "UniquenessConstraint" => null,
            default => "$entity->name is not part of the design of a project, and the Assistant cannot write it. Do not retry this call."
        };
    }

    private function project(ManagedObject $object): ?Project
    {
        if ($object instanceof Project) {
            return $object;
        }
        $owner = match (true) {
            $object instanceof Model, $object instanceof ModelMap => $object->project,
            $object instanceof Entity, $object instanceof Configuration, $object instanceof CompositeType, $object instanceof FetchRequestTemplate, $object instanceof Role => $object->model,
            $object instanceof Attribute => $object->entityProperty ?? $object->compositeType,
            $object instanceof Property, $object instanceof FetchIndex, $object instanceof UniquenessConstraint => $object->entityProperty,
            $object instanceof FetchIndexElement => $object->index,
            $object instanceof AccessControl => $object->property ?? $object->entityProperty,
            $object instanceof EntityMap => $object->modelMap,
            $object instanceof PropertyMap => $object->attributeEntityMap ?? $object->relationshipEntityMap,
            default => null
        };
        return $owner === null ? null : $this->project($owner);
    }

    private function entity(string $name): ?EntityDescription
    {
        $coordinator = $this->context->persistentStoreCoordinator;
        return $coordinator === null ? null : $coordinator->managedObjectModel->entitiesByName[$name];
    }

    private function isAbsent(mixed $value): bool
    {
        return $value === null || $value instanceof Nil;
    }

    private function outsideProject(): string
    {
        return "This call reaches outside the project the Assistant was opened in (objectID: $this->projectID). Do not retry it.";
    }
}
