// One job per process. Only JSON values cross the QuickJS boundary.
import { readSync, writeSync } from 'node:fs'
import { StringDecoder } from 'node:string_decoder'
import variant from '@jitl/quickjs-singlefile-mjs-release-sync'
import { newQuickJSWASMModuleFromVariant, newVariant } from 'quickjs-emscripten-core'

const decoder = new StringDecoder('utf8')
const buffer = Buffer.alloc(65536)
let pending = ''
function receive() {
  while (!pending.includes('\n')) {
    const size = readSync(0, buffer)
    if (!size) throw new Error('closed')
    pending += decoder.write(buffer.subarray(0, size))
  }
  const end = pending.indexOf('\n')
  const message = JSON.parse(pending.slice(0, end))
  pending = pending.slice(end + 1)
  return message
}
function send(message) {
  const bytes = Buffer.from(JSON.stringify(message) + '\n')
  for (let offset = 0; offset < bytes.length;) {
    offset += writeSync(1, bytes, offset, bytes.length - offset)
  }
}

async function run() {
  const { code, cpuMs, memoryBytes, outputBytes } = receive()
  const wasmMemory = new WebAssembly.Memory({ initial: 256, maximum: memoryBytes / 65536 })
  const engine = await newQuickJSWASMModuleFromVariant(newVariant(variant, { wasmMemory }))
  let deadline = performance.now() + cpuMs
  const runtime = engine.newRuntime({
    memoryLimitBytes: memoryBytes, maxStackSizeBytes: 262144,
    interruptHandler: () => performance.now() >= deadline,
  })
  const vm = runtime.newContext()
  const bridge = vm.newFunction('__read', payload => {
    const start = performance.now()
    try {
      const request = vm.getString(payload)
      if (Buffer.byteLength(request) > 65536) return { error: vm.newError('byte_limit') }
      send({ type: 'read', request })
      const reply = receive()
      return vm.newString(JSON.stringify(reply))
    } finally {
      deadline += performance.now() - start
    }
  })
  vm.setProp(vm.global, '__read', bridge)
  bridge.dispose()
  vm.unwrapResult(vm.evalCode(`
    ((read, encode, decode) => {
      delete globalThis.__read
      globalThis.api = Object.freeze({
        call(name, input = {}) {
          const reply = decode(read(encode({ name, input })))
          if (reply.error) throw new Error(reply.error)
          return reply.data
        }
      })
    })(globalThis.__read, JSON.stringify, JSON.parse)
  `)).dispose()
  const result = vm.evalCode(`(async (encode) => {
    const program = (\n${code}\n)
    return encode(await program())
  })(JSON.stringify)`, 'program.js')
  if (result.error) return { error: 'script_failed' }
  for (;;) {
    const jobs = runtime.executePendingJobs()
    if (jobs.error) return { error: 'script_failed' }
    if (jobs.value === 0) break
  }
  const state = vm.getPromiseState(result.value)
  if (state.type !== 'fulfilled' || vm.typeof(state.value) !== 'string') return { error: 'script_failed' }
  const json = vm.getString(state.value)
  if (Buffer.byteLength(json) > outputBytes) return { error: 'byte_limit' }
  return { type: 'result', json }
}

try {
  send(await run())
} catch {
  send({ error: 'script_failed' })
}
