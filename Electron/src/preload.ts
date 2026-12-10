import { contextBridge, ipcRenderer } from "electron"
import type { ErrorBoxPayload, ShowWindowPayload } from "./window-api"

contextBridge.exposeInMainWorld("api", {
    showMessageBox: (messageText: string, informativeText: string, buttons: string[]) => ipcRenderer.invoke("showMessageBox", {
        type: "question",
        message: messageText,
        detail: informativeText,
        buttons: buttons,
        noLink: true
    }),
    showErrorBox: (error: ErrorBoxPayload) => ipcRenderer.invoke("showErrorBox", error),
    showOpenDialog: (
        title: string,
        message: string,
        buttonLabel: string,
        defaultPath: string,
        properties: Electron.OpenDialogOptions["properties"],
        filters: Electron.OpenDialogOptions["filters"]
    ) => ipcRenderer.invoke("showOpenDialog", {
        title,
        message,
        buttonLabel,
        defaultPath,
        properties,
        filters
    }),
    showAboutPanel: (options: Electron.AboutPanelOptionsOptions) => ipcRenderer.send("showAboutPanel", options),
    showWindow: (options: ShowWindowPayload) => ipcRenderer.send("showWindow", options),
    setProgressBar: (progress: number) => ipcRenderer.send("setProgressBar", progress),
    setAppearance: (preference: "system" | "light" | "dark") => ipcRenderer.send("setAppearance", preference),
    onAppearanceChanged: (callback: (appearance: {preference: "system" | "light" | "dark"}) => void) => {
        const listener = (_event: Electron.IpcRendererEvent, appearance: {preference: "system" | "light" | "dark"}) => callback(appearance)
        ipcRenderer.on("appearanceChanged", listener)
        return () => ipcRenderer.removeListener("appearanceChanged", listener)
    },
    openPath: (filePath: string) => ipcRenderer.send("openPath", filePath),
    openURL: (url: string) => ipcRenderer.invoke("openURL", url)
})

window.addEventListener("DOMContentLoaded", () => {
    document.documentElement.dataset.platform = process.platform
})
