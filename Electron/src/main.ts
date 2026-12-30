import {app, BrowserWindow, dialog, ipcMain, Menu, nativeTheme, screen, session, shell} from "electron"
import path from "node:path"
import type {ErrorBoxPayload, ShowWindowPayload} from "./window-api"
const ENTRY_URL = "http://localhost:8000/"

type ThemePreference = "system" | "light" | "dark"

const windowColors = {
    light: {background: "#f5f6f8", symbol: "#222936"},
    dark: {background: "#1e1f22", symbol: "#ffffff"}
} as const

const currentWindowColors = () => nativeTheme.shouldUseDarkColors ? windowColors.dark : windowColors.light

const isThemePreference = (value: unknown): value is ThemePreference => value === "system" || value === "light" || value === "dark"

const titleBarOverlayWindows = new WeakSet<BrowserWindow>()

const applyWindowAppearance = (window: BrowserWindow): void => {
    const colors = currentWindowColors()
    window.setBackgroundColor(colors.background)
    if (titleBarOverlayWindows.has(window)) {
        window.setTitleBarOverlay({
            color: "rgba(0,0,0,0)",
            symbolColor: colors.symbol
        })
    }
}

nativeTheme.on("updated", () => BrowserWindow.getAllWindows().forEach(applyWindowAppearance))

const showWindowWithAppearance = (window: BrowserWindow, isMaximized = false): void => {
    const restoredBounds = window.getBounds()
    if (isMaximized) {
        // The graph and the schema fit themselves to the window once, when they open, so the page loads at the size it will have.
        window.setBounds(screen.getDisplayMatching(restoredBounds).workArea)
    }
    window.on("ready-to-show", () => {
        void window.webContents.executeJavaScript("document.documentElement.dataset.themePreference")
            .then((preference: unknown) => {
                if (isThemePreference(preference)) {
                    nativeTheme.themeSource = preference
                }
                applyWindowAppearance(window)
            })
            .catch(() => undefined)
            .finally(() => {
                if (window.isDestroyed()) {
                    return
                }
                if (isMaximized && !window.isVisible()) {
                    // Maximizing is what shows the window. Done any earlier, it opens empty.
                    window.setBounds(restoredBounds)
                    window.maximize()
                    window.focus()
                } else {
                    window.show()
                }
            })
    })
}

interface BackendErrorBody {
    error?: {
        localizedDescription?: string
        localizedFailureReason?: string
        localizedRecoverySuggestion?: string
        userInfo?: unknown
    }
}

const windowOptions = (): Electron.BrowserWindowConstructorOptions => ({
    webPreferences: {
        webSecurity: true,
        allowRunningInsecureContent: true,
        nodeIntegration: true,
        contextIsolation: true,
        enableBlinkFeatures: "CSSColorSchemeUARendering, OverlayScrollbars, FluentOverlayScrollbars, ElasticOverscrollWin",
        preload: path.join(__dirname, "preload.js")
    },
    backgroundColor: currentWindowColors().background,
    titleBarStyle: "hidden",
    titleBarOverlay: {
        color: "rgba(0,0,0,0)",
        symbolColor: currentWindowColors().symbol
    },
    show: false
})

let isNetworkInterceptorSet = false
const setupWindowErrorHandling = (window: BrowserWindow) => {
    if (!isNetworkInterceptorSet && window.webContents.session) {
        window.webContents.session.webRequest.onHeadersReceived(
            {urls: [ENTRY_URL + "*"]},
            (details, callback) => {
                const shouldCancel = details.resourceType === "mainFrame" && details.statusCode >= 400
                callback({cancel: shouldCancel})
            }
        )
        isNetworkInterceptorSet = true
    }

    window.webContents.on("did-fail-load", async (_event, errorCode, _errorDescription, validatedURL) => {
        if (errorCode === -3) {
            return
        }
        try {
            const targetUrl = validatedURL || ENTRY_URL
            const response = await fetch(targetUrl)
            const json = (await response.json()) as BackendErrorBody
            if (json.error) {
                const error = json.error
                const message = error.localizedDescription ?? "Unexpected error"
                let detail = error.localizedFailureReason ?? ""
                if (error.localizedRecoverySuggestion) {
                    detail += detail ? `\n${error.localizedRecoverySuggestion}` : error.localizedRecoverySuggestion
                }
                if (error.userInfo) {
                    detail += detail ? `\n${JSON.stringify(error.userInfo, null, 4)}` : JSON.stringify(error.userInfo, null, 4)
                }
                await dialog.showMessageBox(window, {
                    type: "error",
                    title: message,
                    message: detail || message,
                    buttons: ["OK"]
                })
            }
        } catch {
            await dialog.showMessageBox(window, {
                type: "error",
                title: "Failed to load",
                message: `Failed to load: ${validatedURL || "server"}.\nCode: ${errorCode}`,
                buttons: ["OK"]
            })
        }
    })
}

const spellCheckerLanguages = ["es", "en-US"]

const spellingMenuItems = (contents: Electron.WebContents, params: Electron.ContextMenuParams): Electron.MenuItemConstructorOptions[] => {
    if (!params.isEditable || !params.misspelledWord) {
        return []
    }
    const suggestions: Electron.MenuItemConstructorOptions[] = params.dictionarySuggestions.map(suggestion => ({
        label: suggestion,
        click: () => contents.replaceMisspelling(suggestion)
    }))
    return [
        ...(suggestions.length > 0 ? suggestions : [{label: "No Guesses Found", enabled: false}]),
        {type: "separator"},
        {
            label: "Add to Dictionary",
            click: () => contents.session.addWordToSpellCheckerDictionary(params.misspelledWord)
        },
        {type: "separator"}
    ]
}

const editingMenuItems = ({isEditable, selectionText, editFlags}: Electron.ContextMenuParams): Electron.MenuItemConstructorOptions[] => {
    if (isEditable) {
        return [
            {role: "cut", enabled: editFlags.canCut},
            {role: "copy", enabled: editFlags.canCopy},
            {role: "paste", enabled: editFlags.canPaste},
            {type: "separator"},
            {role: "selectAll", enabled: editFlags.canSelectAll}
        ]
    }
    return selectionText.trim() ? [{role: "copy", enabled: editFlags.canCopy}] : []
}

app.on("web-contents-created", (_event, contents) => {
    contents.on("context-menu", (_menuEvent, params) => {
        const items = [...spellingMenuItems(contents, params), ...editingMenuItems(params)]
        if (items.length > 0) {
            Menu.buildFromTemplate(items).popup({window: BrowserWindow.fromWebContents(contents) ?? undefined})
        }
    })
})

const createWindow = async () => {
    const mainWindow = new BrowserWindow({
        ...windowOptions(),
        width: 600,
        height: 480
    })
    mainWindow.webContents.setWindowOpenHandler(() => ({
        action: "allow",
        overrideBrowserWindowOptions: windowOptions()
    }))
    setupWindowErrorHandling(mainWindow)
    titleBarOverlayWindows.add(mainWindow)
    showWindowWithAppearance(mainWindow)
    await mainWindow.loadURL(ENTRY_URL)
}

if (process.platform === "win32") {
    app.setAppUserModelId("com.sabatiersoftware.singularity")
}

app.whenReady().then(() => {
    if (process.platform !== "darwin") {
        session.defaultSession.setSpellCheckerLanguages(spellCheckerLanguages)
    }
    return createWindow()
})
app.on("window-all-closed", () => app.quit())

ipcMain.handle("showMessageBox", async (event, arg: Electron.MessageBoxOptions) => {
    const win = BrowserWindow.fromWebContents(event.sender)
    const merged: Electron.MessageBoxOptions = {
        ...arg,
        icon: path.join(__dirname, "icon.png")
    }
    return win ? dialog.showMessageBox(win, merged) : dialog.showMessageBox(merged)
})

ipcMain.handle("showErrorBox", async (_event, error?: ErrorBoxPayload) => {
    const err: ErrorBoxPayload = error ?? {
        localizedDescription: "An unexpected error has occurred",
        localizedFailureReason: undefined,
        localizedRecoverySuggestion: undefined
    }
    const title = err.localizedDescription ?? err.message ?? "An unexpected error has occurred"
    let content = err.localizedFailureReason ?? err.localizedRecoverySuggestion ?? ""
    if (content && err.localizedRecoverySuggestion && content !== err.localizedRecoverySuggestion) {
        if (!content.endsWith(".")) {
            content += "."
        }
        content += `\n${err.localizedRecoverySuggestion}`
    }
    if (err.userInfo) {
        content += `\n${JSON.stringify(err.userInfo, null, 4)}`
    }
    if (content && !content.endsWith(".")) {
        content += "."
    }
    dialog.showErrorBox(title, content)
})

ipcMain.handle("showOpenDialog", async (_event, arg: Electron.OpenDialogOptions) => dialog.showOpenDialog(arg))

ipcMain.on("showAboutPanel", (_event, arg: Electron.AboutPanelOptionsOptions) => {
    app.setAboutPanelOptions({
        ...arg,
        iconPath: path.join(__dirname, "icon.png")
    })
    app.showAboutPanel()
})

ipcMain.on("showWindow", (event, arg: ShowWindowPayload) => {
    const parent = arg.overrideBrowserWindowOptions?.modal
        ? BrowserWindow.fromWebContents(event.sender) ?? undefined
        : undefined
    const window = new BrowserWindow({
        ...windowOptions(),
        ...arg.overrideBrowserWindowOptions,
        parent
    })

    if (arg.overrideBrowserWindowOptions?.titleBarOverlay !== false) {
        titleBarOverlayWindows.add(window)
    }

    setupWindowErrorHandling(window)

    showWindowWithAppearance(window, arg.isMaximized)
    void window.loadURL(arg.url)
})

ipcMain.on("setAppearance", (event, preference: unknown) => {
    if (!isThemePreference(preference)) {
        return
    }
    nativeTheme.themeSource = preference
    for (const window of BrowserWindow.getAllWindows()) {
        if (window.webContents !== event.sender) {
            window.webContents.send("appearanceChanged", {preference})
        }
    }
})

ipcMain.on("setProgressBar", (event, arg: Parameters<BrowserWindow["setProgressBar"]>[0]) => {
    BrowserWindow.fromWebContents(event.sender)?.setProgressBar(arg)
})

ipcMain.on("openPath", (_event, filePath: string) => {
    void shell.openPath(filePath)
})

ipcMain.handle("openURL", async (_event, url: string) => shell.openExternal(url))
