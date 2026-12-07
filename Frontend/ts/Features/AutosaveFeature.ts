import {Feature} from "@/Application/Feature"

export class AutosaveFeature extends Feature {
    private readonly onDocumentChange = async (event: Event) => {
        const target = event.target
        if (!(target instanceof Element)) {
            return
        }
        const checkboxForm = target.closest<HTMLInputElement>("input[type=checkbox]")?.form
        if (checkboxForm) {
            event.stopPropagation()
            await this.context.formSubmissionService.submit(checkboxForm)
            return
        }
        const radioForm = target.closest<HTMLInputElement>("input[type=radio]")?.form
        if (radioForm) {
            event.stopPropagation()
            await this.context.formSubmissionService.submit(radioForm)
            return
        }
        const selectForm = target.closest<HTMLSelectElement>("select[data-autosave=true]")?.form
        if (selectForm) {
            event.stopPropagation()
            await this.context.formSubmissionService.submit(selectForm)
            return
        }
        const input = target.closest<HTMLInputElement>("input[data-autosave=true]")
        if (input?.form) {
            event.stopPropagation()
            if (input.checkValidity()) {
                await this.context.formSubmissionService.submit(input.form)
            }
            return
        }
        const textareaForm = target.closest<HTMLTextAreaElement>("textarea")?.form
        if (!textareaForm) {
            return
        }
        event.stopPropagation()
        await this.context.formSubmissionService.submit(textareaForm)
    }

    public override start(): void {
        document.addEventListener("change", this.onDocumentChange)
    }
}
