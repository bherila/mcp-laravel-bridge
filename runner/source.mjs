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

const logs = []
let logsTruncated = false
let interrupted = false

// Guest text is bounded and well-formed before it crosses to PHP.
function bounded(text, length) {
  return text.slice(0, length).toWellFormed()
}
function describe(vm, handle) {
  if (interrupted) return { error: 'time_limit', detail: 'The script used its CPU time.' }
  let thrown
  try {
    thrown = vm.dump(handle)
  } catch {
    return { error: 'script_failed' }
  }
  if (interrupted) return { error: 'time_limit', detail: 'The script used its CPU time.' }
  if (thrown === null || typeof thrown !== 'object') return { error: 'script_failed', detail: bounded(String(thrown), 1000) }
  const { name, message, stack } = thrown
  if (name === 'InternalError' && message === 'out of memory') return { error: 'memory_limit' }
  const text = `${typeof name === 'string' ? name : 'Error'}: ${typeof message === 'string' ? message : 'thrown value'}`
  const line = typeof stack === 'string' ? /program\.js:(\d+)/.exec(stack)?.[1] : undefined
  return { error: 'script_failed', detail: bounded(text, 1000) + (line ? ` (line ${line})` : '') }
}

async function run() {
  const { code, cpuMs, memoryBytes, outputBytes, logBytes } = receive()
  const wasmMemory = new WebAssembly.Memory({ initial: 256, maximum: memoryBytes / 65536 })
  const engine = await newQuickJSWASMModuleFromVariant(newVariant(variant, { wasmMemory }))
  let deadline = performance.now() + cpuMs
  const runtime = engine.newRuntime({
    memoryLimitBytes: memoryBytes, maxStackSizeBytes: 262144,
    interruptHandler: () => (interrupted = performance.now() >= deadline),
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
  let logged = 0
  const log = vm.newFunction('__log', handle => {
    if (logsTruncated) return
    // Count the quotes and separator, so empty lines spend the budget too.
    const line = vm.getString(handle).toWellFormed()
    const size = Buffer.byteLength(JSON.stringify(line)) + 2
    if (logged + size > logBytes) {
      logsTruncated = true
      return
    }
    logged += size
    logs.push(line)
  })
  vm.setProp(vm.global, '__log', log)
  log.dispose()
  vm.unwrapResult(vm.evalCode(`
    ((read, log, encode, decode) => {
      delete globalThis.__read
      delete globalThis.__log
      const text = value => {
        if (typeof value === 'string') return value
        try { return encode(value) ?? String(value) } catch { return String(value) }
      }
      const write = (...values) => log(values.map(text).join(' '))
      globalThis.console = Object.freeze({ log: write, info: write, warn: write, error: write, debug: write })
      globalThis.api = Object.freeze({
        call(name, input = {}) {
          const reply = decode(read(encode({ name, input })))
          if (reply.error) throw new Error(reply.detail ? reply.error + ': ' + reply.detail : reply.error)
          return reply.data
        }
      })
    })(globalThis.__read, globalThis.__log, JSON.stringify, JSON.parse)
  `)).dispose()
  // The program starts on line 1, so reported line numbers are the caller's own.
  const result = vm.evalCode(`(async (encode) => { const program = (${code}\n)
    return encode(await program())
  })(JSON.stringify)`, 'program.js')
  if (result.error) return describe(vm, result.error)
  for (;;) {
    const jobs = runtime.executePendingJobs()
    if (jobs.error) return describe(vm, jobs.error)
    if (jobs.value === 0) break
  }
  const state = vm.getPromiseState(result.value)
  if (state.type === 'rejected') return describe(vm, state.error)
  if (state.type === 'pending') return { error: 'script_failed', detail: 'The script awaited something that never settles.' }
  if (vm.typeof(state.value) !== 'string') return { error: 'script_failed', detail: 'Return a JSON value.' }
  const json = vm.getString(state.value)
  if (Buffer.byteLength(json) > outputBytes) return { error: 'byte_limit' }
  return { type: 'result', json }
}

try {
  const outcome = await run()
  send(logs.length || logsTruncated ? { ...outcome, logs, logsTruncated } : outcome)
} catch {
  send({ error: interrupted ? 'time_limit' : 'script_failed' })
}
