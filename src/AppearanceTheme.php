<?php

declare(strict_types=1);

namespace App;

use Sabatier\Foundation\UserDefaults;

/** The application color scheme the user chose in Preferences. */
enum AppearanceTheme: string
{
    case system = "system";
    case light = "light";
    case dark = "dark";

    /** The stored preference, or `system` when the stored value is missing or not one of the cases. */
    public static function preferred(): AppearanceTheme
    {
        return AppearanceTheme::tryFrom(UserDefaults::standard()->string(AppearanceThemePreferencesKey) ?? "") ?? AppearanceTheme::system;
    }
}
