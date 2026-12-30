<?php

declare(strict_types=1);

namespace App\ViewControllers;

use Exception;
use Locale;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UserDefaults;
use Sabatier\Service\Action;
use Sabatier\Service\Endpoint;
use Sabatier\Service\HTMLTransformer;
use Sabatier\Service\JSONTransformer;
use App\AppearanceTheme;
use App\LLM\Provider;
use Sabatier\Service\Outlet;
use Sabatier\Service\ViewController;
use const App\AutomaticallyDeleteProjectFoldersPreferencesKey;
use const App\AutomaticallyDeleteMappingModelFilesPreferencesKey;
use const App\AppearanceThemePreferencesKey;
use const App\CompanyNamePreferencesKey;
use const App\EditorAssistantEnabledPreferencesKey;
use const App\EditorAssistantSizePreferencesKey;
use const App\EditorSelectedViewPreferencesKey;
use const App\EditorSplitSizesPreferencesKey;
use const App\ExportIncludeCommentsPreferencesKey;
use const App\ExportIncludeDataPreferencesKey;
use const App\ExportLastDirectoryPreferencesKey;
use const App\LLMMaximumContextTokensPreferencesKey;
use const App\LLMModelPreferencesKey;
use const App\LLMProviderPreferencesKey;
use const App\LLMProvidersPreferencesKey;
use const App\TranscriptionAPIKeyPreferencesKey;
use const App\TranscriptionLanguagePreferencesKey;
use const App\TranscriptionModelPreferencesKey;
use const App\TranscriptionURLPreferencesDefault;
use const App\TranscriptionURLPreferencesKey;

/** Serves the Preferences window and stores what is changed in it. */
#[Endpoint("Preferences", transformers: [HTMLTransformer::class])]
final class PreferencesController extends ViewController
{
    /** @var array<string> The ISO-639-1 codes the dictation menu offers, in the order of their English names. */
    private const array transcriptionLanguageCodes = ["ar", "zh", "nl", "en", "fr", "de", "hi", "it", "ja", "ko", "pl", "pt", "ru", "es", "tr"];

    #[Override]
    protected string $name = "Preferences";
    /** @var ArrayClass<string> */
    #[Override]
    protected ArrayClass $allowedMethods {
        get => new ArrayClass([HTTPRequestMethod::get, HTTPRequestMethod::post]);
    }
    #[Outlet]
    public ?string $companyName {
        get => UserDefaults::standard()->string(CompanyNamePreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, CompanyNamePreferencesKey);
        }
    }
    #[Outlet]
    public string $appearanceTheme {
        get => AppearanceTheme::preferred()->value;
        set {
            UserDefaults::standard()->setObject((AppearanceTheme::tryFrom($value) ?? AppearanceTheme::system)->value, AppearanceThemePreferencesKey);
        }
    }
    #[Outlet]
    public bool $automaticallyDeleteProjectFolders {
        get => UserDefaults::standard()->bool(AutomaticallyDeleteProjectFoldersPreferencesKey);
        set {
            UserDefaults::standard()->setBool($value, AutomaticallyDeleteProjectFoldersPreferencesKey);
        }
    }
    #[Outlet]
    public bool $automaticallyDeleteMappingModelFiles {
        get => UserDefaults::standard()->bool(AutomaticallyDeleteMappingModelFilesPreferencesKey);
        set {
            UserDefaults::standard()->setBool($value, AutomaticallyDeleteMappingModelFilesPreferencesKey);
        }
    }
    #[Outlet]
    public ?string $editorSelectedView {
        get => UserDefaults::standard()->string(EditorSelectedViewPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, EditorSelectedViewPreferencesKey);
        }
    }
    /** @var ArrayClass<int|float>|null The widths of the editor's panes, in percent, with the inspector in the third. */
    #[Outlet]
    public ?ArrayClass $editorSplitSizes {
        get => UserDefaults::standard()->array(EditorSplitSizesPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, EditorSplitSizesPreferencesKey);
        }
    }
    #[Outlet]
    public bool $editorAssistantEnabled {
        get => UserDefaults::standard()->bool(EditorAssistantEnabledPreferencesKey);
        set {
            UserDefaults::standard()->setBool($value, EditorAssistantEnabledPreferencesKey);
        }
    }
    /** @var float The width of the Assistant, in percent. */
    #[Outlet]
    public float $editorAssistantSize {
        get => UserDefaults::standard()->float(EditorAssistantSizePreferencesKey);
        set {
            UserDefaults::standard()->setFloat($value, EditorAssistantSizePreferencesKey);
        }
    }
    #[Outlet]
    public ?string $exportLastDirectory {
        get => UserDefaults::standard()->string(ExportLastDirectoryPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, ExportLastDirectoryPreferencesKey);
        }
    }
    #[Outlet]
    public bool $exportIncludeData {
        get => UserDefaults::standard()->bool(ExportIncludeDataPreferencesKey);
        set {
            UserDefaults::standard()->setBool($value, ExportIncludeDataPreferencesKey);
        }
    }
    #[Outlet]
    public bool $exportIncludeComments {
        get => UserDefaults::standard()->bool(ExportIncludeCommentsPreferencesKey);
        set {
            UserDefaults::standard()->setBool($value, ExportIncludeCommentsPreferencesKey);
        }
    }
    #[Outlet]
    public ?string $editorAIProvider {
        get => UserDefaults::standard()->string(LLMProviderPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, LLMProviderPreferencesKey);
        }
    }
    #[Outlet]
    public ?string $editorAIModel {
        get => UserDefaults::standard()->string(LLMModelPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, LLMModelPreferencesKey);
        }
    }
    /** @var ArrayClass<Dictionary<mixed>>|null The providers as they are stored. */
    #[Outlet]
    public ?ArrayClass $editorAIProviders {
        get => UserDefaults::standard()->array(LLMProvidersPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, LLMProvidersPreferencesKey);
        }
    }
    /** @var int The tokens a conversation may reach before the Assistant summarizes its oldest turns, or zero to never summarize. Null returns to the default. */
    #[Outlet]
    public int $maximumContextTokens {
        get => UserDefaults::standard()->integer(LLMMaximumContextTokensPreferencesKey);
        set(int|float|null $value) {
            UserDefaults::standard()->setObject($value === null ? null : max(0, (int)$value), LLMMaximumContextTokensPreferencesKey);
        }
    }
    /** @var string|null Moving to another server discards the stored key, which belongs to the server it was typed for and must not be sent to a different one. */
    #[Outlet]
    public ?string $transcriptionURL {
        get => UserDefaults::standard()->string(TranscriptionURLPreferencesKey);
        set {
            $current = new URL(UserDefaults::standard()->string(TranscriptionURLPreferencesKey) ?? TranscriptionURLPreferencesDefault);
            $new = new URL($value ?? TranscriptionURLPreferencesDefault);
            if ($new->scheme !== $current->scheme || $new->host !== $current->host || $new->port !== $current->port) {
                UserDefaults::standard()->removeObject(TranscriptionAPIKeyPreferencesKey);
            }
            UserDefaults::standard()->setObject($value, TranscriptionURLPreferencesKey);
        }
    }
    #[Outlet]
    public ?string $transcriptionModel {
        get => UserDefaults::standard()->string(TranscriptionModelPreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, TranscriptionModelPreferencesKey);
        }
    }
    #[Outlet]
    public ?string $transcriptionLanguage {
        get => UserDefaults::standard()->string(TranscriptionLanguagePreferencesKey);
        set {
            UserDefaults::standard()->setObject($value, TranscriptionLanguagePreferencesKey);
        }
    }
    /** @var Dictionary<string> The English name of each language the dictation menu offers, by code. A stored code the menu does not list is added, or saving any other preference would erase it. */
    #[Outlet]
    public Dictionary $transcriptionLanguages {
        get {
            $codes = new ArrayClass(self::transcriptionLanguageCodes);
            $stored = $this->transcriptionLanguage ?? "";
            if ($stored !== "" && !$codes->containsElement($stored)) {
                $codes->append($stored);
            }
            return $codes->reduce(new Dictionary(), function (Dictionary $result, string $code): Dictionary {
                $result[$code] = Locale::getDisplayLanguage($code, "en") ?: $code;
                return $result;
            });
        }
    }
    /** @var string|null Write-only, so the stored credential is never rendered into the page, with the same tidiness `Provider::$redactedDictionaryRepresentation` describes; null is the untouched field of a form that does not show it and keeps the stored key, while an empty string removes it. */
    public ?string $transcriptionAPIKey {
        set {
            match ($value) {
                null => null,
                "" => UserDefaults::standard()->removeObject(TranscriptionAPIKeyPreferencesKey),
                default => UserDefaults::standard()->setObject($value, TranscriptionAPIKeyPreferencesKey),
            };
        }
    }
    #[Outlet]
    public bool $hasTranscriptionAPIKey {
        get => (UserDefaults::standard()->string(TranscriptionAPIKeyPreferencesKey) ?? "") !== "";
    }
    /** @var ArrayClass<Provider> */
    #[Outlet]
    private(set) ArrayClass $aiProviders {
        get => $this->aiProviders ??= Provider::all();
    }

    #[Override]
    public function viewWillLoad(): void
    {
        $this->title = "Preferences";
    }

    /**
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class])]
    public function synchronize(): void
    {
        $parameters = $this->request->parameters;
        foreach ($parameters as $key => $value) {
            if ($key === "editorAIProviders") {
                $value = $this->editorAIProvidersWithPreservedAPIKeys($value);
            }
            $this->$key = $value instanceof Nil ? null : $value;
        }
        $this->data = UserDefaults::standard()->dictionaryRepresentation();
    }

    /**
     * @param ArrayClass<Dictionary<mixed>> $providers
     * @return ArrayClass<Dictionary<mixed>>
     */
    private function editorAIProvidersWithPreservedAPIKeys(ArrayClass $providers): ArrayClass
    {
        /** @var ArrayClass<Dictionary<mixed>> $storedProviders */
        $storedProviders = UserDefaults::standard()->array(LLMProvidersPreferencesKey) ?? new ArrayClass();
        /** @var Dictionary<Dictionary<mixed>> $storedProvidersByIdentifier */
        $storedProvidersByIdentifier = $storedProviders->reduce(new Dictionary(), function (Dictionary $result, Dictionary $storedProvider): Dictionary {
            $result[(string)$storedProvider["identifier"]] = $storedProvider;
            return $result;
        });
        return $providers->map(function (Dictionary $provider) use ($storedProvidersByIdentifier): Dictionary {
            $identifier = (string)$provider["identifier"];
            $credentialIdentifier = (string)($provider["credentialIdentifier"] ?? $identifier);
            $provider->removeValueForKey("credentialIdentifier");
            if ($identifier === "") {
                return $provider;
            }
            $apiKey = (string)($provider["apiKey"] ?? "");
            if ($apiKey !== "") {
                return $provider;
            }
            $storedProvider = $storedProvidersByIdentifier[$credentialIdentifier];
            if (!$storedProvider) {
                return $provider;
            }
            $provider["apiKey"] = $storedProvider["apiKey"] ?? "";
            return $provider;
        });
    }
}
