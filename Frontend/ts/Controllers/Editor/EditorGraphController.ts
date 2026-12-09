import {ApplicationContext} from "@/Application/ApplicationContext"
import {ThemeManager} from "@/Services/ThemeManager"

type GraphAttribute = {
    name: string
    type: string
}

type GraphNodeData = {
    id: string
    label: string
    href?: string
    entityID?: string | number
    type?: string
    attributes?: GraphAttribute[]
    height?: number
    isSelected?: boolean
}

type BoundingBox = {
    x1: number
    y1: number
    x2: number
    y2: number
}

type GraphNode = {
    data: GraphNodeData
    position?: { x: number, y: number }
    classes?: string
}

type GraphEdge = Record<string, unknown>

type GraphModel = {
    id?: string
    zoom?: number
    pan?: { x: number, y: number }
    nodes?: GraphNode[]
    edges?: GraphEdge[]
}

type CytoscapeNode = {
    data(name: string): string | undefined
    position(): { x: number, y: number }
}

type CytoscapeInstance = {
    zoom(value?: number): number
    pan(): { x: number, y: number }
    fit(padding?: number): void
    center(elements?: unknown): void
    extent(): BoundingBox
    elements(): { boundingBox(): BoundingBox }
    resize(): void
    layout(options: Record<string, unknown>): { run(): void }
    nodes(selector?: string): Array<{
        data(name: string): string | undefined
        position(axis: "x" | "y"): number
        boundingBox(): BoundingBox
    }>
    on(event: string, selectorOrHandler: string | ((event: { target: CytoscapeNode }) => void), handler?: (event: {
        target: CytoscapeNode
    }) => void): void
    container(): HTMLElement
    style(stylesheet: Array<Record<string, unknown>>): unknown
    nodeHtmlLabel?(options: Array<Record<string, unknown>>): void
}


const nodesCount = (model: GraphModel): number => model.nodes?.length ?? 0

export class EditorGraphController {
    private cy: CytoscapeInstance | null = null
    private graphInitialized = false
    private currentGraphCanvas: HTMLElement | null = null
    private readonly resizeObserver = new ResizeObserver(() => {
        this.cy?.resize()
    })
    private readonly onDocumentClick = (event: MouseEvent): void => {
        const target = event.target
        if (!(target instanceof Element) || !this.supportsCurrentView()) {
            return
        }
        const segmentButton = target.closest<HTMLButtonElement>("#interactive-switcher .segmented-control-button")
        if (segmentButton) {
            void this.handleSegmentedNavigation(segmentButton)
            return
        }
        const actionButton = target.closest<HTMLButtonElement>("[data-canvas-action]")
        if (!actionButton || !this.cy) {
            return
        }
        const action = actionButton.dataset.canvasAction
        if (!action) {
            return
        }
        switch (action) {
            case "zoomIn":
                this.cy.zoom(this.cy.zoom() * 1.2)
                this.cy.center()
                this.updateZoom(this.graphModel)
                return
            case "zoomOut":
                this.cy.zoom(this.cy.zoom() * 0.8)
                this.cy.center()
                this.updateZoom(this.graphModel)
                return
            case "fit":
                this.cy.fit(50)
                this.updateZoom(this.graphModel)
                return
            case "center":
                this.cy.center()
                return
            case "layout":
                this.layoutGraph(this.graphModel)
                return
            default:
                return
        }
    }
    private graphModel: GraphModel = {}
    private saveTimer: number | null = null

    public constructor(private readonly context: ApplicationContext) {
        document.addEventListener("click", this.onDocumentClick)
        document.addEventListener(ThemeManager.themeDidChangeEvent, () => this.cy?.style(this.graphStyle))
    }

    public initialize(): void {
        if (!this.supportsCurrentView()) {
            return
        }
        this.syncGraphLifecycle()
        this.graphModel = this.readGraphModel()
        this.updateEmptyState()
        this.observeGraphContainer()
        const isGraphViewSelected = document.querySelector('.segmented-control-button[data-target="graphView"]')?.classList.contains("active")
        if (isGraphViewSelected) {
            window.requestAnimationFrame(() => this.initializeGraph())
        }
    }

    private supportsCurrentView(): boolean {
        return document.getElementById("interactive-switcher") !== null
    }

    private async handleSegmentedNavigation(button: HTMLButtonElement): Promise<void> {
        if (button.classList.contains("active")) {
            return
        }
        const target = button.dataset.target
        if (!target) {
            return
        }
        await this.context.actionDispatcher.dispatch("Synchronize", {editorSelectedView: target})
    }

    private readGraphModel(): GraphModel {
        const currentGraphData = document.getElementById("current-graph-data")
        if (!(currentGraphData instanceof HTMLElement)) {
            return {}
        }
        const raw = currentGraphData.dataset.json ?? "{}"
        try {
            const model = JSON.parse(raw) as GraphModel
            const selectedEntityID = new URL(window.location.href).searchParams.get("entity")
            model.nodes?.forEach((node) => {
                node.data.height = this.calculateNodeHeight(node.data.attributes)
                node.data.isSelected = selectedEntityID !== null && String(node.data.entityID) === selectedEntityID
            })
            return model
        } catch {
            return {}
        }
    }

    private calculateNodeHeight(attributes: GraphAttribute[] | undefined): number {
        if (!attributes || attributes.length === 0) {
            return 60
        }
        const headerHeight = 28
        const rowHeight = 24
        const maxAttributes = 10
        const visibleRows = Math.min(attributes.length, maxAttributes)
        const overflowHeight = attributes.length > maxAttributes ? rowHeight : 0
        return headerHeight + (visibleRows * rowHeight) + overflowHeight + 2
    }

    private updateEmptyState(): void {
        const emptyState = document.getElementById("graph-empty-state")
        if (!(emptyState instanceof HTMLElement)) {
            return
        }
        const hasNodes = Array.isArray(this.graphModel.nodes) && this.graphModel.nodes.length > 0
        emptyState.style.display = hasNodes ? "none" : "block"
    }

    private observeGraphContainer(): void {
        const container = document.getElementById("graph-view-container")
        if (!(container instanceof HTMLElement)) {
            return
        }
        this.resizeObserver.disconnect()
        this.resizeObserver.observe(container)
    }

    private initializeGraph(): void {
        if (this.graphInitialized) {
            return
        }
        const container = document.getElementById("graph-canvas")
        if (!(container instanceof HTMLElement) || container.offsetWidth === 0 || container.offsetHeight === 0) {
            return
        }
        const nodes = this.graphModel.nodes ?? []
        const edges = this.graphModel.edges ?? []
        const elements: Array<GraphNode | GraphEdge> = [...nodes, ...edges]
        const hasSavedPositions = elements.some((element) => "position" in element && element.position !== undefined)
        nodes.forEach((node) => {
            node.classes = [node.classes, node.data.isSelected ? "is-selected" : ""].filter(Boolean).join(" ")
        })
        const layout = hasSavedPositions
            ? {name: "preset"}
            : {
                name: "dagre",
                rankDir: "TB",
                nodeSep: 80,
                rankSep: 100,
                padding: 50,
                animate: false,
                fit: false,
            }
        this.cy = window.cytoscape({
            container,
            elements,
            zoom: this.graphModel.zoom ?? 0.1,
            pan: this.graphModel.pan ?? {x: 0, y: 0},
            minZoom: 0.1,
            maxZoom: 3,
            style: this.graphStyle,
            layout,
        }) as unknown as CytoscapeInstance
        window.cy = this.cy
        this.registerNodeHtmlLabel()
        this.bindGraphEvents()
        this.revealContent()
        this.updateZoomLabel(this.cy.zoom())
        this.graphInitialized = true
    }

    private revealContent(): void {
        if (!this.cy || nodesCount(this.graphModel) === 0) {
            return
        }
        const selected = this.cy.nodes(".is-selected")
        if (this.graphModel.zoom === undefined || !this.intersects(this.cy.elements().boundingBox(), this.cy.extent())) {
            this.cy.fit(50)
        }
        if (selected.length > 0 && !this.contains(this.cy.extent(), selected[0].boundingBox())) {
            this.cy.center(selected)
        }
    }

    private intersects(a: BoundingBox, b: BoundingBox): boolean {
        return a.x1 < b.x2 && a.x2 > b.x1 && a.y1 < b.y2 && a.y2 > b.y1
    }

    private contains(outer: BoundingBox, inner: BoundingBox): boolean {
        return inner.x1 >= outer.x1 && inner.x2 <= outer.x2 && inner.y1 >= outer.y1 && inner.y2 <= outer.y2
    }

    private syncGraphLifecycle(): void {
        const graphCanvas = document.getElementById("graph-canvas")
        if (!(graphCanvas instanceof HTMLElement)) {
            this.currentGraphCanvas = null
            this.graphInitialized = false
            this.cy = null
            window.cy = undefined
            return
        }
        if (this.currentGraphCanvas === graphCanvas) {
            return
        }
        this.currentGraphCanvas = graphCanvas
        this.graphInitialized = false
        this.cy = null
        window.cy = undefined
    }

    private get graphStyle(): Array<Record<string, unknown>> {
        const styles = window.getComputedStyle(document.documentElement)
        const color = (name: string): string => styles.getPropertyValue(name).trim()
        return [
            {
                selector: "node",
                style: {
                    shape: "rectangle",
                    width: 200,
                    height: "data(height)",
                    "background-opacity": 0,
                    "border-width": 0,
                },
            },
            {
                selector: "edge",
                style: {
                    width: 2,
                    "curve-style": "taxi",
                    "taxi-direction": "vertical",
                    "taxi-turn": 20,
                    "line-color": color("--text-secondary"),
                    "target-arrow-color": color("--text-secondary"),
                    "source-arrow-color": color("--text-secondary"),
                    "arrow-scale": 1.2,
                    color: color("--text-primary"),
                    "font-size": 10,
                    "text-background-color": color("--bg-primary"),
                    "text-background-opacity": 0.8,
                    "text-background-padding": 2,
                    label: "",
                },
            },
            {
                selector: "edge[type=\"inheritance\"]",
                style: {
                    "target-arrow-shape": "triangle",
                    "target-arrow-fill": "hollow",
                    "line-style": "dashed",
                    "line-color": color("--accent-yellow"),
                    "target-arrow-color": color("--accent-yellow"),
                },
            },
            {
                selector: "edge[type=\"relationship\"]",
                style: {
                    "target-arrow-shape": "none",
                },
            },
            {
                selector: "edge[type=\"relationship\"][?isToMany]",
                style: {
                    "target-arrow-shape": "triangle",
                },
            },
            {
                selector: "edge[type=\"relationship\"][?inverseIsToMany]",
                style: {
                    "source-arrow-shape": "triangle",
                },
            },
        ]
    }

    private registerNodeHtmlLabel(): void {
        if (!this.cy?.nodeHtmlLabel) {
            return
        }
        // noinspection JSUnusedGlobalSymbols
        this.cy.nodeHtmlLabel([{
            query: "node",
            halign: "center",
            valign: "center",
            halignBox: "center",
            valignBox: "center",
            tpl: (data: GraphNodeData): string => this.renderNodeHtml(data),
        }])
    }

    private renderNodeHtml(data: GraphNodeData): string {
        const attributes = data.attributes ?? []
        const classes = ["graph-node", data.type === "abstract" ? "graph-node-abstract" : "", data.isSelected ? "graph-node-selected" : ""].filter(Boolean).join(" ")
        let html = `<div class="${classes}" style="height:${data.height ?? 60}px;">`
        html += `<div class="graph-node-header"><span class="graph-node-title">${data.label ?? data.id}</span></div>`
        html += "<div class=\"graph-node-body\">"
        if (attributes.length === 0) {
            html += "<div class=\"graph-node-empty\">No attributes</div>"
            html += "</div></div>"
            return html
        }
        const maxAttributes = 10
        attributes.slice(0, maxAttributes).forEach((attribute) => {
            html += `<div class="graph-node-row"><span class="graph-node-name">${attribute.name}</span><span class="graph-node-type">${attribute.type}</span></div>`
        })
        if (attributes.length > maxAttributes) {
            html += `<div class="graph-node-more">+ ${attributes.length - maxAttributes} more</div>`
        }
        html += "</div></div>"
        return html
    }

    private bindGraphEvents(): void {
        if (!this.cy) {
            return
        }
        this.cy.on("zoom pan", () => {
            this.updateZoom(this.graphModel)
        })
        this.cy.on("mouseover", "node", () => {
            this.cy?.container().style.setProperty("cursor", "pointer")
        })
        this.cy.on("mouseout", "node", () => {
            this.cy?.container().style.setProperty("cursor", "default")
        })
        this.cy.on("tap", "node", (event) => {
            const href = event.target.data("href")
            if (!href) {
                return
            }
            void this.context.viewNavigator.push(window.location.origin + href)
        })
        this.cy.on("dragfree", "node", (event) => {
            void this.saveNodePosition(event.target)
        })
    }

    private updateZoom(model: GraphModel): void {
        if (!this.cy) {
            return
        }
        this.updateZoomLabel(this.cy.zoom())
        if (this.saveTimer !== null) {
            window.clearTimeout(this.saveTimer)
        }
        this.saveTimer = window.setTimeout(() => {
            void this.context.httpClient.patch("Model", {
                objectID: model.id,
                zoom: this.cy?.zoom(),
                pan: this.cy?.pan(),
            })
        }, 500)
    }

    private updateZoomLabel(zoom: number): void {
        const label = document.getElementById("graph-zoom-level")
        if (!(label instanceof HTMLElement)) {
            return
        }
        label.innerText = `${Math.round(zoom * 100)}%`
    }

    private async saveNodePosition(node: CytoscapeNode): Promise<void> {
        const entityID = node.data("entityID")
        if (!entityID) {
            return
        }
        const position = node.position()
        await this.context.httpClient.patch("Entity", {
            objectID: entityID,
            position: {
                x: position.x,
                y: position.y,
            },
        })
    }

    private layoutGraph(model: GraphModel): void {
        if (!this.cy) {
            return
        }
        // noinspection JSUnusedGlobalSymbols
        this.cy.layout({
            name: "dagre",
            rankDir: "TB",
            nodeSep: 80,
            rankSep: 100,
            padding: 50,
            animate: true,
            stop: () => {
                const entities = this.cy?.nodes().map((node) => ({
                    objectID: node.data("entityID"),
                    name: node.data("label"),
                    position: {
                        x: node.position("x"),
                        y: node.position("y"),
                    },
                })) ?? []
                if (entities.length === 0) {
                    return
                }
                void this.context.httpClient.patch("Model", {
                    objectID: model.id,
                    zoom: this.cy?.zoom(),
                    pan: this.cy?.pan(),
                    entities,
                })
            },
        }).run()
    }
}
