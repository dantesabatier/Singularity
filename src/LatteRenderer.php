<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace App;

use App\Model\AccessControl;
use App\Model\Attribute;
use App\Model\CompositeType;
use App\Model\Configuration;
use App\Model\Entity;
use App\Model\FetchedProperty;
use App\Model\FetchIndex;
use App\Model\FetchIndexElement;
use App\Model\FetchRequestTemplate;
use App\Model\Model;
use App\Model\Project;
use App\Model\Relationship;
use App\Model\Role;
use App\Model\UniquenessConstraint;
use Exception;
use Latte\Engine;
use Latte\Loaders\FileLoader;
use Latte\Runtime\Html;
use Override;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\ManagedObject;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Foundation\SearchPathDirectory;
use Sabatier\Foundation\SearchPathDomainMask;
use Sabatier\Service\Renderer;
use function Sabatier\Foundation\camelcase;
use function Sabatier\Foundation\human_readable_value;
use function Sabatier\Foundation\localized_string;
use function Sabatier\Foundation\substring_to_index;

/** Renders the application's views with Latte, and provides the filters and functions the templates use. */
final class LatteRenderer extends Renderer
{
    private Engine $engine {
        /**
         * @throws Exception
         */
        get {
            if (isset($this->engine)) {
                return $this->engine;
            }
            $engine = new Engine();
            $engine->addFilter("readable", fn(mixed $value): string => human_readable_value($value));
            $engine->addFilter("camelCase", fn(string $value): string => camelcase($value));
            $engine->addFilter("firstLower", lcfirst(...));
            $engine->addFilter("coerced", fn(mixed $value, int $type): mixed => ManagedObject::coercedValue($value, AttributeType::from($type)));
            $engine->addFilter("nonempty", fn(string $value): ?string => $value === "" ? null : $value);
            $engine->addFilter("json", json_encode(...));
            $engine->addFunction("badge", $this->badge(...));
            $engine->addFunction("is_light_color", $this->isLightColor(...));
            $engine->addFunction("vite_asset", fn(): ViteAsset => $this->viteAsset);
            $engine->addFunction("localized_string", fn(string $value): string => localized_string($value));
            $engine->addFunction("appearance_theme", fn(): string => AppearanceTheme::preferred()->value);
            $engine->setCacheDirectory(FileManager::default()->url(SearchPathDirectory::cachesDirectory, SearchPathDomainMask::local, null, true)->path);
            $engine->setLoader(new FileLoader($this->bundle->resourceURL?->appendingPathComponent("Views")?->path));
            return $this->engine = $engine;
        }
    }
    private ViteAsset $viteAsset {
        /**
         * @throws Exception
         */
        get => $this->viteAsset ??= $this->resolveViteAsset("Frontend/ts/main.ts");
    }

    /**
     * @throws Exception
     */
    private function resolveViteAsset(string $entry): ViteAsset
    {
        /** @var string $devServer */
        $devServer = ProcessInfo::processInfo()->environment[ViteDevServerEnvironmentKey] ?? "";
        if ($devServer !== "") {
            return new ViteAsset("$devServer/@vite/client", ["$devServer/Frontend/scss/main.scss"], ["$devServer/$entry"]);
        }
        $fileManager = FileManager::default();
        $manifestURL = $fileManager->documentRootDirectory->appendingPathComponent("Build")->appendingPathComponent(".vite")->appendingPathComponent("manifest.json");
        if (!$fileManager->fileExists($manifestURL->path, $isDirectory) || $isDirectory || !$fileManager->isReadableFile($manifestURL->path)) {
            return new ViteAsset();
        }
        /** @var array<string, array{file: string, css?: list<string>|null}>|null $manifest */
        $manifest = json_decode($fileManager->contents($manifestURL->path) ?? "[]", true);
        $item = $manifest[$entry] ?? null;
        if (!is_array($item) || !isset($item["file"])) {
            return new ViteAsset();
        }
        /** @var list<string> $css */
        $css = $item["css"] ?? [];
        return new ViteAsset(css: array_map(fn(string $file): string => "/Build/$file", $css), js: ["/Build/{$item["file"]}"]);
    }

    private function badge(ManagedObject $object): Html
    {
        if ($object instanceof Project) {
            $color = $object->color ?? "";
            $style = $this->isColor($color) ? " style=\"--badge-color: $color\"" : "";
            $light = $this->isLightColor($color) ? " is-light" : "";
            $letter = htmlspecialchars(mb_strtoupper(mb_substr($object->name, 0, 1)));
            return new Html("<span class=\"model-badge is-project$light\"$style aria-hidden=\"true\">$letter</span>");
        }
        if ($object instanceof FetchIndexElement) {
            return $object->property ? $this->badge($object->property) : new Html("<span class=\"model-badge is-property\" aria-hidden=\"true\">A</span>");
        }
        $letter = match ($object::class) {
            Entity::class => "E",
            Model::class => "M",
            CompositeType::class, Configuration::class => "C",
            Attribute::class => "A",
            Relationship::class => "R",
            FetchedProperty::class, FetchRequestTemplate::class => "F",
            FetchIndex::class => "I",
            UniquenessConstraint::class => "U",
            AccessControl::class => "K",
            Role::class => "G",
            default => strtoupper(substring_to_index($object->entity->name, 1))
        };
        $family = match ($object::class) {
            Entity::class, CompositeType::class => "type",
            Attribute::class, Relationship::class, FetchedProperty::class => "property",
            FetchRequestTemplate::class, FetchIndex::class, UniquenessConstraint::class => "query",
            AccessControl::class, Role::class => "access",
            default => "model"
        };
        return new Html("<span class=\"model-badge is-$family\" aria-hidden=\"true\">$letter</span>");
    }

    #[Override]
    public function render(string $name, object|array $context): string
    {
        return $this->engine->renderToString("$name.latte", $context);
    }

    private function isColor(string $color): bool
    {
        return preg_match("/^#[0-9a-f]{6}$/i", $color) === 1;
    }

    private function isLightColor(?string $color): bool
    {
        if ($color === null || !$this->isColor($color)) {
            return false;
        }
        $linear = function (int $offset) use ($color): float {
            $value = (float) hexdec(substr($color, $offset, 2)) / 255.0;
            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        };
        return 0.2126 * $linear(1) + 0.7152 * $linear(3) + 0.0722 * $linear(5) > 0.179;
    }
}
