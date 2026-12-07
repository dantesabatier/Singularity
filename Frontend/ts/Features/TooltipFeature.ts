import {Feature} from "@/Application/Feature"
import {Tooltip} from "bootstrap"

type TooltipState = {
    readonly tooltip: Tooltip
    isHovered: boolean
    isFocused: boolean
}

export class TooltipFeature extends Feature {
    private readonly states = new Map<HTMLElement, TooltipState>()
    private readonly tooltipSelector = "[data-bs-toggle=tooltip], [data-bs-tooltip]"
    private readonly titledSelector = "[title], [data-bs-title]"
    private readonly labelableSelector = "button, a[href], [role=button]"
    private readonly iconSelector = ".material-symbols-outlined, .bi"

    private readonly observer = new MutationObserver((records) => {
        let removesNodes = false
        records.forEach((record) => {
            if (record.type === "attributes" && record.target instanceof HTMLElement) {
                this.prepare(record.target)
            }
            record.addedNodes.forEach((node) => this.prepareTree(node))
            removesNodes ||= record.removedNodes.length > 0
        })
        if (removesNodes) {
            this.disposeDisconnected()
        }
    })

    private readonly onDocumentMouseOver = (event: MouseEvent): void => {
        const element = this.tooltipElement(event.target, event.relatedTarget)
        if (!element) {
            return
        }
        const state = this.ensureTooltip(element)
        state.isHovered = true
        state.tooltip.show()
    }

    private readonly onDocumentMouseOut = (event: MouseEvent): void => {
        const element = this.tooltipElement(event.target, event.relatedTarget)
        const state = element ? this.states.get(element) : undefined
        if (!state) {
            return
        }
        state.isHovered = false
        this.hideIfInactive(state)
    }

    private readonly onDocumentFocusIn = (event: FocusEvent): void => {
        const element = this.tooltipElement(event.target, event.relatedTarget)
        if (!element?.matches(":focus-visible")) {
            return
        }
        const state = this.ensureTooltip(element)
        state.isFocused = true
        state.tooltip.show()
    }

    private readonly onDocumentFocusOut = (event: FocusEvent): void => {
        const element = this.tooltipElement(event.target, event.relatedTarget)
        const state = element ? this.states.get(element) : undefined
        if (!state) {
            return
        }
        state.isFocused = false
        this.hideIfInactive(state)
    }

    private readonly onDocumentPointerDown = (event: PointerEvent): void => {
        const element = this.tooltipElement(event.target, null)
        const state = element ? this.states.get(element) : undefined
        if (!state) {
            return
        }
        state.isHovered = false
        state.isFocused = false
        state.tooltip.hide()
    }

    public override start(): void {
        document.addEventListener("mouseover", this.onDocumentMouseOver)
        document.addEventListener("mouseout", this.onDocumentMouseOut)
        document.addEventListener("focusin", this.onDocumentFocusIn)
        document.addEventListener("focusout", this.onDocumentFocusOut)
        document.addEventListener("pointerdown", this.onDocumentPointerDown, true)
        this.observer.observe(document.body, {subtree: true, childList: true, attributes: true, attributeFilter: ["title", "data-bs-title"]})
        this.refresh()
    }

    public override refresh(): void {
        this.prepareTree(document.body)
        this.disposeDisconnected()
    }

    private ensureTooltip(element: HTMLElement): TooltipState {
        const existing = this.states.get(element)
        if (existing) {
            return existing
        }
        const tooltip = new Tooltip(element, {container: "body", trigger: "manual", title: () => element.dataset.bsTitle ?? ""})
        const state: TooltipState = {tooltip, isHovered: false, isFocused: false}
        this.states.set(element, state)
        return state
    }

    private hideIfInactive(state: TooltipState): void {
        if (!state.isHovered && !state.isFocused) {
            state.tooltip.hide()
        }
    }

    private disposeDisconnected(): void {
        this.states.forEach((state, element) => {
            if (!element.isConnected) {
                state.tooltip.dispose()
                this.states.delete(element)
            }
        })
    }

    private tooltipElement(target: EventTarget | null, relatedTarget: EventTarget | null): HTMLElement | null {
        if (!(target instanceof Element)) {
            return null
        }
        const element = target.closest<HTMLElement>(this.tooltipSelector)
        if (!element || (relatedTarget instanceof Node && element.contains(relatedTarget))) {
            return null
        }
        return element
    }

    private prepareTree(node: Node): void {
        if (!(node instanceof Element)) {
            return
        }
        if (node instanceof HTMLElement && node.matches(this.titledSelector)) {
            this.prepare(node)
        }
        node.querySelectorAll<HTMLElement>(this.titledSelector).forEach((element) => this.prepare(element))
    }

    private prepare(element: HTMLElement): void {
        if (element instanceof HTMLIFrameElement) {
            return
        }
        this.upgradeNativeTitle(element)
        const title = element.dataset.bsTitle
        if (title === undefined) {
            return
        }
        this.labelIconOnlyControl(element, title)
        this.states.get(element)?.tooltip.setContent({".tooltip-inner": title})
    }

    private upgradeNativeTitle(element: HTMLElement): void {
        const title = element.getAttribute("title")
        if (title === null) {
            return
        }
        element.removeAttribute("title")
        if (title === "") {
            return
        }
        if (element.dataset.bsTitle !== title) {
            element.dataset.bsTitle = title
        }
        element.dataset.bsTooltip = "true"
        if (element instanceof HTMLInputElement && element.hasAttribute("pattern")) {
            element.dataset.patternMessage ??= title
        }
    }

    private labelIconOnlyControl(element: HTMLElement, title: string): void {
        const ownsLabel = element.dataset.tooltipLabel === "true"
        if ((!ownsLabel && element.hasAttribute("aria-label")) || !element.matches(this.labelableSelector) || !this.hasOnlyIcons(element)) {
            return
        }
        element.setAttribute("aria-label", title)
        element.dataset.tooltipLabel = "true"
    }

    private hasOnlyIcons(element: HTMLElement): boolean {
        const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT)
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (node.textContent?.trim() && !node.parentElement?.closest(this.iconSelector)) {
                return false
            }
        }
        return true
    }
}
