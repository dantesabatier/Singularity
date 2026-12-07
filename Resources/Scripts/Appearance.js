(() => {
    const root = document.documentElement
    const preference = root.dataset.themePreference
    root.dataset.bsTheme = preference === "light" || preference === "dark"
        ? preference
        : (window.matchMedia("(prefers-color-scheme: light)").matches ? "light" : "dark")
})()
