<template>
  <view class="mode-page">
    <view class="head">
      <view class="head-title">{{ $t('kds.modeTitle') }}</view>
      <view class="head-sub">{{ $t('kds.modeHelp') }}</view>
    </view>

    <view class="mode-cards">
      <view class="mode-card" v-for="m in modes" :key="m.key"
        :class="{ on: selected.indexOf(m.key) >= 0 }" @click="toggle(m.key)">
        <view class="mc-ico">{{ m.icon }}</view>
        <view class="mc-main">
          <view class="mc-name">{{ $t('kds.' + m.nameKey) }}</view>
          <view class="mc-desc">{{ $t('kds.' + m.descKey) }}</view>
          <view class="mc-sub">{{ $t('kds.' + m.subKey) }}</view>
        </view>
        <view class="mc-check" :class="{ on: selected.indexOf(m.key) >= 0 }">✓</view>
      </view>
    </view>

    <view class="combos">
      <view class="combos-head">☰ {{ $t('kds.modeCombos') }}</view>
      <view class="combo-row">
        <view class="cb-main">
          <view class="cb-name">{{ $t('kds.exampleDining') }}</view>
          <view class="cb-sub">{{ $t('kds.exampleDiningHelp') }}</view>
        </view>
        <view class="cb-tags"><text class="cb-tag">{{ $t('kds.modePrep') }}</text><text class="cb-tag">{{ $t('kds.modeCook') }}</text><text class="cb-tag">{{ $t('kds.modeServe') }}</text></view>
      </view>
      <view class="combo-row">
        <view class="cb-main">
          <view class="cb-name">{{ $t('kds.exampleBbq') }}</view>
          <view class="cb-sub">{{ $t('kds.exampleBbqHelp') }}</view>
        </view>
        <view class="cb-tags"><text class="cb-tag">{{ $t('kds.modeCook') }}</text><text class="cb-tag">{{ $t('kds.modeServe') }}</text></view>
      </view>
      <view class="combo-row">
        <view class="cb-main">
          <view class="cb-name">{{ $t('kds.exampleFast') }}</view>
          <view class="cb-sub">{{ $t('kds.exampleFastHelp') }}</view>
        </view>
        <view class="cb-tags"><text class="cb-tag">{{ $t('kds.modeServe') }}</text></view>
      </view>
    </view>

    <view class="effect-tip">
      <text class="et-ico">⚠️</text>
      <text>{{ $t('kds.modeEffect') }}</text>
    </view>

    <view class="foot">
      <button class="kds-btn kds-btn-ghost prev-btn" @click="goPrev">{{ $t('kds.previous') }}</button>
      <button class="kds-btn kds-btn-primary next-btn" :disabled="!selected.length" @click="confirm">
        ✓ {{ $t('kds.confirmEnter') }}
      </button>
    </view>
  </view>
</template>

<script>
import api from '@/utils/api.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      selected: ['prep', 'cook', 'serve'],
      modes: [
        { key: 'prep', icon: '🍳', nameKey: 'modePrep', descKey: 'modePrepDesc', subKey: 'modePrepSub' },
        { key: 'cook', icon: '🔥', nameKey: 'modeCook', descKey: 'modeCookDesc', subKey: 'modeCookSub' },
        { key: 'serve', icon: '🍱', nameKey: 'modeServe', descKey: 'modeServeDesc', subKey: 'modeServeSub' }
      ]
    }
  },
  onLoad() {
    const d = storage.device.get()
    if (d && d.modes && d.modes.length) this.selected = d.modes.slice()
  },
  methods: {
    toggle(key) {
      const i = this.selected.indexOf(key)
      if (i >= 0) this.selected.splice(i, 1)
      else this.selected.push(key)
    },
    goPrev() { uni.reLaunch({ url: '/pages/login/login' }) },
    async confirm() {
      if (!this.selected.length) return
      // 固定流转顺序：配菜 → 制作 → 传菜
      const order = ['prep', 'cook', 'serve']
      const modes = order.filter((k) => this.selected.indexOf(k) >= 0)
      try {
        const res = await api.deviceSave({ modes })
        storage.device.set(res.device)
        uni.reLaunch({ url: '/pages/work/work' })
      } catch (e) { /* 提示由 request 层弹出 */ }
    }
  }
}
</script>

<style scoped>
.mode-page { width: 100vw; height: 100vh; background: #F4F6FA; display: flex; flex-direction: column; padding: 26px 0 20px; overflow: hidden; }
.head { text-align: center; flex: none; }
.head-title { font-size: 24px; font-weight: 800; color: #111827; }
.head-sub { margin-top: 8px; font-size: 13px; color: #6B7280; }
.mode-cards { display: flex; gap: 16px; padding: 22px 40px 0; flex: none; }
.mode-card {
  flex: 1; background: #fff; border: 2px solid #E5E7EB; border-radius: 16px;
  padding: 18px; display: flex; align-items: flex-start; gap: 14px; position: relative;
}
.mode-card.on { border-color: #2563EB; background: #F5F8FF; }
.mc-ico {
  width: 44px; height: 44px; border-radius: 12px; background: #EFF4FF;
  display: flex; align-items: center; justify-content: center; font-size: 22px; flex: none;
}
.mc-main { flex: 1; }
.mc-name { font-size: 17px; font-weight: 800; color: #111827; }
.mc-desc { margin-top: 6px; font-size: 13px; color: #374151; }
.mc-sub { margin-top: 4px; font-size: 12px; color: #9CA3AF; }
.mc-check {
  width: 24px; height: 24px; border-radius: 50%; border: 2px solid #D1D5DB;
  color: transparent; font-size: 13px; display: flex; align-items: center; justify-content: center; flex: none;
}
.mc-check.on { background: #2563EB; border-color: #2563EB; color: #fff; }
.combos { margin: 18px 40px 0; background: #fff; border-radius: 14px; padding: 6px 18px; flex: 1; overflow: auto; }
.combos-head { font-size: 13.5px; color: #6B7280; padding: 12px 0 4px; }
.combo-row { display: flex; align-items: center; gap: 14px; padding: 13px 0; border-bottom: 1px solid #F3F4F6; }
.combo-row:last-child { border-bottom: none; }
.cb-main { flex: 1; }
.cb-name { font-size: 15px; font-weight: 700; color: #111827; }
.cb-sub { margin-top: 4px; font-size: 12.5px; color: #9CA3AF; }
.cb-tags { display: flex; gap: 6px; }
.cb-tag { font-size: 11.5px; color: #2563EB; background: #EFF4FF; border-radius: 6px; padding: 4px 8px; }
.effect-tip {
  margin: 14px 40px 0; background: #EFF4FF; border-radius: 12px;
  padding: 12px 16px; display: flex; gap: 10px; font-size: 12.5px; color: #3B5CA8; line-height: 1.65; flex: none;
}
.et-ico { flex: none; }
.foot { display: flex; gap: 14px; padding: 16px 40px 0; flex: none; }
.prev-btn { width: 180px; height: 50px; font-size: 15px; }
.next-btn { flex: 1; height: 50px; font-size: 16px; }
.next-btn[disabled] { opacity: 0.5; }
</style>
