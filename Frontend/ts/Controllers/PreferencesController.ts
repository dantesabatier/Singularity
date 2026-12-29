import {ViewController} from "@/Application/ViewController"
import {ActionDispatcher} from "@/Services/ActionDispatcher"
import {ThemeManager} from "@/Services/ThemeManager"

export class PreferencesController extends ViewController {
    private readonly defaultPaneID = "general"
    private readonly selectedPaneKey = "preferencesSelectedPane"
    private readonly savedDuration = 2000
    private savedTimer: number | null = null

    private readonly onActionDidSucceed = (): void => {
        this.showSaved()
    }

    protected override supportsCurrentView(): boolean {
        return document.querySelector("#main[data-view=preferences]") !== null
    }

    protected override setup(): void {
        document.addEventListener(ActionDispatcher.didSucceedEvent, this.onActionDidSucceed)
        this.bindView()
    }

    protected override viewDidUpdate(): void {
        this.bindView()
    }

    private bindView(): void {
        this.bindNavigation()
        this.showPane(window.location.hash.slice(1) || (localStorage.getItem(this.selectedPaneKey) ?? ""))
        this.bindAppearanceTheme()
        this.bindDictation()
        if (this.savedTimer !== null) {
            this.renderStatus(true)
        }
    }

    private bindAppearanceTheme(): void {
        document.querySelectorAll<HTMLInputElement>("input[name=appearanceTheme]").forEach((input) => {
            input.onchange = () => {
                if (input.checked) {
                    ThemeManager.apply(input.value)
                }
            }
        })
    }

    private bindDictation(): void {
        const removeButton = document.querySelector<HTMLButtonElement>("#dictation [data-preferences-action=removeTranscriptionAPIKey]")
        if (removeButton) {
            removeButton.onclick = () => void this.removeTranscriptionAPIKey()
        }
    }

    private async removeTranscriptionAPIKey(): Promise<void> {
        const result = await this.context.desktopBridge.showMessageBox("Remove the dictation API key?", "This action cannot be undone.", ["Cancel", "OK"])
        if (!result?.response) {
            return
        }
        await this.context.actionDispatcher.dispatch("Synchronize", {transcriptionAPIKey: ""})
    }

    private bindNavigation(): void {
        this.navItems.forEach((item) => {
            item.onclick = (event) => {
                event.preventDefault()
                const paneID = item.hash.slice(1)
                this.showPane(paneID, true)
                history.replaceState(history.state, "", `#${paneID}`)
                localStorage.setItem(this.selectedPaneKey, paneID)
            }
        })
    }

    private showPane(requestedID: string, animated: boolean = false): void {
        const panes = Array.from(document.querySelectorAll<HTMLElement>("#main[data-view=preferences] .preferences-pane"))
        const paneID = panes.some((pane) => pane.id === requestedID) ? requestedID : this.defaultPaneID
        panes.forEach((pane) => {
            const isActive = pane.id === paneID
            pane.classList.toggle("is-entering", animated && isActive && pane.hasAttribute("hidden"))
            pane.hidden = !isActive
        })
        this.navItems.forEach((item) => {
            const isActive = item.hash === `#${paneID}`
            item.classList.toggle("active", isActive)
            if (isActive) {
                item.setAttribute("aria-current", "page")
            } else {
                item.removeAttribute("aria-current")
            }
        })
    }

    private get navItems(): HTMLAnchorElement[] {
        return Array.from(document.querySelectorAll<HTMLAnchorElement>("#preferences-sidebar .nav-item"))
    }

    private showSaved(): void {
        if (this.savedTimer !== null) {
            window.clearTimeout(this.savedTimer)
        }
        this.renderStatus(true)
        this.savedTimer = window.setTimeout(() => {
            this.savedTimer = null
            this.renderStatus(false)
        }, this.savedDuration)
    }

    private renderStatus(isSaved: boolean): void {
        const status = document.getElementById("preferences-status")
        const [icon, label] = Array.from(status?.children ?? [])
        if (!status || !icon || !label) {
            return
        }
        status.classList.toggle("is-saved", isSaved)
        icon.textContent = isSaved ? "check_circle" : "cloud_done"
        label.textContent = isSaved ? "Saved" : "Saves automatically"
    }
}
