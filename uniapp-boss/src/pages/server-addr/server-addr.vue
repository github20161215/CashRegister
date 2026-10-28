<template>
  <view class="sa-page">
    <view class="sa-nav">
      <text class="sa-back" @click="goBack">‹</text>
      <text class="sa-title">{{ $t('serverAddr.title') }}</text>
      <text class="sa-status" :class="online ? 'ok' : 'no'">{{ online ? $t('serverAddr.connected') : $t('serverAddr.disconnected') }}</text>
    </view>

    <scroll-view class="sa-body" scroll-y>
      <view class="sa-cur">
        <view class="sa-cur-line">{{ $t('serverAddr.currentAddress') }}<text class="sa-strong">{{ base || $t('serverAddr.notSet') }}</text></view>
        <view class="sa-cur-sub">{{ lastShop.name ? $t('serverAddr.lastShop', { shop: lastShop.name }) : $t('serverAddr.noLastShop') }}</view>
      </view>

      <view class="sa-sec">① {{ $t('serverAddr.history') }}</view>
      <view class="sa-empty" v-if="!cands.length">{{ $t('serverAddr.noHistory') }}</view>
      <view class="sa-item" v-for="it in cands" :key="it.url" :class="{ now: isNow(it.url) }">
        <view class="sa-item-m">
          <view class="sa-url">{{ it.url }}</view>
          <view class="sa-shop">{{ it.shop || '' }}{{ isNow(it.url) ? $t('serverAddr.inUse') : '' }}</view>
        </view>
        <button class="sa-btn sm" v-if="!isNow(it.url)" @click="pick(it.url, it.shop)">{{ $t('serverAddr.switch') }}</button>
      </view>

      <view class="sa-sec">② {{ $t('serverAddr.manualFull') }}</view>
      <input class="sa-in" v-model="input" :placeholder="$t('serverAddr.exampleUrl')" placeholder-class="sa-ph" />
      <view class="sa-row">
        <button class="sa-btn" :disabled="testing" @click="doTest">{{ testing ? $t('serverAddr.testing') : $t('serverAddr.testConnection') }}</button>
        <text class="sa-tip" :class="testOk === true ? 'ok' : (testOk === false ? 'err' : '')">{{ testTip }}</text>
      </view>

      <view class="sa-sec">{{ $t('serverAddr.managerVerify') }}</view>
      <input class="sa-in" v-model="emp" :placeholder="$t('serverAddr.employeeNo')" placeholder-class="sa-ph" />
      <input class="sa-in" v-model="pwd" password :placeholder="$t('serverAddr.password')" placeholder-class="sa-ph" />

      <view class="sa-actions">
        <button class="sa-btn primary" :disabled="busy" @click="pick(input, '')">{{ busy ? $t('serverAddr.applying') : $t('serverAddr.applyConnect') }}</button>
        <button class="sa-btn" :disabled="busy" @click="doRestore">{{ $t('serverAddr.restoreDefault') }}</button>
      </view>
      <view class="sa-tip" :class="msgCls">{{ message }}</view>

      <view class="sa-sec">{{ $t('serverAddr.qrTitle') }}</view>
      <view class="sa-qr">
        <image v-if="qrDataUrl" :src="qrDataUrl" class="sa-qr-img" mode="aspectFit" />
        <view class="sa-qr-m">
          <view class="sa-url">{{ base }}</view>
          <view class="sa-tip" style="margin-left:0">{{ $t('serverAddr.qrHint') }}</view>
        </view>
      </view>

      <view class="sa-foot">
        {{ $t('serverAddr.notice') }}
      </view>
    </scroll-view>
  </view>
</template>

<script>
import nr from '@/utils/netResolver.js'
import QRCode from 'qrcode'

// 本端标识：'kds' | 'boss' | 'waiter'（唯一的三端差异：改完后回哪个登录页）
const END = 'boss'

export default {
  data() {
    return {
      base: '',
      lastShop: { code: '', name: '' },
      cands: [],
      input: '',
      emp: '',
      pwd: '',
      testing: false,
      busy: false,
      online: false,
      testOk: null,
      testTip: '',
      message: '',
      qrDataUrl: ''
    }
  },
  computed: {
    msgCls() { return /失败|错误|无法|请|fail|error|unable|required/i.test(this.message) ? 'err' : (/已|成功|success|connected/i.test(this.message) ? 'ok' : '') }
  },
  onLoad() {
    this.refresh()
    this.checkOnline()
    this.makeQr()
  },
  methods: {
    goBack() {
      // H5 刷新后页面栈只剩当前页，navigateBack 静默无效且 fail 不触发 → 先查栈深度
      if (getCurrentPages().length > 1) {
        uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/login/login' }) })
      } else {
        uni.reLaunch({ url: '/pages/login/login' })
      }
    },
    refresh() {
      this.base = nr.currentBase()
      this.lastShop = nr.getLastShop()
      this.cands = nr.getCandidates()
      if (!this.input) this.input = this.base
    },
    async checkOnline() {
      const r = await nr.probe(this.base, 2200)
      this.online = !!r.ok
    },
    // 生成「服务地址」二维码：其他设备扫码即可得到当前后端地址
    async makeQr() {
      try {
        this.qrDataUrl = await QRCode.toDataURL(this.base, { width: 220, margin: 1 })
      } catch (e) { /* 生成失败不影响其它功能 */ }
    },
    isNow(u) { return nr.baseKey(u) === nr.baseKey(this.base) },

    async doTest() {
      const url = nr.normalizeBase(this.input)
      if (!url) { this.testOk = false; this.testTip = this.$t('serverAddr.fillAddress'); return }
      this.testing = true
      this.testOk = null
      this.testTip = this.$t('serverAddr.testing')
      const r = await nr.probe(url)
      this.testing = false
      this.testOk = !!r.ok
      this.testTip = r.ok
        ? this.$t('serverAddr.connectedWith', { shop: r.shop || this.$t('serverAddr.shopFallback'), ms: r.ms })
        : this.$t('serverAddr.failedWith', { message: r.message || this.$t('serverAddr.disconnected') })
    },

    pick(url, shop) {
      const b = nr.normalizeBase(url)
      if (!b) { this.message = this.$t('serverAddr.fillAddress'); return }
      const tip = shop ? (this.$t('serverAddr.targetShop', { shop }) + '\n' + b) : b
      uni.showModal({
        title: this.$t('serverAddr.confirmSwitchTitle'),
        content: tip + '\n\n' + this.$t('serverAddr.confirmSwitchHelp'),
        confirmText: this.$t('serverAddr.confirmSwitch'),
        success: res => { if (res.confirm) this.applyBase(b) }
      })
    },

    // 应用：先 ping 通，再用店长账号在【新地址】上校验
    async applyBase(url) {
      if (this.busy) return
      this.busy = true
      this.message = ''
      try {
        const r = await nr.probe(url, 2500)
        if (!r.ok) { this.message = this.$t('serverAddr.failedWith', { message: r.message || this.$t('serverAddr.disconnected') }); return }

        const chk = await nr.managerCheck(url, this.emp, this.pwd)
        if (!chk.ok) { this.message = this.$t('serverAddr.failedWith', { message: chk.message }); return }

        const b = nr.applyBase(url)
        nr.addCandidate(b, r.shop, r.shopCode)
        this.base = b
        this.message = this.$t('serverAddr.switched', { url: b, shop: r.shop || this.$t('serverAddr.shopFallback') })
        uni.showToast({ title: this.$t('serverAddr.addressUpdated'), icon: 'none' })
        setTimeout(() => {
          uni.reLaunch({ url: END === 'kds' ? '/pages/login/login' : '/pages/common/login/login' })
        }, 1200)
      } finally {
        this.busy = false
      }
    },

    async doRestore() {
      if (this.busy) return
      this.busy = true
      this.message = this.$t('serverAddr.searching')
      try {
        const r = await nr.restoreDefault()
        if (!r) { this.message = this.$t('serverAddr.noCandidate'); return }
        this.input = r.url
        this.message = this.$t('serverAddr.foundAddress', { url: r.url, shop: r.shop || '' })
        uni.showToast({ title: this.$t('serverAddr.foundToast', { url: r.url }), icon: 'none' })
      } finally {
        this.busy = false
      }
    }
  }
}
</script>

<style scoped>
.sa-page { width: 100vw; height: 100vh; background: #F4F6FA; display: flex; flex-direction: column; }
.sa-nav { display: flex; align-items: center; padding: 14px 18px; background: #fff; border-bottom: 1px solid #EEF0F3; }
.sa-back { font-size: 26px; color: #4B5563; width: 34px; line-height: 1; }
.sa-title { flex: 1; font-size: 17px; font-weight: 600; color: #1F2937; }
.sa-status { font-size: 13px; padding: 3px 10px; border-radius: 10px; }
.sa-status.ok { color: #15803D; background: #EAF3DE; }
.sa-status.no { color: #B91C1C; background: #FCEBEB; }

.sa-body { flex: 1; padding: 16px 18px 40px; box-sizing: border-box; }
.sa-cur { background: #fff; border-radius: 12px; padding: 14px 16px; }
.sa-cur-line { font-size: 14px; color: #4B5563; word-break: break-all; }
.sa-strong { color: #111827; font-weight: 600; }
.sa-cur-sub { margin-top: 6px; font-size: 12px; color: #9AA3AF; }

.sa-sec { margin: 20px 0 10px; font-size: 13px; color: #6B7280; font-weight: 600; }
.sa-row { display: flex; align-items: center; flex-wrap: wrap; }
.sa-btn { background: #fff; border: 1px solid #D0D5DD; border-radius: 10px; color: #344054;
  font-size: 13px; padding: 0 18px; height: 38px; line-height: 38px; margin: 0; }
.sa-btn::after { border: none; }
.sa-btn.primary { background: #2563EB; border-color: #2563EB; color: #fff; }
.sa-btn.sm { height: 32px; line-height: 32px; font-size: 12px; padding: 0 14px; }
.sa-btn[disabled] { opacity: .5; }

.sa-item { display: flex; align-items: center; background: #fff; border-radius: 12px;
  padding: 12px 14px; margin-top: 10px; }
.sa-item.now { border: 1px solid #2563EB; }
.sa-item-m { flex: 1; min-width: 0; }
.sa-url { font-size: 14px; color: #111827; word-break: break-all; }
.sa-shop { margin-top: 4px; font-size: 12px; color: #9AA3AF; }
.sa-empty { font-size: 12px; color: #9AA3AF; }

.sa-in { background: #fff; border: 1px solid #E5E7EB; border-radius: 10px; height: 42px;
  padding: 0 14px; font-size: 14px; color: #111827; margin-bottom: 10px; }
.sa-ph { color: #B4B2A9; }

.sa-actions { display: flex; margin-top: 18px; }
.sa-actions .sa-btn { flex: 1; margin-right: 10px; }
.sa-actions .sa-btn:last-child { margin-right: 0; }

.sa-tip { font-size: 12px; color: #6B7280; margin-left: 10px; line-height: 1.5; }
.sa-tip.ok { color: #15803D; }
.sa-tip.err { color: #B91C1C; }
.sa-foot { margin-top: 22px; font-size: 12px; color: #9AA3AF; line-height: 1.7; }

.sa-qr { display: flex; align-items: center; background: #fff; border-radius: 12px; padding: 14px; }
.sa-qr-img { width: 120px; height: 120px; flex: none; }
.sa-qr-m { flex: 1; min-width: 0; margin-left: 14px; }
</style>
