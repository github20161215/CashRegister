import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const source = fs.readFileSync(
  path.join(root, 'uniapp-waiter/src/api/request.js'),
  'utf8'
)
const storageSource = fs.readFileSync(
  path.join(root, 'uniapp-waiter/src/utils/storage.js'),
  'utf8'
)

const memory = new Map()
globalThis.uni = {
  setStorageSync(key, value) { memory.set(key, value) },
  getStorageSync(key) { return memory.get(key) || '' },
  removeStorageSync(key) { memory.delete(key) },
  getStorageInfoSync() { return { keys: [...memory.keys()] } }
}
const storageModule = await import(
  'data:text/javascript;base64,' + Buffer.from(storageSource).toString('base64')
)
const wrappedUser = storageModule.default.user
wrappedUser.set({ employeeNo: 'E001', token: 'test-token' })
const storedUser = wrappedUser.get()
const wrapperRoundTrip = storedUser.employeeNo === 'E001' && storedUser.token === 'test-token'
wrappedUser.remove()
const wrapperRemoved = wrappedUser.get() === null

const checks = [
  ['storage import', /import storage from '@\/utils\/storage\.js'/.test(source)],
  ['token from wrapped user storage', /const user = storage\.user\.get\(\) \|\| \{\}[\s\S]*?const token = user\.token/.test(source)],
  ['bearer header', /header\['Authorization'\] = 'Bearer ' \+ token/.test(source)],
  ['401 clears wrapped user', /res\.statusCode === 401[\s\S]*?storage\.user\.remove\(\)/.test(source)],
  ['operator from wrapped user storage', /export function post[\s\S]*?const user = storage\.user\.get\(\) \|\| \{\}/.test(source)],
  ['wrapped storage round trip', wrapperRoundTrip],
  ['wrapped storage removal', wrapperRemoved],
  ['no raw user_info key read', !/getStorageSync\(['"]user_info['"]\)/.test(source)],
  ['no raw user_info key removed', !/removeStorageSync\(['"]user_info['"]\)/.test(source)]
]

let failed = 0
for (const [name, ok] of checks) {
  if (ok) {
    console.log(`PASS ${name}`)
  } else {
    failed++
    console.error(`FAIL ${name}`)
  }
}

console.log(`WAITER AUTH CONTRACT PASS=${checks.length - failed} FAIL=${failed}`)
process.exit(failed === 0 ? 0 : 1)
