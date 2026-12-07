import {Feature} from "@/Application/Feature"

export class ValidationFeature extends Feature {
    private handleSubmit = async (event: Event) => {
        const form = event.target
        if (!(form instanceof HTMLFormElement) || !form.matches(".needs-validation")) {
            return
        }
        event.preventDefault()
        this.updatePatternMessages(form)
        if (!form.checkValidity()) {
            event.stopPropagation()
            form.classList.add("was-validated")
            return
        }
        if (!form.classList.contains("form-new-project")) {
            await this.context.formSubmissionService.submit(form)
        }
    }

    private handleInputChange = (event: Event): void => {
        const target = event.target
        if (!(target instanceof HTMLInputElement) && !(target instanceof HTMLSelectElement) && !(target instanceof HTMLTextAreaElement)) {
            return
        }
        this.updatePatternMessage(target)
        const isValid = target.checkValidity()
        target.classList.toggle("is-invalid", !isValid)
        target.classList.toggle("is-valid", isValid)
    }

    private updatePatternMessages(form: HTMLFormElement): void {
        form.querySelectorAll<HTMLInputElement>("input[data-pattern-message]").forEach((input) => this.updatePatternMessage(input))
    }

    private updatePatternMessage(input: HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement): void {
        if (!(input instanceof HTMLInputElement) || !input.dataset.patternMessage) {
            return
        }
        input.setCustomValidity(input.validity.patternMismatch ? input.dataset.patternMessage : "")
    }

    public override start(): void {
        document.addEventListener("submit", this.handleSubmit, true)
        document.addEventListener("input", this.handleInputChange, true)
        document.addEventListener("change", this.handleInputChange, true)
    }
}
