<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace App\ViewControllers;

use App\Approval\WritePreview;
use App\Approval\WritePreviewBuilder;
use App\Bundles\BundleUpdater;
use App\Bundles\ExtractLocalizablesTransaction;
use App\Bundles\NewModelVersionTransaction;
use App\Bundles\ReorderPropertiesTransaction;
use App\Bundles\SaveBundleTransaction;
use App\Bundles\SubclassTransaction;
use App\FileWriters\Generators\AuthorizableCodeGenerator;
use App\FileWriters\Generators\AuthorizableRoleCodeGenerator;
use App\FileWriters\Generators\AuthorizationCodeGenerator;
use App\FileWriters\Generators\PropertyAttributeGenerator;
use App\LLM\ConversationRunner;
use App\LLM\IsolatedToolExecutor;
use App\LLM\Provider;
use App\LLM\RunStatus;
use App\Model\AccessControl;
use App\Model\Attachment;
use App\Model\Attribute;
use App\Model\CompositeType;
use App\Model\Configuration;
use App\Model\Conversation;
use App\Model\ConversationGroup;
use App\Model\ConversationHistory;
use App\Model\Entity;
use App\Model\EntityType;
use App\Model\FetchIndex;
use App\Model\FetchIndexElement;
use App\Model\FetchRequestTemplate;
use App\Model\Message;
use App\Model\Project;
use App\Model\Property;
use App\Model\Relationship;
use App\Model\Role;
use App\Model\ToolCall;
use App\Model\UniquenessConstraint;
use Exception;
use Override;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\DeleteRule;
use Sabatier\CoreData\FetchIndexElementType;
use Sabatier\CoreData\FetchRequestResultType;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\KeyedUnarchiver;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\SearchPathDirectory;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\SortDescriptor;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\URLFileTypeMappings;
use Sabatier\Foundation\UserDefaults;
use Sabatier\Foundation\UUID;
use Sabatier\Service\Action;
use Sabatier\Service\AuthorizationScope;
use Sabatier\Service\BadRequestException;
use Sabatier\Service\Endpoint;
use Sabatier\Service\ForbiddenException;
use Sabatier\Service\HTMLTransformer;
use Sabatier\Service\InternalServerErrorException;
use Sabatier\Service\JSONTransformer;
use Sabatier\Service\LLM\LLMConversationCompactor;
use Sabatier\Service\LLM\LLMExecutionPolicy;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\TranscriptionClient;
use Sabatier\Service\MCP\MCPInstructionsProvider;
use Sabatier\Service\MCP\Resources\ResourceRegistry;
use Sabatier\Service\MCP\Resources\ResourceResolver;
use Sabatier\Service\MCP\Response\ResourceContents;
use Sabatier\Service\MCP\Response\ToolCallResult;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\MCP\Schema\AttributeSchemaFactory;
use Sabatier\Service\MCP\Schema\ModelDescriptor;
use Sabatier\Service\MCP\Schema\ModelSchemaExtractor;
use Sabatier\Service\MCP\Schema\PredicateGuideFactory;
use Sabatier\Service\MCP\Schema\SchemaLocalizer;
use Sabatier\Service\MCP\Schema\VocabularyRepository;
use Sabatier\Service\MCP\ToolResolver;
use Sabatier\Service\MCP\Tools\ToolRegistry;
use Sabatier\Service\NotFoundException;
use Sabatier\Service\Outlet;
use Throwable;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;
use const App\EditorAssistantEnabledPreferencesKey;
use const App\EditorAssistantSizePreferencesKey;
use const App\EditorGraphViewValue;
use const App\EditorSelectedViewPreferencesKey;
use const App\EditorSplitSizesPreferencesKey;
use const App\EditorTableViewValue;
use const App\LLMMaximumContextTokensPreferencesKey;
use const App\LLMModelPreferencesKey;
use const App\LLMProviderPreferencesDefault;
use const App\LLMProviderPreferencesKey;
use const App\TranscriptionAPIKeyPreferencesKey;
use const App\TranscriptionLanguagePreferencesKey;
use const App\TranscriptionModelPreferencesDefault;
use const App\TranscriptionModelPreferencesKey;
use const App\TranscriptionURLPreferencesDefault;
use const App\TranscriptionURLPreferencesKey;
use const Sabatier\CoreData\SQLStoreType;
use const Sabatier\Foundation\kCFBundleDocumentTypesKey;
use const Sabatier\Foundation\kCFBundleTypeNameKey;

/** Serves the model editor and the actions of its menus, its inspector and the Assistant. */
#[Endpoint("Editor", transformers: [HTMLTransformer::class])]
final class EditorController extends ProjectController
{
    private const int maximumTranscriptionPromptLength = 800;

    public const string tableViewValue = EditorTableViewValue;
    public const string graphViewValue = EditorGraphViewValue;
    #[Override]
    protected string $name = "Editor";
    /** @var ArrayClass<string> */
    #[Override]
    protected ArrayClass $allowedMethods {
        get => new ArrayClass([HTTPRequestMethod::get, HTTPRequestMethod::post]);
    }
    #[Outlet]
    public ?string $selectedView {
        get => UserDefaults::standard()->string(EditorSelectedViewPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, EditorSelectedViewPreferencesKey);
        }
    }
    /** @var ArrayClass<int|float>|null The widths of the editor's panes, in percent, with the inspector in the third. */
    #[Outlet]
    public ?ArrayClass $splitSizes {
        get => UserDefaults::standard()->array(EditorSplitSizesPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, EditorSplitSizesPreferencesKey);
        }
    }
    #[Outlet]
    public bool $isAssistantEnabled {
        get => UserDefaults::standard()->bool(EditorAssistantEnabledPreferencesKey);
        set {
            UserDefaults::standard()->setBool($value, EditorAssistantEnabledPreferencesKey);
        }
    }
    #[Outlet]
    public float $assistantSize {
        get => UserDefaults::standard()->float(EditorAssistantSizePreferencesKey);
    }
    /** @var ArrayClass<int|float> The widths the panes open at, in percent. The Assistant stands where the inspector does, at a width of its own and leaving at least a fifth to the content, as `EditorSplitViewController` keeps it. */
    #[Outlet]
    private(set) ArrayClass $paneSizes {
        get {
            if (isset($this->paneSizes)) {
                return $this->paneSizes;
            }
            $splitSizes = $this->splitSizes ?? new ArrayClass([20, 60, 20]);
            if (!$this->isAssistantEnabled) {
                return $this->paneSizes = $splitSizes;
            }
            $sourceSize = min($splitSizes[0], 60);
            $assistantSize = max(20, min($this->assistantSize, 80 - $sourceSize));
            return $this->paneSizes = new ArrayClass([$sourceSize, 100 - $sourceSize - $assistantSize, $assistantSize]);
        }
    }
    /** @var bool Whether the selected conversation has messages, which is when its provider stops being the user's to choose. */
    #[Outlet]
    public bool $isProviderLocked {
        get => $this->selectedConversation !== null && !$this->selectedConversation->messages->isEmpty;
    }
    /** @var string The provider the next message goes to. */
    #[Outlet]
    public string $assistantProviderIdentifier {
        get => $this->isProviderLocked ? $this->selectedConversation->provider ?? $this->selectedLLMProviderIdentifier : $this->selectedLLMProviderIdentifier;
    }
    /** @var ArrayClass<ConversationGroup> */
    #[Outlet]
    private(set) ArrayClass $conversationGroups {
        get => $this->conversationGroups ??= new ConversationHistory($this->project->conversations)->groups;
    }
    /** @var bool Whether dictation can reach a transcription service: the default endpoint is OpenAI's, which refuses a recording without a key, while a server the user pointed it at may need none. */
    #[Outlet]
    public bool $isDictationConfigured {
        get => $this->transcriptionClient->key !== null || $this->transcriptionClient->endpoint?->absoluteString !== TranscriptionURLPreferencesDefault;
    }
    #[Outlet]
    public string $selectedLLMProviderIdentifier {
        get => UserDefaults::standard()->string(LLMProviderPreferencesKey) ?? LLMProviderPreferencesDefault;
        set {
            UserDefaults::standard()->setObject($value, LLMProviderPreferencesKey);
        }
    }
    #[Outlet]
    public ?string $selectedAIModel {
        get => UserDefaults::standard()->string(LLMModelPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, LLMModelPreferencesKey);
        }
    }
    /** @var ArrayClass<Provider> */
    #[Outlet]
    private(set) ArrayClass $aiProviders {
        get => $this->aiProviders ??= Provider::all();
    }
    /** @var ArrayClass<string> The tools whose answers the Assistant renders in an interface of their own. */
    #[Outlet]
    private(set) ArrayClass $appToolNames {
        get => $this->appToolNames ??= $this->appResources->keys;
    }
    #[Outlet]
    public bool $isTableViewSelected {
        get => $this->selectedView === self::tableViewValue;
    }
    #[Outlet]
    public bool $isGraphViewSelected {
        get => $this->selectedView === self::graphViewValue;
    }
    #[Outlet]
    private(set) bool $isSQLViewerEnabled {
        get {
            if (isset($this->isSQLViewerEnabled)) {
                return $this->isSQLViewerEnabled;
            }
            if (!($url = $this->project->url)) {
                return $this->isSQLViewerEnabled = false;
            }
            /** @var ArrayClass<Dictionary<string>> $documentTypes */
            $documentTypes = Bundle::bundleWithURL($url)->object(kCFBundleDocumentTypesKey);
            return $this->isSQLViewerEnabled = $documentTypes->contains(fn(Dictionary $dictionary): bool => $dictionary[kCFBundleTypeNameKey] === SQLStoreType);
        }
    }
    /** @var ArrayClass<Project> */
    #[Outlet]
    private(set) ArrayClass $projects {
        /**
         * @throws Exception
         */
        get {
            if (isset($this->projects)) {
                return $this->projects;
            }
            $fetchRequest = Project::fetchRequest();
            $fetchRequest->sortDescriptors = new ArrayClass([new SortDescriptor("creationDate")]);
            $projects = $this->managedObjectContext->fetch($fetchRequest);
            if ($projects->count > 1 && ($index = $projects->firstIndex(fn(Project $project): bool => $project->isEqual($this->project)))) {
                $projects->insertAt($projects->removeAt($index), 0);
            }
            return $this->projects = $projects;
        }
    }
    /** @var ArrayClass<ManagedObject> */
    private ArrayClass $selections {
        /**
         * @throws Exception
         */
        get {
            if (isset($this->selections)) {
                return $this->selections;
            }
            $selections = new ArrayClass();
            $keys = ["entity", "fetchRequest", "configuration", "composite", "constraint", "property", "index", "element", "accessControl", "role"];
            foreach ($keys as $key) {
                if (!($objectID = $this->referenceObject($key))) {
                    continue;
                }
                /** @var class-string<ManagedObject> $managedObjectClass */
                $managedObjectClass = match ($key) {
                    "entity" => Entity::class,
                    "fetchRequest" => FetchRequestTemplate::class,
                    "configuration" => Configuration::class,
                    "composite" => CompositeType::class,
                    "constraint" => UniquenessConstraint::class,
                    "property" => Property::class,
                    "index" => FetchIndex::class,
                    "element" => FetchIndexElement::class,
                    "accessControl" => AccessControl::class,
                    "role" => Role::class,
                };
                if (!($selection = $this->fetchByReference($managedObjectClass, $objectID))) {
                    break;
                }
                $selections->append($selection);
            }
            return $this->selections = $selections;
        }
    }
    #[Outlet]
    public ?Entity $selectedEntity {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(Entity::class);
    }
    #[Outlet]
    public ?Property $selectedProperty {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(Property::class);
    }
    #[Outlet]
    public ?FetchIndex $selectedIndex {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(FetchIndex::class);
    }
    #[Outlet]
    public ?FetchIndexElement $selectedIndexElement {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(FetchIndexElement::class);
    }
    #[Outlet]
    public ?UniquenessConstraint $selectedUniquenessConstraint {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(UniquenessConstraint::class);
    }
    #[Outlet]
    public ?FetchRequestTemplate $selectedFetchRequestTemplate {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(FetchRequestTemplate::class);
    }
    #[Outlet]
    public ?Configuration $selectedConfiguration {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(Configuration::class);
    }
    #[Outlet]
    public ?CompositeType $selectedCompositeType {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(CompositeType::class);
    }
    #[Outlet]
    public ?AccessControl $selectedAccessControl {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(AccessControl::class);
    }
    #[Outlet]
    public ?Role $selectedRole {
        /**
         * @throws Exception
         */
        get => $this->selectedObject(Role::class);
    }
    private bool $isSelectedConversationResolved = false;
    #[Outlet]
    private(set) ?Conversation $selectedConversation {
        get {
            if ($this->isSelectedConversationResolved) {
                return $this->selectedConversation;
            }
            $this->isSelectedConversationResolved = true;
            if ($this->request->parameters["fresh"] === "1") {
                return $this->selectedConversation = null;
            }
            return $this->selectedConversation = $this->project->selectedConversation;
        }
        set {
            $this->isSelectedConversationResolved = true;
            $this->selectedConversation = $value;
        }
    }
    #[Outlet]
    public ?ManagedObject $selection {
        /**
         * @throws Exception
         */
        get => $this->selections->last;
    }
    /** @var ArrayClass<ManagedObject> */
    #[Outlet]
    private(set) ArrayClass $breadcrumb {
        /**
         * @throws Exception
         */
        get => $this->breadcrumb ??= new ArrayClass([$this->project, $this->project->model ?? throw new NotFoundException("Model not found")])->appendingContentsOf($this->selections);
    }
    /** @var ArrayClass<object{name: string, value: int}> */
    #[Outlet]
    private(set) ArrayClass $attributeTypes {
        get => $this->attributeTypes ??= new ArrayClass(AttributeType::cases())->compactMap(fn(AttributeType $type): ?object => match ($type) {
            AttributeType::undefined, AttributeType::decimal, AttributeType::double, AttributeType::float, AttributeType::string, AttributeType::boolean, AttributeType::date, AttributeType::transformable => (object)["name" => ucfirst($type->name), "value" => $type->value],
            AttributeType::uuid, AttributeType::uri => (object)["name" => strtoupper($type->name), "value" => $type->value],
            AttributeType::integer16 => (object)["name" => "Integer 16", "value" => $type->value],
            AttributeType::integer32 => (object)["name" => "Integer 32", "value" => $type->value],
            AttributeType::integer64 => (object)["name" => "Integer 64", "value" => $type->value],
            AttributeType::binaryData => (object)["name" => "Binary Data", "value" => $type->value],
            default => null
        });
    }
    /** @var ArrayClass<object{name: string, value: int}> */
    #[Outlet]
    private(set) ArrayClass $fetchRequestResultTypes {
        get => $this->fetchRequestResultTypes ??= new ArrayClass(FetchRequestResultType::cases())->compactMap(fn(FetchRequestResultType $type): object => (object)["name" => match ($type) {
            FetchRequestResultType::managedObjectResultType => "Objects",
            FetchRequestResultType::managedObjectIDResultType => "Object IDs",
            FetchRequestResultType::dictionaryResultType => "Dictionaries",
            default => null
        }, "value" => $type->value]);
    }
    /** @var ArrayClass<object{name: string, value: int}> */
    #[Outlet]
    private(set) ArrayClass $deleteRules {
        get => $this->deleteRules ??= new ArrayClass(DeleteRule::cases())->map(fn(DeleteRule $rule): object => (object)["name" => match ($rule) {
            DeleteRule::noActionDeleteRule => "No Action",
            DeleteRule::nullifyDeleteRule => "Nullify",
            DeleteRule::cascadeDeleteRule => "Cascade",
            DeleteRule::denyDeleteRule => "Deny",
        }, "value" => $rule->value]);
    }
    /** @var ArrayClass<object{name: string, value: int}> */
    #[Outlet]
    private(set) ArrayClass $relationshipTypes {
        get => $this->relationshipTypes ??= new ArrayClass([
            (object)["name" => "To One", "value" => 0],
            (object)["name" => "To Many", "value" => 1],
        ]);
    }
    /** @var ArrayClass<object{name: string, value: int}> */
    #[Outlet]
    private(set) ArrayClass $collationTypes {
        get => $this->collationTypes ??= new ArrayClass(FetchIndexElementType::cases())->map(fn(FetchIndexElementType $type): object => (object)["name" => match ($type) {
            FetchIndexElementType::binary => "Binary",
            FetchIndexElementType::bTree => "R-Tree",
            FetchIndexElementType::rTree => "B-Tree"
        }, "value" => $type->value]);
    }
    /** @var ArrayClass<object{name: string, value: string}> */
    #[Outlet]
    private(set) ArrayClass $booleanValues {
        get => $this->booleanValues ??= new ArrayClass([
            (object)["name" => "None", "value" => ""],
            (object)["name" => "True", "value" => "true"],
            (object)["name" => "False", "value" => "false"],
        ]);
    }
    /** @var ArrayClass<object{name: string, value: int}> */
    #[Outlet]
    private(set) ArrayClass $scopes {
        get => $this->scopes ??= new ArrayClass(AuthorizationScope::cases())->map(fn(AuthorizationScope $scope): object => (object)["name" => match ($scope) {
            AuthorizationScope::all => "All",
            AuthorizationScope::own => "Own"
        }, "value" => $scope->value]);
    }
    /** @var ArrayClass<object{name: string, summary: string, value: int}> */
    #[Outlet]
    private(set) ArrayClass $entityTypes {
        get => $this->entityTypes ??= new ArrayClass(EntityType::cases())->map(fn(EntityType $type): object => (object)["name" => match ($type) {
            EntityType::none => "None",
            EntityType::authorizable => "Authorizable",
            EntityType::authorizableRole => "Authorizable Role",
            EntityType::authorization => "Authorization"
        }, "summary" => match ($type) {
            EntityType::none => "A plain managed object.",
            EntityType::authorizable => "The account that signs in, with its username, password and roles.",
            EntityType::authorizableRole => "A role an account holds, grouping its authorizations.",
            EntityType::authorization => "One permission a role grants, with its type and scope."
        }, "value" => $type->value]);
    }
    /** @var Set<string> */
    #[Outlet]
    private(set) Set $missingReservedProperties {
        get {
            if (isset($this->missingReservedProperties)) {
                return $this->missingReservedProperties;
            }
            $entity = $this->selectedEntity;
            if ($entity === null || $entity->type === EntityType::none) {
                return $this->missingReservedProperties = new Set();
            }
            $accessControlGenerator = new PropertyAttributeGenerator();
            $reservedPropertyNames = match ($entity->type) {
                EntityType::authorizable => new AuthorizableCodeGenerator($accessControlGenerator)->reservedPropertyNames,
                EntityType::authorizableRole => new AuthorizableRoleCodeGenerator($accessControlGenerator)->reservedPropertyNames,
                EntityType::authorization => new AuthorizationCodeGenerator($accessControlGenerator)->reservedPropertyNames,
                EntityType::none => new ArrayClass(),
            };
            $existing = new Set($entity->attributesByName->keys)->union($entity->relationshipsByName->keys);
            return $this->missingReservedProperties = new Set($reservedPropertyNames)->subtracting($existing);
        }
    }
    /** @var Set<Role> */
    #[Outlet]
    private(set) Set $roles {
        get => $this->roles ??= $this->project->model?->roles ?? new Set();
    }
    /** @var Set<string> */
    #[Outlet]
    private(set) Set $defaultRoles {
        get => $this->defaultRoles ??= $this->roles->map(fn(Role $role): string => $role->name);
    }
    /** @var Set<string> */
    #[Outlet]
    private(set) Set $allRoles {
        get {
            if (isset($this->allRoles)) {
                return $this->allRoles;
            }
            $allRoles = $this->defaultRoles->map(fn(string $name): string => $name);
            $allRoles->insert("Custom...");
            return $this->allRoles = $allRoles;
        }
    }
    #[Outlet]
    private(set) bool $isCustomRole {
        get => $this->isCustomRole ??= $this->selectedRole !== null && !$this->defaultRoles->contains(fn(string $name): bool => $name === $this->selectedRole?->name);
    }
    #[Outlet]
    private(set) int $roleUsageCount {
        get => $this->roleUsageCount ??= $this->selectedRole?->accessControls->count ?? 0;
    }
    private ModelDescriptor $descriptor {
        get => $this->descriptor ??= new ModelDescriptor(new ModelSchemaExtractor($this->managedObjectContext, new AttributeSchemaFactory()), new VocabularyRepository(), new SchemaLocalizer(), new PredicateGuideFactory());
    }
    private ToolRegistry $registry {
        get => $this->registry ??= new ToolRegistry(new ToolResolver($this->managedObjectContext, $this->descriptor)->resolve());
    }
    /** @var Dictionary<ResourceContents> The interfaces the tools declare, by tool name. */
    private Dictionary $appResources {
        get {
            if (isset($this->appResources)) {
                return $this->appResources;
            }
            $resources = new ResourceRegistry(new ResourceResolver()->resolve());
            return $this->appResources = $this->registry->list->reduce(new Dictionary(),
                /**
                 * @param Dictionary<ResourceContents> $apps
                 * @return Dictionary<ResourceContents>
                 */
                function (Dictionary $apps, ToolDescriptor $tool) use ($resources): Dictionary {
                    $resource = $resources->resource((string)($tool->meta["ui"]["resourceUri"] ?? ""));
                    if ($resource !== null) {
                        $apps[$tool->name] = $resource->read();
                    }
                    return $apps;
                });
        }
    }
    /** @var Dictionary<WritePreview> What each write that waits for the user would do, by the identifier of its call. It is worked out when it is shown rather than when the run stops, because the answer may come another day, with other values stored. */
    #[Outlet]
    private(set) Dictionary $writePreviews {
        get => $this->writePreviews ??= ($this->selectedConversation->awaitingToolCalls ?? new Set())->reduce(new Dictionary(),
            /**
             * @param Dictionary<WritePreview> $writePreviews
             * @return Dictionary<WritePreview>
             */
            function (Dictionary $writePreviews, ToolCall $toolCall): Dictionary {
                $writePreviews[$toolCall->identifier] = new WritePreviewBuilder($this->managedObjectContext, $this->descriptor->schema, $toolCall)->writePreview;
                return $writePreviews;
            });
    }
    /** @var LLMExecutionPolicy The one place that says which writes run without asking the user, and it approves none. The public access policy says who may use Singularity, not what the model may do unasked. */
    private LLMExecutionPolicy $executionPolicy {
        get => $this->executionPolicy ??= new LLMExecutionPolicy();
    }
    private ConversationRunner $runner {
        /**
         * @throws Exception
         */
        get {
            if (isset($this->runner)) {
                return $this->runner;
            }
            /** @var string $model */
            $model = $this->request->parameters["model"] ?? UserDefaults::standard()->string(LLMModelPreferencesKey) ?? throw new BadRequestException("No model configured.");
            $provider = Provider::find($this->providerID) ?? throw new InternalServerErrorException("Provider `$this->providerID` not configured");
            $client = $provider->client($model);
            $maximumTokens = UserDefaults::standard()->integer(LLMMaximumContextTokensPreferencesKey);
            return $this->runner = new ConversationRunner($this->managedObjectContext, $this->project, $client, new IsolatedToolExecutor($this->managedObjectContext), $this->executionPolicy, $maximumTokens > 0 ? new LLMConversationCompactor($client, $maximumTokens, intdiv($maximumTokens, 5)) : null);
        }
    }
    private string $providerID {
        get => $this->providerID ??= (string)($this->request->parameters["provider"] ?? UserDefaults::standard()->string(LLMProviderPreferencesKey) ?? throw new BadRequestException("No provider configured."));
    }
    private TranscriptionClient $transcriptionClient {
        get {
            if (isset($this->transcriptionClient)) {
                return $this->transcriptionClient;
            }
            $defaults = UserDefaults::standard();
            $client = new TranscriptionClient($defaults->string(TranscriptionModelPreferencesKey) ?? TranscriptionModelPreferencesDefault, new URL($defaults->string(TranscriptionURLPreferencesKey) ?? TranscriptionURLPreferencesDefault), $defaults->string(TranscriptionAPIKeyPreferencesKey) ?: null);
            $client->language = $defaults->string(TranscriptionLanguagePreferencesKey) ?: null;
            $client->timeoutIntervalForRequest = 120.0;
            $client->maximumRetryCount = 1;
            return $this->transcriptionClient = $client;
        }
    }
    /** @var string The names a dictation is likely to mention, for the model to spell them as they are. The selected entity's properties come last because Whisper reads only the end of a long prompt, about 224 tokens, and the beginning of a longer one is left out for the services that refuse it. */
    private string $transcriptionPrompt {
        /**
         * @throws Exception
         */
        get {
            if (isset($this->transcriptionPrompt)) {
                return $this->transcriptionPrompt;
            }
            $entity = $this->selectedEntity;
            $prompt = new Dictionary([
                "Entities" => $this->project->model?->entities->map(fn(Entity $entity): string => $entity->name)->join(", "),
                "Relationships of $entity?->name" => $entity?->relationships->map(fn(Relationship $relationship): string => $relationship->name)->join(", "),
                "Attributes of $entity?->name" => $entity?->attributes->map(fn(Attribute $attribute): string => $attribute->name)->join(", "),
            ])->filter(fn(?string $names): bool => (bool)$names)->map(fn(string $names, string $label): string => "$label: $names.")->join(" ");
            return $this->transcriptionPrompt = mb_strlen($prompt) <= self::maximumTranscriptionPromptLength ? $prompt : (string)preg_replace("/^\\S*\\s+/", "", mb_substr($prompt, -self::maximumTranscriptionPromptLength));
        }
    }

    /**
     * @throws Exception
     */
    #[Override]
    public function viewWillLoad(): void
    {
        if ($this->request->parameters["partial"] === "1") {
            $this->name = "EditorSelection";
        }
    }

    /**
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class])]
    public function save(): void
    {
        $project = $this->project;
        $updater = new BundleUpdater($project);
        $transaction = new SaveBundleTransaction($updater);
        $transaction->execute();
        $this->managedObjectContext->save();
        $this->data = $project;
    }

    /**
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class])]
    public function import(): void
    {
        $parameters = $this->request->parameters;
        /** @var string $path */
        $path = $parameters["path"] ?? throw new BadRequestException("`path` is required");
        $project = $this->project;
        $model = $project->model ?? throw new InternalServerErrorException("Project model is missing");
        $fileManager = FileManager::default();
        $fileManager->fileExists($path) ?: throw new BadRequestException("File $path does not exist");
        $data = $fileManager->contents($path) ?? throw new InternalServerErrorException("Unable to read model file at `$path`");
        $managedObjectModel = KeyedUnarchiver::unarchiveTopLevelObjectWithData($data);
        $managedObjectModel instanceof ManagedObjectModel ?: throw new InternalServerErrorException("Imported file does not contain a valid ManagedObjectModel");
        $model->managedObjectModel = $managedObjectModel;
        $model->url = URL::fileURL($path);
        $project->model = $model;
        $this->data = $project;
    }

    /**
     * Freezes the model as it stands and opens the next version for editing.
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class])]
    public function version(): void
    {
        $project = $this->project;
        $transaction = new NewModelVersionTransaction($project);
        $transaction->execute();
        $this->managedObjectContext->save();
        $this->data = new Dictionary([
            "project" => $project,
            "frozenVersionName" => $transaction->frozenVersionName,
            "currentVersionName" => $transaction->currentVersionName,
        ]);
    }

    /**
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class])]
    public function subclass(): void
    {
        $transaction = new SubclassTransaction($this->project);
        $transaction->execute();
        $this->save();
    }

    /**
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class])]
    public function localize(): void
    {
        /** @var ArrayClass<string>|null $languages */
        $languages = $this->request->parameters["languages"];
        $transaction = new ExtractLocalizablesTransaction($this->project, $languages === null ? null : new ArrayClass($languages));
        $transaction->execute();
        $this->data = $this->project;
    }

    /**
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class])]
    public function reorder(): void
    {
        $parameters = $this->request->parameters;
        /** @var int $fromIndex */
        $fromIndex = $parameters["fromIndex"] ?? throw new BadRequestException("`fromIndex` is required");
        /** @var int $toIndex */
        $toIndex = $parameters["toIndex"] ?? throw new BadRequestException("`toIndex` is required");
        /** @var string $key */
        $key = $parameters["key"] ?? throw new BadRequestException("`key` is required");
        /** @var string $name */
        $name = $parameters["entity"] ?? throw new BadRequestException("`entity` is required");
        $model = $this->project->model;
        /** @var Entity $entity */
        $entity = $model->entitiesByName[$name] ?? throw new NotFoundException("Entity `$name` was not found");
        $transaction = new ReorderPropertiesTransaction($entity, $key, $fromIndex, $toIndex);
        $transaction->execute();
        $this->managedObjectContext->save();
        $this->data = $entity;
    }

    /**
     * @template SelectionType of ManagedObject
     * @param class-string<SelectionType> $managedObjectClass
     * @return SelectionType|null
     * @throws Exception
     */
    private function selectedObject(string $managedObjectClass): ?ManagedObject
    {
        /** @var SelectionType|null $selection */
        $selection = $this->selections->first(fn(ManagedObject $selection): bool => $selection instanceof $managedObjectClass);
        return $selection;
    }

    /**
     * @throws Exception
     */
    private function buildSystemPrompt(): string
    {
        $project = $this->project;
        $lines = new ArrayClass([
            "Your name is Singularity and you are the assistant inside the editor of the same name. Say your name only when asked.",
            "",
            new MCPInstructionsProvider()->build(),
            "",
            "## Current context",
            "",
            "Project: $project->name (objectID: $project->objectID)",
        ]);
        if ($model = $project->model) {
            $lines->append("Model: $model->name (objectID: $model->objectID)");
        }
        if ($entity = $this->selectedEntity) {
            $lines->append("");
            $lines->append("Selected entity: \"$entity->name\" (objectID: $entity->objectID)");
            if (!$entity->attributes->isEmpty) {
                $attributes = $entity->attributes->map(fn(Attribute $attribute): string => "$attribute->name (objectID: $attribute->objectID, type: {$attribute->type->name}, " . ($attribute->isOptional ? "optional" : "required") . ")")->join(", ");
                $lines->append("  Attributes: $attributes");
            }
            if (!$entity->relationships->isEmpty) {
                $relationships = $entity->relationships->map(fn(Relationship $relationship): string => "$relationship->name (objectID: $relationship->objectID, " . ($relationship->isToMany ? "to-many" : "to-one") . " → $relationship->lazyDestinationEntityName)")->join(", ");
                $lines->append("  Relationships: $relationships");
            }
            if ($entity->superentity) {
                $lines->append("  Parent entity: {$entity->superentity->name} (objectID: {$entity->superentity->objectID})");
            }
        }
        if ($property = $this->selectedProperty) {
            $lines->append("");
            $detail = match (true) {
                $property instanceof Attribute => "Attribute, type: {$property->type->name}",
                $property instanceof Relationship => "Relationship, " . ($property->isToMany ? "to-many" : "to-one") . " → $property->lazyDestinationEntityName",
                default => "Property",
            };
            $optional = $property->isOptional ? "optional" : "required";
            $lines->append("Selected property: \"$property->name\" (objectID: $property->objectID) — $detail, $optional");
        }
        $lines->append("");
        $lines->append("When the user asks questions or requests changes, assume they refer to the selected context unless otherwise specified.");
        $lines->append("");
        $lines->append("## Approval of writes");
        $lines->append("");
        $lines->append("Every call that writes waits for the user: the editor shows them what it would change and runs nothing until they accept it. Make the call directly, without asking for confirmation in the text.");
        $lines->append("");
        $lines->append("- Write only what the user asked for. Never save the project, generate its classes or extract its localizables on your own initiative.");
        $lines->append("- Each call is a question to the user, so ask few: create an entity in one call, with its properties nested in it.");
        $lines->append("- Do not hand writes to a subagent: it cannot make them.");
        $lines->append("- When the result says that the user rejected a call or did not approve it, nothing changed: do not repeat it or look for another way to do the same.");
        $lines->append("- Do not say that something was done until you have the result that confirms it.");
        return $lines->join("\n");
    }

    /**
     * @throws Throwable
     */
    #[Action(HTTPRequestMethod::post, "/assistant", [JSONTransformer::class])]
    public function send(): void
    {
        $parameters = $this->request->parameters;
        /** @var string $content */
        $content = $parameters["content"] ?? throw new BadRequestException("`content` is required");
        $conversation = $this->conversation();
        $userMessage = new Message($this->managedObjectContext);
        $userMessage->role = LLMMessageRole::user;
        $userMessage->content = $content;
        $images = $parameters["images"];
        if ($images instanceof ArrayClass) {
            $fileManager = FileManager::default();
            $attachmentDirectory = $fileManager->url(SearchPathDirectory::applicationSupportDirectory)->appendingPathComponent("Singularity")->appendingPathComponent("Attachments");
            if (!$fileManager->fileExists($attachmentDirectory->path)) {
                $fileManager->createDirectory($attachmentDirectory, true);
            }
            foreach ($images as $image) {
                $extension = URLFileTypeMappings::shared()->preferredExtension((string)$image["mimeType"]) ?? "bin";
                $fileURL = $attachmentDirectory->appendingPathComponent(new UUID()->uuidString . "." . $extension);
                $fileManager->createFile($fileURL->path, base64_decode((string)$image["data"]));
                $attachment = new Attachment($this->managedObjectContext);
                $attachment->name = (string)$image["name"];
                $attachment->url = $fileURL;
                $userMessage->addAttachmentsObject($attachment);
            }
        }
        $conversation->addMessagesObject($userMessage);
        $this->run($conversation, $userMessage, $images instanceof ArrayClass ? $images : null);
    }

    /**
     * Runs the agent again over the stored history without adding a user message, so it continues where the previous run stopped and does not repeat the calls that already answered.
     *
     * @throws Throwable
     */
    #[Action(HTTPRequestMethod::post, "/assistant/retry", [JSONTransformer::class])]
    public function retry(): void
    {
        $conversation = $this->conversation();
        $last = $conversation->messages->last;
        $last !== null && ($last->role !== LLMMessageRole::assistant || !$last->toolCalls->isEmpty) ?: throw new BadRequestException("The conversation has no run to retry.");
        $this->run($conversation);
    }

    /**
     * Takes the user's answer to a write the model asked for. An accepted one runs with the stored arguments, never with any that come in the request, and the run continues once none is left to answer.
     *
     * @throws Throwable
     */
    #[Action(HTTPRequestMethod::post, "/assistant/approval", [JSONTransformer::class])]
    public function answerApproval(): void
    {
        $parameters = $this->request->parameters;
        $isApproved = $parameters["isApproved"];
        is_bool($isApproved) ?: throw new BadRequestException("`isApproved` is required");
        $identifier = (string)($parameters["toolCall"] ?? throw new BadRequestException("`toolCall` is required"));
        /** @var Dictionary<mixed> $snapshot */
        $snapshot = $parameters["conversation"] ?? throw new BadRequestException("`conversation` is required");
        // Read from the store rather than built from the request, so that what runs is what the user was shown.
        $conversation = $this->fetchByReference(Conversation::class, (int)$snapshot[ManagedObjectObjectIDKey]) ?? throw new NotFoundException("Conversation not found");
        $toolCall = $conversation->awaitingToolCalls->first(fn(ToolCall $toolCall): bool => $toolCall->identifier === $identifier) ?? throw new BadRequestException("That call was already answered.");
        $this->runner->answer($toolCall, $isApproved);
        if ($conversation->awaitingToolCalls->isEmpty) {
            $this->run($conversation);
        } else {
            $this->data = $conversation->dictionaryRepresentation;
        }
    }

    /**
     * Answers with the text of a dictated message, which the composer shows for review rather than sending: a transcript misheard is the user's to correct before the Assistant acts on it. The names of the project's entities, and of the selected entity's properties, go with the recording as the prompt, so the model spells them as the model under edit does instead of as it would guess.
     *
     * @throws Throwable
     */
    #[Action(HTTPRequestMethod::post, "/assistant/transcribe", [JSONTransformer::class])]
    public function transcribe(): void
    {
        $parameters = $this->request->parameters;
        $audio = base64_decode((string)($parameters["audio"] ?? throw new BadRequestException("`audio` is required")), true) ?: throw new BadRequestException("`audio` must be a base64-encoded recording.");
        $mimeType = (string)($parameters["mimeType"] ?? throw new BadRequestException("`mimeType` is required"));
        $this->data = new Dictionary(["text" => $this->transcriptionClient->transcribe($audio, $mimeType, $this->transcriptionPrompt)]);
    }

    /** Answers with the interfaces the tools declare, by tool name: the markup the Assistant renders beside an answer. They travel together because they are few and the Assistant does not know which it needs until it shows the calls. */
    #[Action(HTTPRequestMethod::post, "/assistant/apps", [JSONTransformer::class])]
    public function apps(): void
    {
        $this->data = $this->appResources;
    }

    /**
     * Serves the call an interface makes from its iframe, as an MCP host forwards it: the whole result, since the interface reads the data rather than the text. Only reads are admitted — an interface recalculates what it shows and never writes on the user's behalf, which also keeps it clear of the write approval the agent asks for.
     *
     * @throws Throwable
     */
    #[Action(HTTPRequestMethod::post, "/assistant/apps/call", [JSONTransformer::class])]
    public function callApp(): void
    {
        $parameters = $this->request->parameters;
        $name = (string)($parameters["name"] ?? throw new BadRequestException("`name` is required"));
        $arguments = $parameters["arguments"] ?? new Dictionary();
        $arguments instanceof Dictionary ?: throw new BadRequestException("`arguments` must be an object.");
        $this->registry->isReadOnly($name) ?: throw new ForbiddenException("An interface may only call read-only tools.");
        $result = $this->registry->call($name, $arguments);
        $this->data = new ToolCallResult($result->content, $result->isError, $result->structuredContent);
    }

    /**
     * @throws Throwable
     */
    private function conversation(): Conversation
    {
        /** @var Dictionary<mixed> $snapshot */
        $snapshot = $this->request->parameters["conversation"] ?? throw new BadRequestException("`conversation` is required");
        $objectID = $snapshot[ManagedObjectObjectIDKey];
        // One that exists is read from the store: built from the request, it would save its messages and none of its own changes.
        $conversation = $objectID && !$objectID instanceof Nil ? $this->fetchByReference(Conversation::class, (int)$objectID) ?? throw new NotFoundException("Conversation not found") : new Conversation($this->managedObjectContext);
        if (!$snapshot["title"]) {
            $conversation->title = "";
        }
        $conversation->provider = $this->providerID;
        return $conversation;
    }

    /**
     * @param Conversation $conversation The conversation whose history the model receives.
     * @param Message|null $userMessage The message just added, whose images travel inline, or `null` when retrying.
     * @param ArrayClass<Dictionary<string>>|null $images The images of `$userMessage` as they arrived.
     * @throws Throwable
     */
    private function run(Conversation $conversation, ?Message $userMessage = null, ?ArrayClass $images = null): void
    {
        $run = $this->runner->run($conversation, $this->buildSystemPrompt(), $userMessage, $images);
        $data = $conversation->dictionaryRepresentation;
        $data["run"] = new RunStatus($run);
        $this->data = $data;
    }
}
