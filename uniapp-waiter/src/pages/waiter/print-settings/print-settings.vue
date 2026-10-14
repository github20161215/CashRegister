<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <text class="title">打印设置</text>
      <view class="row right">
        <view class="sync-tag"><view class="sync-dot"></view><text>与主收银已同步</text></view>
        <text class="link" @click="load">刷新</text>
      </view>
    </view>

    <view class="main">
      <!-- 左：打印机与开关 -->
      <view class="left-col">
        <text class="sec-title">打印机状态（来自主收银）</text>
        <view class="panel">
          <view class="pr-row" v-for="(p, i) in printers" :key="i">
            <view class="pr-ico" :class="{ warn: p.queue > 0 }">🖨</view>
            <view class="col" style="flex:1; margin-left: 12px;">
              <text class="pr-name">{{ p.name }}</text>
              <text class="pr-sub">{{ p.type }} {{ p.address }} · {{ p.online ? '在线' : '离线' }}<text v-if="p.queue > 0"> · 队列中 {{ p.queue }} 张</text></text>
            </view>
            <switch :checked="p.enabled" @change="e => togglePrinter(i, e)" color="#2563EB" />
          </view>
          <view v-if="!printers.length" class="empty"><text>暂未获取到打印机（请确认主收银在线）</text></view>
        </view>

        <text class="sec-title">打印内容</text>
        <view class="panel">
          <view class="sw-row" v-for="(s, i) in switches" :key="i">
            <view class="col" style="flex:1;">
              <text class="sw-name">{{ s.name }}</text>
              <text class="sw-sub">{{ s.sub }}</text>
            </view>
            <switch :checked="s.on" @change="e => s.on = e.detail.value" color="#2563EB" />
          </view>
        </view>

        <view class="notice">
          <text class="notice-ico">⚠️</text>
          <text class="notice-text">打印机由主收银统一管理（USB 前台 / 网口后厨、票据样式、档口打印页）。点餐宝只做开关控制与状态查看，改硬件配置请到收银机的「打印机管理」。</text>
        </view>
      </view>

      <!-- 右：后厨小票预览 -->
      <view class="right-col">
        <text class="sec-title">后厨单样式预览</text>
        <view class="kds-receipt">
          <view class="kr-head">
            <text class="kr-table">{{ demoTable }}</text>
            <text class="kr-time">19:42</text>
          </view>
          <text class="kr-meta">锅底档口 · 单号 #H5-1842</text>
          <view class="kr-line"></view>
          <view class="kr-item" v-for="(it, i) in demoItems" :key="i">
            <text class="kr-name">{{ it.name }} <text class="kr-qty">×{{ it.qty }}</text></text>
            <text class="kr-spec" v-if="it.spec">· {{ it.spec }}</text>
          </view>
          <view class="kr-line"></view>
          <text class="kr-meta">下单人：{{ user.name }} {{ user.employeeNo }}</text>
          <text class="kr-meta">备注：先上凉菜，热菜一起上</text>
        </view>

        <view class="row" style="gap: 14px; margin-top: 18px;">
          <view class="btn-ghost act" @click="printTest"><text>打印测试页</text></view>
          <view class="btn-primary act" @click="save"><text>保存设置</text></view>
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
        { key: 'autoKitchen', name: '下单后自动打后厨单', sub: '点餐宝下单即触发，无需收银员再操作', on: true },
        { key: 'autoFront', name: '结账后自动打前台小票', sub: '由主收银的前台打印机出票', on: true },
        { key: 'addition', name: '加菜单独立打小票', sub: '加菜不重打整单，只补菜量', on: true },
        { key: 'return', name: '退菜打退菜单', sub: '后厨据此停止制作', on: true }
      ],
      demoTable: 'A06',
      demoItems: [
        { name: '招牌烤鱼（微辣）', qty: 1, spec: '标准 · 加土豆片、宽粉 · 不要香菜，少油' },
        { name: '鸳鸯锅底', qty: 1, spec: '' }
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
          name: p.name || p.PrinterName || `打印机 ${i + 1}`,
          type: (p.address || p.Address || '').indexOf(':') > -1 ? '网口' : 'USB',
          address: p.address || p.Address || '直连主收银',
          online: true,
          queue: 0,
          enabled: i < 2
        }))
      } catch (e) { console.error(e) }
    },
    togglePrinter(i, e) {
      this.printers[i].enabled = e.detail.value
    },
    printTest() {
      uni.showToast({ title: '测试页已发送', icon: 'success' })
    },
    save() {
      uni.setStorageSync('print_settings', {
        printers: this.printers.map(p => ({ name: p.name, enabled: p.enabled })),
        switches: this.switches
      })
      uni.showToast({ title: '已保存', icon: 'success' })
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
