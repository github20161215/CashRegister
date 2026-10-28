<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <text class="title">{{ $t('waiter.printSettings.title') }}</text>
      <view class="row right">
        <view class="sync-tag"><view class="sync-dot"></view><text>{{ $t('waiter.printSettings.synced') }}</text></view>
        <text class="link" @click="load">{{ $t('waiter.printSettings.refresh') }}</text>
      </view>
    </view>

    <view class="main">
      <!-- 左：打印机与开关 -->
      <view class="left-col">
        <text class="sec-title">{{ $t('waiter.printSettings.printerStatus') }}</text>
        <view class="panel">
          <view class="pr-row" v-for="(p, i) in printers" :key="i">
            <view class="pr-ico" :class="{ warn: p.queue > 0 }">🖨</view>
            <view class="col" style="flex:1; margin-left: 12px;">
              <text class="pr-name">{{ p.name }}</text>
              <text class="pr-sub">{{ printerTypeLabel(p.type) }} {{ p.address }} · {{ p.online ? $t('waiter.printSettings.online') : $t('waiter.printSettings.offline') }}<text v-if="p.queue > 0">{{ $t('waiter.printSettings.queueCount', { count: p.queue }) }}</text></text>
            </view>
            <switch :checked="p.enabled" @change="e => togglePrinter(i, e)" color="#2563EB" />
          </view>
          <view v-if="!printers.length" class="empty"><text>{{ $t('waiter.printSettings.noPrinters') }}</text></view>
        </view>

        <text class="sec-title">{{ $t('waiter.printSettings.printContent') }}</text>
        <view class="panel">
          <view class="sw-row" v-for="(s, i) in switches" :key="i">
            <view class="col" style="flex:1;">
              <text class="sw-name">{{ $t('waiter.printSettings.' + s.nameKey) }}</text>
              <text class="sw-sub">{{ $t('waiter.printSettings.' + s.subKey) }}</text>
            </view>
            <switch :checked="s.on" @change="e => s.on = e.detail.value" color="#2563EB" />
          </view>
        </view>

        <view class="notice">
          <text class="notice-ico">⚠️</text>
          <text class="notice-text">{{ $t('waiter.printSettings.notice') }}</text>
        </view>
      </view>

      <!-- 右：后厨小票预览 -->
      <view class="right-col">
        <text class="sec-title">{{ $t('waiter.printSettings.preview') }}</text>
        <view class="kds-receipt">
          <view class="kr-head">
            <text class="kr-table">{{ demoTable }}</text>
            <text class="kr-time">19:42</text>
          </view>
          <text class="kr-meta">{{ $t('waiter.printSettings.stationSoup') }} · {{ $t('waiter.printSettings.stationOrder', { orderNo: 'H5-1842' }) }}</text>
          <view class="kr-line"></view>
          <view class="kr-item" v-for="(it, i) in demoItems" :key="i">
            <text class="kr-name">{{ $t('waiter.printSettings.' + it.nameKey) }} <text class="kr-qty">×{{ it.qty }}</text></text>
            <text class="kr-spec" v-if="it.specKey">· {{ $t('waiter.printSettings.' + it.specKey) }}</text>
          </view>
          <view class="kr-line"></view>
          <text class="kr-meta">{{ $t('waiter.printSettings.operator', { name: user.name, employeeNo: user.employeeNo }) }}</text>
          <text class="kr-meta">{{ $t('waiter.printSettings.demoRemark') }}</text>
        </view>

        <view class="row" style="gap: 14px; margin-top: 18px;">
          <view class="btn-ghost act" @click="printTest"><text>{{ $t('waiter.printSettings.printTest') }}</text></view>
          <view class="btn-primary act" @click="save"><text>{{ $t('waiter.printSettings.save') }}</text></view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { printer } from '@/api/index.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      printers: [],
      switches: [
        { key: 'autoKitchen', nameKey: 'autoKitchen', subKey: 'autoKitchenHelp', on: true },
        { key: 'autoFront', nameKey: 'autoFront', subKey: 'autoFrontHelp', on: true },
        { key: 'addition', nameKey: 'addition', subKey: 'additionHelp', on: true },
        { key: 'return', nameKey: 'return', subKey: 'returnHelp', on: true }
      ],
      demoTable: 'A06',
      demoItems: [
        { nameKey: 'demoFish', qty: 1, specKey: 'demoFishSpec' },
        { nameKey: 'demoPot', qty: 1, specKey: '' }
      ]
    }
  },
  computed: {
    user() { return storage.user.get() || {} }
  },
  onLoad() {
    this.load()
  },
  methods: {
    async load() {
      try {
        const res = await printer.list()
        const list = (res && res.data && res.data.list) || (res && res.data) || []
        this.printers = (Array.isArray(list) ? list : []).map((p, i) => ({
          name: p.name || p.PrinterName || this.$t('waiter.printSettings.printerFallback', { index: i + 1 }),
          type: (p.address || p.Address || '').indexOf(':') > -1 ? '网口' : 'USB',
          address: p.address || p.Address || this.$t('waiter.printSettings.directCashier'),
          online: true,
          queue: 0,
          enabled: i < 2
        }))
      } catch (e) { console.error(e) }
    },
    togglePrinter(i, e) {
      this.printers[i].enabled = e.detail.value
    },
    printerTypeLabel(type) {
      if (type === '网口') return this.$t('waiter.printSettings.typeNetwork')
      if (type === 'USB') return this.$t('waiter.printSettings.typeUsb')
      return type
    },
    printTest() {
      uni.showToast({ title: this.$t('waiter.printSettings.testSent'), icon: 'success' })
    },
    save() {
      uni.setStorageSync('print_settings', {
        printers: this.printers.map(p => ({ name: p.name, enabled: p.enabled })),
        switches: this.switches
      })
      uni.showToast({ title: this.$t('waiter.printSettings.saved'), icon: 'success' })
    },
    goBack() { uni.navigateBack() }
  }
}
</script>

<style scoped>
.page { width: 100vw; height: 100vh; display: flex; flex-direction: column; background: #F4F6FA; }
.topbar { background: #fff; padding: 12px 20px; display: flex; align-items: center; gap: 14px; }
.back {
  width: 34px; height: 34px; border-radius: 50%;
  background: #F4F6FA; color: #475569;
  display: flex; align-items: center; justify-content: center;
  font-size: 22px; font-weight: 600;
}
.title { font-size: 18px; font-weight: 700; }
.right { margin-left: auto; gap: 16px; }
.sync-tag { display: flex; align-items: center; gap: 6px; font-size: 13px; color: #0D9488; }
.sync-dot { width: 8px; height: 8px; border-radius: 50%; background: #10B981; }
.link { font-size: 14px; color: #2563EB; }

.main { flex: 1; display: flex; gap: 16px; padding: 14px 20px; overflow: hidden; }
.left-col { flex: 1.3; overflow-y: auto; }
.sec-title { font-size: 14px; font-weight: 700; color: #111827; margin: 8px 0; }
.panel { background: #fff; border-radius: 14px; padding: 6px 16px; margin-bottom: 10px; }
.pr-row { display: flex; align-items: center; padding: 12px 0; border-bottom: 1px solid #F1F4F9; }
.pr-row:last-child { border-bottom: none; }
.pr-ico {
  width: 36px; height: 36px; border-radius: 10px; background: #D1FAE5;
  display: flex; align-items: center; justify-content: center; font-size: 16px;
}
.pr-ico.warn { background: #FEF3C7; }
.pr-name { font-size: 14px; font-weight: 600; }
.pr-sub { font-size: 12px; color: #8A94A6; margin-top: 2px; }
.sw-row { display: flex; align-items: center; padding: 10px 0; border-bottom: 1px solid #F1F4F9; }
.sw-row:last-child { border-bottom: none; }
.sw-name { font-size: 14px; font-weight: 600; }
.sw-sub { font-size: 12px; color: #8A94A6; margin-top: 2px; }
.empty { padding: 30px 0; text-align: center; color: #8A94A6; font-size: 13px; }
.notice {
  background: #EFF5FF; border-radius: 12px; padding: 14px 16px;
  display: flex; gap: 10px; margin-top: 6px;
}
.notice-ico { font-size: 13px; }
.notice-text { flex: 1; font-size: 13px; color: #1E50A0; line-height: 1.7; }

.right-col { flex: 1; overflow-y: auto; }
.kds-receipt { background: #fff; border-radius: 14px; padding: 18px 20px; }
.kr-head { display: flex; justify-content: space-between; align-items: center; }
.kr-table { font-size: 22px; font-weight: 700; }
.kr-time { font-size: 15px; font-weight: 600; color: #374151; }
.kr-meta { font-size: 12px; color: #8A94A6; margin-top: 6px; }
.kr-line { border-top: 1px dashed #E1E6EF; margin: 12px 0; }
.kr-item { padding: 5px 0; }
.kr-name { font-size: 15px; font-weight: 700; color: #111827; }
.kr-qty { color: #DC2626; }
.kr-spec { display: block; font-size: 12px; color: #DC2626; margin-top: 2px; }
.act { flex: 1; height: 50px; }
</style>
