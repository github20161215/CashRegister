<template>
  <view class="license-page">
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <text class="title">{{ $t('boss.license.title') }}</text>
      <view class="refresh" @click="loadData">{{ loading ? $t('boss.license.refreshing') : $t('boss.license.refresh') }}</view>
    </view>

    <scroll-view scroll-y class="body">
      <view v-if="error" class="error-card">
        <text class="err-title">{{ $t('boss.license.loadFailed') }}</text>
        <text class="err-sub">{{ error }}</text>
        <button class="retry" @click="loadData">{{ $t('boss.license.retry') }}</button>
      </view>

      <template v-else>
        <view class="hero" :class="statusClass">
          <view class="hero-icon"><lsf-icon name="shield" :size="34" /></view>
          <view class="hero-main">
            <text class="hero-status">{{ statusText }}</text>
            <text class="hero-sub">{{ softwareLabel }} · {{ modeLabel }}</text>
          </view>
          <view v-if="baseDays !== null" class="days">
            <text class="days-num">{{ baseDays }}</text>
            <text class="days-label">{{ $t('boss.license.days') }}</text>
          </view>
        </view>

        <view class="section">
          <view class="section-head">
            <text class="section-title">{{ $t('boss.license.entitlements') }}</text>
            <text class="section-sub">{{ $t('boss.license.seatHint') }}</text>
          </view>
          <view class="ent-list">
            <view class="ent-row" v-for="e in entitlements" :key="e.code">
              <view class="ent-main">
                <text class="ent-name">{{ e.name }}</text>
                <text class="ent-sub">{{ e.detail }}</text>
              </view>
              <text class="ent-status" :class="e.statusClass">{{ e.statusText }}</text>
            </view>
            <view class="empty" v-if="!entitlements.length">{{ $t('boss.license.noLicense') }}</view>
          </view>
        </view>

        <view class="section" v-if="diagnostics">
          <view class="section-head">
            <text class="section-title">{{ $t('boss.license.installInfo') }}</text>
            <text class="section-sub">{{ diagnostics.deploymentMode === 'offline' ? $t('boss.license.offlineDeploy') : $t('boss.license.onlineDeploy') }}</text>
          </view>
          <view class="kv"><text>{{ $t('boss.license.installId') }}</text><text class="mono">{{ diagnostics.installationId || $t('boss.license.onlineNoInstallId') }}</text></view>
          <view class="kv"><text>{{ $t('boss.license.scope') }}</text><text class="mono">{{ diagnostics.scope }}</text></view>
          <view class="kv"><text>{{ $t('boss.license.enforcement') }}</text><text>{{ diagnostics.enforcementEnabled ? $t('boss.license.enabled') : $t('boss.license.disabled') }}</text></view>
          <view class="copy" v-if="diagnostics.installationId" @click="copyInstallationId">{{ $t('boss.license.copyInstallId') }}</view>
        </view>

        <view class="section" v-if="diagnostics && diagnostics.deploymentMode === 'cloud'">
          <view class="section-head">
            <text class="section-title">{{ $t('boss.license.rentalTitle') }}</text>
            <text class="section-sub">{{ rentalStatusText }}</text>
          </view>
          <view class="kv"><text>{{ $t('boss.license.lastRenew') }}</text><text>{{ rental.issuedAt || '—' }}</text></view>
          <view class="kv"><text>{{ $t('boss.license.rentalExpires') }}</text><text>{{ rental.expiresAt || '—' }}</text></view>
          <view class="kv"><text>{{ $t('boss.license.graceUntil') }}</text><text>{{ rental.graceUntil || '—' }}</text></view>
          <button class="import-btn" :disabled="renewing" @click="renewRental">
            {{ renewing ? $t('boss.license.renewing') : $t('boss.license.renewNow') }}
          </button>
        </view>

        <view class="section">
          <view class="section-head">
            <text class="section-title">{{ $t('boss.license.deviceTitle') }}</text>
            <text class="section-sub">{{ $t('boss.license.deviceHint') }}</text>
          </view>
          <view class="seat-grid">
            <view class="seat-card">
              <text class="seat-title">{{ $t('boss.license.tablet') }}</text>
              <text class="seat-num">{{ usedSeats.tablet_seat || 0 }}<text class="seat-total"> / {{ quantity('tablet_seat') }}</text></text>
            </view>
            <view class="seat-card">
              <text class="seat-title">KDS</text>
              <text class="seat-num">{{ usedSeats.kds_seat || 0 }}<text class="seat-total"> / {{ quantity('kds_seat') }}</text></text>
            </view>
          </view>
          <view class="device-list">
            <view class="device-row" v-for="d in devices" :key="d.id">
              <view class="device-main">
                <text class="device-name">{{ d.name || d.code }}</text>
                <text class="device-sub">{{ deviceType(d.type) }} · {{ d.code }}</text>
              </view>
              <view class="device-actions">
                <text class="device-status">{{ deviceStatusLabel(d.assignmentStatus || d.status) }}</text>
                <text class="release" v-if="d.assignmentId" @click="releaseDevice(d)">{{ $t('boss.license.release') }}</text>
              </view>
            </view>
            <view class="empty" v-if="!devices.length">{{ $t('boss.license.noDevices') }}</view>
          </view>
        </view>

        <view class="section" v-if="diagnostics && diagnostics.deploymentMode === 'offline'">
          <view class="section-head">
            <text class="section-title">{{ $t('boss.license.backupTitle') }}</text>
            <text class="section-sub">{{ $t('boss.license.backupHint') }}</text>
          </view>
          <button class="import-btn" :disabled="backingUp" @click="backupNow">
            {{ backingUp ? $t('boss.license.backingUp') : $t('boss.license.backupNow') }}
          </button>
          <text class="backup-result" v-if="backupMessage">{{ backupMessage }}</text>
          <text class="backup-result" v-if="backupReportText">{{ backupReportText }}</text>
        </view>

        <view class="section" v-if="diagnostics && diagnostics.deploymentMode === 'offline'">
          <view class="section-head">
            <text class="section-title">{{ $t('boss.license.offlineImport') }}</text>
            <text class="section-sub">{{ $t('boss.license.offlineHelp') }}</text>
          </view>
          <button class="import-btn" :disabled="requestingCode" @click="copyRequestCode">
            {{ requestingCode ? $t('boss.license.requestingCode') : $t('boss.license.requestCode') }}
          </button>
          <!-- #ifdef H5 -->
          <label class="file-pick">
            <input type="file" accept=".lic,.json,application/json" @change="onFilePicked" />
            <text>{{ $t('boss.license.chooseFile') }}</text>
          </label>
          <!-- #endif -->
          <textarea v-model="manualLicense" class="license-input" maxlength="-1"
            :placeholder="$t('boss.license.jsonPlaceholder')" />
          <button class="import-btn" :disabled="importing || !manualLicense.trim()" @click="importLicense">
            {{ importing ? $t('boss.license.importing') : $t('boss.license.import') }}
          </button>
        </view>

        <view class="foot-note">
          {{ $t('boss.license.footnote') }}
        </view>
      </template>
    </scroll-view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'

const ENTITLEMENT_NAME = {
  'base.trial': 'entTrial',
  'base.lifetime': 'entLifetime',
  scan_order: 'entScan',
  tablet_seat: 'entTablet',
  kds_seat: 'entKds'
}

export default {
  data() {
    return {
      loading: false,
      importing: false,
      renewing: false,
      requestingCode: false,
      backingUp: false,
      backupMessage: '',
      backupReport: null,
      backupTimer: null,
      error: '',
      summary: null,
      diagnostics: null,
      manualLicense: ''
    }
  },
  computed: {
    status() { return (this.summary && this.summary.status) || 'not_activated' },
    statusText() {
      const keys = {
        not_activated: 'statusNotActivated',
        active: 'statusActive',
        grace: 'statusGrace',
        expired: 'statusExpired',
        suspended: 'statusSuspended',
        revoked: 'statusRevoked'
      }
      return keys[this.status] ? this.$t('boss.license.' + keys[this.status]) : this.status
    },
    statusClass() { return this.status === 'active' ? 'ok' : (this.status === 'grace' ? 'warn' : 'bad') },
    source() { return (this.summary && this.summary.entitlements) || {} },
    softwareLabel() {
      if (this.source['base.lifetime']) return this.$t('boss.license.softwareLifetime')
      if (this.source['base.trial']) return this.$t('boss.license.softwareTrial')
      return this.$t('boss.license.softwareNone')
    },
    modeLabel() {
      return this.diagnostics && this.diagnostics.deploymentMode === 'offline'
        ? this.$t('boss.license.modeOffline')
        : this.$t('boss.license.modeOnline')
    },
    baseDays() {
      const e = this.source['base.trial']
      return e ? this.daysLeft(e.validUntil) : null
    },
    usedSeats() { return (this.diagnostics && this.diagnostics.usedSeats) || {} },
    devices() { return (this.diagnostics && this.diagnostics.devices) || [] },
    rental() { return (this.summary && this.summary.rental) || {} },
    rentalStatusText() {
      const keys = {
        active: 'rentalActive',
        grace: 'rentalGrace',
        pending: 'rentalPending',
        expired: 'rentalExpired'
      }
      return keys[this.rental.status] ? this.$t('boss.license.' + keys[this.rental.status]) : this.$t('boss.license.rentalNone')
    },
    backupReportText() {
      if (!this.backupReport) return ''
      return this.backupReport.ok
        ? this.$t('boss.license.backupSuccess', { container: this.backupReport.container || '' })
        : this.$t('boss.license.backupFailed')
    },
    entitlements() {
      return Object.keys(this.source).map((code) => {
        const e = this.source[code]
        return {
          code,
          name: ENTITLEMENT_NAME[code] ? this.$t('boss.license.' + ENTITLEMENT_NAME[code]) : code,
          detail: code === 'scan_order'
            ? (e.validUntil ? this.$t('boss.license.expiresAtDetail', { date: e.validUntil }) : this.$t('boss.license.annualEntitlement'))
            : (code.endsWith('_seat')
              ? this.$t('boss.license.permanentQuantity', { count: e.quantity || 0 })
              : this.$t('boss.license.permanentLicense')),
          statusText: this.entStatusText(e.status),
          statusClass: e.status === 'active' ? 'ok' : (e.status === 'grace' ? 'warn' : 'bad')
        }
      })
    }
  },
  onLoad() { this.loadData() },
  onUnload() {
    if (this.backupTimer) { clearInterval(this.backupTimer); this.backupTimer = null }
  },
  onPullDownRefresh() {
    this.loadData().finally(() => uni.stopPullDownRefresh())
  },
  methods: {
    async loadData() {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const [summary, diagnostics] = await Promise.all([
          boss.licenseSummary(),
          boss.licenseDiagnostics()
        ])
        this.summary = summary || null
        this.diagnostics = diagnostics || null
        // Cloud deployments return E_BACKUP_OFFLINE_ONLY; keep the license
        // page usable and simply hide the offline backup section.
        try {
          const backupStatus = await boss.backupStatus()
          this.backupReport = (backupStatus && backupStatus.report) || null
        } catch (e) {
          this.backupReport = null
        }
      } catch (e) {
        this.error = (e && (e.message || e.errorCode)) || this.$t('boss.license.loginConnectionError')
      } finally {
        this.loading = false
      }
    },
    async backupNow() {
      if (this.backingUp) return
      this.backingUp = true
      this.backupMessage = ''
      try {
        const startedAt = Date.now()
        await boss.backupNow()
        this.backupMessage = this.$t('boss.license.backupQueued')
        this.pollBackupStatus(0, startedAt)
      } catch (e) {
        this.backupMessage = (e && (e.message || e.errorCode)) || this.$t('boss.license.backupFailed')
      } finally {
        this.backingUp = false
      }
    },
    pollBackupStatus(attempt, startedAt) {
      if (this.backupTimer) clearInterval(this.backupTimer)
      if (attempt >= 30) {
        this.backupMessage = this.$t('boss.license.backupStillRunning')
        return
      }
      this.backupTimer = setInterval(async () => {
        try {
          const status = await boss.backupStatus()
          const reportAt = status && status.report && status.report.at
            ? new Date(status.report.at).getTime()
            : 0
          if (status && status.available && status.report && reportAt >= startedAt - 2000) {
            this.backupReport = status.report
            this.backupMessage = ''
            clearInterval(this.backupTimer)
            this.backupTimer = null
            return
          }
        } catch (e) { /* keep polling until the timeout */ }
        attempt += 1
        if (attempt >= 30) {
          clearInterval(this.backupTimer)
          this.backupTimer = null
          this.backupMessage = this.$t('boss.license.backupStillRunning')
        }
      }, 2000)
    },
    daysLeft(until) {
      if (!until) return null
      const end = new Date(String(until).replace(' ', 'T')).getTime()
      if (!isFinite(end)) return null
      return Math.max(0, Math.ceil((end - Date.now()) / 86400000))
    },
    quantity(code) {
      return (this.source[code] && this.source[code].quantity) || 0
    },
    entStatusText(status) {
      const keys = {
        active: 'entActive',
        grace: 'entGrace',
        expired: 'entExpired',
        revoked: 'entRevoked',
        suspended: 'entSuspended'
      }
      return keys[status] ? this.$t('boss.license.' + keys[status]) : status
    },
    deviceStatusLabel(status) {
      const keys = {
        active: 'deviceAssigned',
        assigned: 'deviceAssigned',
        inactive: 'deviceUnassigned',
        unassigned: 'deviceUnassigned',
        已分配: 'deviceAssigned',
        未分配: 'deviceUnassigned'
      }
      return keys[status] ? this.$t('boss.license.' + keys[status]) : status
    },
    deviceType(type) {
      const keys = { tablet: 'deviceTablet', kds: 'deviceKds', cashier: 'deviceCashier' }
      return keys[type] ? this.$t('boss.license.' + keys[type]) : type
    },
    copyInstallationId() {
      uni.setClipboardData({ data: this.diagnostics.installationId })
    },
    releaseDevice(device) {
      uni.showModal({
        title: this.$t('boss.license.releaseTitle'),
        content: this.$t('boss.license.releaseConfirm'),
        success: async ({ confirm }) => {
          if (!confirm) return
          try {
            await boss.licenseDeviceRelease(device.assignmentId)
            uni.showToast({ title: this.$t('boss.license.released'), icon: 'none' })
            await this.loadData()
          } catch (e) {
            this.error = (e && (e.message || e.errorCode)) || this.$t('boss.license.releaseFailed')
          }
        }
      })
    },
    async onFilePicked(e) {
      const file = e && e.target && e.target.files && e.target.files[0]
      if (!file) return
      if (file.size > 2 * 1024 * 1024) {
        uni.showToast({ title: this.$t('boss.license.fileTooLarge'), icon: 'none' })
        return
      }
      const reader = new FileReader()
      reader.onload = () => { this.manualLicense = String(reader.result || '') }
      reader.readAsText(file, 'utf-8')
    },
    async importLicense() {
      const text = this.manualLicense.trim()
      if (!text || this.importing) return
      let license
      try { license = JSON.parse(text) } catch (e) {
        uni.showToast({ title: this.$t('boss.license.jsonInvalid'), icon: 'none' })
        return
      }
      this.importing = true
      try {
        await boss.licenseImport(license, this.diagnostics && this.diagnostics.hardwareFingerprintComponents)
        uni.showToast({ title: this.$t('boss.license.importSuccess'), icon: 'none' })
        this.manualLicense = ''
        await this.loadData()
      } catch (e) {
        uni.showModal({
          title: this.$t('boss.license.importFailed'),
          content: (e && (e.message || e.errorCode)) || this.$t('boss.license.invalidLicense'),
          showCancel: false
        })
      } finally {
        this.importing = false
      }
    },
    async renewRental() {
      if (this.renewing) return
      this.renewing = true
      try {
        await boss.licenseRental()
        uni.showToast({ title: this.$t('boss.license.renewSuccess'), icon: 'none' })
        await this.loadData()
      } catch (e) {
        uni.showModal({
          title: this.$t('boss.license.renewFailed'),
          content: (e && (e.message || e.errorCode)) || this.$t('boss.license.vendorConfigError'),
          showCancel: false
        })
      } finally {
        this.renewing = false
      }
    },
    async copyRequestCode() {
      if (this.requestingCode) return
      this.requestingCode = true
      try {
        const result = await boss.licenseRequestCode(
          this.diagnostics && this.diagnostics.hardwareFingerprintComponents
        )
        uni.setClipboardData({
          data: result.requestCode,
          success: () => uni.showToast({ title: this.$t('boss.license.requestCopied'), icon: 'none' })
        })
      } catch (e) {
        this.error = (e && (e.message || e.errorCode)) || this.$t('boss.license.requestFailed')
      } finally {
        this.requestingCode = false
      }
    },
    goBack() {
      const pages = getCurrentPages()
      pages.length > 1 ? uni.navigateBack() : uni.reLaunch({ url: '/pages/boss/settings/settings' })
    }
  }
}
</script>

<style scoped>
.license-page { min-height: 100vh; background: #f4f6fa; }
.topbar { position: sticky; top: 0; z-index: 5; height: 56px; padding: 12px 16px 0; box-sizing: border-box; background: #fff; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #eef1f6; }
.back { width: 56px; font-size: 28px; color: #1f2937; }.title { font-size: 17px; font-weight: 800; color: #111827; }.refresh { width: 56px; text-align: right; font-size: 13px; color: #2563eb; }
.body { height: calc(100vh - 56px); padding: 14px 14px 30px; box-sizing: border-box; }
.hero { display: flex; align-items: center; padding: 20px; border-radius: 16px; background: #fff; color: #111827; box-shadow: 0 4px 16px rgba(31,41,55,.07); border-left: 5px solid #2563eb; }
.hero.warn { border-left-color: #f59e0b; }.hero.bad { border-left-color: #ef4444; }.hero-icon { width: 50px; height: 50px; border-radius: 14px; background: #eff4ff; color: #2563eb; display: flex; align-items: center; justify-content: center; }
.hero-main { flex: 1; margin-left: 14px; display: flex; flex-direction: column; }.hero-status { font-size: 20px; font-weight: 800; }.hero-sub { margin-top: 5px; color: #6b7280; font-size: 13px; }.days { display: flex; align-items: baseline; }.days-num { font-size: 34px; font-weight: 900; color: #2563eb; }.days-label { margin-left: 3px; color: #6b7280; }
.section { margin-top: 16px; padding: 16px; border-radius: 14px; background: #fff; }.section-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }.section-title { font-size: 16px; font-weight: 800; }.section-sub { font-size: 12px; color: #9ca3af; }
.ent-row,.device-row { min-height: 58px; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #f0f2f6; }.ent-row:last-child,.device-row:last-child { border-bottom: 0; }.ent-main,.device-main { display: flex; flex-direction: column; }.ent-name,.device-name { font-size: 14px; font-weight: 700; }.ent-sub,.device-sub { margin-top: 3px; font-size: 12px; color: #8b94a5; }.ent-status,.device-status { font-size: 12px; color: #10b981; }.ent-status.warn { color: #f59e0b; }.ent-status.bad { color: #ef4444; }
.kv { display: flex; justify-content: space-between; padding: 9px 0; font-size: 13px; color: #6b7280; }.mono { max-width: 64%; text-align: right; font-family: Consolas, monospace; word-break: break-all; color: #374151; }.copy { color: #2563eb; text-align: right; font-size: 12px; }
.seat-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 10px; }.seat-card { padding: 14px; border-radius: 10px; background: #f7f9fc; }.seat-title { color: #6b7280; font-size: 13px; }.seat-num { display: block; margin-top: 5px; font-size: 27px; font-weight: 900; }.seat-total { font-size: 13px; color: #9ca3af; font-weight: 500; }
.device-actions { display: flex; align-items: center; gap: 10px; }.release { color: #ef4444; font-size: 12px; }.empty { padding: 22px 0; text-align: center; color: #9ca3af; font-size: 13px; }
.file-pick { display: flex; justify-content: center; margin: 8px 0 12px; padding: 10px; border: 1px dashed #9db7f4; border-radius: 10px; color: #2563eb; font-size: 13px; }.file-pick input { display: none; }.license-input { width: 100%; height: 150px; padding: 10px; box-sizing: border-box; background: #f7f9fc; border-radius: 10px; font-size: 12px; }.import-btn { margin-top: 12px; border-radius: 10px; background: #2563eb; color: #fff; font-size: 14px; }.import-btn[disabled] { opacity: .45; }.backup-result { display: block; margin-top: 8px; color: #4b5563; font-size: 12px; line-height: 1.5; word-break: break-all; }.foot-note { padding: 18px 8px; color: #9ca3af; font-size: 11px; line-height: 1.6; text-align: center; }
.error-card { padding: 24px 18px; border-radius: 14px; background: #fff; text-align: center; }.err-title { font-size: 16px; font-weight: 800; color: #ef4444; }.err-sub { display: block; margin-top: 8px; color: #6b7280; font-size: 13px; }.retry { margin-top: 16px; border-radius: 9px; background: #2563eb; color: white; }
</style>
