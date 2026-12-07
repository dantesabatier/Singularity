import {ViewController} from "@/Application/ViewController"
import {ActionDispatcher} from "@/Services/ActionDispatcher"
import {ThemeManager} from "@/Services/ThemeManager"

export class PreferencesController extends ViewController {
    private readonly defaultPaneID = "general"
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
        this.showPane(window.location.hash.slice(1))
        this.bindAppearanceTheme()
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

    private bindNavigation(): void {
        this.navItems.forEach((item) => {
            item.onclick = (event) => {
                event.preventDefault()
                const paneID = item.hash.slice(1)
                this.showPane(paneID)
                history.replaceState(history.state, "", `#${paneID}`)
            }
        })
    }

    private showPane(requestedID: string): void {
        const panes = Array.from(document.querySelectorAll<HTMLElement>("#main[data-view=preferences] .preferences-pane"))
        const paneID = panes.some((pane) => pane.id === requestedID) ? requestedID : this.defaultPaneID
        panes.forEach((pane) => {
            pane.hidden = pane.id !== paneID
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
