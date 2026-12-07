export class AudioRecorder {
    private static readonly preferredMimeTypes = ["audio/webm;codecs=opus", "audio/webm", "audio/ogg;codecs=opus", "audio/mp4"]
    private static readonly speechBitsPerSecond = 32_000

    private recorder: MediaRecorder | null = null
    private stream: MediaStream | null = null
    private chunks: Blob[] = []

    public static get isSupported(): boolean {
        return typeof MediaRecorder !== "undefined" && typeof navigator.mediaDevices?.getUserMedia === "function"
    }

    public get isRecording(): boolean {
        return this.recorder?.state === "recording"
    }

    public async start(): Promise<void> {
        if (this.recorder) {
            return
        }
        const stream = await navigator.mediaDevices.getUserMedia({audio: true})
        const mimeType = AudioRecorder.preferredMimeTypes.find((type) => MediaRecorder.isTypeSupported(type))
        const recorder = new MediaRecorder(stream, {mimeType, audioBitsPerSecond: AudioRecorder.speechBitsPerSecond})
        recorder.ondataavailable = (event) => {
            if (event.data.size > 0) {
                this.chunks.push(event.data)
            }
        }
        this.stream = stream
        this.recorder = recorder
        this.chunks = []
        recorder.start()
    }

    public stop(): Promise<Blob | null> {
        const recorder = this.recorder
        if (!recorder) {
            return Promise.resolve(null)
        }
        return new Promise((resolve) => {
            recorder.onstop = () => {
                const recording = new Blob(this.chunks, {type: recorder.mimeType})
                this.release()
                resolve(recording.size > 0 ? recording : null)
            }
            recorder.stop()
        })
    }

    public cancel(): void {
        if (this.recorder && this.recorder.state !== "inactive") {
            this.recorder.onstop = null
            this.recorder.stop()
        }
        this.release()
    }

    private release(): void {
        this.stream?.getTracks().forEach((track) => track.stop())
        this.stream = null
        this.recorder = null
        this.chunks = []
    }
}
