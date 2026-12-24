<?php

declare(strict_types=1);

namespace App\FileWriters\Generators;

use App\Model\AccessControl;
use App\Model\Property;
use App\Model\Relationship;
use App\Model\Role;
use Sabatier\Foundation\Set;
use Sabatier\Service\AuthorizationScope;
use function Sabatier\Foundation\class_name;

/** Generates the PHP attributes that enforce a model's access controls and ownership. */
final readonly class PropertyAttributeGenerator
{
    private string $scopeClass;

    public function __construct()
    {
        $this->scopeClass = class_name(AuthorizationScope::class);
    }

    /**
     * @param Property $property
     * @param Set<string> $uses Reference to uses set to add necessary imports
     * @return Set<string>
     */
    public function generateAttributes(Property $property, Set $uses): Set
    {
        /** @var Set<string> $attributes */
        $attributes = new Set();
        if ($property instanceof Relationship && $property->isOwner) {
            $uses->insert("use Sabatier\\Service\\Owner;");
            $attributes->insert("#[Owner]");
        }
        $attributes->formUnion($this->generateFieldAttributes($property->accessControls, $uses));
        return $attributes;
    }

    /**
     * @param Set<AccessControl> $accessControls
     * @param Set<string> $uses Reference to uses set to add necessary imports
     * @return Set<non-empty-string>
     */
    public function generateFieldAttributes(Set $accessControls, Set $uses): Set
    {
        return $accessControls->filter(fn(AccessControl $accessControl): bool => $accessControl->isEnabled)->map(function (AccessControl $accessControl) use ($uses): string {
            $uses->insert("use Sabatier\\Service\\$accessControl->name;");
            $uses->insert("use " . AuthorizationScope::class . ";");
            $where = ($predicateString = $accessControl->predicateString) ? ", where: \"" . addcslashes($predicateString, "\\\"\$") . "\"" : "";
            return "#[$accessControl->name({$accessControl->roles->map(fn(Role $role) => "\"$role->name\"")}, $this->scopeClass::{$accessControl->scope->name}$where)]";
        });
    }

    /**
     * Whether the property needs PHP attributes, and so a declaration of its own instead of a `@property` tag.
     *
     * @param Property $property The property to test.
     */
    public function shouldGenerateAttributes(Property $property): bool
    {
        return ($property instanceof Relationship && $property->isOwner) || $property->accessControls->contains(fn(AccessControl $accessControl): bool => $accessControl->isEnabled);
    }
}
