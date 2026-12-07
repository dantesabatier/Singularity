export type ThemePreference = "system" | "light" | "dark"

export type Theme = "light" | "dark"

export class ThemeManager {
    public static readonly themeDidChangeEvent = "themedidchange"

    private static readonly systemColorScheme = window.matchMedia("(prefers-color-scheme: light)")

    public static get theme(): Theme {
        return document.documentElement.dataset.bsTheme === "light" ? "light" : "dark"
    }

    public static start(): void {
        this.apply(document.documentElement.dataset.themePreference ?? "system", false)
        window.addEventListener("load", () => this.updateThemeColor(), {once: true})
        window.api?.onAppearanceChanged?.(({preference}) => this.apply(preference, false))
        this.systemColorScheme.addEventListener("change", () => {
            if (document.documentElement.dataset.themePreference === "system") {
                this.apply("system", false)
            }
        })
    }

    public static apply(preference: string, notifyHost = true): void {
        const themePreference: ThemePreference = preference === "light" || preference === "dark" ? preference : "system"
        const root = document.documentElement
        root.dataset.themePreference = themePreference
        root.dataset.bsTheme = themePreference === "system"
            ? (this.systemColorScheme.matches ? "light" : "dark")
            : themePreference
        this.updateThemeColor()
        if (notifyHost) {
            window.api?.setAppearance?.(themePreference)
        }
        document.dispatchEvent(new CustomEvent<Theme>(this.themeDidChangeEvent, {detail: this.theme}))
    }

    private static updateThemeColor(): void {
        const themeColor = document.querySelector<HTMLMetaElement>("meta[name=theme-color]")
        if (themeColor) {
            themeColor.content = window.getComputedStyle(document.documentElement).getPropertyValue("--bg-primary").trim()
        }
    }
}
