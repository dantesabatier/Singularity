<?php

declare(strict_types=1);

namespace App\FileWriters;

use App\Bundles\BrowserFeature;
use App\Bundles\BundleGenerationOptions;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\URL;
use function Sabatier\Foundation\read_random;
use function Sabatier\Foundation\string_split_trimmed;
use const Sabatier\Service\CORSAllowCredentialsKey;
use const Sabatier\Service\CORSAllowedHeadersKey;
use const Sabatier\Service\CORSAllowedMethodsKey;
use const Sabatier\Service\CORSAllowedOriginsKey;
use const Sabatier\Service\FileTransferAllowedExtensionsKey;
use const Sabatier\Service\FileTransferMaximumSizeKey;
use const Sabatier\Service\IdempotencyEnabledKey;
use const Sabatier\Service\IdempotencyTTLDefault;
use const Sabatier\Service\IdempotencyTTLKey;
use const Sabatier\Service\JWTPrivateKey;
use const Sabatier\Service\JWTValidityTimeIntervalKey;
use const Sabatier\Service\RateLimitEnabledKey;
use const Sabatier\Service\RateLimitMaxRequestsIPDefault;
use const Sabatier\Service\RateLimitMaxRequestsIPKey;
use const Sabatier\Service\RateLimitMaxRequestsUserDefault;
use const Sabatier\Service\RateLimitMaxRequestsUserKey;
use const Sabatier\Service\RateLimitWindowSecondsDefault;
use const Sabatier\Service\RateLimitWindowSecondsKey;
use const Sabatier\Service\SecurityContentSecurityPolicyKey;
use const Sabatier\Service\SecurityPermissionsPolicyKey;
use const Sabatier\Service\SecurityReferrerPolicyDefault;
use const Sabatier\Service\SecurityReferrerPolicyKey;
use const Sabatier\Service\SecurityStrictTransportSecurityKey;
use const Sabatier\Service\SecurityXContentTypeOptionsDefault;
use const Sabatier\Service\SecurityXContentTypeOptionsKey;
use const Sabatier\Service\SecurityXFrameOptionsDefault;
use const Sabatier\Service\SecurityXFrameOptionsKey;

/** Generates the `.env` of a project from the options it is created with. */
final class DotEnvFileWriter extends FileWriter
{
    #[Override]
    public string $contents {
        get {
            $options = $this->options;
            /** @var Dictionary<string> $dictionary */
            $dictionary = new Dictionary([
                "SQL_SCHEMA_NAME" => $this->name,
                "SQL_SCHEMA_HOST" => "127.0.0.1",
                "SQL_SCHEMA_CREDENTIAL_USER" => "root",
                "SQL_SCHEMA_CREDENTIAL_PASSWORD" => ""
            ]);
            if ($options->withCORS) {
                $dictionary->merge([
                    CORSAllowedOriginsKey => $options->allowedOrigins,
                    CORSAllowedMethodsKey => "OPTIONS,HEAD,GET,POST,PATCH,DELETE",
                    CORSAllowedHeadersKey => "Content-Type,Authorization,Serialization",
                    CORSAllowCredentialsKey => new ArrayClass(string_split_trimmed($options->allowedOrigins))->containsElement("*") ? "false" : "true"
                ]);
            }
            if ($options->withJWT) {
                $dictionary->merge([
                    JWTPrivateKey => base64_encode(read_random(16)),
                    JWTValidityTimeIntervalKey => "28800"
                ]);
            }
            $dictionary->merge([
                SecurityXContentTypeOptionsKey => SecurityXContentTypeOptionsDefault,
                SecurityXFrameOptionsKey => $options->allowsSameOriginFraming ? SecurityXFrameOptionsDefault : "DENY",
                SecurityReferrerPolicyKey => SecurityReferrerPolicyDefault,
                SecurityPermissionsPolicyKey => new ArrayClass(BrowserFeature::cases())->map(fn(BrowserFeature $feature): string => $feature->value . ($options->allowedBrowserFeatures->containsElement($feature) ? "=(self)" : "=()"))->join(", ")
            ]);
            if ($options->withContentSecurityPolicy) {
                $dictionary[SecurityContentSecurityPolicyKey] = "default-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors " . ($options->allowsSameOriginFraming ? "'self'" : "'none'");
            }
            if ($options->withHSTS) {
                $dictionary[SecurityStrictTransportSecurityKey] = "max-age=31536000; includeSubDomains";
            }
            $dictionary->merge([
                RateLimitEnabledKey => $options->withRateLimit ? "true" : "false",
                RateLimitMaxRequestsIPKey => (string)RateLimitMaxRequestsIPDefault,
                RateLimitMaxRequestsUserKey => (string)RateLimitMaxRequestsUserDefault,
                RateLimitWindowSecondsKey => (string)RateLimitWindowSecondsDefault,
                IdempotencyEnabledKey => $options->withIdempotency ? "true" : "false",
                IdempotencyTTLKey => (string)IdempotencyTTLDefault,
                FileTransferMaximumSizeKey => (string)$options->maximumUploadSize
            ]);
            if ($options->allowedUploadExtensions !== "") {
                $dictionary[FileTransferAllowedExtensionsKey] = $options->allowedUploadExtensions;
            }
            return $dictionary->reduce("", fn(string &$result, string $value, string $key): string => $result .= "$key=$value\n");
        }
    }
    private readonly BundleGenerationOptions $options;

    /**
     * @param URL $url The destination file this writer generates.
     * @param BundleGenerationOptions $options The choices that decide which access, browser, network, abuse and upload settings the `.env` carries.
     */
    public function __construct(URL $url, BundleGenerationOptions $options)
    {
        parent::__construct($url);
        $this->options = $options;
    }
}
