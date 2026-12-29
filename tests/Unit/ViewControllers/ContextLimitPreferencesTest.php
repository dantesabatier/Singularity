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
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\UserDefaults;
use Sabatier\Foundation\UUID;
use const App\LLMMaximumContextTokensPreferencesDefault;
use const App\LLMMaximumContextTokensPreferencesKey;

/** Covers what saving Preferences does to the context limit. The shared defaults are replaced with a suite of the test's own, because every write reaches the preferences file of whoever runs it. */
final class ContextLimitPreferencesTest extends TestCase
{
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
        $this->defaults->register(new Dictionary([LLMMaximumContextTokensPreferencesKey => LLMMaximumContextTokensPreferencesDefault]));
        $this->standard = new ReflectionProperty(UserDefaults::class, "standard");
        $this->originalDefaults = $this->standard->getValue();
        $this->standard->setValue(null, $this->defaults);
        $this->controller = new ReflectionClass(PreferencesController::class)->newInstanceWithoutConstructor();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->standard->setValue(null, $this->originalDefaults);
        FileManager::default()->removeItem($this->defaults->applicationPreferences->url);
        parent::tearDown();
    }

    /** @return array<string, array{int|float|null, int}> */
    public static function limits(): array
    {
        return [
            "another limit" => [20000, 20000],
            "zero, which never summarizes" => [0, 0],
            "a negative one" => [-5, 0],
            "a fraction" => [1500.5, 1500],
            "an empty field" => [null, LLMMaximumContextTokensPreferencesDefault],
        ];
    }

    #[DataProvider("limits")]
    public function testTheLimitIsStored(int|float|null $value, int $expected): void
    {
        $this->controller->maximumContextTokens = 50000;
        $this->controller->maximumContextTokens = $value;
        self::assertSame($expected, $this->controller->maximumContextTokens);
        self::assertSame($expected, $this->defaults->integer(LLMMaximumContextTokensPreferencesKey));
    }

    public function testTheDefaultIsShownUntilItIsChanged(): void
    {
        self::assertSame(LLMMaximumContextTokensPreferencesDefault, $this->controller->maximumContextTokens);
    }
}
