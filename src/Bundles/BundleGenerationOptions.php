<?php

declare(strict_types=1);

namespace App\Bundles;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;

/** The optional capabilities a new project is generated with, as chosen in the Create New Project form. */
final class BundleGenerationOptions
{
    /** @var Dictionary<mixed> The request parameters that describe these options, keyed as the Create New Project form names its controls. */
    public Dictionary $parameters {
        get {
            $parameters = new Dictionary([
                "withSecurity" => $this->withSecurity,
                "withJWT" => $this->withJWT,
                "withCORS" => $this->withCORS,
                "allowedOrigins" => $this->allowedOrigins,
                "allowsSameOriginFraming" => $this->allowsSameOriginFraming,
                "withContentSecurityPolicy" => $this->withContentSecurityPolicy,
                "withHSTS" => $this->withHSTS,
                "withRateLimit" => $this->withRateLimit,
                "withIdempotency" => $this->withIdempotency,
                "maximumUploadSize" => $this->maximumUploadSize,
                "allowedUploadExtensions" => $this->allowedUploadExtensions
            ]);
            return new ArrayClass(BrowserFeature::cases())->reduce($parameters, function (Dictionary $result, BrowserFeature $feature): Dictionary {
                $result[$feature->parameterName()] = $this->allowedBrowserFeatures->containsElement($feature);
                return $result;
            });
        }
    }

    /**
     * @param bool $withSecurity Whether the generated service requires authentication; without it the delegate installs a public access policy.
     * @param bool $withCORS Whether the generated bundle includes CORS configuration.
     * @param bool $withJWT Whether the generated bundle is configured for JWT authentication instead of session mode.
     * @param string $allowedOrigins The comma-separated origins CORS admits; `*` admits any origin and, because browsers refuse credentials with a wildcard, turns credentials off.
     * @param Set<BrowserFeature> $allowedBrowserFeatures The browser features the generated service's pages may use from their own origin; every other feature is blocked.
     * @param bool $allowsSameOriginFraming Whether the generated service's pages may be embedded in a frame of their own origin; otherwise framing is denied entirely.
     * @param bool $withContentSecurityPolicy Whether the generated service sends a strict Content Security Policy that restricts every resource to its own origin.
     * @param bool $withHSTS Whether the generated service tells browsers to reach it only over HTTPS.
     * @param bool $withRateLimit Whether the generated service limits how many requests a client may send per window.
     * @param bool $withIdempotency Whether the generated service replays the stored response to a retried request that carries the same idempotency key.
     * @param int $maximumUploadSize The largest upload the generated service accepts, in bytes; zero leaves the limit to the transport.
     * @param string $allowedUploadExtensions The comma-separated file extensions the generated service accepts for uploads; empty accepts any extension.
     */
    public function __construct(public readonly bool $withSecurity = false, public readonly bool $withCORS = false, public readonly bool $withJWT = false, public readonly string $allowedOrigins = "http://localhost", public readonly Set $allowedBrowserFeatures = new Set([BrowserFeature::fullscreen]), public readonly bool $allowsSameOriginFraming = true, public readonly bool $withContentSecurityPolicy = false, public readonly bool $withHSTS = false, public readonly bool $withRateLimit = true, public readonly bool $withIdempotency = true, public readonly int $maximumUploadSize = 0, public readonly string $allowedUploadExtensions = "")
    {
    }

    /**
     * Reads the options the Create New Project form submitted. A control the form leaves out, disables or leaves empty reads as off, and a size that is not a positive integer reads as no limit.
     * @param Dictionary<mixed> $parameters The request parameters, keyed as {@see BundleGenerationOptions::$parameters} names them.
     * @return BundleGenerationOptions The options the parameters describe.
     */
    public static function fromParameters(Dictionary $parameters): BundleGenerationOptions
    {
        $maximumUploadSize = $parameters["maximumUploadSize"];
        return new BundleGenerationOptions(withSecurity: $parameters["withSecurity"] === true, withCORS: $parameters["withCORS"] === true, withJWT: $parameters["withJWT"] === true, allowedOrigins: self::trimmedString($parameters["allowedOrigins"]), allowedBrowserFeatures: new Set(BrowserFeature::cases())->filter(fn(BrowserFeature $feature): bool => $parameters[$feature->parameterName()] === true), allowsSameOriginFraming: $parameters["allowsSameOriginFraming"] === true, withContentSecurityPolicy: $parameters["withContentSecurityPolicy"] === true, withHSTS: $parameters["withHSTS"] === true, withRateLimit: $parameters["withRateLimit"] === true, withIdempotency: $parameters["withIdempotency"] === true, maximumUploadSize: is_int($maximumUploadSize) ? max($maximumUploadSize, 0) : 0, allowedUploadExtensions: self::trimmedString($parameters["allowedUploadExtensions"]));
    }

    private static function trimmedString(mixed $value): string
    {
        return is_string($value) ? trim($value) : "";
    }
}
