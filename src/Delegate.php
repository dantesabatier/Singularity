<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace App;

use App\LLM\Provider;
use Override;
use Sabatier\CoreData\MergePolicy;
use Sabatier\CoreData\PersistentStore;
use Sabatier\CoreData\RedisRowCache;
use Sabatier\CoreData\SQLCore;
use Sabatier\CoreData\SQLDebugLevel;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\ObjectClass;
use Sabatier\Foundation\UserDefaults;
use Sabatier\Service\Application;
use Sabatier\Service\ApplicationDelegate;
use Sabatier\Service\PublicAccessPolicy;
use Sabatier\Service\RedisIdempotencyStore;
use Sabatier\Service\SecurityHeadersPolicy;
use Sabatier\Service\ViewController;
use Throwable;
use function Sabatier\Foundation\full_user_name;
use const Sabatier\CoreData\PersistentHistoryTrackingKey;
use const Sabatier\CoreData\PersistentStoreRemoteChangeNotificationPostOptionKey;

/** The application's delegate: registers the default preferences, and configures the row cache, the renderer, the access policy and the security headers. */
final class Delegate extends ObjectClass implements ApplicationDelegate
{
    /** @var string The service's default with the microphone opened to the app's own pages, which the Assistant's dictation records from. */
    private const string permissionsPolicy = "camera=(), microphone=(self), geolocation=()";

    #[Override]
    public static function initialize(): void
    {
        SQLCore::$debugLevel = SQLDebugLevel::none;
        SQLCore::$debugColorOutputDefault = true;
        PersistentStore::$rowCacheClass = RedisRowCache::class;
        ViewController::$rendererClass = LatteRenderer::class;
        UserDefaults::standard()->register(new Dictionary([
            PersistentHistoryTrackingKey => false,
            PersistentStoreRemoteChangeNotificationPostOptionKey => false,
            AutomaticallyDeleteProjectFoldersPreferencesKey => false,
            AutomaticallyDeleteMappingModelFilesPreferencesKey => false,
            CompanyNamePreferencesKey => full_user_name(),
            AppearanceThemePreferencesKey => AppearanceTheme::system->value,
            EditorSelectedViewPreferencesKey => EditorTableViewValue,
            EditorSplitSizesPreferencesKey => new ArrayClass([20, 60, 20]),
            EditorAssistantEnabledPreferencesKey => false,
            EditorAssistantSizePreferencesKey => EditorAssistantSizePreferencesDefault,
            ExportIncludeDataPreferencesKey => true,
            ExportIncludeCommentsPreferencesKey => false,
            LLMProviderPreferencesKey => LLMProviderPreferencesDefault,
            LLMModelPreferencesKey => LLMModelPreferencesDefault,
            LLMMaximumContextTokensPreferencesKey => LLMMaximumContextTokensPreferencesDefault,
            LLMProvidersPreferencesKey => Provider::defaults()->map(fn(Provider $provider): Dictionary => $provider->dictionaryRepresentation),
            TranscriptionURLPreferencesKey => TranscriptionURLPreferencesDefault,
            TranscriptionModelPreferencesKey => TranscriptionModelPreferencesDefault,
        ]));
    }

    #[Override]
    public function applicationWillFinishLaunching(Application $application): void
    {
        $application->accessPolicy = new PublicAccessPolicy();
        $application->idempotencyStore = new RedisIdempotencyStore();
        $policy = $application->securityHeadersPolicy;
        $application->securityHeadersPolicy = new SecurityHeadersPolicy($policy->contentSecurityPolicy, $policy->strictTransportSecurity, $policy->xContentTypeOptions, $policy->xFrameOptions, $policy->referrerPolicy, self::permissionsPolicy);
        $application->persistentContainer->viewContext->mergePolicy = MergePolicy::mergeByPropertyObjectTrump();
    }

    #[Override]
    public function applicationDidFinishLaunching(Application $application): void
    {
    }

    #[Override]
    public function applicationWillTerminate(Application $application): void
    {
    }

    #[Override]
    public function applicationDidCrash(Application $application, Throwable $throwable): void
    {
    }
}
