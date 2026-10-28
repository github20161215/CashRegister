#!/usr/bin/env node
'use strict'

const { execFileSync } = require('child_process')
const path = require('path')

const root = path.resolve(__dirname, '..')
execFileSync(process.execPath, [path.join(__dirname, 'generate-license-route-catalog.js'), '--check'], {
  cwd: root,
  stdio: 'inherit'
})

const catalog = require(path.join(root, 'shared', 'license', 'route-catalog-v1.json'))
const all = Object.values(catalog.groups).flat()
if (new Set(all).size !== all.length) {
  console.error('FAIL route action appears in multiple groups')
  process.exit(1)
}
for (const key of ['exempt', 'recovery', 'h5Write', 'h5Existing', 'kds']) {
  if (!Array.isArray(catalog.groups[key])) {
    console.error('FAIL missing group', key)
    process.exit(1)
  }
}
console.log(`LICENSE_ROUTE_CATALOG PASS actions=${all.length}`)
