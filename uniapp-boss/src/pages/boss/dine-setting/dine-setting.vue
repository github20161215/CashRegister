<template>
  <view class="dine-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <text class="nb-title">扫码点餐设置</text>
      </view>
      <view class="nb-right" @click="save">
        <text class="save-btn" :class="{ dim: saving }">保存</text>
      </view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 骨架屏 -->
      <view v-if="loading && !loaded" class="skeleton">
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-card"></view>
      </view>

      <!-- 加载失败 -->
      <view v-else-if="error && !loaded" class="empty">
        <view class="empty-ic"><lsf-icon name="warn" :size="26" /></view>
        <view class="empty-title">设置加载失败</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="load"><text>重新加载</text></view>
      </view>

      <template v-else>
        <!-- ============ 用餐方式 ============ -->
        <view class="sec-title">支持的用餐方式</view>
        <view class="card pad0">
          <view
            v-for="(m, i) in modeMeta"
            :key="m.key"
            class="mode-row"
            :class="{ split: i > 0 }"
            @click="flipMode(m.key)"
          >
            <view class="cb" :class="{ on: modes.indexOf(m.key) >= 0 }">
              <lsf-icon v-if="modes.indexOf(m.key) >= 0" name="check" :size="13" />
            </view>
            <view class="mode-txt">
              <text class="mode-name">{{ m.name }}</text>
              <text class="mode-sub">{{ m.sub }}</text>
            </view>
          </view>
        </view>

        <!-- ============ 支付时机 ============ -->
        <view class="sec-title">支付时机</view>
        <view class="card pad0">
          <view
            v-for="(p, i) in payMeta"
            :key="p.key"
            class="mode-row"
            :class="{ split: i > 0 }"
            @click="pay = p.key"
          >
            <view class="radio" :class="{ on: pay === p.key }"><view class="rdot"></view></view>
            <view class="mode-txt">
              <text class="mode-name">{{ p.name }}</text>
              <text class="mode-sub">{{ p.sub }}</text>
            </view>
          </view>
        </view>

        <!-- ============ 点餐规则 ============ -->
        <view class="sec-title">点餐规则</view>
        <view class="rules">
          <view v-for="r in ruleMeta" :key="r.key" class="rule">
            <view class="rule-txt">
              <text class="rule-name">{{ r.name }}</text>
              <text class="rule-sub">{{ r.sub }}</text>
            </view>
            <switch
              :checked="rules[r.key]"
              color="#2563EB"
              class="rule-sw"
              @change="onRule(r.key, $event)"
            />
          </view>
        </view>

        <!-- ============ 点餐页面地址 ============ -->
        <view class="sec-title">点餐页面地址</view>
        <view class="card">
          <input
            class="ipt"
            v-model="h5Url"
            placeholder="如 http://192.168.1.10:8087，留空用接口服务器地址"
            placeholder-class="ph"
          />
          <text class="ipt-sub">桌台二维码将指向该地址，顾客手机需能访问</text>
        </view>

        <!-- ============ 桌台二维码入口 ============ -->
        <view class="card qr-entry" @click="navQr">
          <view class="qe-ic"><lsf-icon name="qr" :size="20" /></view>
          <view class="qe-txt">
            <text class="qe-name">桌台二维码下载</text>
            <text class="qe-sub">预览、保存、批量下载与打印桌台码</text>
          </view>
          <lsf-icon name="chev" :size="14" class="qe-chev" />
        </view>
      </template>
    </scroll-view>
  </view>
</template>

<script>
import boss from '@/api/boss.js'
import storage from '@/utils/storage.js'
import LsfIcon from '@/components/lsf-icon/lsf-icon.vue'
import { goBackOr } from '@/utils/nav.js'

export default {
  components: { LsfIcon },
  data() {
    return {
      loading: false,
      loaded: false,
      error: '',
      saving: false,
      modes: ['堂食'],
      pay: 'prepay',
      rules: { confirmOrder: true, requireDiners: false, selfAdd: true, mergeOrders: false },
      h5Url: '',
      modeMeta: [
        { key: '堂食',   name: '堂食',   sub: '扫码后绑定桌号，出菜直接送到桌' },
        { key: '到店自取', name: '到店自取', sub: '顾客到店凭取号自取' },
        { key: '外带',   name: '外带',   sub: '打包带走，可选加收餐盒费' }
      ],
      payMeta: [
        { key: 'prepay',  name: '先付后吃', sub: '下单即支付，适合快餐、茶饮' },
        { key: 'postpay', name: '先吃后付', sub: '下单直接出票，餐后到收银台结账' }
      ],
      ruleMeta: [
        { key: 'confirmOrder',  name: '下单后需要店员确认', sub: '关闭后顾客下单直接进入后厨' },
        { key: 'requireDiners', name: '必填就餐人数',      sub: '用于统计人均消费' },
        { key: 'selfAdd',       name: '允许顾客自助加菜',   sub: '未结账订单可继续下单合并出票' },
        { key: 'mergeOrders',   name: '允许多单合并',      sub: '同桌多笔订单合并到一张单' }
      ]
    }
  },
  onLoad() {
    if (!storage.token.get()) {
      uni.reLaunch({ url: '/pages/common/login/login' })
    }
  },
  onShow() {
    if (storage.token.get() && !this.loaded) this.load()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/settings/settings') },

    async load() {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const d = await boss.dineSetting()
        this.modes = d.dineModes || ['堂食']
        this.pay = d.payTiming || 'prepay'
        this.rules = {
          confirmOrder: !!d.confirmOrder,
          requireDiners: !!d.requireDiners,
          selfAdd: !!d.selfAdd,
          mergeOrders: !!d.mergeOrders
        }
        this.h5Url = d.h5Url || ''
        this.loaded = true
      } catch (e) {
        if (e && e.code === 401) return
        this.error = (e && (e.message || e.errMsg)) || '网络异常，请稍后重试'
      } finally {
        this.loading = false
      }
    },

    flipMode(key) {
      const i = this.modes.indexOf(key)
      if (i >= 0) {
        if (this.modes.length === 1) {
          uni.showToast({ title: '至少保留一种用餐方式', icon: 'none' })
          return
        }
        this.modes.splice(i, 1)
      } else {
        this.modes.push(key)
      }
    },

    onRule(key, ev) {
      this.rules[key] = !!(ev && ev.detail && ev.detail.value)
    },

    async save() {
      if (this.saving) return
      if (!this.modes.length) {
        uni.showToast({ title: '至少选择一种用餐方式', icon: 'none' })
        return
      }
      this.saving = true
      try {
        await boss.dineSettingSave({
          dineModes: this.modes.slice(),
          payTiming: this.pay,
          confirmOrder: this.rules.confirmOrder,
          requireDiners: this.rules.requireDiners,
          selfAdd: this.rules.selfAdd,
          mergeOrders: this.rules.mergeOrders,
          h5Url: this.h5Url.trim()
        })
        uni.showToast({ title: '设置已保存', icon: 'success' })
      } catch (e) {
        if (e && e.code === 401) return
        uni.showToast({ title: (e && (e.message || e.errMsg)) || '保存失败', icon: 'none' })
      } finally {
        this.saving = false
      }
    },

    navQr() {
      uni.navigateTo({ url: '/pages/boss/table-qr/table-qr' })
    }
  }
}
</script>

<style scoped>
.dine-page {
  min-height: 100vh;
  background: #F4F6FA;
  display: flex;
  flex-direction: column;
}

/* ===================== 导航栏 ===================== */
.nb {
  display: flex;
  align-items: center;
  padding: 10px 14px;
  padding-top: calc(10px + env(safe-area-inset-top));
  background: #fff;
  border-bottom: 1px solid #EEF2F8;
}
.nb-btn {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #0F172A;
  flex: 0 0 auto;
}
.nb-title-wrap { flex: 1; text-align: center; }
.nb-title { font-size: 16px; font-weight: 600; color: #0F172A; }
.nb-right { min-width: 34px; display: flex; justify-content: flex-end; }
.save-btn { font-size: 14.5px; color: #2563EB; font-weight: 500; padding: 6px 2px; }
.save-btn.dim { opacity: 0.5; }

/* ===================== 内容 ===================== */
.body {
  flex: 1;
  min-height: 0;
  padding: 14px 16px 34px;
  box-sizing: border-box;
}

/* 骨架屏 */
.skeleton { margin-top: 2px; }
.sk-block {
  border-radius: 14px;
  background: linear-gradient(90deg, #EDF1F7 25%, #F6F8FB 40%, #EDF1F7 55%);
  background-size: 400% 100%;
  animation: shine 1.3s infinite;
}
.sk-card { height: 150px; margin-bottom: 14px; }
@keyframes shine {
  0% { background-position: 100% 0; }
  100% { background-position: 0 0; }
}

.sec-title {
  font-size: 12.5px;
  color: #8A94A6;
  margin: 14px 2px 8px;
}
.sec-title:first-child { margin-top: 2px; }

.card {
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
  padding: 14px 15px;
}
.card.pad0 { padding: 2px 15px; }

/* 方式 / 时机行 */
.mode-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 14px 0;
}
.mode-row.split { border-top: 1px solid #F1F5F9; }

.cb {
  width: 21px;
  height: 21px;
  border-radius: 7px;
  border: 1.5px solid #CBD5E1;
  background: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  box-sizing: border-box;
}
.cb.on { background: #2563EB; border-color: #2563EB; color: #fff; }

.radio {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  border: 1.5px solid #CBD5E1;
  background: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  box-sizing: border-box;
}
.radio.on { border-color: #2563EB; }
.rdot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background: #2563EB;
  opacity: 0;
}
.radio.on .rdot { opacity: 1; }

.mode-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.mode-name { font-size: 15px; font-weight: 500; color: #0F172A; }
.mode-sub { font-size: 12px; color: #8A94A6; }

/* 规则开关 */
.rules { display: flex; flex-direction: column; gap: 10px; }
.rule {
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
  padding: 13px 15px;
  display: flex;
  align-items: center;
  gap: 12px;
}
.rule-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.rule-name { font-size: 14.5px; font-weight: 500; color: #0F172A; }
.rule-sub { font-size: 11.5px; color: #8A94A6; }
.rule-sw { transform: scale(0.82); transform-origin: right center; }

/* 地址输入 */
.ipt {
  height: 44px;
  border-radius: 11px;
  background: #F6F8FB;
  padding: 0 13px;
  font-size: 14px;
  color: #0F172A;
  width: 100%;
  box-sizing: border-box;
}
.ph { color: #AEB8C6; }
.ipt-sub { display: block; font-size: 11.5px; color: #8A94A6; margin-top: 8px; line-height: 1.5; }

/* 二维码入口 */
.qr-entry { margin-top: 16px; display: flex; align-items: center; gap: 12px; }
.qe-ic {
  width: 40px;
  height: 40px;
  border-radius: 12px;
  background: #EFF6FF;
  color: #2563EB;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
}
.qe-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.qe-name { font-size: 14.5px; font-weight: 500; color: #0F172A; }
.qe-sub { font-size: 11.5px; color: #8A94A6; }
.qe-chev { color: #C4CDD9; }

/* 空态 */
.empty { text-align: center; padding: 60px 20px 0; }
.empty-ic {
  width: 56px;
  height: 56px;
  margin: 0 auto 14px;
  border-radius: 18px;
  background: #F1F5F9;
  color: #B6C0CE;
  display: flex;
  align-items: center;
  justify-content: center;
}
.empty-title { font-size: 15px; color: #0F172A; font-weight: 500; }
.empty-sub { font-size: 12.5px; color: #8A94A6; margin-top: 6px; }
.empty-btn {
  display: inline-block;
  margin-top: 18px;
  padding: 9px 26px;
  border-radius: 11px;
  background: #2563EB;
  color: #fff;
  font-size: 13.5px;
  font-weight: 500;
}
</style>
