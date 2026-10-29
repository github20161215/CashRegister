#!/usr/bin/env node
'use strict'

const { execFileSync } = require('child_process')
const fs = require('fs')
const path = require('path')

const root = path.resolve(__dirname, '..')
execFileSync(process.execPath, [path.join(__dirname, 'generate-license-route-catalog.js'), '--check'], {
  cwd: root,
  stdio: 'inherit'
})

const catalog = require(path.join(root, 'shared', 'license', 'route-catalog-v1.json'))
const all = Object.values(catalog.groups).flat()
const occurrences = new Map()
for (const action of all) occurrences.set(action, (occurrences.get(action) || 0) + 1)
const duplicates = [...occurrences].filter(([, count]) => count > 1).map(([action]) => action)
const unexpectedDuplicates = duplicates.filter(action =>
  action !== 'pos-promo-match' &&
  action !== 'printerslist' &&
  !action.startsWith('printer-') &&
  !action.startsWith('stall-')
)
if (unexpectedDuplicates.length) {
  console.error('FAIL unexpected duplicate actions:', unexpectedDuplicates.join(', '))
  process.exit(1)
}
for (const key of ['exempt', 'recovery', 'h5Write', 'h5Existing', 'kds']) {
  if (!Array.isArray(catalog.groups[key])) {
    console.error('FAIL missing group', key)
    process.exit(1)
  }
}
const required = [
  'h5-session-open', 'h5-table-open', 'h5-order-recover', 'h5-order-status',
  'print-task-poll', 'print-task-ack', 'print-task-intent', 'print-task-resolve',
  'print-task-list', 'print-task-heartbeat', 'tpl-list', 'tpl-save', 'tpl-preview',
  'item-map', 'item-map-save'
]
const missing = required.filter(action => !occurrences.has(action))
if (missing.length) {
  console.error('FAIL missing required actions:', missing.join(', '))
  process.exit(1)
}
if (occurrences.has('license-export-request')) {
  console.error('FAIL non-existent action in catalog: license-export-request')
  process.exit(1)
}
const controllerDir = path.join(root, 'backend-interface-yii2.0.55', 'controllers')
const gatedControllers = [
  'CategoryController.php', 'MemberController.php', 'PaymentController.php', 'SpecController.php'
]
for (const file of gatedControllers) {
  const source = fs.readFileSync(path.join(controllerDir, file), 'utf8')
  if (!source.includes('LicenseGateTrait')) {
    console.error(`FAIL controller bypasses license gate: ${file}`)
    process.exit(1)
  }
}
console.log(
  `LICENSE_ROUTE_CATALOG PASS actions=${new Set(all).size} shared=${duplicates.length}`
)
