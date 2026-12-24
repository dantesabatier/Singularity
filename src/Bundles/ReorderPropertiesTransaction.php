<?php

declare(strict_types=1);

namespace App\Bundles;

use App\Model\Entity;
use App\Model\Property;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\SortDescriptor;

/** Moves a property of an entity to another position within its own kind. */
final readonly class ReorderPropertiesTransaction implements Transaction
{
    /**
     * Only the positions change: the entity's properties relationship is left as it is, because assigning it again re-applies every member's values onto itself and the observers on those values discard state, such as an attribute's default value.
     * @param Entity $entity The entity whose property is moved.
     * @param string $key The collection the indexes refer to: "attributes", "relationships" or "fetchedProperties".
     * @param int $fromIndex The index of the property to move, in that collection ordered by position.
     * @param int $toIndex The index the property moves to, in that collection ordered by position.
     */
    public function __construct(private Entity $entity, private string $key, private int $fromIndex, private int $toIndex)
    {
    }

    #[Override]
    public function execute(): void
    {
        if ($this->fromIndex === $this->toIndex) {
            return;
        }
        /** @var ArrayClass<Property> $subset */
        $subset = $this->entity->valueForKey($this->key);
        $subset = $subset->map(fn(Property $property): Property => $property)->sorted([new SortDescriptor("position")]);
        /** @var Property $moved */
        $moved = $subset[$this->fromIndex];
        /** @var Property $target */
        $target = $subset[$this->toIndex];
        /** @var ArrayClass<Property> $properties */
        $properties = $this->entity->attributes->map(fn(Property $property): Property => $property)->sorted([new SortDescriptor("position")]);
        $properties->appendContentsOf($this->entity->relationships->map(fn(Property $property): Property => $property)->sorted([new SortDescriptor("position")]));
        $properties->appendContentsOf($this->entity->fetchedProperties->map(fn(Property $property): Property => $property)->sorted([new SortDescriptor("position")]));
        $properties->remove($moved);
        /** @var int<0, max> $globalToIndex */
        $globalToIndex = $properties->indexOf($target);
        if ($this->toIndex > $this->fromIndex) {
            $globalToIndex += 1;
        }
        $properties->insertAt($moved, $globalToIndex);
        $properties->forEach(function (Property $property, int $idx): void {
            $property->position = max($idx, 0);
        });
    }
}
