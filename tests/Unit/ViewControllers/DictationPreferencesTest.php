<?php

declare(strict_types=1);

namespace App\Tests\Unit\ViewControllers;

use App\ViewControllers\PreferencesController;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\UserDefaults;
use Sabatier\Foundation\UUID;
use const App\TranscriptionAPIKeyPreferencesKey;
use const App\TranscriptionLanguagePreferencesKey;
use const App\TranscriptionURLPreferencesKey;

/**
 * Covers what saving Preferences does to the dictation key, and the languages its menu offers. The shared defaults are replaced with a suite of the test's own, because every write reaches the preferences file of whoever runs it, key included.
 *
 * - The key used to survive a change of endpoint, so OpenAI's was sent to whatever server came next; it now belongs to the server it was typed for.
 * - A saved key could be replaced but never removed: an empty string removes it, while null is a form that left the field untouched.
 */
final class DictationPreferencesTest extends TestCase
{
    private const string storedKey = "test-key";

    private ReflectionProperty $standard;
    private ?UserDefaults $originalDefaults;
    private UserDefaults $defaults;
    private PreferencesController $controller;

    /** @throws ReflectionException */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->defaults = new UserDefaults("com.sabatier.singularity.tests." . new UUID()->uuidString);
        $this->standard = new ReflectionProperty(UserDefaults::class, "standard");
        $this->originalDefaults = $this->standard->getValue();
        $this->standard->setValue(null, $this->defaults);
        $this->defaults->setObject(self::storedKey, TranscriptionAPIKeyPreferencesKey);
        $this->controller = new ReflectionClass(PreferencesController::class)->newInstanceWithoutConstructor();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->standard->setValue(null, $this->originalDefaults);
        FileManager::default()->removeItem($this->defaults->applicationPreferences->url);
        parent::tearDown();
    }

    /** @return array<string, array{string|null, string|null, bool}> */
    public static function endpoints(): array
    {
        return [
            "the same endpoint" => ["https://example.test/v1/audio/transcriptions", "https://example.test/v1/audio/transcriptions", true],
            "another path of the same server" => ["https://example.test/inference", "https://example.test/v1/audio/transcriptions", true],
            "the default endpoint, written out" => [null, "https://api.openai.com/v1/audio/transcriptions", true],
            "another host" => [null, "https://example.test/v1/audio/transcriptions", false],
            "another port" => ["http://127.0.0.1:8080/v1/audio/transcriptions", "http://127.0.0.1:9090/v1/audio/transcriptions", false],
            "another scheme" => ["https://example.test/v1/audio/transcriptions", "http://example.test/v1/audio/transcriptions", false],
            "back to the default endpoint" => ["https://example.test/v1/audio/transcriptions", null, false],
        ];
    }

    #[DataProvider("endpoints")]
    public function testTheKeyStaysOnlyWithTheServerItWasTypedFor(?string $current, ?string $new, bool $isKept): void
    {
        $this->defaults->setObject($current, TranscriptionURLPreferencesKey);
        $this->controller->transcriptionURL = $new;
        self::assertSame($new, $this->defaults->string(TranscriptionURLPreferencesKey));
        self::assertSame($isKept ? self::storedKey : null, $this->defaults->string(TranscriptionAPIKeyPreferencesKey));
        self::assertSame($isKept, $this->controller->hasTranscriptionAPIKey);
    }

    public function testAnUntouchedFieldKeepsTheKey(): void
    {
        $this->controller->transcriptionAPIKey = null;
        self::assertSame(self::storedKey, $this->defaults->string(TranscriptionAPIKeyPreferencesKey));
    }

    public function testAnotherKeyReplacesTheStoredOne(): void
    {
        $this->controller->transcriptionAPIKey = "another-key";
        self::assertSame("another-key", $this->defaults->string(TranscriptionAPIKeyPreferencesKey));
    }

    public function testAnEmptyKeyRemovesTheStoredOne(): void
    {
        $this->controller->transcriptionAPIKey = "";
        self::assertFalse($this->controller->hasTranscriptionAPIKey);
    }

    public function testTheMenuNamesItsLanguagesInAlphabeticalOrder(): void
    {
        $names = [...$this->controller->transcriptionLanguages];
        $sorted = $names;
        asort($sorted);
        self::assertSame($sorted, $names);
        self::assertSame("Spanish", $names["es"]);
    }

    public function testAStoredLanguageTheMenuDoesNotListIsKept(): void
    {
        self::assertNull($this->controller->transcriptionLanguages["ca"]);
        $this->defaults->setObject("ca", TranscriptionLanguagePreferencesKey);
        self::assertSame("Catalan", $this->controller->transcriptionLanguages["ca"]);
    }
}
