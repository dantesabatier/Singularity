<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Bundles\BrowserFeature;
use App\Bundles\BundleGenerationOptions;
use App\FileWriters\DotEnvFileWriter;
use App\Tests\Support\TemporaryDirectoryTestCase;
use Exception;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URL;
use function Sabatier\Foundation\parse_env_file;

/**
 * The `.env` is where every security choice of the Create New Project form lands: the Service framework reads each policy from it, so a value written in a shape its parser does not read back is a setting the developer chose and silently does not get.
 *
 * - Every policy is written explicitly, defaults included, so the developer sees what the service does instead of having to know the framework's defaults.
 * - The browser features are listed one by one, each either granted to the service's own origin or blocked; a feature left out of the header would fall back to the browser's default, which allows it.
 * - A wildcard CORS origin turns credentials off, because browsers refuse a credentialed response to `*`.
 * - The Content Security Policy and HSTS are written only when chosen: an empty value would still send an empty header.
 */
final class DotEnvFileWriterTest extends TemporaryDirectoryTestCase
{
    private const string bundleName = "Bookstore";

    /**
     * @throws Exception
     */
    private function write(BundleGenerationOptions $options = new BundleGenerationOptions()): string
    {
        return FileManager::default()->contents($this->save($options)->path) ?? self::fail("Environment file is unreadable");
    }

    /**
     * @throws Exception
     */
    private function save(BundleGenerationOptions $options): URL
    {
        $url = $this->bundleURL()->appendingPathComponent(".env");
        new DotEnvFileWriter($url, $options)->save();
        return $url;
    }

    /**
     * @throws Exception
     */
    private function bundleURL(): URL
    {
        return $this->makeTemporaryDirectory(self::bundleName);
    }

    /**
     * @throws Exception
     */
    public function testTheStoreIsPointedAtASchemaNamedAfterTheBundleDirectory(): void
    {
        $bundleURL = $this->bundleURL();
        $url = $bundleURL->appendingPathComponent(".env");
        new DotEnvFileWriter($url, new BundleGenerationOptions())->save();
        $contents = FileManager::default()->contents($url->path) ?? self::fail("Environment file is unreadable");
        self::assertStringContainsString("SQL_SCHEMA_NAME=" . $bundleURL->lastPathComponent . "\n", $contents);
        self::assertStringContainsString("SQL_SCHEMA_HOST=127.0.0.1\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testTheCredentialsAreScaffoldedForTheDeveloperToFillIn(): void
    {
        $contents = $this->write();
        self::assertStringContainsString("SQL_SCHEMA_CREDENTIAL_USER=root\n", $contents);
        self::assertStringContainsString("SQL_SCHEMA_CREDENTIAL_PASSWORD=\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testAProjectWithoutCrossOriginAccessCarriesNoneOfItsConfiguration(): void
    {
        self::assertStringNotContainsString("CORS_", $this->write());
    }

    /**
     * @throws Exception
     */
    public function testAProjectWithCrossOriginAccessCarriesTheOriginsMethodsAndHeadersItAdmits(): void
    {
        $contents = $this->write(new BundleGenerationOptions(withCORS: true));
        self::assertStringContainsString("CORS_ALLOWED_ORIGINS=http://localhost\n", $contents);
        self::assertStringContainsString("CORS_ALLOWED_METHODS=OPTIONS,HEAD,GET,POST,PATCH,DELETE\n", $contents);
        self::assertStringContainsString("CORS_ALLOWED_HEADERS=Content-Type,Authorization,Serialization\n", $contents);
        self::assertStringContainsString("CORS_ALLOW_CREDENTIALS=true\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testTheOriginsTheDeveloperChoseAreTheOnesAdmitted(): void
    {
        self::assertStringContainsString("CORS_ALLOWED_ORIGINS=https://app.example.com,http://localhost:5173\n", $this->write(new BundleGenerationOptions(withCORS: true, allowedOrigins: "https://app.example.com,http://localhost:5173")));
    }

    /**
     * @throws Exception
     */
    public function testAWildcardOriginTurnsCredentialsOffBecauseBrowsersRefuseThemWithAWildcard(): void
    {
        $contents = $this->write(new BundleGenerationOptions(withCORS: true, allowedOrigins: "*"));
        self::assertStringContainsString("CORS_ALLOWED_ORIGINS=*\n", $contents);
        self::assertStringContainsString("CORS_ALLOW_CREDENTIALS=false\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testAProjectWithoutTokenAuthenticationCarriesNoSigningKey(): void
    {
        self::assertStringNotContainsString("JWT_", $this->write());
    }

    /**
     * @throws Exception
     */
    public function testAProjectWithTokenAuthenticationCarriesASigningKeyAndAValidityWindow(): void
    {
        $contents = $this->write(new BundleGenerationOptions(withJWT: true));
        self::assertMatchesRegularExpression("/JWT_PRIVATE_KEY=[A-Za-z0-9+\\/]+={0,2}\\n/", $contents);
        self::assertStringContainsString("JWT_VALIDITY_TIME_INTERVAL=28800\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testTheSigningKeyIsFreshForEveryProjectSoTwoNeverShareOne(): void
    {
        $options = new BundleGenerationOptions(withJWT: true);
        self::assertNotSame($this->signingKey($this->write($options)), $this->signingKey($this->write($options)));
    }

    /**
     * @throws Exception
     */
    public function testAProjectCanCarryBothCrossOriginAccessAndTokenAuthentication(): void
    {
        $contents = $this->write(new BundleGenerationOptions(withCORS: true, withJWT: true));
        self::assertStringContainsString("CORS_ALLOWED_ORIGINS=", $contents);
        self::assertStringContainsString("JWT_PRIVATE_KEY=", $contents);
    }

    /**
     * @throws Exception
     */
    public function testEveryBrowserFeatureIsListedEitherGrantedToItsOwnOriginOrBlocked(): void
    {
        $contents = $this->write(new BundleGenerationOptions(allowedBrowserFeatures: new Set([BrowserFeature::microphone, BrowserFeature::fullscreen])));
        self::assertStringContainsString("SECURITY_PERMISSIONS_POLICY=camera=(), microphone=(self), geolocation=(), display-capture=(), payment=(), fullscreen=(self)\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testAProjectThatAllowsNoBrowserFeatureBlocksEveryOne(): void
    {
        self::assertStringContainsString("SECURITY_PERMISSIONS_POLICY=camera=(), microphone=(), geolocation=(), display-capture=(), payment=(), fullscreen=()\n", $this->write(new BundleGenerationOptions(allowedBrowserFeatures: new Set())));
    }

    /**
     * @throws Exception
     */
    public function testTheHeadersTheFrameworkSendsByDefaultAreWrittenOutForTheDeveloperToSee(): void
    {
        $contents = $this->write();
        self::assertStringContainsString("SECURITY_X_CONTENT_TYPE_OPTIONS=nosniff\n", $contents);
        self::assertStringContainsString("SECURITY_X_FRAME_OPTIONS=SAMEORIGIN\n", $contents);
        self::assertStringContainsString("SECURITY_REFERRER_POLICY=strict-origin-when-cross-origin\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testAProjectThatDeniesFramingSaysSoInBothTheFrameOptionsAndTheContentSecurityPolicy(): void
    {
        $contents = $this->write(new BundleGenerationOptions(allowsSameOriginFraming: false, withContentSecurityPolicy: true));
        self::assertStringContainsString("SECURITY_X_FRAME_OPTIONS=DENY\n", $contents);
        self::assertStringContainsString("SECURITY_CSP=default-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testAStrictContentSecurityPolicyAllowsSameOriginFramingWhenTheProjectDoes(): void
    {
        self::assertStringContainsString("frame-ancestors 'self'\n", $this->write(new BundleGenerationOptions(withContentSecurityPolicy: true)));
    }

    /**
     * @throws Exception
     */
    public function testTheContentSecurityPolicyAndHSTSAreLeftOutUnlessChosenBecauseAnEmptyValueStillSendsTheHeader(): void
    {
        $contents = $this->write();
        self::assertStringNotContainsString("SECURITY_CSP", $contents);
        self::assertStringNotContainsString("SECURITY_HSTS", $contents);
    }

    /**
     * @throws Exception
     */
    public function testAProjectServedOnlyOverHTTPSTellsBrowsersSoForAYear(): void
    {
        self::assertStringContainsString("SECURITY_HSTS=max-age=31536000; includeSubDomains\n", $this->write(new BundleGenerationOptions(withHSTS: true)));
    }

    /**
     * @throws Exception
     */
    public function testRateLimitingAndIdempotencyAreWrittenOnWithTheFrameworkDefaults(): void
    {
        $contents = $this->write();
        self::assertStringContainsString("RATE_LIMIT_ENABLED=true\n", $contents);
        self::assertStringContainsString("RATE_LIMIT_MAX_REQUESTS_IP=30\n", $contents);
        self::assertStringContainsString("RATE_LIMIT_MAX_REQUESTS_USER=120\n", $contents);
        self::assertStringContainsString("RATE_LIMIT_WINDOW_SECONDS=60\n", $contents);
        self::assertStringContainsString("IDEMPOTENCY_ENABLED=true\n", $contents);
        self::assertStringContainsString("IDEMPOTENCY_TTL=86400\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testRateLimitingAndIdempotencyTurnedOffAreWrittenOffRatherThanLeftToTheDefault(): void
    {
        $contents = $this->write(new BundleGenerationOptions(withRateLimit: false, withIdempotency: false));
        self::assertStringContainsString("RATE_LIMIT_ENABLED=false\n", $contents);
        self::assertStringContainsString("IDEMPOTENCY_ENABLED=false\n", $contents);
    }

    /**
     * @throws Exception
     */
    public function testTheUploadSizeIsAlwaysWrittenAndZeroLeavesTheLimitToTheTransport(): void
    {
        self::assertStringContainsString("FILE_TRANSFER_MAXIMUM_SIZE=0\n", $this->write());
        self::assertStringContainsString("FILE_TRANSFER_MAXIMUM_SIZE=10485760\n", $this->write(new BundleGenerationOptions(maximumUploadSize: 10485760)));
    }

    /**
     * @throws Exception
     */
    public function testUploadExtensionsAreWrittenOnlyWhenRestrictedBecauseTheFrameworkReadsAnUnsetListAsUnrestricted(): void
    {
        self::assertStringNotContainsString("FILE_TRANSFER_ALLOWED_EXTENSIONS", $this->write());
        self::assertStringContainsString("FILE_TRANSFER_ALLOWED_EXTENSIONS=jpg,png,pdf\n", $this->write(new BundleGenerationOptions(allowedUploadExtensions: "jpg,png,pdf")));
    }

    /**
     * @throws Exception
     */
    public function testEveryEntryIsWrittenAsOneLineTheEnvironmentParserReads(): void
    {
        foreach (explode("\n", rtrim($this->write(new BundleGenerationOptions(withCORS: true, withJWT: true, withContentSecurityPolicy: true, withHSTS: true, allowedUploadExtensions: "pdf")), "\n")) as $line) {
            self::assertMatchesRegularExpression("/^[A-Z_]+=/", $line);
        }
    }

    /**
     * @throws Exception
     */
    public function testValuesWithQuotesSemicolonsAndEqualsSignsReadBackIntactThroughTheFrameworkParser(): void
    {
        $environment = parse_env_file($this->save(new BundleGenerationOptions(withContentSecurityPolicy: true, withHSTS: true))->path);
        self::assertSame("default-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'", $environment["SECURITY_CSP"] ?? null);
        self::assertSame("max-age=31536000; includeSubDomains", $environment["SECURITY_HSTS"] ?? null);
        self::assertSame("camera=(), microphone=(), geolocation=(), display-capture=(), payment=(), fullscreen=(self)", $environment["SECURITY_PERMISSIONS_POLICY"] ?? null);
    }

    private function signingKey(string $contents): string
    {
        preg_match("/JWT_PRIVATE_KEY=(.*)/", $contents, $matches);
        return $matches[1] ?? self::fail("No signing key was written");
    }
}
