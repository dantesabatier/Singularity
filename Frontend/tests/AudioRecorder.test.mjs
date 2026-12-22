import assert from "node:assert/strict"
import {readFile} from "node:fs/promises"
import {beforeEach, test} from "node:test"
import {transformWithEsbuild} from "vite"

const source = new URL("../ts/Services/AudioRecorder.ts", import.meta.url)
const {code} = await transformWithEsbuild(await readFile(source, "utf8"), "AudioRecorder.ts", {sourcemap: false})
const {AudioRecorder} = await import(`data:text/javascript,${encodeURIComponent(code)}`)

class FakeStream {
    isOpen = true
    getTracks() {
        return [{stop: () => { this.isOpen = false }}]
    }
}

// As in a browser, stopping an inactive recorder does nothing and a stop event comes once, after the last data.
class FakeMediaRecorder {
    static failure = null
    static instances = []
    static isTypeSupported = () => true
    state = "inactive"
    constructor(stream, {mimeType}) {
        if (FakeMediaRecorder.failure) {
            throw FakeMediaRecorder.failure
        }
        this.mimeType = mimeType
        FakeMediaRecorder.instances.push(this)
    }
    start() {
        this.state = "recording"
    }
    stop() {
        if (this.state === "inactive") {
            return
        }
        this.state = "inactive"
        queueMicrotask(() => {
            this.ondataavailable({data: new Blob(["voice"])})
            this.onstop()
        })
    }
}

let permissions = []
const unexpected = () => assert.fail("The recording was not interrupted.")
const settle = () => new Promise((resolve) => setImmediate(resolve))

beforeEach(() => {
    permissions = []
    FakeMediaRecorder.failure = null
    FakeMediaRecorder.instances = []
    globalThis.MediaRecorder = FakeMediaRecorder
    Object.defineProperty(globalThis, "navigator", {configurable: true, value: {mediaDevices: {getUserMedia: () => new Promise((resolve, reject) => permissions.push({resolve, reject}))}}})
})

async function startRecording(recorder, onInterrupted = unexpected) {
    const stream = new FakeStream()
    const started = recorder.start(onInterrupted)
    permissions.at(-1).resolve(stream)
    assert.equal(await started, true)
    return stream
}

test("stopping answers with the recording and closes the microphone", async () => {
    const recorder = new AudioRecorder()
    const stream = await startRecording(recorder)
    const recording = await recorder.stop()
    assert.equal(await recording.text(), "voice")
    assert.equal(recording.type, "audio/webm;codecs=opus")
    assert.equal(stream.isOpen, false)
})

test("a recording that ends by itself is reported and can still be collected", async () => {
    const recorder = new AudioRecorder()
    let interruptions = 0
    await startRecording(recorder, () => interruptions++)
    FakeMediaRecorder.instances[0].stop()
    await settle()
    assert.equal(interruptions, 1)
    assert.equal(await (await recorder.stop()).text(), "voice")
    await startRecording(recorder)
})

test("starting twice while the permission is pending keeps a single microphone open", async () => {
    const recorder = new AudioRecorder()
    const streams = [new FakeStream(), new FakeStream()]
    const starts = [recorder.start(unexpected), recorder.start(unexpected)]
    permissions.forEach((permission, index) => permission.resolve(streams[index]))
    assert.deepEqual(await Promise.all(starts), [false, true])
    assert.deepEqual(streams.map((stream) => stream.isOpen), [false, true])
    assert.equal(FakeMediaRecorder.instances.length, 1)
})

test("cancelling while the permission is pending closes the microphone once granted", async () => {
    const recorder = new AudioRecorder()
    const stream = new FakeStream()
    const started = recorder.start(unexpected)
    recorder.cancel()
    permissions[0].resolve(stream)
    assert.equal(await started, false)
    assert.equal(stream.isOpen, false)
})

test("a permission refused after cancelling is not an error", async () => {
    const recorder = new AudioRecorder()
    const started = recorder.start(unexpected)
    recorder.cancel()
    permissions[0].reject(new Error("Permission denied"))
    assert.equal(await started, false)
})

test("cancelling a recording closes the microphone without reporting an interruption", async () => {
    const recorder = new AudioRecorder()
    const stream = await startRecording(recorder)
    recorder.cancel()
    await settle()
    assert.equal(stream.isOpen, false)
    assert.equal(await recorder.stop(), null)
})

test("a recorder that cannot be created closes the microphone", async () => {
    const recorder = new AudioRecorder()
    const stream = new FakeStream()
    FakeMediaRecorder.failure = new Error("Not supported")
    const started = recorder.start(unexpected)
    permissions[0].resolve(stream)
    await assert.rejects(started, /Not supported/)
    assert.equal(stream.isOpen, false)
})
