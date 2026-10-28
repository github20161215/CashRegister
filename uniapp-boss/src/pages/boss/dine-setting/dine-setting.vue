<template>
  <view class="dine-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <text class="nb-title">{{ $t('boss.dineSetting.title') }}</text>
      </view>
      <view class="nb-right" @click="save">
        <text class="save-btn" :class="{ dim: saving }">{{ $t('boss.dineSetting.save') }}</text>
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
        <view class="empty-title">{{ $t('boss.dineSetting.loadFailed') }}</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="load"><text>{{ $t('boss.dineSetting.reload') }}</text></view>
      </view>

      <template v-else>
        <!-- ============ 用餐方式 ============ -->
        <view class="sec-title">{{ $t('boss.dineSetting.modeTitle') }}</view>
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
              <text class="mode-name">{{ $t('boss.dineSetting.' + m.nameKey) }}</text>
              <text class="mode-sub">{{ $t('boss.dineSetting.' + m.subKey) }}</text>
            </view>
          </view>
        </view>

        <!-- ============ 支付时机 ============ -->
        <view class="sec-title">{{ $t('boss.dineSetting.payTitle') }}</view>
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
              <text class="mode-name">{{ $t('boss.dineSetting.' + p.nameKey) }}</text>
              <text class="mode-sub">{{ $t('boss.dineSetting.' + p.subKey) }}</text>
            </view>
          </view>
        </view>

        <!-- ============ 点餐规则 ============ -->
        <view class="sec-title">{{ $t('boss.dineSetting.rulesTitle') }}</view>
        <view class="rules">
          <view v-for="r in ruleMeta" :key="r.key" class="rule">
            <view class="rule-txt">
              <text class="rule-name">{{ $t('boss.dineSetting.' + r.nameKey) }}</text>
              <text class="rule-sub">{{ $t('boss.dineSetting.' + r.subKey) }}</text>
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
        <view class="sec-title">{{ $t('boss.dineSetting.addressTitle') }}</view>
        <view class="card">
          <input
            class="ipt"
            v-model="h5Url"
            :placeholder="$t('boss.dineSetting.addressPlaceholder')"
            placeholder-class="ph"
          />
          <text class="ipt-sub">{{ $t('boss.dineSetting.addressHelp') }}</text>
        </view>

        <!-- ============ 桌台二维码入口 ============ -->
        <view class="card qr-entry" @click="navQr">
          <view class="qe-ic"><lsf-icon name="qr" :size="20" /></view>
          <view class="qe-txt">
            <text class="qe-name">{{ $t('boss.dineSetting.qrTitle') }}</text>
            <text class="qe-sub">{{ $t('boss.dineSetting.qrHelp') }}</text>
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
        { key: '堂食', nameKey: 'modeDine', subKey: 'modeDineHelp' },
        { key: '到店自取', nameKey: 'modePickup', subKey: 'modePickupHelp' },
        { key: '外带', nameKey: 'modeTakeaway', subKey: 'modeTakeawayHelp' }
      ],
      payMeta: [
        { key: 'prepay', nameKey: 'prepay', subKey: 'prepayHelp' },
        { key: 'postpay', nameKey: 'postpay', subKey: 'postpayHelp' }
      ],
      ruleMeta: [
        { key: 'confirmOrder', nameKey: 'confirmOrder', subKey: 'confirmOrderHelp' },
        { key: 'requireDiners', nameKey: 'requireDiners', subKey: 'requireDinersHelp' },
        { key: 'selfAdd', nameKey: 'selfAdd', subKey: 'selfAddHelp' },
        { key: 'mergeOrders', nameKey: 'mergeOrders', subKey: 'mergeOrdersHelp' }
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
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.dineSetting.networkError')
      } finally {
        this.loading = false
      }
    },

    flipMode(key) {
      const i = this.modes.indexOf(key)
      if (i >= 0) {
        if (this.modes.length === 1) {
          uni.showToast({ title: this.$t('boss.dineSetting.keepOneMode'), icon: 'none' })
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
        uni.showToast({ title: this.$t('boss.dineSetting.selectOneMode'), icon: 'none' })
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
        uni.showToast({ title: this.$t('boss.dineSetting.saved'), icon: 'success' })
      } catch (e) {
        if (e && e.code === 401) return
        uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.dineSetting.saveFailed'), icon: 'none' })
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
