import {Feature} from "@/Application/Feature"

const SELECTION_DELAY = 200

export class SourceTreeKeyboardFeature extends Feature {
    private tree: HTMLElement | null = null
    private selectionTimer: number | undefined
    private readonly onKeyDown = (event: KeyboardEvent): void => {
        const row = (event.target as Element).closest<HTMLElement>(".source-row[data-href]")
        if (!row || event.altKey || event.ctrlKey || event.metaKey) {
            return
        }
        const rows = this.visibleRows()
        const index = rows.indexOf(row)
        switch (event.key) {
            case "ArrowDown":
                this.move(rows[index + 1])
                break
            case "ArrowUp":
                this.move(rows[index - 1])
                break
            case "Home":
                this.move(rows[0])
                break
            case "End":
                this.move(rows[rows.length - 1])
                break
            case "ArrowRight":
                if (this.isCollapsed(row)) {
                    this.toggle(row)
                } else if (this.isExpanded(row)) {
                    this.move(rows[index + 1])
                }
                break
            case "ArrowLeft":
                if (this.isExpanded(row)) {
                    this.toggle(row)
                } else {
                    this.move(this.parentRow(rows, index))
                }
                break
            case "Enter":
            case " ":
                window.clearTimeout(this.selectionTimer)
                this.select(row)
                break
            default:
                return
        }
        event.preventDefault()
    }

    private readonly onCollapseChange = (): void => {
        this.refresh()
    }

    public override start(): void {
        document.addEventListener("shown.bs.collapse", this.onCollapseChange)
        document.addEventListener("hidden.bs.collapse", this.onCollapseChange)
        super.start()
    }

    public override refresh(): void {
        const tree = document.getElementById("source")
        if (!tree) {
            return
        }
        if (tree !== this.tree) {
            this.tree?.removeEventListener("keydown", this.onKeyDown)
            tree.addEventListener("keydown", this.onKeyDown)
            this.tree = tree
        }
        tree.setAttribute("role", "tree")
        tree.setAttribute("aria-label", "Navigator")
        const rows = [...tree.querySelectorAll<HTMLElement>(".source-row[data-href]")]
        rows.forEach((row) => {
            row.setAttribute("role", "treeitem")
            row.setAttribute("aria-level", String(Number(row.style.getPropertyValue("--level") || 0) + 1))
            row.setAttribute("aria-selected", String(row.classList.contains("active")))
            const toggle = row.querySelector<HTMLElement>(".tree-toggle")
            if (toggle) {
                row.setAttribute("aria-expanded", toggle.getAttribute("aria-expanded") ?? "false")
                toggle.tabIndex = -1
            }
            row.tabIndex = -1
        })
        const current = rows.find((row) => row === document.activeElement) ?? rows.find((row) => row.classList.contains("active")) ?? rows.find((row) => row.offsetParent !== null)
        if (current) {
            current.tabIndex = 0
        }
    }

    private visibleRows(): HTMLElement[] {
        return [...(this.tree?.querySelectorAll<HTMLElement>(".source-row[data-href]") ?? [])].filter((row) => row.offsetParent !== null)
    }

    private move(row: HTMLElement | undefined): void {
        if (!row) {
            return
        }
        this.tree?.querySelectorAll<HTMLElement>(".source-row[tabindex='0']").forEach((other) => {
            other.tabIndex = -1
        })
        row.tabIndex = 0
        row.focus()
        window.clearTimeout(this.selectionTimer)
        this.selectionTimer = window.setTimeout(() => this.select(row), SELECTION_DELAY)
    }

    private select(row: HTMLElement): void {
        if (row.classList.contains("active")) {
            return
        }
        row.click()
    }

    private toggle(row: HTMLElement): void {
        const toggle = row.querySelector<HTMLElement>(".tree-toggle")
        if (!toggle) {
            return
        }
        toggle.click()
        row.setAttribute("aria-expanded", toggle.getAttribute("aria-expanded") ?? "false")
    }

    private isExpanded(row: HTMLElement): boolean {
        return row.querySelector(".tree-toggle")?.getAttribute("aria-expanded") === "true"
    }

    private isCollapsed(row: HTMLElement): boolean {
        return row.querySelector(".tree-toggle")?.getAttribute("aria-expanded") === "false"
    }

    private parentRow(rows: HTMLElement[], index: number): HTMLElement | undefined {
        const level = Number(rows[index]?.getAttribute("aria-level") ?? 1)
        return rows.slice(0, index).reverse().find((row) => Number(row.getAttribute("aria-level")) < level)
    }
}
