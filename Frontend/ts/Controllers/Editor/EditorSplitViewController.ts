import {ApplicationContext} from "@/Application/ApplicationContext"

type SplitPanel = "source" | "sidebar"
type SplitSizes = [number, number, number]

type SplitInstance = {
    getSizes(): SplitSizes
    setSizes(sizes: SplitSizes): void
    destroy?(): void
}

const DEFAULT_SIZES: SplitSizes = [20, 60, 20]
const DEFAULT_ASSISTANT_SIZE = 30
const EXPANDED_ASSISTANT_SIZE = 55
const MINIMUM_VISIBLE_SIZE = 2

export class EditorSplitViewController {
    private splitInstance: SplitInstance | null = null
    private isAssistantEnabled = false
    private isAssistantExpanded = false
    private currentContainer: HTMLElement | null = null
    // What the panes measure with the inspector in the third. The Assistant covers it at a width of its own, so closing the Assistant brings back these.
    private sizes: SplitSizes = DEFAULT_SIZES
    private assistantSize = DEFAULT_ASSISTANT_SIZE
    private expandedSizes: Record<SplitPanel, number> = {source: 20, sidebar: 20}

    public constructor(private readonly context: ApplicationContext) {
    }

    public initialize(): void {
        const container = document.getElementById("split-container")
        if (!(container instanceof HTMLElement)) {
            return
        }
        if (this.currentContainer !== container) {
            this.currentContainer = container
            this.isAssistantEnabled = container.dataset.assistantEnabled === "true"
            this.sizes = this.parseSplitSizes(container.dataset.splitSizes)
            this.assistantSize = Number(container.dataset.assistantSize) || DEFAULT_ASSISTANT_SIZE
            this.rememberExpandedSizes()
            this.rebuildSplitView()
        }
        this.updateControls()
    }

    public toggleSourcePanel(): void {
        this.togglePanel("source")
    }

    // While the Assistant covers the inspector, asking for the inspector uncovers it instead of closing it.
    public async toggleSidebarPanel(): Promise<void> {
        if (this.isAssistantEnabled) {
            await this.showInspector()
        } else {
            this.togglePanel("sidebar")
        }
    }

    public async showInspector(): Promise<void> {
        await this.setAssistantEnabled(false)
        if (!this.isVisible(this.sizes[2])) {
            this.togglePanel("sidebar")
        }
    }

    public async toggleAssistant(): Promise<void> {
        await this.setAssistantEnabled(!this.isAssistantEnabled)
    }

    public async closeAssistant(): Promise<void> {
        await this.setAssistantEnabled(false)
    }

    public toggleAssistantSize(): void {
        this.isAssistantExpanded = !this.isAssistantExpanded
        this.applyLayout()
    }

    private async setAssistantEnabled(isEnabled: boolean): Promise<void> {
        const container = this.currentContainer
        if (!container || this.isAssistantEnabled === isEnabled) {
            return
        }
        this.isAssistantEnabled = isEnabled
        container.dataset.assistantEnabled = String(isEnabled)
        this.applyLayout()
        const response = await this.context.httpClient.post("Synchronize", {editorAssistantEnabled: isEnabled})
        if (!response.ok) {
            await this.context.desktopBridge.showErrorBox(await this.context.httpClient.errorDescription(response))
            return
        }
        // The server leaves the Assistant out of the page while it is closed.
        if (isEnabled && !document.getElementById("ai-assistant-panel")) {
            await this.context.viewNavigator.navigatePartial(new URL(window.location.href), {zones: ["ai-assistant-pane"]})
        }
        if (this.isAssistantEnabled) {
            document.getElementById("assistant-input")?.focus()
        }
    }

    // EditorController::$paneSizes opens the page with the same arithmetic.
    private get visibleSizes(): SplitSizes {
        if (!this.isAssistantEnabled) {
            return this.sizes
        }
        const source = Math.min(this.sizes[0], 60)
        const assistant = Math.max(20, Math.min(this.isAssistantExpanded ? EXPANDED_ASSISTANT_SIZE : this.assistantSize, 80 - source))
        return [source, 100 - source - assistant, assistant]
    }

    private isVisible(size: number): boolean {
        return size >= MINIMUM_VISIBLE_SIZE
    }

    private rebuildSplitView(): void {
        this.splitInstance?.destroy?.()
        this.splitInstance = null
        const source = document.getElementById("source")
        const content = document.getElementById("content")
        const sidebar = document.getElementById("sidebar")
        if (!(source instanceof HTMLElement) || !(content instanceof HTMLElement) || !(sidebar instanceof HTMLElement)) {
            return
        }
        // noinspection JSUnusedGlobalSymbols
        this.splitInstance = window.Split([source, content, sidebar], {
            sizes: this.visibleSizes,
            minSize: 0,
            gutterSize: 3,
            cursor: "col-resize",
            onDrag: () => this.updateControls(),
            onDragEnd: (sizes: SplitSizes) => this.adoptDraggedSizes(sizes),
            elementStyle: (dimension: string, size: number, gutterSize: number) => ({
                [dimension]: `calc(${size}% - ${gutterSize}px)`,
            }),
            gutterStyle: () => ({
                "background-color": "var(--border-color)",
                "width": "3px",
            }),
        }) as SplitInstance
    }

    private adoptDraggedSizes(sizes: SplitSizes): void {
        if (!this.isAssistantEnabled) {
            this.sizes = sizes
        } else {
            const source = sizes[0]
            const inspector = Math.min(this.sizes[2], 100 - source)
            this.sizes = [source, 100 - source - inspector, inspector]
            // Dragged shut, the Assistant is closed and keeps the width it had. Moving the other divider while it is expanded does not change its width either.
            if (!this.isVisible(sizes[2])) {
                this.sizes = [source, 100 - source, 0]
                void this.closeAssistant()
            } else if (Math.abs(sizes[2] - this.visibleSizes[2]) > 0.5) {
                this.assistantSize = sizes[2]
                this.isAssistantExpanded = false
            }
        }
        this.rememberExpandedSizes()
        this.updateControls()
        this.saveSplitState()
        this.resizeGraph()
    }

    private togglePanel(panel: SplitPanel): void {
        if (!this.splitInstance) {
            return
        }
        const index = panel === "source" ? 0 : 2
        const [source, content, sidebar] = this.sizes
        const available = content + (panel === "source" ? source : sidebar)
        const size = this.isVisible(this.sizes[index]) ? 0 : Math.min(this.expandedSizes[panel], Math.max(available - 20, available / 2))
        this.sizes = panel === "source" ? [size, available - size, sidebar] : [source, available - size, size]
        this.rememberExpandedSizes()
        this.applyLayout()
        this.saveSplitState()
    }

    private applyLayout(): void {
        this.splitInstance?.setSizes(this.visibleSizes)
        this.updateControls()
        this.resizeGraph()
    }

    private resizeGraph(): void {
        window.setTimeout(() => {
            const graph = window.cy as { resize?: () => void } | undefined
            graph?.resize?.()
        }, 150)
    }

    private parseSplitSizes(rawSizes: string | undefined): SplitSizes {
        if (!rawSizes) {
            return DEFAULT_SIZES
        }
        try {
            const parsed = JSON.parse(rawSizes) as unknown
            if (Array.isArray(parsed) && parsed.length === 3) {
                return [Number(parsed[0]), Number(parsed[1]), Number(parsed[2])]
            }
        } catch {
        }
        return DEFAULT_SIZES
    }

    private saveSplitState(): void {
        if (this.currentContainer) {
            this.currentContainer.dataset.splitSizes = JSON.stringify(this.sizes)
            this.currentContainer.dataset.assistantSize = String(this.assistantSize)
        }
        void this.context.httpClient.post("Synchronize", {editorSplitSizes: this.sizes, editorAssistantSize: this.assistantSize})
    }

    private rememberExpandedSizes(): void {
        if (this.isVisible(this.sizes[0])) {
            this.expandedSizes.source = this.sizes[0]
        }
        if (this.isVisible(this.sizes[2])) {
            this.expandedSizes.sidebar = this.sizes[2]
        }
    }

    private updateControls(): void {
        const inspectorPane = document.getElementById("inspector-pane")
        const assistantPane = document.getElementById("ai-assistant-pane")
        if (inspectorPane && assistantPane) {
            inspectorPane.style.display = this.isAssistantEnabled ? "none" : "block"
            assistantPane.style.display = this.isAssistantEnabled ? "block" : "none"
        }
        const sizes = this.splitInstance?.getSizes() ?? this.visibleSizes
        this.setActive("btn-toggle-source", this.isVisible(sizes[0]))
        this.setActive("btn-toggle-sidebar", !this.isAssistantEnabled && this.isVisible(sizes[2]))
        this.setActive("btn-toggle-assistant", this.isAssistantEnabled)
        const sizeButton = document.getElementById("assistant-size-btn")
        const icon = sizeButton?.querySelector(".material-symbols-outlined")
        if (sizeButton && icon) {
            sizeButton.title = this.isAssistantExpanded ? "Reduce" : "Expand"
            icon.textContent = this.isAssistantExpanded ? "close_fullscreen" : "open_in_full"
        }
    }

    private setActive(identifier: string, isActive: boolean): void {
        const button = document.getElementById(identifier)
        button?.classList.toggle("active", isActive)
        button?.setAttribute("aria-pressed", String(isActive))
    }
}
