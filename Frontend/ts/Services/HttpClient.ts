export interface RequestOptions {
    readonly method?: string
    readonly body?: unknown
    readonly cache?: RequestCache
    readonly signal?: AbortSignal
}

export interface ErrorResponse {
    readonly error?: string
}

export type ServiceError = {
    localizedDescription?: string | null
    localizedFailureReason?: string | null
    localizedRecoverySuggestion?: string | null
}

// noinspection JSUnusedGlobalSymbols
export class HttpClient {
    public async request(url: string, options: RequestOptions = {}): Promise<Response> {
        const headers: Record<string, string> = {
            "X-Requested-With": "XmlHttpRequest",
        }
        if (options.body !== undefined) {
            headers["Content-Type"] = "application/json; charset=utf-8"
        }
        return await fetch(url, {
            method: options.method ?? "POST",
            headers,
            body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
            cache: options.cache,
            signal: options.signal,
        })
    }

    public async get(url: string, cache?: RequestCache): Promise<Response> {
        return await this.request(url, {method: "GET", cache})
    }

    public async post(url: string, body?: unknown): Promise<Response> {
        return await this.request(url, {method: "POST", body})
    }

    public async patch(url: string, body?: unknown): Promise<Response> {
        return await this.request(url, {method: "PATCH", body})
    }

    public async delete(url: string, body?: unknown): Promise<Response> {
        return await this.request(url, {method: "DELETE", body})
    }

    // The service replies with the error described ({error: {localizedDescription, ...}}); it is returned as-is since showErrorBox presents exactly those fields.
    public async errorDescription(response: Response): Promise<ServiceError> {
        const described = await response.clone().json().then(
            (body: {error?: ServiceError}) => body?.error,
            () => undefined,
        )
        return described ?? {
            localizedDescription: await this.tryGetErrorMessage(response) ?? `${response.status} ${response.statusText}`,
        }
    }

    private async tryGetErrorMessage(response: Response): Promise<string | undefined> {
        const clone = response.clone()
        try {
            const json = await clone.json() as ErrorResponse
            if (typeof json?.error === "string" && json.error.length > 0) {
                return json.error
            }
        } catch {
        }
        try {
            const text = await response.text()
            return text.length > 0 ? text : undefined
        } catch {
            return undefined
        }
    }
}
