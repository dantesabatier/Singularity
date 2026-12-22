export class AudioRecorder {
    private static readonly preferredMimeTypes = ["audio/webm;codecs=opus", "audio/webm", "audio/ogg;codecs=opus", "audio/mp4"]
    private static readonly speechBitsPerSecond = 32_000

    private recorder: MediaRecorder | null = null
    private stream: MediaStream | null = null
    private finished: Promise<Blob | null> = Promise.resolve(null)
    private attempt = 0

    public static get isSupported(): boolean {
        return typeof MediaRecorder !== "undefined" && typeof navigator.mediaDevices?.getUserMedia === "function"
    }

    // Answers false when cancelled, or superseded by another start, while the user was still deciding on the permission. A recording that ends by itself, as when the microphone is unplugged, calls onInterrupted and is still collected with stop().
    public async start(onInterrupted: () => void): Promise<boolean> {
        if (this.recorder) {
            return false
        }
        const attempt = ++this.attempt
        let stream: MediaStream
        try {
            stream = await navigator.mediaDevices.getUserMedia({audio: true})
        } catch (error) {
            if (attempt !== this.attempt) {
                return false
            }
            throw error
        }
        if (attempt !== this.attempt) {
            this.close(stream)
            return false
        }
        try {
            this.record(stream, onInterrupted)
        } catch (error) {
            this.close(stream)
            throw error
        }
        return true
    }

    public stop(): Promise<Blob | null> {
        const recorder = this.recorder
        const finished = this.finished
        this.recorder = null
        this.stream = null
        this.finished = Promise.resolve(null)
        if (recorder && recorder.state !== "inactive") {
            recorder.stop()
        }
        return finished
    }

    public cancel(): void {
        this.attempt++
        const stream = this.stream
        void this.stop()
        if (stream) {
            this.close(stream)
        }
    }

    private record(stream: MediaStream, onInterrupted: () => void): void {
        const mimeType = AudioRecorder.preferredMimeTypes.find((type) => MediaRecorder.isTypeSupported(type))
        const recorder = new MediaRecorder(stream, {mimeType, audioBitsPerSecond: AudioRecorder.speechBitsPerSecond})
        const chunks: Blob[] = []
        recorder.ondataavailable = (event) => {
            if (event.data.size > 0) {
                chunks.push(event.data)
            }
        }
        const finished = new Promise<Blob | null>((resolve) => {
            recorder.onstop = () => {
                this.close(stream)
                resolve(chunks.length > 0 ? new Blob(chunks, {type: recorder.mimeType}) : null)
                if (this.recorder === recorder) {
                    onInterrupted()
                }
            }
        })
        recorder.start()
        this.recorder = recorder
        this.stream = stream
        this.finished = finished
    }

    private close(stream: MediaStream): void {
        stream.getTracks().forEach((track) => track.stop())
    }
}
