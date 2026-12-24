<?php

declare(strict_types=1);

namespace App\FileWriters\Generators;

use App\Model\Entity;
use Sabatier\CoreData\ManagedObject;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Set;
use function Sabatier\Foundation\class_name;

/** Puts the generated parts of a managed-object subclass together as the contents of its file. */
final class ClassFileAssembler
{
    /**
     * @param string $namespace
     * @param Entity $entity
     * @param Set<string> $uses
     * @param Set<string> $properties
     * @param ArrayClass<string> $methods
     * @param string $declaration
     * @param Set<string> $classAttributes
     */
    public function assemble(string $namespace, Entity $entity, Set $uses, Set $properties, ArrayClass $methods, string $declaration, Set $classAttributes = new Set()): string
    {
        $content = "<?php\n\ndeclare(strict_types=1);\n\n";
        $content .= "namespace $namespace;\n";
        $superentity = $entity->superentity;
        if (!$superentity) {
            $content .= "\n";
        }
        if (!$uses->isEmpty) {
            if ($superentity) {
                $content .= "\n";
            }
            $content .= $uses->sort()->join("\n");
        }
        $content .= "\n";
        if (!$properties->isEmpty || !$methods->isEmpty) {
            $content .= "\n/**\n";
            if (!$properties->isEmpty) {
                $content .= $properties->join("\n");
            }
            if (!$methods->isEmpty) {
                if (!$properties->isEmpty) {
                    $content .= "\n";
                }
                $content .= $methods->join("\n");
            }
            $content .= "\n";
            $content .= " */\n";
        }
        if (!$classAttributes->isEmpty) {
            $content .= $classAttributes->sort()->join("\n") . "\n";
        }
        if ($entity->isAbstract) {
            $content .= "abstract ";
        } elseif ($entity->isFinal) {
            $content .= "final ";
        }
        return "$content$declaration";
    }

    /**
     * Returns the empty declaration of a class that has no file yet, extending the superentity's class or `ManagedObject`.
     *
     * @param string $class The unqualified name of the class.
     * @param Entity $entity The entity the class models, whose role decides the interface it implements.
     */
    public function createDefaultDeclaration(string $class, Entity $entity): string
    {
        $superclass = $entity->superentity?->name ?? class_name(ManagedObject::class);
        $implements = match (true) {
            $entity->isAuthorizable => " implements Authorizable",
            $entity->isAuthorizableRole => " implements AuthorizableRole",
            $entity->isAuthorization => " implements Authorization",
            default => "",
        };
        return "class $class extends $superclass$implements\n{\n}\n";
    }
}
