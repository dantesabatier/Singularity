<?php

declare(strict_types=1);

namespace App\Bundles;

/** A powerful browser feature that the generated service's `Permissions-Policy` header either grants to its own origin or blocks. */
enum BrowserFeature: string
{
    case camera = "camera";
    case microphone = "microphone";
    case geolocation = "geolocation";
    case displayCapture = "display-capture";
    case payment = "payment";
    case fullscreen = "fullscreen";

    /** The request parameter that carries whether the feature is allowed, as the Create New Project form names it. */
    public function parameterName(): string
    {
        return "allows" . ucfirst($this->name);
    }

    /** The label the Create New Project form shows for the feature. */
    public function title(): string
    {
        return match ($this) {
            BrowserFeature::camera => "Camera",
            BrowserFeature::microphone => "Microphone",
            BrowserFeature::geolocation => "Location",
            BrowserFeature::displayCapture => "Screen capture",
            BrowserFeature::payment => "Payment",
            BrowserFeature::fullscreen => "Fullscreen",
        };
    }

    /** The Material Symbols glyph the Create New Project form shows for the feature. */
    public function symbol(): string
    {
        return match ($this) {
            BrowserFeature::camera => "photo_camera",
            BrowserFeature::microphone => "mic",
            BrowserFeature::geolocation => "location_on",
            BrowserFeature::displayCapture => "screen_share",
            BrowserFeature::payment => "credit_card",
            BrowserFeature::fullscreen => "fullscreen",
        };
    }
}
