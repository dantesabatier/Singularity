import "../scss/main.scss"
import * as bootstrap from "bootstrap"
import {ThemeManager} from "@/Services/ThemeManager"
window.bootstrap = bootstrap
ThemeManager.start()

const closeOpenDropdowns = (event: MouseEvent): void => {
    const target = event.target
    if (!(target instanceof Element)) {
        return
    }
    document.querySelectorAll<HTMLElement>(".dropdown-menu.show").forEach((menu) => {
        const container = menu.closest<HTMLElement>(".dropdown, .dropup, .dropstart, .dropend")
        const toggle = container?.querySelector<HTMLElement>("[data-bs-toggle=dropdown]")
        if (toggle && !toggle.contains(target)) {
            bootstrap.Dropdown.getOrCreateInstance(toggle).hide()
        }
    })
}

document.addEventListener("click", closeOpenDropdowns, true)

const initializeApp = async (): Promise<void> => {
    const currentView = document.querySelector("#main")?.getAttribute("data-view")
    switch (currentView) {
        case "editor": {
            const module = await import("@/Bootstraps/editor")
            module.bootstrapEditor()
            return
        }
        case "mapping": {
            const module = await import("@/Bootstraps/mapping")
            module.bootstrapMapping()
            return
        }
        case "viewer": {
            const module = await import("@/Bootstraps/viewer")
            module.bootstrapViewer()
            return
        }
        case "welcome": {
            const module = await import("@/Bootstraps/welcome")
            module.bootstrapWelcome()
            return
        }
        case "about": {
            const module = await import("@/Bootstraps/about")
            module.bootstrapAbout()
            return
        }
        case "preferences": {
            const module = await import("@/Bootstraps/preferences")
            module.bootstrapPreferences()
            return
        }
        case "help": {
            const module = await import("@/Bootstraps/help")
            module.bootstrapHelp()
            return
        }
        default:
            break
    }
    const module = await import("@/Bootstraps/default")
    module.bootstrapDefault()
}

void initializeApp()
