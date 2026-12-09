<?php

declare(strict_types=1);

namespace App\Bundles;

use Sabatier\Foundation\Set;

/** A starting point the Create New Project form offers for the generated service's security, which the developer can then customize option by option. */
enum BundleGenerationProfile: string
{
    case publicAPI = "public-api";
    case webApplication = "web-application";
    case hardened = "hardened";

    /** The profile the Create New Project form selects when it opens. */
    public static function preferred(): BundleGenerationProfile
    {
        return BundleGenerationProfile::webApplication;
    }

    /** The name the Create New Project form shows for the profile. */
    public function title(): string
    {
        return match ($this) {
            BundleGenerationProfile::publicAPI => "Public API",
            BundleGenerationProfile::webApplication => "Web app",
            BundleGenerationProfile::hardened => "Hardened",
        };
    }

    /** The one-line description the Create New Project form shows under the profile's name. */
    public function summary(): string
    {
        return match ($this) {
            BundleGenerationProfile::publicAPI => "No sign-in, any origin, rate limited",
            BundleGenerationProfile::webApplication => "JWT sign-in, CORS for your frontend",
            BundleGenerationProfile::hardened => "HTTPS only, strict CSP, no framing",
        };
    }

    /** The Material Symbols glyph the Create New Project form shows for the profile. */
    public function symbol(): string
    {
        return match ($this) {
            BundleGenerationProfile::publicAPI => "api",
            BundleGenerationProfile::webApplication => "web",
            BundleGenerationProfile::hardened => "verified_user",
        };
    }

    /** The generation options the profile stands for. */
    public function options(): BundleGenerationOptions
    {
        return match ($this) {
            BundleGenerationProfile::publicAPI => new BundleGenerationOptions(withCORS: true, allowedOrigins: "*", maximumUploadSize: 10485760),
            BundleGenerationProfile::webApplication => new BundleGenerationOptions(withSecurity: true, withCORS: true, withJWT: true, maximumUploadSize: 10485760),
            BundleGenerationProfile::hardened => new BundleGenerationOptions(withSecurity: true, withJWT: true, allowedBrowserFeatures: new Set(), allowsSameOriginFraming: false, withContentSecurityPolicy: true, withHSTS: true, maximumUploadSize: 10485760, allowedUploadExtensions: "jpg,jpeg,png,gif,webp,pdf"),
        };
    }
}
