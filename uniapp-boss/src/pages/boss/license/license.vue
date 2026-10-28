<template>
  <view class="license-page">
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <text class="title">授权中心</text>
      <view class="refresh" @click="loadData">{{ loading ? '刷新中' : '刷新' }}</view>
    </view>

    <scroll-view scroll-y class="body">
      <view v-if="error" class="error-card">
        <text class="err-title">授权状态读取失败</text>
        <text class="err-sub">{{ error }}</text>
        <button class="retry" @click="loadData">重试</button>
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
            <text class="days-label">天</text>
          </view>
        </view>

        <view class="section">
          <view class="section-head">
            <text class="section-title">授权权益</text>
            <text class="section-sub">点数按已激活设备计算</text>
          </view>
          <view class="ent-list">
            <view class="ent-row" v-for="e in entitlements" :key="e.code">
              <view class="ent-main">
                <text class="ent-name">{{ e.name }}</text>
                <text class="ent-sub">{{ e.detail }}</text>
              </view>
              <text class="ent-status" :class="e.statusClass">{{ e.statusText }}</text>
            </view>
            <view class="empty" v-if="!entitlements.length">尚未导入有效许可证</view>
          </view>
        </view>

        <view class="section" v-if="diagnostics">
          <view class="section-head">
            <text class="section-title">安装信息</text>
            <text class="section-sub">{{ diagnostics.deploymentMode === 'offline' ? '离线部署' : '在线部署' }}</text>
          </view>
          <view class="kv"><text>安装 ID</text><text class="mono">{{ diagnostics.installationId || '在线门店无需填写' }}</text></view>
          <view class="kv"><text>授权作用域</text><text class="mono">{{ diagnostics.scope }}</text></view>
          <view class="kv"><text>强制验权</text><text>{{ diagnostics.enforcementEnabled ? '已开启' : '未开启' }}</text></view>
          <view class="copy" v-if="diagnostics.installationId" @click="copyInstallationId">复制安装 ID</view>
        </view>

        <view class="section" v-if="diagnostics && diagnostics.deploymentMode === 'cloud'">
          <view class="section-head">
            <text class="section-title">在线授权租约</text>
            <text class="section-sub">{{ rentalStatusText }}</text>
          </view>
          <view class="kv"><text>最近续约</text><text>{{ rental.issuedAt || '—' }}</text></view>
          <view class="kv"><text>租约到期</text><text>{{ rental.expiresAt || '—' }}</text></view>
          <view class="kv"><text>宽限截止</text><text>{{ rental.graceUntil || '—' }}</text></view>
          <button class="import-btn" :disabled="renewing" @click="renewRental">
            {{ renewing ? '续约中…' : '立即续约' }}
          </button>
        </view>

        <view class="section">
          <view class="section-head">
            <text class="section-title">设备点位</text>
            <text class="section-sub">平板和 KDS 永久点位</text>
          </view>
          <view class="seat-grid">
            <view class="seat-card">
              <text class="seat-title">平板端</text>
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
                <text class="device-status">{{ d.assignmentStatus || d.status }}</text>
                <text class="release" v-if="d.assignmentId" @click="releaseDevice(d)">释放</text>
              </view>
            </view>
            <view class="empty" v-if="!devices.length">暂无已登记设备</view>
          </view>
        </view>

        <view class="section" v-if="diagnostics && diagnostics.deploymentMode === 'offline'">
          <view class="section-head">
            <text class="section-title">导入离线许可证</text>
            <text class="section-sub">基础 / 续费 / 吊销文件</text>
          </view>
          <button class="import-btn" :disabled="requestingCode" @click="copyRequestCode">
            {{ requestingCode ? '生成中…' : '生成安装/续费申请码' }}
          </button>
          <!-- #ifdef H5 -->
          <label class="file-pick">
            <input type="file" accept=".lic,.json,application/json" @change="onFilePicked" />
            <text>选择许可证文件</text>
          </label>
          <!-- #endif -->
          <textarea v-model="manualLicense" class="license-input" maxlength="-1"
            placeholder="也可以粘贴许可证 JSON" />
          <button class="import-btn" :disabled="importing || !manualLicense.trim()" @click="importLicense">
            {{ importing ? '导入中…' : '导入许可证' }}
          </button>
        </view>

        <view class="foot-note">
          许可证由厂商签发。任何提示“免费解锁”“修改 JSON 延期”的方式均无效。
        </view>
      </template>
    </scroll-view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'

const ENTITLEMENT_NAME = {
  'base.trial': '软件试用',
  'base.lifetime': '软件终身版',
  scan_order: '扫码点餐',
  tablet_seat: '平板端点位',
  kds_seat: 'KDS 点位'
}

export default {
  data() {
    return {
      loading: false,
      importing: false,
      renewing: false,
      requestingCode: false,
      error: '',
      summary: null,
      diagnostics: null,
      manualLicense: ''
    }
  },
  computed: {
    status() { return (this.summary && this.summary.status) || 'not_activated' },
    statusText() {
      return {
        not_activated: '尚未激活',
        active: '授权正常',
        grace: '已进入宽限期',
        expired: '授权已到期',
        suspended: '授权已暂停',
        revoked: '授权已撤销'
      }[this.status] || this.status
    },
    statusClass() { return this.status === 'active' ? 'ok' : (this.status === 'grace' ? 'warn' : 'bad') },
    source() { return (this.summary && this.summary.entitlements) || {} },
    softwareLabel() {
      if (this.source['base.lifetime']) return '终身版'
      if (this.source['base.trial']) return '7 天试用版'
      return '未导入基础授权'
    },
    modeLabel() { return this.diagnostics && this.diagnostics.deploymentMode === 'offline' ? '离线版' : '在线版' },
    baseDays() {
      const e = this.source['base.trial']
      return e ? this.daysLeft(e.validUntil) : null
    },
    usedSeats() { return (this.diagnostics && this.diagnostics.usedSeats) || {} },
    devices() { return (this.diagnostics && this.diagnostics.devices) || [] },
    rental() { return (this.summary && this.summary.rental) || {} },
    rentalStatusText() {
      return {
        active: '租约有效',
        grace: '断网宽限期',
        pending: '尚未生效',
        expired: '租约已过期'
      }[this.rental.status] || '尚未续约'
    },
    entitlements() {
      return Object.keys(this.source).map((code) => {
        const e = this.source[code]
        return {
          code,
          name: ENTITLEMENT_NAME[code] || code,
          detail: code === 'scan_order' ? (e.validUntil ? '到期 ' + e.validUntil : '年度权益') :
            (code.endsWith('_seat') ? '永久 · ' + (e.quantity || 0) + ' 个' : '永久授权'),
          statusText: this.entStatusText(e.status),
          statusClass: e.status === 'active' ? 'ok' : (e.status === 'grace' ? 'warn' : 'bad')
        }
      })
    }
  },
  onLoad() { this.loadData() },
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
      } catch (e) {
        this.error = (e && (e.message || e.errorCode)) || '请检查登录状态和后端连接'
      } finally {
        this.loading = false
      }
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
      return { active: '有效', grace: '宽限期', expired: '已到期', revoked: '已撤销', suspended: '已暂停' }[status] || status
    },
    deviceType(type) { return { tablet: '平板端', kds: 'KDS', cashier: '收银端' }[type] || type },
    copyInstallationId() {
      uni.setClipboardData({ data: this.diagnostics.installationId })
    },
    releaseDevice(device) {
      uni.showModal({
        title: '释放设备点位',
        content: '释放后该设备将不能继续使用对应权益，确定继续？',
        success: async ({ confirm }) => {
          if (!confirm) return
          try {
            await boss.licenseDeviceRelease(device.assignmentId)
            uni.showToast({ title: '点位已释放', icon: 'none' })
            await this.loadData()
          } catch (e) {
            this.error = (e && (e.message || e.errorCode)) || '释放失败'
          }
        }
      })
    },
    async onFilePicked(e) {
      const file = e && e.target && e.target.files && e.target.files[0]
      if (!file) return
      if (file.size > 2 * 1024 * 1024) {
        uni.showToast({ title: '许可证文件不能超过 2MB', icon: 'none' })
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
        uni.showToast({ title: '许可证 JSON 格式错误', icon: 'none' })
        return
      }
      this.importing = true
      try {
        await boss.licenseImport(license, this.diagnostics && this.diagnostics.hardwareFingerprintComponents)
        uni.showToast({ title: '许可证导入成功', icon: 'none' })
        this.manualLicense = ''
        await this.loadData()
      } catch (e) {
        uni.showModal({
          title: '导入失败',
          content: (e && (e.message || e.errorCode)) || '许可证无效',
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
        uni.showToast({ title: '租约已续约', icon: 'none' })
        await this.loadData()
      } catch (e) {
        uni.showModal({
          title: '续约失败',
          content: (e && (e.message || e.errorCode)) || '请检查厂商授权服务配置和网络',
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
          success: () => uni.showToast({ title: '申请码已复制', icon: 'none' })
        })
      } catch (e) {
        this.error = (e && (e.message || e.errorCode)) || '申请码生成失败'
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
.file-pick { display: flex; justify-content: center; margin: 8px 0 12px; padding: 10px; border: 1px dashed #9db7f4; border-radius: 10px; color: #2563eb; font-size: 13px; }.file-pick input { display: none; }.license-input { width: 100%; height: 150px; padding: 10px; box-sizing: border-box; background: #f7f9fc; border-radius: 10px; font-size: 12px; }.import-btn { margin-top: 12px; border-radius: 10px; background: #2563eb; color: #fff; font-size: 14px; }.import-btn[disabled] { opacity: .45; }.foot-note { padding: 18px 8px; color: #9ca3af; font-size: 11px; line-height: 1.6; text-align: center; }
.error-card { padding: 24px 18px; border-radius: 14px; background: #fff; text-align: center; }.err-title { font-size: 16px; font-weight: 800; color: #ef4444; }.err-sub { display: block; margin-top: 8px; color: #6b7280; font-size: 13px; }.retry { margin-top: 16px; border-radius: 9px; background: #2563eb; color: white; }
</style>
