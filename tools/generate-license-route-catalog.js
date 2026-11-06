#!/usr/bin/env node
'use strict'

const fs = require('fs')
const path = require('path')

const root = path.resolve(__dirname, '..')
const controllerDir = path.join(root, 'backend-interface-yii2.0.55', 'controllers')
const output = path.join(root, 'shared', 'license', 'route-catalog-v1.json')
const checkOnly = process.argv.includes('--check')

const special = {
  exempt: new Set([
    'ping', 'login', 'boss-login', 'sms-login', 'sms-send',
    'kds-login', 'kds-ping', 'bind-verify', 'staff-roster', 'shop-info',
    'table-list', 'pos-menu', 'h5-member-login', 'h5-member-sendcode',
    'h5-claim-coupon', 'h5-promo-coupons', 'upload-image', 'h5-session-open'
  ]),
  recovery: new Set([
    'license-summary', 'license-rental', 'license-trial-start',
    'license-device-enable', 'license-device-release', 'license-device-replace',
    'license-import', 'license-request-code', 'license-diagnostics', 'change-password', 'backup-now', 'backup-status'
  ]),
  // v1.3 §7.6: read-only exports survive expired/revoked/clock-anomaly, but
  // require an authenticated owner/manager/admin token (never device/H5/KDS).
  exportReadOnly: new Set(['reportexport', 'pos-order-export', 'stock-export']),
  h5Write: new Set(['h5-table-open', 'h5-order-submit']),
  h5Existing: new Set([
    'h5-order-recover', 'h5-table-detail', 'h5-order-status', 'h5-order-pay',
    'pos-promo-match'
  ]),
  cashierExtra: new Set(['printer-mode-save']),
  sharedKdsCashier: new Set(),
  sharedH5Cashier: new Set(['pos-promo-match'])
}

function kebab(action) {
  return action.replace(/^action/, '').replace(/[A-Z]/g, c => '-' + c.toLowerCase()).replace(/^-/, '')
}

const actions = new Set()
for (const group of Object.values(special)) {
  for (const action of group) actions.add(action)
}
for (const action of ['boss-i18n-locales', 'boss-i18n-matrix', 'boss-i18n-save']) {
  actions.add(action)
}
for (const name of fs.readdirSync(controllerDir)) {
  if (!name.endsWith('.php')) continue
  const full = path.join(controllerDir, name)
  const text = fs.readFileSync(full, 'utf8')
  for (const match of text.matchAll(/public\s+function\s+(action[A-Za-z0-9_]+)\s*\(/g)) {
    const action = kebab(match[1])
    actions.add(action)
    if (action === 'printerslist' || action.startsWith('printer-') || action.startsWith('stall-')) {
      special.sharedKdsCashier.add(action)
    }
  }
}

const groups = {
  exempt: [],
  recovery: [],
  exportReadOnly: [],
  h5Write: [],
  h5Existing: [],
  kds: [],
  cashier: []
}

for (const action of [...actions].sort()) {
  if (special.exempt.has(action)) groups.exempt.push(action)
  else if (special.recovery.has(action)) groups.recovery.push(action)
  else if (special.exportReadOnly.has(action)) groups.exportReadOnly.push(action)
  else if (special.h5Write.has(action)) groups.h5Write.push(action)
  else if (special.h5Existing.has(action)) {
    groups.h5Existing.push(action)
    if (special.sharedH5Cashier.has(action)) groups.cashier.push(action)
  }
  else if (special.cashierExtra.has(action)) groups.cashier.push(action)
  else if (action.startsWith('kds-')) groups.kds.push(action)
  else if (special.sharedKdsCashier.has(action)) {
    groups.kds.push(action)
    groups.cashier.push(action)
  }
  else groups.cashier.push(action)
}

const catalog = {
  catalogVersion: 1,
  generatedFrom: 'all controller action methods',
  groups
}
const rendered = JSON.stringify(catalog, null, 2) + '\n'

if (checkOnly) {
  const current = fs.existsSync(output) ? fs.readFileSync(output, 'utf8') : ''
  if (current !== rendered) {
    console.error('LICENSE_ROUTE_CATALOG_STALE')
    process.exit(1)
  }
  console.log('LICENSE_ROUTE_CATALOG_PASS')
} else {
  fs.writeFileSync(output, rendered)
  console.log('LICENSE_ROUTE_CATALOG_WRITTEN', output)
}
