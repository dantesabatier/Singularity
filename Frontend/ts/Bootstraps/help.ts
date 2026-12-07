import {Application} from "@/Application/Application"
import {TooltipFeature} from "@/Features/TooltipFeature"
import {HelpController} from "@/Controllers/HelpController"

export const bootstrapHelp = (): void => {
    new Application(
        (context) => [new TooltipFeature(context)],
        (context) => [new HelpController(context)],
    ).start()
}
