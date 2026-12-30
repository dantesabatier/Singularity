import {ApplicationContext} from "@/Application/ApplicationContext"

// The history of the Assistant: a view that takes the place of the conversation while it is open.
export class EditorConversationListController {
    private isVisible = false
    private query = ""
    private currentSearchField: HTMLInputElement | null = null
    private readonly onSearchInput = (): void => {
        this.query = this.currentSearchField?.value ?? ""
        this.filter()
    }

    public constructor(private readonly context: ApplicationContext) {
    }

    public initialize(): void {
        const field = document.getElementById("assistant-conversations-search")
        if (field instanceof HTMLInputElement && field !== this.currentSearchField) {
            this.currentSearchField?.removeEventListener("input", this.onSearchInput)
            field.addEventListener("input", this.onSearchInput)
            field.value = this.query
            this.currentSearchField = field
        }
        this.render()
        this.filter()
    }

    public show(): void {
        this.isVisible = true
        this.query = ""
        if (this.currentSearchField) {
            this.currentSearchField.value = ""
        }
        this.render()
        this.filter()
        this.currentSearchField?.focus()
        document.querySelector(".ai-conversation.is-selected")?.scrollIntoView({block: "nearest"})
    }

    public hide(): void {
        this.isVisible = false
        this.render()
    }

    // The title is edited where it stands: Enter or leaving the field saves it, Esc leaves it as it was.
    public beginRenaming(conversationID: string): void {
        const row = [...document.querySelectorAll<HTMLElement>(".ai-conversation")].find(element => element.dataset.conversationId === conversationID)
        const button = row?.querySelector<HTMLElement>(".ai-conversation__select")
        const title = button?.querySelector(".ai-conversation__title")?.textContent?.trim() ?? ""
        if (!button) {
            return
        }
        const field = document.createElement("input")
        field.type = "text"
        field.className = "form-control form-control-sm ai-conversation__field"
        field.value = title
        field.setAttribute("aria-label", "Conversation title")
        let isFinished = false
        const finish = (isSaving: boolean): void => {
            if (isFinished) {
                return
            }
            isFinished = true
            const newTitle = field.value.trim()
            field.replaceWith(button)
            if (isSaving && newTitle && newTitle !== title) {
                void this.rename(conversationID, newTitle)
            }
        }
        field.addEventListener("blur", () => finish(true))
        field.addEventListener("keydown", (event) => {
            if (event.key === "Enter" || event.key === "Escape") {
                event.preventDefault()
                finish(event.key === "Enter")
                button.focus()
            }
        })
        button.replaceWith(field)
        field.focus()
        field.select()
    }

    private async rename(conversationID: string, title: string): Promise<void> {
        try {
            const response = await this.context.httpClient.patch("/Conversation", {objectID: conversationID, title})
            if (!response.ok) {
                throw await this.context.httpClient.errorDescription(response)
            }
        } catch (error) {
            await this.context.desktopBridge.showErrorBox(error)
            return
        }
        await this.context.viewNavigator.navigatePartial(new URL(window.location.href), {zones: ["ai-assistant-pane"]})
    }

    private render(): void {
        const list = document.getElementById("assistant-conversations")
        const conversation = document.getElementById("assistant-conversation")
        if (list && conversation) {
            list.hidden = !this.isVisible
            conversation.hidden = this.isVisible
        }
    }

    private filter(): void {
        const query = this.normalize(this.query.trim())
        let hasMatches = false
        document.querySelectorAll<HTMLElement>(".ai-conversations__group").forEach(group => {
            let isGroupVisible = false
            group.querySelectorAll<HTMLElement>(".ai-conversation").forEach(row => {
                row.hidden = !this.normalize(row.querySelector(".ai-conversation__title")?.textContent ?? "").includes(query)
                isGroupVisible ||= !row.hidden
            })
            group.hidden = !isGroupVisible
            hasMatches ||= isGroupVisible
        })
        const unmatched = document.getElementById("assistant-conversations-unmatched")
        if (unmatched) {
            unmatched.hidden = hasMatches
        }
    }

    // A search without accents finds the titles that have them.
    private normalize(text: string): string {
        return text.normalize("NFD").replace(/\p{Diacritic}/gu, "").toLowerCase()
    }
}
