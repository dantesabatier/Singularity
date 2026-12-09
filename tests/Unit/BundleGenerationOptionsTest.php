<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Bundles\BrowserFeature;
use App\Bundles\BundleGenerationOptions;
use App\Bundles\BundleGenerationProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Nil;

/**
 * The Create New Project form applies a profile by writing `BundleGenerationOptions::$parameters` into its controls, and submits them back through `fromParameters`; the two must agree, or picking a profile and submitting it untouched would generate a different project.
 *
 * - Every profile survives the round trip unchanged.
 * - A control the form leaves out, disables or empties reads as off: the request carries a JSON `null` as `Nil`, not as `null`, so a `??` fallback would never fire and a typed constructor would reject it.
 * - The profile the form opens on keeps the three options the form used to default to — authentication, CORS and JWT — so opening the form and pressing Create generates what it did before the profiles existed.
 */
final class BundleGenerationOptionsTest extends TestCase
{
    /**
     * @return iterable<string, array{BundleGenerationProfile}>
     */
    public static function profiles(): iterable
    {
        foreach (BundleGenerationProfile::cases() as $profile) {
            yield $profile->value => [$profile];
        }
    }

    #[DataProvider("profiles")]
    public function testAProfileSubmittedUntouchedGeneratesTheOptionsItStandsFor(BundleGenerationProfile $profile): void
    {
        $parameters = $profile->options()->parameters;
        self::assertEquals($parameters->array, BundleGenerationOptions::fromParameters($parameters)->parameters->array);
    }

    public function testEveryBrowserFeatureHasAControlOfItsOwn(): void
    {
        $parameters = new BundleGenerationOptions()->parameters;
        foreach (BrowserFeature::cases() as $feature) {
            self::assertNotNull($parameters[$feature->parameterName()], "No control for $feature->value");
        }
    }

    public function testAnEmptySubmissionReadsAsEveryOptionOff(): void
    {
        $options = BundleGenerationOptions::fromParameters(new Dictionary());
        self::assertFalse($options->withSecurity);
        self::assertFalse($options->withCORS);
        self::assertFalse($options->withJWT);
        self::assertSame("", $options->allowedOrigins);
        self::assertSame(0, $options->allowedBrowserFeatures->count);
        self::assertFalse($options->allowsSameOriginFraming);
        self::assertFalse($options->withRateLimit);
        self::assertFalse($options->withIdempotency);
        self::assertSame(0, $options->maximumUploadSize);
        self::assertSame("", $options->allowedUploadExtensions);
    }

    public function testAnEmptiedTextFieldArrivesAsNilAndReadsAsEmpty(): void
    {
        $options = BundleGenerationOptions::fromParameters(new Dictionary(["allowedOrigins" => Nil::nil(), "allowedUploadExtensions" => Nil::nil()]));
        self::assertSame("", $options->allowedOrigins);
        self::assertSame("", $options->allowedUploadExtensions);
    }

    public function testSurroundingWhitespaceIsTrimmedFromTheTextFields(): void
    {
        $options = BundleGenerationOptions::fromParameters(new Dictionary(["allowedOrigins" => "  https://app.example.com ", "allowedUploadExtensions" => " pdf "]));
        self::assertSame("https://app.example.com", $options->allowedOrigins);
        self::assertSame("pdf", $options->allowedUploadExtensions);
    }

    public function testAnUploadSizeThatIsNotAPositiveIntegerReadsAsNoLimit(): void
    {
        self::assertSame(0, BundleGenerationOptions::fromParameters(new Dictionary(["maximumUploadSize" => -1]))->maximumUploadSize);
        self::assertSame(0, BundleGenerationOptions::fromParameters(new Dictionary(["maximumUploadSize" => "big"]))->maximumUploadSize);
    }

    public function testOnlyTheBrowserFeaturesCheckedAreAllowed(): void
    {
        $options = BundleGenerationOptions::fromParameters(new Dictionary([BrowserFeature::microphone->parameterName() => true, BrowserFeature::camera->parameterName() => false]));
        self::assertTrue($options->allowedBrowserFeatures->containsElement(BrowserFeature::microphone));
        self::assertFalse($options->allowedBrowserFeatures->containsElement(BrowserFeature::camera));
        self::assertSame(1, $options->allowedBrowserFeatures->count);
    }

    public function testTheProfileTheFormOpensOnKeepsTheOptionsTheFormUsedToDefaultTo(): void
    {
        $options = BundleGenerationProfile::preferred()->options();
        self::assertTrue($options->withSecurity);
        self::assertTrue($options->withCORS);
        self::assertTrue($options->withJWT);
    }

    public function testThePublicAPIProfileRequiresNoSignInAndAdmitsAnyOrigin(): void
    {
        $options = BundleGenerationProfile::publicAPI->options();
        self::assertFalse($options->withSecurity);
        self::assertSame("*", $options->allowedOrigins);
    }

    public function testTheHardenedProfileBlocksEveryBrowserFeatureAndFramingAndRequiresHTTPS(): void
    {
        $options = BundleGenerationProfile::hardened->options();
        self::assertSame(0, $options->allowedBrowserFeatures->count);
        self::assertFalse($options->allowsSameOriginFraming);
        self::assertTrue($options->withContentSecurityPolicy);
        self::assertTrue($options->withHSTS);
        self::assertFalse($options->withCORS);
    }
}
