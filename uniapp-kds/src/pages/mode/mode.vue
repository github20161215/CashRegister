<template>
  <view class="mode-page">
    <view class="head">
      <view class="head-title">选择本机工作模式</view>
      <view class="head-sub">模式支持单选也可以多选，不同工作模式适合不同的商家，可根据实际需要勾选</view>
    </view>

    <view class="mode-cards">
      <view class="mode-card" v-for="m in modes" :key="m.key"
        :class="{ on: selected.indexOf(m.key) >= 0 }" @click="toggle(m.key)">
        <view class="mc-ico">{{ m.icon }}</view>
        <view class="mc-main">
          <view class="mc-name">{{ m.name }}</view>
          <view class="mc-desc">{{ m.desc }}</view>
          <view class="mc-sub">{{ m.sub }}</view>
        </view>
        <view class="mc-check" :class="{ on: selected.indexOf(m.key) >= 0 }">✓</view>
      </view>
    </view>

    <view class="combos">
      <view class="combos-head">☰ 不同业态的推荐组合</view>
      <view class="combo-row">
        <view class="cb-main">
          <view class="cb-name">例 1 · 正餐商家</view>
          <view class="cb-sub">有完整的配菜 → 制作 → 传菜需求 → 全部勾选</view>
        </view>
        <view class="cb-tags"><text class="cb-tag">配菜</text><text class="cb-tag">制作</text><text class="cb-tag">传菜</text></view>
      </view>
      <view class="combo-row">
        <view class="cb-main">
          <view class="cb-name">例 2 · 烧烤商家</view>
          <view class="cb-sub">只经营烤串，不需要配菜 → 勾选「制作 + 传菜」</view>
        </view>
        <view class="cb-tags"><text class="cb-tag">制作</text><text class="cb-tag">传菜</text></view>
      </view>
      <view class="combo-row">
        <view class="cb-main">
          <view class="cb-name">例 3 · 快餐商家</view>
          <view class="cb-sub">菜品全部由客人自选，无需帮和制作 → 只勾选传菜</view>
        </view>
        <view class="cb-tags"><text class="cb-tag">传菜</text></view>
      </view>
    </view>

    <view class="effect-tip">
      <text class="et-ico">⚠️</text>
      <text>启用后效果：启用了哪些模式，KDS 工作页面左上角就显示并切换对应环节。勾选「配菜+制作+传菜」后，可切换「待配菜 / 待制作 / 待传菜 / 已完成」四个页签。</text>
    </view>

    <view class="foot">
      <button class="kds-btn kds-btn-ghost prev-btn" @click="goPrev">上一步</button>
      <button class="kds-btn kds-btn-primary next-btn" :disabled="!selected.length" @click="confirm">
        ✓ 确定，进入 KDS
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
        { key: 'prep', icon: '🍳', name: '配菜', desc: '切菜、清洗、备料环节', sub: '适用于需要粗加工的菜品' },
        { key: 'cook', icon: '🔥', name: '制作', desc: '煎、炒、烹、炸环节', sub: '厨师按屏出餐' },
        { key: 'serve', icon: '🍱', name: '传菜', desc: '装盘、打包、送餐到桌', sub: '含外卖与自取订单' }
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
