<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\LatteRenderer;
use App\Model\AccessControl;
use App\Model\CompositeType;
use App\Model\Configuration;
use App\Model\Entity;
use App\Model\FetchIndex;
use App\Model\FetchRequestTemplate;
use App\Model\Project;
use App\Model\Role;
use App\Model\UniquenessConstraint;
use App\Tests\Support\GeneratorTestCase;
use Exception;
use Override;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\ManagedObject;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\PropertyListSerialization;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UUID;

final class LatteRendererTest extends GeneratorTestCase
{
    private LatteRenderer $renderer;
    private URL $viewsURL;

    /**
     * Stands up one bundle-shaped directory the renderer loads its templates from, so no probe
     * template is ever written into the application's own views.
     * @throws Exception
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $bundleURL = $this->makeTemporaryDirectory("renderer");
        $this->viewsURL = $bundleURL->appendingPathComponent("Resources")->appendingPathComponent("Views");
        FileManager::default()->createDirectory($this->viewsURL, true);
        PropertyListSerialization::writePropertyList(new Dictionary(["CFBundleName" => "Bookstore"]), $bundleURL->appendingPathComponent("Info")->appendingPathExtension("plist"));
        $this->renderer = new LatteRenderer(Bundle::bundleWithURL($bundleURL));
    }

    /**
     * Renders a one-off template through the renderer under test.
     * @param array<string, mixed> $context
     * @throws Exception
     */
    private function render(string $template, array $context = []): string
    {
        $name = "Probe" . new UUID()->uuidString;
        FileManager::default()->createFile($this->viewsURL->appendingPathComponent($name)->appendingPathExtension("latte")->path, $template);
        return $this->renderer->render($name, $context);
    }

    /**
     * @throws Exception
     */
    private function badge(ManagedObject $object): string
    {
        return $this->render("{badge(\$object)}", ["object" => $object]);
    }

    /**
     * The page is painted before the scripts size the panes, so the widths have to be valid as the server writes them.
     * @throws Exception
     */
    public function testTheEditorWritesThePaneWidthsWithTheirDecimals(): void
    {
        $view = FileManager::default()->contents(dirname(__DIR__, 2) . "/Resources/Views/Editor.latte") ?? self::fail("The Editor has no view");
        $this->assertSame(3, preg_match_all('/width: \{[^}]*\$paneSizes[^}]*}%/', $view, $matches));
        $template = implode("", array_map(fn(string $width): string => "<p style=\"$width\"></p>", $matches[0]));
        $this->assertSame('<p style="width: 19.8828125%"></p><p style="width: 50.1171875%"></p><p style="width: 30%"></p>', $this->render($template, ["paneSizes" => new ArrayClass([19.8828125, 50.1171875, 30])]));
    }

    private function expectedBadge(string $letter, string $family): string
    {
        return "<span class=\"model-badge is-$family\" aria-hidden=\"true\">$letter</span>";
    }

    /**
     * @throws Exception
     */
    public function testATemplateIsRenderedWithTheContextItIsGiven(): void
    {
        self::assertSame("Bookstore", $this->render("{\$name}", ["name" => "Bookstore"]));
    }

    /**
     * @throws Exception
     */
    public function testTheReadableFilterSpellsAValueOutForAReader(): void
    {
        self::assertSame("true", $this->render("{\$value|readable}", ["value" => true]));
        self::assertSame("Bookstore", $this->render("{\$value|readable}", ["value" => "Bookstore"]));
    }

    /**
     * @throws Exception
     */
    public function testTheCamelCaseFilterTurnsAnEditedNameIntoAnIdentifier(): void
    {
        self::assertSame("publishedOn", $this->render("{\$value|camelCase}", ["value" => "published on"]));
    }

    /**
     * @throws Exception
     */
    public function testTheFirstLowerFilterLowersOnlyTheLeadingLetter(): void
    {
        self::assertSame("bookStore", $this->render("{\$value|firstLower}", ["value" => "BookStore"]));
    }

    /**
     * @throws Exception
     */
    public function testTheCoercedFilterReadsAValueBackAsTheAttributeTypeItIsStoredAs(): void
    {
        self::assertSame("42", $this->render("{\$value|coerced: \$type}", ["value" => "42", "type" => AttributeType::integer32->value]));
    }

    /**
     * @throws Exception
     */
    public function testTheNonemptyFilterTurnsABlankStringIntoNothingSoADefaultCanTakeOver(): void
    {
        self::assertSame("none", $this->render("{(\$value|nonempty) ?? \"none\"}", ["value" => ""]));
        self::assertSame("set", $this->render("{(\$value|nonempty) ?? \"none\"}", ["value" => "set"]));
    }

    /**
     * @throws Exception
     */
    public function testTheJsonFilterHandsTheFrontendAValueItCanParse(): void
    {
        self::assertSame("[1,2]", $this->render("{\$value|json|noescape}", ["value" => [1, 2]]));
    }

    /**
     * @throws Exception
     */
    public function testTheLocalizedStringFunctionIsAvailableToTemplates(): void
    {
        self::assertSame("Entity", $this->render("{localized_string(\"Entity\")}"));
    }

    /**
     * @throws Exception
     */
    public function testTheViteAssetFunctionHandsTemplatesTheEntryPointsToLoad(): void
    {
        self::assertSame("", $this->render("{vite_asset()->client}"));
    }

    /**
     * @throws Exception
     */
    public function testAnEntityAndACompositeTypeAreDrawnAsTypes(): void
    {
        self::assertSame($this->expectedBadge("E", "type"), $this->badge($this->makeEmptyEntity("Book")));
        self::assertSame($this->expectedBadge("C", "type"), $this->badge(new CompositeType($this->context)));
    }

    /**
     * @throws Exception
     */
    public function testAnAttributeIsDrawnAsAnAttributeWhateverItsType(): void
    {
        $book = $this->makeEmptyEntity("Book");
        foreach ([AttributeType::string, AttributeType::boolean, AttributeType::binaryData, AttributeType::uri, AttributeType::uuid, AttributeType::integer16, AttributeType::double] as $type) {
            self::assertSame($this->expectedBadge("A", "property"), $this->badge($this->addAttribute($book, "value" . $type->value, $type)));
        }
    }

    /**
     * @throws Exception
     */
    public function testARelationshipIsDrawnAsARelationshipWhateverItHolds(): void
    {
        $book = $this->makeEmptyEntity("Book");
        self::assertSame($this->expectedBadge("R", "property"), $this->badge($this->addRelationship($book, "author", "Author")));
        self::assertSame($this->expectedBadge("R", "property"), $this->badge($this->addRelationship($book, "chapters", "Chapter", true)));
    }

    /**
     * @throws Exception
     */
    public function testAFetchedPropertyAndAFetchRequestShareALetterButNotAFamily(): void
    {
        self::assertSame($this->expectedBadge("F", "property"), $this->badge($this->addFetchedProperty($this->makeEmptyEntity("Book"), "recentReviews", "Review")));
        self::assertSame($this->expectedBadge("F", "query"), $this->badge(new FetchRequestTemplate($this->context)));
    }

    /**
     * @throws Exception
     */
    public function testAnIndexAndAConstraintAreDrawnAsQueries(): void
    {
        self::assertSame($this->expectedBadge("I", "query"), $this->badge(new FetchIndex($this->context)));
        self::assertSame($this->expectedBadge("U", "query"), $this->badge(new UniquenessConstraint($this->context)));
    }

    /**
     * @throws Exception
     */
    public function testAnAccessControlAndARoleAreDrawnAsAccess(): void
    {
        self::assertSame($this->expectedBadge("K", "access"), $this->badge($this->makeAccessControl()));
        self::assertSame($this->expectedBadge("G", "access"), $this->badge($this->makeRole()));
    }

    /**
     * @throws Exception
     */
    public function testTheModelAndAConfigurationAreDrawnAsPartOfTheModel(): void
    {
        self::assertSame($this->expectedBadge("M", "model"), $this->badge($this->model));
        self::assertSame($this->expectedBadge("C", "model"), $this->badge(new Configuration($this->context)));
    }

    /**
     * @throws Exception
     */
    public function testAProjectOnADarkColorIsDrawnInItsColorWithAWhiteLetter(): void
    {
        self::assertSame("<span class=\"model-badge is-project\" style=\"--badge-color: #2868a6\" aria-hidden=\"true\">B</span>", $this->badge($this->makeColoredProject("bookstore", "#2868a6")));
    }

    /**
     * @throws Exception
     */
    public function testAProjectOnALightColorIsDrawnWithADarkLetter(): void
    {
        self::assertSame("<span class=\"model-badge is-project is-light\" style=\"--badge-color: #19E68D\" aria-hidden=\"true\">Ñ</span>", $this->badge($this->makeColoredProject("ñandú", "#19E68D")));
    }

    /**
     * @throws Exception
     */
    public function testAProjectNameIsEscapedAndAColorThatIsNotHexadecimalIsLeftOut(): void
    {
        self::assertSame("<span class=\"model-badge is-project\" aria-hidden=\"true\">&lt;</span>", $this->badge($this->makeColoredProject("<b>", "red; background: url(x)")));
    }

    /**
     * @throws Exception
     */
    public function testATemplateCanAskWhetherAColorIsLight(): void
    {
        self::assertSame("light dark dark", $this->render("{is_light_color(\"#19E68D\") ? light : dark} {is_light_color(\"#2868a6\") ? light : dark} {is_light_color(null) ? light : dark}"));
    }

    private function makeColoredProject(string $name, string $color): Project
    {
        $project = new Project($this->context);
        $project->name = $name;
        $project->color = $color;
        return $project;
    }

    /**
     * @throws Exception
     */
    private function makeRole(): Role
    {
        $role = new Role($this->context);
        $role->name = "Admin";
        $this->model->addRolesObject($role);
        return $role;
    }

    /**
     * @throws Exception
     */
    private function makeAccessControl(): AccessControl
    {
        $accessControl = new AccessControl($this->context);
        $accessControl->name = "Readable";
        return $accessControl;
    }
}
