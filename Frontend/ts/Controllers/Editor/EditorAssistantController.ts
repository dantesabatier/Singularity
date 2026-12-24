import {ApplicationContext} from "@/Application/ApplicationContext"
import { marked } from "marked"
import hljs from "highlight.js/lib/core"
import php from "highlight.js/lib/languages/php"
import typescript from "highlight.js/lib/languages/typescript"
import javascript from "highlight.js/lib/languages/javascript"
import json from "highlight.js/lib/languages/json"
import bash from "highlight.js/lib/languages/bash"
import xml from "highlight.js/lib/languages/xml"
import css from "highlight.js/lib/languages/css"
import sql from "highlight.js/lib/languages/sql"
import DOMPurify from "dompurify"
import {AssistantAppResource, AssistantAppToolCall, EditorAssistantAppFrame} from "@/Controllers/Editor/EditorAssistantAppFrame"
import {AudioRecorder} from "@/Services/AudioRecorder"

let languagesRegistered = false

function registerHighlightLanguages(): void {
    if (languagesRegistered) {
        return
    }
    languagesRegistered = true
    hljs.registerLanguage("php", php)
    hljs.registerLanguage("typescript", typescript)
    hljs.registerLanguage("javascript", javascript)
    hljs.registerLanguage("json", json)
    hljs.registerLanguage("bash", bash)
    hljs.registerLanguage("xml", xml)
    hljs.registerLanguage("css", css)
    hljs.registerLanguage("sql", sql)
    hljs.registerAliases(["ts"], {languageName: "typescript"})
    hljs.registerAliases(["js"], {languageName: "javascript"})
    hljs.registerAliases(["html"], {languageName: "xml"})
    hljs.registerAliases(["sh", "shell", "zsh"], {languageName: "bash"})
}

type AssistantToolCall = {id: string; name: string; input: unknown; result?: string | null; structuredContent?: Record<string, unknown> | null; isError?: boolean; status?: number}

type RunStatus = {
    stopReason: string
    isComplete: boolean
    isRetryable: boolean | null
}

// What stopped a run midway, as the conversation stores it until a run completes.
type Interruption = {
    stopReason: string
    message: string
}

type AssistantMessage = {
    objectID?: string | null
    role: "user" | "assistant" | "tool"
    content: string | null
    toolCalls?: AssistantToolCall[] | null
    // What the run that ended in this message used; zero on every other message.
    inputTokens?: number
    outputTokens?: number
    cacheCreationInputTokens?: number
    cacheReadInputTokens?: number
    toolCallId?: string | null
    images?: Array<{ name: string; mimeType: string; data: string }>
    thumbnailURLs?: string[]
}

type DictationState = "idle" | "starting" | "recording" | "transcribing" | "failed"

const DEFAULT_PROVIDER = "anthropic"
const DEFAULT_MODEL = "claude-opus-5-6"
const MAXIMUM_DICTATION_SECONDS = 300

export class EditorAssistantController {
    private currentConversationID: string | null = null
    private currentConversationTitle: string | null = null
    private currentProjectID: string | null = null
    private selectedProvider: string = DEFAULT_PROVIDER
    private selectedModel: string = DEFAULT_MODEL
    private pendingAttachments: File[] = []
    private readonly runStatuses = new Map<string, RunStatus>()
    private readonly interruptions = new Map<string, Interruption>()
    private isSending = false
    // Set only while a request is waiting for its answer, which is when there is something to cancel.
    private pendingRequest: AbortController | null = null
    private apps: Promise<Record<string, AssistantAppResource>> | null = null
    private readonly recorder = new AudioRecorder()
    private dictationState: DictationState = "idle"
    private dictationStartedAt = 0
    private dictationTimer: number | null = null
    private dictationContext: Record<string, unknown> = {}
    private dictationRecording: Blob | null = null
    private transcription: AbortController | null = null
    private currentMicBtn: HTMLButtonElement | null = null
    private readonly onMicClick = (): void => {
        switch (this.dictationState) {
            case "idle":
                void this.startDictation()
                return
            case "recording":
                void this.finishDictation()
                return
            case "transcribing":
                this.cancelDictation()
                return
            case "failed":
                void this.transcribeDictation()
                return
        }
    }
    // Listens on the document while a dictation is under way, so Esc works wherever the focus is, except where it already means something else: a dialog, an open menu or another field.
    private readonly onDictationKeydown = (event: KeyboardEvent): void => {
        if (event.key !== "Escape" || event.defaultPrevented || document.querySelector(".modal.show, .dropdown-menu.show")) {
            return
        }
        const target = event.target
        if (target instanceof HTMLElement && target !== this.currentInput && (target.isContentEditable || target.matches("input, textarea, select"))) {
            return
        }
        event.preventDefault()
        this.cancelDictation()
    }

    private readonly onSendClick = (): void => {
        if (this.pendingRequest) {
            this.pendingRequest.abort()
            return
        }
        void this.sendMessage()
    }
    private readonly onInputKeydown = (event: KeyboardEvent): void => {
        if (event.key === "Enter" && (event.metaKey || event.ctrlKey)) {
            void this.sendMessage()
        }
    }
    private readonly onInputChange = (): void => {
        this.updateSendButton()
    }

    private currentSendBtn: HTMLButtonElement | null = null
    private currentInput: HTMLTextAreaElement | null = null
    private currentModelMenu: Element | null = null
    private currentProviderMenu: Element | null = null
    private currentFileInput: HTMLInputElement | null = null
    private currentAttachBtn: Element | null = null
    private currentMessages: Element | null = null
    private readonly onPopState = (): void => { this.updateContextIndicator() }

    private readonly onFileInputChange = (): void => {
        if (this.currentFileInput) {
            this.onFilesSelected(this.currentFileInput)
        }
    }
    private readonly onAttachClick = (): void => { this.currentFileInput?.click() }
    private readonly onMessagesClick = (e: Event): void => {
        const btn = (e.target as Element).closest<HTMLElement>("[data-msg-action]")
        if (btn) {
            void this.handleMessageAction(btn)
            return
        }
        const toolHeader = (e.target as Element).closest<HTMLElement>("[data-action='toggle-tools']")
        if (toolHeader) {
            this.toggleToolGroup(toolHeader)
            return
        }
        if ((e.target as Element).closest("[data-action='retry-run']")) {
            void this.retryRun()
            return
        }
        const answer = (e.target as Element).closest<HTMLElement>("[data-action='answer-approval']")
        if (answer) {
            void this.answerApproval(answer)
            return
        }
        const suggestion = (e.target as Element).closest<HTMLElement>("[data-assistant-suggestion]")
        if (suggestion) {
            this.applySuggestion(suggestion.dataset.assistantSuggestion ?? "")
        }
    }

    private applySuggestion(text: string): void {
        const input = this.currentInput
        if (!input || !text) {
            return
        }
        input.value = text
        input.dispatchEvent(new Event("input", {bubbles: true}))
        input.focus()
        input.setSelectionRange(text.length, text.length)
    }

    private readonly onModelMenuClick = (e: Event): void => {
        const btn = (e.target as Element).closest<HTMLElement>("[data-model]")
        if (!btn?.dataset.model) {
            return
        }
        // The model menu is already filtered to the active provider, so this only changes the model; the model stays free and can be switched even with messages.
        this.applyModel(btn.dataset.model, true)
    }

    private readonly onProviderMenuClick = (e: Event): void => {
        const btn = (e.target as Element).closest<HTMLElement>("[data-provider]")
        if (!btn?.dataset.provider) {
            return
        }
        this.applyProvider(btn.dataset.provider, true)
    }

    public constructor(private readonly context: ApplicationContext) {
    }

    public initialize(): void {
        if (!document.getElementById("ai-assistant-panel")) {
            this.discardDictation()
            return
        }
        this.bindElements()
        this.loadSelectionsFromDOM()
        this.bindModelPicker()
        this.renderServerMessages()
        void this.mountApps()
        this.renderRunStatus()
        this.updateContextIndicator()
        window.removeEventListener("popstate", this.onPopState)
        window.addEventListener("popstate", this.onPopState)
    }

    private bindElements(): void {
        const sendBtn = document.getElementById("assistant-send-btn")
        const input = document.getElementById("assistant-input")
        const panel = document.getElementById("ai-assistant-panel")
        const projectObjectID = panel instanceof HTMLElement ? (panel.dataset.projectObjectId ?? "") : ""
        this.currentProjectID = projectObjectID || null
        const messagesContainer = document.getElementById("assistant-messages")
        this.currentConversationID = messagesContainer instanceof HTMLElement ? (messagesContainer.dataset.conversationId ?? null) : null
        this.currentConversationTitle = messagesContainer instanceof HTMLElement ? (messagesContainer.dataset.conversationTitle ?? null) : null
        this.restoreInterruption(messagesContainer)

        if (sendBtn instanceof HTMLButtonElement && sendBtn !== this.currentSendBtn) {
            this.currentSendBtn?.removeEventListener("click", this.onSendClick)
            sendBtn.addEventListener("click", this.onSendClick)
            this.currentSendBtn = sendBtn
        }
        if (input instanceof HTMLTextAreaElement && input !== this.currentInput) {
            this.currentInput?.removeEventListener("keydown", this.onInputKeydown)
            this.currentInput?.removeEventListener("input", this.onInputChange)
            input.addEventListener("keydown", this.onInputKeydown)
            input.addEventListener("input", this.onInputChange)
            this.currentInput = input
        }

        const fileInput = document.getElementById("assistant-file-input")
        if (fileInput instanceof HTMLInputElement && fileInput !== this.currentFileInput) {
            this.currentFileInput?.removeEventListener("change", this.onFileInputChange)
            fileInput.addEventListener("change", this.onFileInputChange)
            this.currentFileInput = fileInput
        }
        const attachBtn = document.getElementById("assistant-attach-btn")
        if (attachBtn && attachBtn !== this.currentAttachBtn) {
            this.currentAttachBtn?.removeEventListener("click", this.onAttachClick)
            attachBtn.addEventListener("click", this.onAttachClick)
            this.currentAttachBtn = attachBtn
        }

        const micBtn = document.getElementById("assistant-mic-btn")
        if (micBtn instanceof HTMLButtonElement && micBtn !== this.currentMicBtn) {
            this.currentMicBtn?.removeEventListener("click", this.onMicClick)
            micBtn.addEventListener("click", this.onMicClick)
            micBtn.hidden = !AudioRecorder.isSupported
            this.currentMicBtn = micBtn
        }
        this.renderDictationState()

        const messages = document.getElementById("assistant-messages")
        if (messages && messages !== this.currentMessages) {
            this.currentMessages?.removeEventListener("click", this.onMessagesClick)
            messages.addEventListener("click", this.onMessagesClick)
            this.currentMessages = messages
        }

        this.updateSendButton()
    }

    private loadSelectionsFromDOM(): void {
        const panel = document.getElementById("ai-assistant-panel")
        if (!(panel instanceof HTMLElement)) {
            return
        }
        const provider = panel.dataset.aiProvider ?? DEFAULT_PROVIDER
        const model = panel.dataset.aiModel ?? DEFAULT_MODEL
        // The provider may come from the conversation and the model from preferences, so the saved model does not always belong to it: applying it first lets applyProvider fall back to the first valid model instead of overwriting it.
        this.selectedModel = model
        this.applyProvider(provider, false)
        if (this.selectedModel === model) {
            this.applyModel(model, false)
        }
        if (panel.dataset.conversationLocked === "true") {
            this.lockProviderPicker()
        }
    }

    private bindModelPicker(): void {
        const menu = document.querySelector(".ai-model-dropdown")
        if (menu && menu !== this.currentModelMenu) {
            this.currentModelMenu?.removeEventListener("click", this.onModelMenuClick)
            menu.addEventListener("click", this.onModelMenuClick)
            this.currentModelMenu = menu
        }
        const providerMenu = document.querySelector(".ai-provider-dropdown")
        if (providerMenu && providerMenu !== this.currentProviderMenu) {
            this.currentProviderMenu?.removeEventListener("click", this.onProviderMenuClick)
            providerMenu.addEventListener("click", this.onProviderMenuClick)
            this.currentProviderMenu = providerMenu
        }
    }

    private applyProvider(provider: string, persist: boolean): void {
        this.selectedProvider = provider

        const providerBtn = document.querySelector<HTMLElement>(`.ai-provider-item[data-provider="${provider}"]`)
        const label = providerBtn?.dataset.label ?? provider
        const icon = document.getElementById("assistant-provider-icon")
        if (icon) {
            icon.textContent = label.charAt(0)
        }
        const pickerBtn = document.getElementById("assistant-provider-picker-btn")
        if (pickerBtn) {
            pickerBtn.dataset.bsTitle = label
        }

        // The model menu must only offer this provider's models.
        let firstModelOfProvider: string | null = null
        let currentStillValid = false
        document.querySelectorAll<HTMLElement>("#assistant-model-dropdown .ai-model-option").forEach((option) => {
            const matches = option.dataset.provider === provider
            option.hidden = !matches
            if (matches) {
                const model = option.querySelector<HTMLElement>("[data-model]")?.dataset.model ?? null
                firstModelOfProvider ??= model
                if (model === this.selectedModel) {
                    currentStillValid = true
                }
            }
        })
        // If the active model does not belong to the new provider, fall back to its first one.
        if (!currentStillValid && firstModelOfProvider) {
            this.applyModel(firstModelOfProvider, persist)
        }

        if (persist) {
            void this.context.actionDispatcher.dispatch("Synchronize", {
                editorAIProvider: provider,
            })
        }
    }

    private applyModel(model: string, persist: boolean): void {
        this.selectedModel = model
        const modelBtn = document.querySelector<HTMLElement>(`.ai-model-item[data-model="${model}"]`)
        const label = modelBtn?.dataset.label ?? model

        const nameEl = document.getElementById("assistant-model-name")
        if (nameEl) {
            nameEl.textContent = label
        }
        document.querySelectorAll<HTMLElement>("#assistant-model-dropdown .ai-model-item").forEach((item) => {
            item.querySelector(".ai-model-item-dot")?.classList.toggle("ai-model-item-dot-selected", item.dataset.model === model)
        })
        document.getElementById("assistant-model-indicator")?.classList.add("ai-model-indicator-selected")
        if (persist) {
            void this.context.actionDispatcher.dispatch("Synchronize", {
                editorAIModel: model,
            })
        }
    }

    private async sendMessage(): Promise<void> {
        if (this.isSending) {
            return
        }
        const input = document.getElementById("assistant-input")
        if (!(input instanceof HTMLTextAreaElement)) {
            return
        }
        const content = input.value.trim()
        if (!content) {
            return
        }
        this.isSending = true
        input.value = ""
        if (this.currentConversationID) this.runStatuses.delete(this.currentConversationID)
        document.getElementById("assistant-run-status")?.remove()
        this.setStatus("thinking")

        const thumbnailURLs = this.pendingAttachments.map(f => URL.createObjectURL(f))
        const attachments = this.pendingAttachments
        const images = await Promise.all(attachments.map(f => this.fileToBase64(f)))
        this.pendingAttachments = []
        this.clearAttachmentChips()

        const sentMessage = this.appendMessageBubble({role: "user", content, images: images.length > 0 ? images : undefined, thumbnailURLs: thumbnailURLs.length > 0 ? thumbnailURLs : undefined})

        const isNewConversation = !this.currentConversationID
        // Writing another message rejects the writes that were waiting, so the conversation has to be drawn again without them.
        const hasApprovals = document.querySelector(".ai-approval") !== null
        this.setApprovalsDisabled(true)

        const body: Record<string, unknown> = {
            project: this.currentProjectID,
            conversation: {objectID: this.currentConversationID, title: this.storedConversationTitle},
            content,
            provider: this.selectedProvider,
            model: this.selectedModel,
            ...this.selection(),
        }
        if (images.length > 0) {
            body.images = images
        }

        try {
            let data: {objectID: string; title: string; messages: AssistantMessage[]; interruption: Interruption | null; run: RunStatus}
            try {
                const response = await this.requestRun("/assistant", body)
                if (!response.ok) {
                    this.appendErrorBubble(await this.extractErrorMessage(response))
                    this.setStatus("error")
                    return
                }
                data = await response.json()
            } catch (error) {
                sentMessage?.remove()
                this.restoreMessage(content, attachments)
                this.renderMissingAnswer(error)
                return
            }
            this.runStatuses.set(String(data.objectID), data.run)
            this.storeInterruption(String(data.objectID), data.interruption)
            if (!this.currentConversationID) {
                this.currentConversationID = String(data.objectID)
            }
            this.currentConversationTitle = data.title
            const titleEl = document.querySelector(".ai-assistant-title")
            if (titleEl) {
                titleEl.textContent = data.title
            }
            let modelWasChanged = hasApprovals
            const sentMessageIndex = data.messages.map(message => message.role).lastIndexOf("user")
            for (const msg of this.groupToolCallRounds(data.messages.slice(sentMessageIndex + 1))) {
                this.appendMessageBubble(msg)
                if (msg.toolCalls && msg.toolCalls.length > 0) {
                    modelWasChanged = true
                }
            }
            this.setStatus("idle")
            this.lockProviderPicker()

            if (modelWasChanged) {
                await this.context.viewNavigator.push(window.location.href)
            } else if (isNewConversation) {
                await this.reloadSelectedConversation()
            }
            this.renderRunStatus()
        } finally {
            this.isSending = false
            this.setApprovalsDisabled(false)
            this.updateSendButton()
        }
    }

    // The title the conversation travels with: a placeholder ("New conversation N") travels empty, because the server asks the model for a title for a conversation that arrives without one.
    private get storedConversationTitle(): string {
        const title = this.currentConversationTitle ?? ""
        return title.startsWith("New conversation") ? "" : title
    }

    // Runs the last request again over the stored history without adding another copy of the message: the server continues where the run stopped.
    private async retryRun(): Promise<void> {
        await this.continueRun("/assistant/retry")
    }

    // The server runs an accepted write with the arguments it stored and shows the model the answer, so only which call and what was decided travel.
    private async answerApproval(button: HTMLElement): Promise<void> {
        const toolCall = button.closest<HTMLElement>(".ai-approval")?.dataset.toolCallId
        if (toolCall) {
            await this.continueRun("/assistant/approval", {toolCall, isApproved: button.dataset.approved === "true"})
        }
    }

    private async continueRun(url: string, answer: Record<string, unknown> = {}): Promise<void> {
        if (this.isSending || !this.currentConversationID) {
            return
        }
        this.isSending = true
        this.runStatuses.delete(this.currentConversationID)
        document.getElementById("assistant-run-status")?.remove()
        this.setApprovalsDisabled(true)
        this.setStatus("thinking")
        try {
            let data: {objectID: string; interruption: Interruption | null; run?: RunStatus}
            try {
                const response = await this.requestRun(url, {
                    ...answer,
                    project: this.currentProjectID,
                    conversation: {objectID: this.currentConversationID, title: this.storedConversationTitle},
                    provider: this.selectedProvider,
                    model: this.selectedModel,
                    ...this.selection(),
                })
                if (!response.ok) {
                    this.appendErrorBubble(await this.extractErrorMessage(response))
                    this.setStatus("error")
                    return
                }
                data = await response.json()
            } catch (error) {
                this.renderMissingAnswer(error)
                return
            }
            // Without a run, other writes of the same round are still waiting for their answer.
            if (data.run) {
                this.runStatuses.set(String(data.objectID), data.run)
            }
            this.storeInterruption(String(data.objectID), data.interruption)
            // The continued run may have added tool rounds after messages already on screen, so the conversation is rendered again from the server rather than appended to.
            await this.context.viewNavigator.push(window.location.href)
            this.renderRunStatus()
        } finally {
            this.isSending = false
            this.setApprovalsDisabled(false)
            this.updateSendButton()
        }
    }

    // One whose effect the server could not work out arrives without the option to accept it, and stays that way.
    private setApprovalsDisabled(isDisabled: boolean): void {
        document.querySelectorAll<HTMLElement>(".ai-approval").forEach(approval => approval.toggleAttribute("inert", isDisabled))
    }

    private async requestRun(url: string, body: Record<string, unknown>): Promise<Response> {
        const request = new AbortController()
        this.pendingRequest = request
        this.updateSendButton()
        try {
            return await this.context.httpClient.request(url, {body, signal: request.signal})
        } finally {
            this.pendingRequest = null
            this.updateSendButton()
        }
    }

    // The field stays open during the wait, so what was written or attached meanwhile is kept after the message that comes back.
    private restoreMessage(content: string, attachments: File[]): void {
        this.pendingAttachments = [...attachments, ...this.pendingAttachments]
        this.renderAttachmentChips()
        const input = this.currentInput
        if (input) {
            input.value = [content, input.value].filter(text => text.trim().length > 0).join("\n")
            input.focus()
        }
    }

    // No retry is offered: the server may still be running the request, and a second run would work on the model at the same time.
    private renderMissingAnswer(error: unknown): void {
        const isCancelled = error instanceof DOMException && error.name === "AbortError"
        const reason = isCancelled ? "You stopped waiting for this answer." : `The answer did not arrive (${error instanceof Error ? error.message : String(error)}).`
        this.setStatus(isCancelled ? "stopped" : "error")
        this.appendNotice(`${reason} The Assistant may still finish it on the server, including changes to the model: open the conversation again to check.`, isCancelled ? "alert-info" : "alert-danger")
    }

    private selection(): Record<string, string> {
        const selectionKeys = ["entity", "property", "index", "element", "constraint", "fetchRequest", "configuration", "composite", "accessControl", "role"]
        const urlParams = new URLSearchParams(window.location.search)
        const selection: Record<string, string> = {}
        for (const key of selectionKeys) {
            const val = urlParams.get(key)
            if (val) {
                selection[key] = val
            }
        }
        return selection
    }

    private async handleMessageAction(btn: HTMLElement): Promise<void> {
        const action = btn.dataset.msgAction
        const msgWrapper = btn.closest<HTMLElement>(".ai-msg")
        if (!msgWrapper) {
            return
        }
        const messageID = msgWrapper.dataset.messageId ?? null

        if (action === "copy") {
            const bubble = msgWrapper.querySelector(".ai-bubble")
            await navigator.clipboard.writeText(this.bubbleText(bubble))
            const icon = btn.querySelector("span.material-symbols-outlined")
            if (icon) {
                icon.textContent = "check"
                window.setTimeout(() => { icon.textContent = "content_paste" }, 1000)
            }
        } else if (action === "edit") {
            this.enterEditMode(msgWrapper, messageID)
        }
    }

    // The server's template indents the text inside the bubble, and that indentation is not part of the message.
    private bubbleText(bubble: Element | null): string {
        return bubble?.textContent?.trim() ?? ""
    }

    private enterEditMode(wrapper: HTMLElement, messageID: string | null): void {
        const bubble = wrapper.querySelector<HTMLElement>(".ai-bubble")
        if (!bubble) {
            return
        }
        const originalHTML = bubble.innerHTML
        const originalText = this.bubbleText(bubble)

        const editContainer = document.createElement("div")
        editContainer.className = "ai-bubble-edit"

        const textarea = document.createElement("textarea")
        textarea.value = originalText
        textarea.rows = 1

        const autoGrow = (): void => {
            textarea.style.height = "auto"
            textarea.style.height = `${textarea.scrollHeight}px`
        }

        const cancel = (): void => {
            bubble.innerHTML = originalHTML
            editContainer.replaceWith(bubble)
        }

        const actions = document.createElement("div")
        actions.className = "ai-edit-actions"

        const hint = document.createElement("span")
        hint.className = "ai-edit-hint"
        hint.textContent = "Esc to cancel · ⌘↵ to save"

        const cancelBtn = document.createElement("button")
        cancelBtn.type = "button"
        cancelBtn.className = "ai-edit-cancel-btn"
        cancelBtn.textContent = "Cancel"
        cancelBtn.addEventListener("click", cancel)

        const saveBtn = document.createElement("button")
        saveBtn.type = "button"
        saveBtn.className = "ai-edit-save-btn"
        saveBtn.textContent = "Save"

        const save = async (): Promise<void> => {
            if (!messageID) {
                return
            }
            const newContent = textarea.value.trim()
            if (!newContent) {
                return
            }
            saveBtn.disabled = true
            const response = await this.context.httpClient.patch("/Message", { objectID: messageID, content: newContent })
            if (!response.ok) {
                saveBtn.disabled = false
                this.appendErrorBubble(await this.extractErrorMessage(response))
                return
            }
            bubble.textContent = newContent
            editContainer.replaceWith(bubble)
        }

        saveBtn.addEventListener("click", () => { void save() })

        textarea.addEventListener("input", autoGrow)
        textarea.addEventListener("keydown", (e: KeyboardEvent) => {
            if (e.key === "Escape") {
                e.preventDefault()
                cancel()
            } else if (e.key === "Enter" && (e.metaKey || e.ctrlKey)) {
                e.preventDefault()
                void save()
            }
        })

        actions.appendChild(hint)
        actions.appendChild(cancelBtn)
        actions.appendChild(saveBtn)
        editContainer.appendChild(textarea)
        editContainer.appendChild(actions)

        bubble.replaceWith(editContainer)
        textarea.focus()
        textarea.selectionStart = textarea.value.length
        autoGrow()
    }

    private buildActionBar(role: "user" | "assistant"): HTMLElement {
        const bar = document.createElement("div")
        bar.className = "ai-msg-actions"

        const copyBtn = document.createElement("button")
        copyBtn.className = "ai-msg-action-btn"
        copyBtn.dataset.msgAction = "copy"
        copyBtn.dataset.bsTooltip = "true"
        copyBtn.dataset.bsTitle = "Copy"
        copyBtn.innerHTML = `<span class="material-symbols-outlined">content_paste</span>`
        bar.appendChild(copyBtn)

        if (role === "user") {
            const editBtn = document.createElement("button")
            editBtn.className = "ai-msg-action-btn"
            editBtn.dataset.msgAction = "edit"
            editBtn.dataset.bsTooltip = "true"
            editBtn.dataset.bsTitle = "Edit"
            editBtn.innerHTML = `<span class="material-symbols-outlined">edit</span>`
            bar.appendChild(editBtn)
        }

        return bar
    }

    private onFilesSelected(input: HTMLInputElement): void {
        const files = Array.from(input.files ?? [])
        for (const file of files) {
            if (!this.pendingAttachments.some(f => f.name === file.name && f.size === file.size)) {
                this.pendingAttachments.push(file)
            }
        }
        input.value = ""
        this.renderAttachmentChips()
        this.updateSendButton()
    }

    private renderAttachmentChips(): void {
        const container = document.getElementById("assistant-attachments")
        if (!container) {
            return
        }
        container.innerHTML = ""
        for (const [index, file] of this.pendingAttachments.entries()) {
            const chip = document.createElement("div")
            chip.className = "ai-attachment-chip"

            const thumb = document.createElement("img")
            thumb.src = URL.createObjectURL(file)
            thumb.alt = file.name
            chip.appendChild(thumb)

            const name = document.createElement("span")
            name.className = "ai-attachment-name"
            name.textContent = file.name
            chip.appendChild(name)

            const removeBtn = document.createElement("button")
            removeBtn.type = "button"
            removeBtn.textContent = "×"
            removeBtn.addEventListener("click", () => {
                this.pendingAttachments.splice(index, 1)
                this.renderAttachmentChips()
                this.updateSendButton()
            })
            chip.appendChild(removeBtn)

            container.appendChild(chip)
        }
    }

    private clearAttachmentChips(): void {
        const container = document.getElementById("assistant-attachments")
        if (container) {
            container.innerHTML = ""
        }
    }

    private async fileToBase64(file: File): Promise<{ name: string; mimeType: string; data: string }> {
        return { name: file.name, mimeType: file.type, data: await this.blobToBase64(file) }
    }

    private blobToBase64(blob: Blob): Promise<string> {
        return new Promise((resolve, reject) => {
            const reader = new FileReader()
            reader.onload = () => {
                const dataUrl = reader.result as string
                resolve(dataUrl.split(",")[1] ?? "")
            }
            reader.onerror = reject
            reader.readAsDataURL(blob)
        })
    }

    private async startDictation(): Promise<void> {
        this.dictationContext = {project: this.currentProjectID, ...this.selection()}
        this.setDictationState("starting")
        try {
            if (!await this.recorder.start(() => { void this.finishDictation() })) {
                return
            }
        } catch (error) {
            this.setDictationState("idle")
            await this.context.desktopBridge.showErrorBox(error)
            return
        }
        this.dictationStartedAt = Date.now()
        this.dictationTimer = window.setInterval(() => {
            if (this.elapsedDictationSeconds() >= MAXIMUM_DICTATION_SECONDS) {
                void this.finishDictation()
            } else {
                this.renderDictationState()
            }
        }, 1000)
        this.setDictationState("recording")
        this.currentInput?.focus()
    }

    private async finishDictation(): Promise<void> {
        if (this.dictationState !== "recording") {
            return
        }
        this.stopDictationTimer()
        this.setDictationState("transcribing")
        const recording = await this.recorder.stop()
        if (!this.isTranscribing) {
            return
        }
        this.dictationRecording = recording
        await this.transcribeDictation()
    }

    // The recording is kept until its transcript arrives, so a failed or cancelled transcription can be tried again without dictating it again.
    private async transcribeDictation(): Promise<void> {
        const recording = this.dictationRecording
        if (!recording) {
            this.setDictationState("idle")
            return
        }
        const transcription = new AbortController()
        this.transcription = transcription
        this.setDictationState("transcribing")
        try {
            const text = await this.requestTranscript(recording, transcription.signal)
            if (this.transcription === transcription) {
                this.discardDictation()
                this.insertDictatedText(text)
            }
        } catch (error) {
            if (this.transcription !== transcription) {
                return
            }
            this.transcription = null
            this.setDictationState("failed")
            if (!transcription.signal.aborted) {
                await this.context.desktopBridge.showErrorBox(error)
            }
        }
    }

    private async requestTranscript(recording: Blob, signal: AbortSignal): Promise<string> {
        const response = await this.context.httpClient.request("/assistant/transcribe", {
            body: {
                ...this.dictationContext,
                audio: await this.blobToBase64(recording),
                mimeType: recording.type,
            },
            signal,
        })
        if (!response.ok) {
            throw await this.context.httpClient.errorDescription(response)
        }
        const data = await response.json() as {text?: string | null}
        return data.text ?? ""
    }

    private cancelDictation(): void {
        if (this.dictationState === "transcribing") {
            this.transcription?.abort()
        } else {
            this.discardDictation()
        }
    }

    private discardDictation(): void {
        this.stopDictationTimer()
        this.recorder.cancel()
        const transcription = this.transcription
        this.transcription = null
        transcription?.abort()
        this.dictationRecording = null
        this.setDictationState("idle")
    }

    private insertDictatedText(text: string): void {
        const input = this.currentInput
        if (!input || text.length === 0) {
            return
        }
        const precedingText = input.value.slice(0, input.selectionStart)
        const separator = precedingText.length > 0 && !/\s$/.test(precedingText) ? " " : ""
        input.setRangeText(separator + text, input.selectionStart, input.selectionEnd, "end")
        input.dispatchEvent(new Event("input", {bubbles: true}))
        input.focus()
    }

    private get isTranscribing(): boolean {
        return this.dictationState === "transcribing"
    }

    private elapsedDictationSeconds(): number {
        return Math.floor((Date.now() - this.dictationStartedAt) / 1000)
    }

    private stopDictationTimer(): void {
        if (this.dictationTimer !== null) {
            window.clearInterval(this.dictationTimer)
            this.dictationTimer = null
        }
    }

    private setDictationState(state: DictationState): void {
        this.dictationState = state
        if (state === "idle") {
            document.removeEventListener("keydown", this.onDictationKeydown)
        } else {
            document.addEventListener("keydown", this.onDictationKeydown)
        }
        this.renderDictationState()
    }

    private renderDictationState(): void {
        const state = this.dictationState
        const button = this.currentMicBtn
        if (button) {
            const isConfigured = button.dataset.configured !== "false"
            const label = isConfigured ? {idle: "Dictate", starting: "Waiting for the microphone…", recording: "Stop dictating", transcribing: "Cancel transcription", failed: "Transcribe again"}[state] : "Set up dictation in Preferences"
            button.dataset.state = state
            button.disabled = !isConfigured || state === "starting"
            button.title = label
            button.setAttribute("aria-label", label)
            button.setAttribute("aria-pressed", String(state === "recording"))
            const icon = button.querySelector(".material-symbols-outlined")
            if (icon) {
                icon.textContent = {idle: "mic", starting: "mic", recording: "stop", transcribing: "progress_activity", failed: "refresh"}[state]
            }
        }
        const input = this.currentInput
        if (input) {
            input.dataset.placeholder ??= input.placeholder
            const elapsed = this.elapsedDictationSeconds()
            input.placeholder = {
                idle: input.dataset.placeholder,
                recording: `Listening… ${Math.floor(elapsed / 60)}:${String(elapsed % 60).padStart(2, "0")} · Esc to cancel`,
                starting: "Waiting for the microphone… · Esc to cancel",
                transcribing: "Transcribing… · Esc to cancel",
                failed: "Not transcribed · Click ↻ to try again, Esc to discard",
            }[state]
        }
    }

    private async extractErrorMessage(response: Response): Promise<string> {
        let errorMessage = "Something went wrong. Please try again."
        try {
            const errorData = await response.json() as {
                error?: {
                    localizedDescription?: string | null
                    localizedFailureReason?: string | null
                    localizedRecoverySuggestion?: string | null
                }
            }
            const e = errorData.error
            if (e) {
                const title = e.localizedDescription ?? errorMessage
                let detail = e.localizedFailureReason ?? e.localizedRecoverySuggestion ?? ""
                if (detail && e.localizedRecoverySuggestion && detail !== e.localizedRecoverySuggestion) {
                    if (!detail.endsWith(".")) {
                        detail += "."
                    }
                    detail += "\n" + e.localizedRecoverySuggestion
                }
                if (detail && !detail.endsWith(".")) {
                    detail += "."
                }
                errorMessage = detail ? `${title}\n${detail}` : title
            }
        } catch {
            // ignore parse error
        }
        return errorMessage
    }

    private messagesContainer(): HTMLElement | null {
        const container = document.getElementById("assistant-messages")
        container?.querySelector(".ai-assistant-empty")?.remove()
        return container
    }

    private appendErrorBubble(message: string): void {
        const container = this.messagesContainer()
        if (!container) {
            return
        }
        const wrapper = document.createElement("div")
        wrapper.className = "ai-msg ai-msg--error"
        const bubble = document.createElement("div")
        bubble.className = "ai-bubble"
        bubble.textContent = message
        wrapper.appendChild(bubble)
        this.insertBeforeThinking(container, wrapper)
        this.scrollToBottom()
    }

    private insertBeforeThinking(container: HTMLElement, wrapper: HTMLElement): void {
        container.insertBefore(wrapper, document.getElementById("assistant-thinking"))
    }

    private async reloadSelectedConversation(): Promise<void> {
        const nextUrl = new URL(window.location.href)
        nextUrl.searchParams.delete("conversation")
        await this.context.viewNavigator.navigatePartial(nextUrl)
    }

    private appendMessageBubble(message: AssistantMessage): HTMLElement | undefined {
        if (message.role === "tool") {
            return undefined
        }

        const container = this.messagesContainer()
        if (!container) {
            return
        }

        const wrapper = document.createElement("div")
        wrapper.className = `ai-msg ai-msg--${message.role}`
        if (message.objectID) {
            wrapper.dataset.messageId = message.objectID
        }

        const bubble = document.createElement("div")
        bubble.className = "ai-bubble"

        if (message.role === "assistant") {
            if (message.content) {
                bubble.innerHTML = this.renderMarkdown(message.content)
                bubble.setAttribute("data-md", "")
                registerHighlightLanguages()
                bubble.querySelectorAll("pre code").forEach((block) => {
                    hljs.highlightElement(block as HTMLElement)
                })
            }
        } else {
            if (message.thumbnailURLs?.length) {
                const imgRow = document.createElement("div")
                imgRow.className = "ai-msg-images"
                for (const url of message.thumbnailURLs) {
                    const thumb = document.createElement("img")
                    thumb.src = url
                    thumb.className = "ai-msg-img"
                    imgRow.appendChild(thumb)
                }
                bubble.appendChild(imgRow)
            }
            bubble.appendChild(document.createTextNode(message.content ?? ""))
        }

        if (bubble.children.length > 0 || message.content) {
            wrapper.appendChild(bubble)
        }

        if (message.toolCalls?.length) {
            this.appendAppSlots(wrapper, message.toolCalls)
            wrapper.appendChild(this.buildToolGroup(message.toolCalls))
        }

        const inputTokens = message.inputTokens ?? 0
        const outputTokens = message.outputTokens ?? 0
        if (inputTokens + outputTokens > 0) {
            const usage = document.createElement("div")
            usage.className = "ai-token-usage"
            const format = (value: number): string => value.toLocaleString("en-US")
            const cache = [message.cacheReadInputTokens ? `${format(message.cacheReadInputTokens)} read` : "", message.cacheCreationInputTokens ? `${format(message.cacheCreationInputTokens)} written` : ""].filter(Boolean)
            const cached = cache.length > 0 ? ` (cache: ${cache.join(", ")})` : ""
            usage.textContent = `${format(inputTokens + outputTokens)} tokens · ${format(inputTokens)} input${cached} · ${format(outputTokens)} output`
            wrapper.appendChild(usage)
        }

        if (message.role === "user" || message.content) {
            wrapper.appendChild(this.buildActionBar(message.role as "user" | "assistant"))
        }

        this.insertBeforeThinking(container, wrapper)
        this.scrollToBottom()
        void this.mountApps()
        return wrapper
    }

    // The interfaces are few and fixed for the session, so they are asked for once; without them the Assistant is still whole, and the calls show in their group as before.
    private loadApps(): Promise<Record<string, AssistantAppResource>> {
        this.apps ??= fetch("/assistant/apps", {
            method: "POST",
            headers: {
                "Content-Type": "application/json; charset=utf-8",
                "X-Requested-With": "XmlHttpRequest",
            },
            body: "{}",
        }).then(response => response.ok ? response.json() as Promise<Record<string, AssistantAppResource>> : {}).catch(() => ({}))
        return this.apps
    }

    // A call that answered with data leaves a slot, as the server-rendered history does; it becomes an interface once the tool turns out to declare one.
    private appendAppSlots(wrapper: HTMLElement, toolCalls: AssistantToolCall[]): void {
        for (const call of toolCalls) {
            if (call.structuredContent && !call.isError) {
                const slot = document.createElement("div")
                slot.className = "ai-app-slot"
                slot.dataset.toolCall = JSON.stringify(call)
                wrapper.appendChild(slot)
            }
        }
    }

    // The interfaces are part of the answer, so they sit beside it rather than inside the collapsible group, which is for reviewing the calls.
    private async mountApps(): Promise<void> {
        const apps = await this.loadApps()
        for (const message of document.getElementById("assistant-messages")?.querySelectorAll(".ai-msg") ?? []) {
            const slots = [...message.querySelectorAll<HTMLElement>(":scope > .ai-app-slot")].map(slot => ({slot, call: JSON.parse(slot.dataset.toolCall ?? "{}") as AssistantAppToolCall}))
            // A round that called the same tool several times was refining it: only its last answer is shown, not one interface per attempt.
            const last = new Map(slots.filter(({call}) => apps[call.name]).map(({slot, call}) => [call.name, slot]))
            for (const {slot, call} of slots) {
                const app = apps[call.name]
                if (app && last.get(call.name) === slot) {
                    slot.replaceWith(new EditorAssistantAppFrame(call, app).element)
                } else {
                    slot.remove()
                }
            }
        }
    }

    // The agent loop persists one message per round, so a reply that queried three times arrives as three "Used 1 tool" messages; consecutive text-less rounds are folded onto the next assistant message that carries text, showing a single "Used 3 tools". A message with content closes the group, keeping its text and calls together, and if the last round ends without a reply (error or still in flight) the carrier message is kept so the block is not lost. Token usage is added up the same way.
    private groupToolCallRounds(messages: AssistantMessage[]): AssistantMessage[] {
        const keys = ["inputTokens", "outputTokens", "cacheCreationInputTokens", "cacheReadInputTokens"] as const
        type Usage = Pick<AssistantMessage, (typeof keys)[number]>
        const sum = (usage: Usage, msg: Usage): Usage => Object.fromEntries(keys.map(key => [key, (usage[key] ?? 0) + (msg[key] ?? 0)])) as Usage
        const grouped: AssistantMessage[] = []
        let pending: NonNullable<AssistantMessage["toolCalls"]> = []
        let carrier: AssistantMessage | null = null
        let usage: Usage = {}
        for (const msg of messages) {
            if (msg.role === "assistant" && !msg.content) {
                pending.push(...(msg.toolCalls ?? []))
                carrier ??= msg
                usage = sum(usage, msg)
                continue
            }
            if (pending.length > 0 && msg.role === "assistant") {
                grouped.push({...msg, toolCalls: [...pending, ...(msg.toolCalls ?? [])], ...sum(usage, msg)})
            } else {
                if (carrier) {
                    grouped.push({...carrier, toolCalls: pending, ...usage})
                }
                grouped.push(msg)
            }
            pending = []
            carrier = null
            usage = {}
        }
        if (carrier) {
            grouped.push({...carrier, toolCalls: pending, ...usage})
        }
        return grouped
    }

    private buildToolGroup(toolCalls: AssistantToolCall[]): HTMLElement {
        const group = document.createElement("div")
        group.className = "ai-tool-group"

        const failedCount = toolCalls.filter(c => c.isError).length
        const pendingCount = toolCalls.filter(c => c.status === 0).length
        const awaitingCount = toolCalls.filter(c => c.status === 3).length
        const rejectedCount = toolCalls.filter(c => c.status === 4).length
        const count = toolCalls.length
        const header = document.createElement("button")
        header.type = "button"
        header.className = "ai-tool-group__header"
        header.dataset.action = "toggle-tools"
        const headerLabel = `${count} tool ${count === 1 ? "call" : "calls"}`
            + (failedCount > 0 ? ` · ${failedCount} failed` : "")
            + (rejectedCount > 0 ? ` · ${rejectedCount} rejected` : "")
            + (awaitingCount > 0 ? ` · ${awaitingCount} waiting for you` : "")
            + (pendingCount > 0 ? ` · ${pendingCount} without result` : "")
        header.classList.toggle("ai-tool-group__header--error", failedCount > 0)
        header.innerHTML = `<span class="material-symbols-outlined ai-tool-group__arrow">chevron_right</span><span class="ai-tool-group__label">${headerLabel}</span>`
        group.appendChild(header)

        const list = document.createElement("div")
        list.className = "ai-tool-list"
        list.hidden = true

        for (const call of toolCalls) {
            const item = document.createElement("div")
            item.className = call.isError ? "ai-tool-item ai-tool-item--error" : "ai-tool-item"
            const icon = call.status === 0 || call.status === 3 ? "pause_circle" : call.status === 4 ? "block" : call.isError ? "error" : "manufacturing"
            item.innerHTML = `<span class="material-symbols-outlined ai-tool-item__icon">${icon}</span><span class="ai-tool-item__name">${this.escapeHTML(call.name)}</span>`
            list.appendChild(item)
        }

        const done = document.createElement("div")
        done.className = failedCount > 0 ? "ai-tool-done ai-tool-done--error" : "ai-tool-done"
        const doneIcon = pendingCount + awaitingCount > 0 ? "pause_circle" : failedCount > 0 ? "warning" : "check_circle"
        const doneLabel = awaitingCount > 0 ? "Waiting for you" : pendingCount > 0 ? "Not completed" : failedCount > 0 ? "Completed with errors" : "Done"
        done.innerHTML = `<span class="material-symbols-outlined ai-tool-done__icon">${doneIcon}</span><span class="ai-tool-done__label">${doneLabel}</span>`
        list.appendChild(done)

        group.appendChild(list)
        return group
    }

    private lockProviderPicker(): void {
        // The provider is locked once the conversation has messages; the model stays free, since changing provider would invalidate the chosen model.
        const btn = document.getElementById("assistant-provider-picker-btn")
        if (btn instanceof HTMLButtonElement && !btn.disabled) {
            btn.disabled = true
            btn.dataset.bsTitle = "Provider locked for this conversation"
        }
    }

    private toggleToolGroup(header: HTMLElement): void {
        const list = header.nextElementSibling as HTMLElement | null
        const arrow = header.querySelector<HTMLElement>(".ai-tool-group__arrow")
        if (!list) {
            return
        }
        list.hidden = !list.hidden
        arrow?.classList.toggle("ai-tool-group__arrow--open", !list.hidden)
    }

    // The stored interruption lives in the page the server renders, so the notice is still there after reopening the conversation or the application.
    private restoreInterruption(messagesContainer: HTMLElement | null): void {
        if (!(messagesContainer instanceof HTMLElement) || !this.currentConversationID) return
        const encoded = messagesContainer.dataset.interruption
        this.storeInterruption(this.currentConversationID, encoded ? JSON.parse(encoded) as Interruption | null : null)
    }

    private storeInterruption(conversationID: string, interruption: Interruption | null): void {
        if (interruption) {
            this.interruptions.set(conversationID, interruption)
        } else {
            this.interruptions.delete(conversationID)
        }
    }

    private renderRunStatus(): void {
        document.getElementById("assistant-run-status")?.remove()
        const run = this.currentConversationID ? this.runStatuses.get(this.currentConversationID) : undefined
        const interruption = this.currentConversationID ? this.interruptions.get(this.currentConversationID) : undefined
        if (document.querySelector("#assistant-messages .ai-approval")) {
            this.setStatus("waiting")
            this.scrollToBottom()
            return
        }
        if (run) this.setStatus(run.isComplete ? "done" : "stopped")
        if (!interruption) return
        if (!run) this.setStatus("stopped")
        const notice = this.appendNotice(interruption.message, "alert-warning")
        if (!notice) return
        notice.dataset.bsTooltip = "true"
        notice.dataset.bsTitle = interruption.stopReason
        // Only where the run stopped midway and the stored history can continue it. Offered even when the failure is not recoverable: the model can be changed before retrying.
        if (interruption.stopReason === "providerFailure" || interruption.stopReason === "deadline") {
            const retry = document.createElement("button")
            retry.type = "button"
            retry.className = "btn btn-sm btn-outline-warning d-flex align-items-center gap-1 mt-2"
            retry.dataset.action = "retry-run"
            retry.innerHTML = `<span class="material-symbols-outlined">refresh</span>Retry`
            notice.append(retry)
        }
        this.scrollToBottom()
    }

    private appendNotice(message: string, style: "alert-info" | "alert-warning" | "alert-danger"): HTMLElement | null {
        const container = this.messagesContainer()
        if (!container) {
            return null
        }
        const notice = document.createElement("div")
        notice.id = "assistant-run-status"
        notice.className = `alert ${style}`
        notice.setAttribute("role", "status")
        notice.textContent = message
        this.insertBeforeThinking(container, notice)
        this.scrollToBottom()
        return notice
    }

    private setStatus(state: "idle" | "thinking" | "waiting" | "error" | "done" | "stopped"): void {
        const statusEl = document.getElementById("ai-status")
        if (statusEl) {
            statusEl.classList.remove("is-idle", "is-thinking", "is-waiting", "is-error", "is-done", "is-stopped")
            statusEl.classList.add(`is-${state}`)
            statusEl.textContent = ({"idle": "Idle", "thinking": "Thinking…", "waiting": "Waiting", "error": "Error", "done": "Done", "stopped": "Incomplete"})[state]
        }
        const thinkingEl = document.getElementById("assistant-thinking")
        const isRunning = state === "thinking"
        if (thinkingEl) {
            thinkingEl.classList.toggle("is-visible", isRunning)
            if (isRunning) {
                const container = document.getElementById("assistant-messages")
                if (container) {
                    container.scrollTop = container.scrollHeight
                }
            }
        }
        this.updateSendButton()
    }

    private updateContextIndicator(): void {
        const bar = document.getElementById("assistant-context")
        if (!bar) return
        const urlParams = new URLSearchParams(window.location.search)
        const keys: Array<{ key: string; label: string; icon: string }> = [
            { key: "entity", label: "Entity", icon: "category" },
            { key: "property", label: "Property", icon: "text_fields" },
            { key: "constraint", label: "Constraint", icon: "rule" },
            { key: "index", label: "Index", icon: "view_list" },
            { key: "element", label: "Element", icon: "code" },
            { key: "role", label: "Role", icon: "manage_accounts" },
        ]
        const chips = keys
            .filter(({ key }) => urlParams.has(key))
            .map(({ label, icon }) => `<span class="ai-ctx-chip"><span class="material-symbols-outlined ai-ctx-chip__icon">${icon}</span>${label}</span>`)
        bar.innerHTML = chips.join("")
        bar.hidden = chips.length === 0
    }

    private updateSendButton(): void {
        const sendBtn = document.getElementById("assistant-send-btn")
        const input = document.getElementById("assistant-input")
        if (sendBtn instanceof HTMLButtonElement) {
            const hasContent = (input instanceof HTMLTextAreaElement && input.value.trim().length > 0)
                || this.pendingAttachments.length > 0
            const isCancellable = this.pendingRequest !== null
            const label = isCancellable ? "Stop waiting" : "Send"
            sendBtn.toggleAttribute("disabled", !isCancellable && (this.isSending || !hasContent))
            sendBtn.title = label
            sendBtn.setAttribute("aria-label", label)
            const icon = sendBtn.querySelector(".material-symbols-outlined")
            if (icon) {
                icon.textContent = isCancellable ? "stop" : "arrow_upward"
            }
        }
    }

    private renderServerMessages(): void {
        const container = document.getElementById("assistant-messages")
        if (!container) {
            return
        }
        container.querySelectorAll<HTMLElement>(".ai-msg--assistant .ai-bubble:not([data-md])").forEach((bubble) => {
            const content = bubble.textContent?.trim() ?? ""
            bubble.innerHTML = this.renderMarkdown(content)
            bubble.setAttribute("data-md", "")
            registerHighlightLanguages()
            bubble.querySelectorAll("pre code").forEach((block) => {
                hljs.highlightElement(block as HTMLElement)
            })
        })
        this.scrollToBottom()
    }

    private scrollToBottom(): void {
        const container = document.getElementById("assistant-messages")
        if (!container) {
            return
        }
        container.scrollTop = container.scrollHeight
        window.requestAnimationFrame(() => {
            container.scrollTop = container.scrollHeight
        })
    }

    private renderMarkdown(content: string): string {
        return DOMPurify.sanitize(marked.parse(content) as string)
    }

    private escapeHTML(value: unknown): string {
        return String(value ?? "").replace(/[&<>"']/g, (c) => ({
            "&": "&amp;",
            "<": "&lt;",
            ">": "&gt;",
            "\"": "&quot;",
            "'": "&#39;"
        })[c] ?? c)
    }
}
