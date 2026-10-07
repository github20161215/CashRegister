<template>
  <view class="connect-page">
    <view class="nav">
      <text class="nav-back" @click="goBack">‹</text>
      <text class="nav-title">连接主收银</text>
      <text class="nav-status" :class="state === 'ok' ? 'st-ok' : 'st-no'">{{ state === 'ok' ? '已连接' : '未连接' }}</text>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 手动输入 -->
      <view class="hero">
        <view class="hero-ico">🔗</view>
        <view class="hero-title">手动输入主收银 IP 地址</view>
        <view class="hero-sub">未能自动连接主收银时，请填写主收银机的 IP 地址并手动连接。连接成功后，KDS 才能接收订单与菜品。</view>
      </view>

      <view class="ip-row">
        <view class="ip-label">主收银 IP 地址</view>
        <view class="ip-input-wrap" :class="{ focus: focusIp }">
          <input class="ip-input" v-model="ip" placeholder="例如 192.168.1.108"
            placeholder-class="ph" @focus="focusIp = true" @blur="focusIp = false" />
        </view>
        <button class="kds-btn kds-btn-primary conn-btn" :loading="connecting" @click="doConnect">
          ⟳ 连接
        </button>
      </view>

      <!-- 连接成功 -->
      <view class="ok-card" v-if="state === 'ok'">
        <text class="ok-ico">✓</text>
        <view class="ok-main">
          <view class="ok-title">连接成功 · {{ shopName }}</view>
          <view class="ok-sub">KDS 已与主收银建立连接，订单与菜品实时同步中</view>
        </view>
        <button class="kds-btn kds-btn-primary ok-btn" @click="goNext">进入 KDS →</button>
      </view>

      <!-- 三步指引 -->
      <view class="steps">
        <view class="step-card">
          <view class="step-no">1</view>
          <view class="step-title">打开立收富收银</view>
          <view class="step-sub">点击右上头像，进入「个人中心」</view>
        </view>
        <view class="step-card">
          <view class="step-no">2</view>
          <view class="step-title">查看 IP 地址</view>
          <view class="step-sub">在个人中心页面查看收银机的 IP 地址</view>
        </view>
        <view class="step-card">
          <view class="step-no">3</view>
          <view class="step-title">填入并连接</view>
          <view class="step-sub">将 IP 填入上方输入框，点「连接」</view>
        </view>
      </view>

      <view class="warn-tip">
        <text class="warn-ico">⚠️</text>
        <text>立收富收银需 <text class="strong">2.7.15.400 及以上版本</text> 才支持在「个人中心」查看 IP 地址。版本过低请到下载中心更新：shop.xgd.com/11</text>
      </view>
      <view class="danger-tip">
        <text class="warn-ico">⚠️</text>
        <text>若 KDS 始终无法连接主收银，请关闭主收银机的<text class="strong">局域网防火墙</text>，再回到本页输入 IP 重新尝试连接。</text>
      </view>

      <view class="adv-link" @click="goAdvanced">
        <text>找不到主收银？用「扫描局域网 + 服务器地址」自动查找 →</text>
      </view>
    </scroll-view>
  </view>
</template>

<script>
import api from '@/utils/api.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      ip: '',
      connecting: false,
      state: 'idle',
      shopName: '',
      focusIp: false
    }
  },
  onLoad() {
    const saved = storage.getManualBase()
    if (saved) {
      const m = saved.match(/^https?:\/\/([^:/]+)(?::\d+)?$/)
      if (m) this.ip = m[1]
    }
  },
  methods: {
    goBack() {
      if (getCurrentPages().length > 1) {
        uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/login/login' }) })
      } else {
        uni.reLaunch({ url: '/pages/login/login' })
      }
    },
    goAdvanced() { uni.navigateTo({ url: '/pages/server-addr/server-addr' }) },
    async doConnect() {
      if (this.connecting) return
      const ip = String(this.ip).trim()
      if (!/^(\d{1,3}\.){3}\d{1,3}$/.test(ip) && !/^[a-zA-Z][\w.-]*$/.test(ip)) {
        uni.showToast({ title: '请输入正确的 IP 地址', icon: 'none' })
        return
      }
      this.connecting = true
      this.state = 'idle'
      try {
        const base = 'http://' + ip + ':8081'
        const res = await api.ping(base)
        storage.setManualBase(base)
        this.shopName = res.shop || '门店'
        this.state = 'ok'
        uni.showToast({ title: '连接成功', icon: 'none' })
      } catch (e) {
        this.state = 'fail'
        uni.showModal({
          title: '无法连接主收银',
          content: '请确认：1) 与主收银机在同一局域网；2) IP 地址输入正确；3) 主收银机防火墙已允许 8081 端口。若始终无法连接，请关闭主收银机的局域网防火墙后重试。',
          showCancel: false
        })
      } finally {
        this.connecting = false
      }
    },
    goNext() {
      // 已登录 → 直接进工作台；否则先登录
      if (storage.token.get() && storage.device.get()) {
        const d = storage.device.get()
        if (d && d.modes && d.modes.length) uni.reLaunch({ url: '/pages/work/work' })
        else uni.reLaunch({ url: '/pages/mode/mode' })
      } else {
        uni.reLaunch({ url: '/pages/login/login' })
      }
    }
  }
}
</script>

<style scoped>
.connect-page { width: 100vw; height: 100vh; background: #F4F6FA; display: flex; flex-direction: column; }
.nav {
  height: 56px; background: #fff; display: flex; align-items: center;
  padding: 0 18px; gap: 12px; flex: none; border-bottom: 1px solid #EEF0F4;
}
.nav-back { font-size: 26px; color: #374151; line-height: 1; padding: 0 6px; }
.nav-title { flex: 1; font-size: 17px; font-weight: 700; color: #111827; }
.nav-status { font-size: 12px; padding: 4px 10px; border-radius: 20px; }
.st-ok { background: #E7F8F1; color: #10B981; }
.st-no { background: #F3F4F6; color: #9CA3AF; }
.body { flex: 1; overflow: hidden; padding: 30px 0 40px; }
.hero { text-align: center; }
.hero-ico {
  width: 64px; height: 64px; margin: 0 auto; border-radius: 18px; background: #EFF4FF;
  display: flex; align-items: center; justify-content: center; font-size: 30px;
}
.hero-title { margin-top: 16px; font-size: 21px; font-weight: 800; color: #111827; }
.hero-sub { margin: 10px auto 0; width: 520px; max-width: 84%; font-size: 13px; color: #6B7280; line-height: 1.7; }
.ip-row { width: 640px; max-width: 88%; margin: 26px auto 0; }
.ip-label { font-size: 13px; color: #374151; margin-bottom: 8px; }
.ip-input-wrap {
  display: flex; align-items: center; gap: 14px;
}
.ip-input {
  flex: 1; height: 54px; border: 1.5px solid #E5E7EB; border-radius: 13px;
  padding: 0 16px; font-size: 16px; background: #fff; box-sizing: border-box;
}
.ip-input-wrap.focus .ip-input { border-color: #2563EB; box-shadow: 0 0 0 3px rgba(37,99,235,.12); }
.conn-btn { width: 130px; height: 54px; font-size: 15px; flex: none; }
.ok-card {
  width: 640px; max-width: 88%; margin: 18px auto 0; background: #E7F8F1;
  border: 1px solid #B9EBD6; border-radius: 14px; padding: 14px 18px;
  display: flex; align-items: center; gap: 14px;
}
.ok-ico { width: 34px; height: 34px; border-radius: 50%; background: #10B981; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 18px; flex: none; }
.ok-main { flex: 1; }
.ok-title { font-size: 15px; font-weight: 700; color: #065F46; }
.ok-sub { font-size: 12.5px; color: #047857; margin-top: 3px; }
.ok-btn { width: 130px; height: 42px; font-size: 14px; flex: none; }
.steps { width: 760px; max-width: 92%; margin: 26px auto 0; display: flex; gap: 14px; }
.step-card { flex: 1; background: #fff; border-radius: 14px; padding: 18px; }
.step-no {
  width: 26px; height: 26px; border-radius: 8px; background: #2563EB; color: #fff;
  display: flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 700;
}
.step-title { margin-top: 12px; font-size: 15px; font-weight: 700; color: #111827; }
.step-sub { margin-top: 6px; font-size: 12.5px; color: #6B7280; line-height: 1.6; }
.warn-tip, .danger-tip {
  width: 760px; max-width: 92%; margin: 16px auto 0; border-radius: 12px;
  padding: 12px 16px; display: flex; gap: 10px; font-size: 12.5px; line-height: 1.7;
}
.warn-tip { background: #FEF7E0; color: #92700B; border: 1px solid #F5E4A8; }
.danger-tip { background: #FDECEC; color: #B42318; border: 1px solid #F5C6C6; margin-bottom: 0; }
.adv-link { margin-top: 16px; padding: 14px; border-radius: 12px; background: #EEF4FE;
  color: #1D4ED8; font-size: 13px; text-align: center; line-height: 1.6; }
.strong { font-weight: 700; }
.ph { color: #B4BCC9; }
</style>
