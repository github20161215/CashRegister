<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <text class="title">{{ $t('waiter.confirm.title') }}</text>
      <view class="row right">
        <view class="tag tag-green big">{{ $t('waiter.confirm.dining') }}</view>
        <text class="table-chip">{{ $t('waiter.confirm.tableMeta', { table: payload.tableNo, people: payload.people }) }}</text>
      </view>
    </view>

    <view class="main">
      <!-- 左：本次新增菜品 -->
      <view class="left-col">
        <view class="row lh-head">
          <text class="lh-title">{{ $t('waiter.confirm.newItems') }}</text>
          <text class="lh-sub">{{ $t('waiter.confirm.itemsSummary', { qty: totalQty, count: distinctCount }) }}</text>
        </view>
        <scroll-view scroll-y class="lh-list">
          <view v-for="(it, i) in items" :key="i" class="li-row">
            <view class="li-icon" :style="{ background: iconBg(it.name) }">
              <view class="li-ball" :style="{ background: iconColor(it.name) }"></view>
            </view>
            <view class="li-info">
              <text class="li-name ellipsis">{{ it.name }}</text>
              <text class="li-spec ellipsis" v-if="it.spec">{{ it.spec }}</text>
            </view>
            <view class="li-ctrl">
              <view class="li-btn" @click="qtyMinus(i)">−</view>
              <text class="li-qty">{{ it.qty }}</text>
              <view class="li-btn plus" @click="qtyPlus(i)">＋</view>
            </view>
            <text class="li-price">¥{{ money(it.price * it.qty) }}</text>
          </view>
        </scroll-view>

        <view class="stall-box">
          <text class="stall-title">{{ $t('waiter.confirm.autoDispatch') }}</text>
          <view class="stall-row">
            <view class="stall-card" v-for="(st, i) in stallPreview" :key="i">
              <text class="stall-name">{{ st.name }}</text>
              <text class="stall-items">{{ st.text }}</text>
            </view>
          </view>
        </view>
      </view>

      <!-- 右：下单信息 -->
      <view class="right-col">
        <view class="panel">
          <text class="p-title">{{ $t('waiter.confirm.orderInfo') }}</text>
          <view class="p-row"><text class="p-label">{{ $t('waiter.confirm.table') }}</text><text class="p-val">{{ $t('waiter.confirm.tableValue', { table: payload.tableNo, area: payload.area ? $t('waiter.confirm.areaSuffix', { area: payload.area }) : '' }) }}</text></view>
          <view class="p-row"><text class="p-label">{{ $t('waiter.confirm.people') }}</text><text class="p-val">{{ $t('waiter.confirm.peopleValue', { count: payload.people }) }}</text></view>
          <view class="p-row"><text class="p-label">{{ $t('waiter.confirm.waiter') }}</text><text class="p-val">{{ user.name }} {{ user.employeeNo }}</text></view>
          <view class="p-row"><text class="p-label">{{ $t('waiter.confirm.orderTime') }}</text><text class="p-val">{{ nowText }}</text></view>
        </view>

        <view class="panel">
          <text class="p-title">{{ $t('waiter.confirm.orderNote') }}</text>
          <textarea class="remark-input" v-model="remark" :placeholder="$t('waiter.confirm.orderNotePlaceholder')" :maxlength="200" />
        </view>

        <view class="panel">
          <text class="p-title">{{ $t('waiter.confirm.printSettings') }}</text>
          <view class="switch-row">
            <view class="col">
              <text class="sw-name">{{ $t('waiter.confirm.kitchenTicket') }}</text>
              <text class="sw-sub">{{ $t('waiter.confirm.kitchenTicketHelp') }}</text>
            </view>
            <switch :checked="printKitchen" @change="e => printKitchen = e.detail.value" color="#2563EB" />
          </view>
          <view class="switch-row">
            <view class="col">
              <text class="sw-name">{{ $t('waiter.confirm.frontTicket') }}</text>
              <text class="sw-sub">{{ $t('waiter.confirm.frontTicketHelp') }}</text>
            </view>
            <switch :checked="printFront" @change="e => printFront = e.detail.value" color="#2563EB" />
          </view>
        </view>
      </view>
    </view>

    <!-- 底部 -->
    <view class="footer">
      <view class="col">
        <text class="f-label">{{ $t('waiter.confirm.addedSummary', { count: totalQty }) }}</text>
        <text class="f-amount">¥{{ money(totalAmount) }}</text>
      </view>
      <view class="row" style="gap: 14px;">
        <view class="btn-ghost f-btn" @click="goBack"><text>{{ $t('waiter.confirm.continueOrder') }}</text></view>
        <view class="btn-primary f-btn" :class="{ disabled: submitting }" @click="submit"><text>{{ submitting ? $t('waiter.confirm.submitting') : $t('waiter.confirm.submit') }}</text></view>
      </view>
    </view>
  </view>
</template>

<script>
import { table } from '@/api/index.js'
import { formatMoney } from '@/utils/money.js'
import storage from '@/utils/storage.js'
import IdempotencyCore from '@/common/idempotency.js'

export default {
  data() {
    return {
      payload: { items: [] },
      remark: '',
      printKitchen: true,
      printFront: true,
      submitting: false,
      nowText: '',
      submitActionId: '',  // 本次下单动作的幂等键（C33-01）：失败重试原样重发，成功后换新
      submitFingerprint: '' // 对应载荷指纹；数量/备注变化时强制换新 ID
    }
  },
  computed: {
    user() { return storage.user.get() || {} },
    items() { return this.payload.items || [] },
    distinctCount() { return this.items.length },
    totalQty() { return this.items.reduce((s, i) => s + i.qty, 0) },
    totalAmount() { return this.items.reduce((s, i) => s + i.price * i.qty, 0) },
    // 档口预览：按分类关键词粗分（锅底/荤菜/水吧/其它）
    stallPreview() {
      const groups = { stationSoup: [], stationMeat: [], stationDrinks: [], stationOther: [] }
      this.items.forEach(it => {
        const n = it.name || ''
        const cat = it.category || ''
        if (/锅/.test(n) || /锅底/.test(cat)) groups.stationSoup.push(it)
        else if (/肉|鱼|虾|牛|羊|排/.test(n)) groups.stationMeat.push(it)
        else if (/饮|茶|汁|奶|水|可乐|雪碧|酒/.test(n)) groups.stationDrinks.push(it)
        else groups.stationOther.push(it)
      })
      return Object.keys(groups)
        .filter(k => groups[k].length)
        .map(k => ({ name: this.$t('waiter.confirm.' + k), text: groups[k].map(i => `${i.name} ×${i.qty}`).join('\n') }))
    }
  },
  onLoad() {
    this.payload = uni.getStorageSync('order_confirm_payload') || { items: [] }
    const d = new Date()
    this.nowText = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0')
  },
  methods: {
    /** 客户端动作幂等键（C33-01）：端前缀 waiter_ + uuid；同一次动作重试必须原样重发 */
    newActionId() {
      const rand = () => Math.random().toString(16).slice(2, 10)
      return 'waiter_' + Date.now().toString(16) + '-' + rand() + '-' + rand() + '-' + rand()
    },
    money: formatMoney,
    iconBg(name) {
      return ['#FEF3E2', '#FDE8E8', '#E8F5EE', '#EEF2FF', '#F3E8FF'][(name || '?').charCodeAt(0) % 5]
    },
    iconColor(name) {
      return ['#F59E0B', '#EF4444', '#10B981', '#6366F1', '#A855F7'][(name || '?').charCodeAt(0) % 5]
    },
    qtyMinus(i) {
      this.items[i].qty -= 1
      if (this.items[i].qty <= 0) this.items.splice(i, 1)
    },
    qtyPlus(i) { this.items[i].qty += 1 },
    goBack() { uni.navigateBack() },
    async submit() {
      if (!this.items.length || this.submitting) return
      this.submitting = true
      try {
        const payload = {
          orderId: this.payload.orderId,
          // 只上送 ID（规格项 / 加料项 / SKU），金额一律由服务端重算，前端价不采信
          items: this.items.map(i => ({
            productId: i.id, qty: i.qty, spec: i.spec || '',
            specItemIds: i.specItemIds || [],
            addonItemIds: i.addonItemIds || [],
            skuId: i.skuId || 0
          })),
          remark: this.remark
        }
        const fingerprint = JSON.stringify(payload)
        if (this.submitFingerprint && this.submitFingerprint !== fingerprint) this.submitActionId = ''
        this.submitFingerprint = fingerprint
        const res = await table.orderSubmit({
          ...payload,
          // 幂等键：同一次下单动作（含失败重试）复用同一 ID；同一 ID 只对应同一载荷
          clientActionId: this.submitActionId || (this.submitActionId = this.newActionId())
        })
        this.submitting = false
        if (res.success) {
          this.submitActionId = ''
          this.submitFingerprint = ''
          uni.showToast({ title: this.$t('waiter.confirm.success'), icon: 'success' })
          // 清空点餐页购物车（payload 复位）
          uni.removeStorageSync('order_confirm_payload')
          setTimeout(() => uni.navigateBack({ delta: 2 }), 900)
        } else {
          // 明确响应（业务失败）＝动作终结：清掉幂等键，避免同一 ID 反复失败卡死；
          // 保留条件统一走四端共用纯函数 shouldKeepClientActionId（C41-04）：
          // E_ACTION_IN_FLIGHT（409 并发在途）保留原 ID 退避重试
          if (!IdempotencyCore.shouldKeepClientActionId(0, res.code, false)) {
            this.submitActionId = ''
            this.submitFingerprint = ''
          }
          uni.showToast({ title: res.message || this.$t('waiter.confirm.failed'), icon: 'none' })
        }
      } catch (e) {
        this.submitting = false
        // 幂等键保留条件（C40-03/C41-04，四端统一纯函数 shouldKeepClientActionId）：
        // 网络异常/超时（无 statusCode → st=0 按 networkError 处理）、HTTP 5xx、
        // 409 E_ACTION_IN_FLIGHT 一律保留原 ID 重试；仅确定不可重试的 4xx 清键
        const body = (e && e.data) || {}
        const st = e && e.statusCode ? Number(e.statusCode) : 0
        if (!IdempotencyCore.shouldKeepClientActionId(st, body.code, st === 0)) {
          this.submitActionId = ''
          this.submitFingerprint = ''
        }
      }
    }
  }
}
</script>

<style scoped>
.page { width: 100vw; height: 100vh; display: flex; flex-direction: column; background: #F4F6FA; }
.topbar {
  background: #fff; padding: 12px 20px;
  display: flex; align-items: center; gap: 14px;
}
.back {
  width: 34px; height: 34px; border-radius: 50%;
  background: #F4F6FA; color: #475569;
  display: flex; align-items: center; justify-content: center;
  font-size: 22px; font-weight: 600;
}
.title { font-size: 18px; font-weight: 700; }
.right { margin-left: auto; gap: 12px; }
.tag.big { font-size: 13px; padding: 5px 12px; }
.table-chip { font-size: 13px; color: #64748B; }

.main { flex: 1; display: flex; gap: 14px; padding: 14px 20px; overflow: hidden; }
.left-col { flex: 1.4; background: #fff; border-radius: 14px; padding: 16px; display: flex; flex-direction: column; overflow: hidden; }
.lh-head { justify-content: space-between; }
.lh-title { font-size: 16px; font-weight: 700; }
.lh-sub { font-size: 13px; color: #8A94A6; }
.lh-list { flex: 1; margin-top: 8px; }
.li-row { display: flex; align-items: center; gap: 12px; padding: 10px 0; border-bottom: 1px solid #F1F4F9; }
.li-icon { width: 40px; height: 40px; border-radius: 50%; flex: none; display: flex; align-items: center; justify-content: center; }
.li-ball { width: 16px; height: 16px; border-radius: 50%; }
.li-info { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.li-name { font-size: 14px; font-weight: 600; }
.li-spec { font-size: 12px; color: #8A94A6; }
.li-ctrl { display: flex; align-items: center; gap: 8px; }
.li-btn {
  width: 24px; height: 24px; border-radius: 50%;
  border: 1.5px solid #CBD5E1; color: #64748B; font-size: 14px;
  display: flex; align-items: center; justify-content: center;
}
.li-btn.plus { background: #2563EB; border-color: #2563EB; color: #fff; }
.li-qty { font-size: 14px; font-weight: 600; min-width: 20px; text-align: center; }
.li-price { width: 70px; text-align: right; font-size: 14px; font-weight: 700; color: #DC2626; }

.stall-box { border-top: 1px solid #F1F4F9; padding-top: 12px; margin-top: 8px; }
.stall-title { font-size: 13px; color: #64748B; }
.stall-row { display: flex; gap: 10px; margin-top: 8px; }
.stall-card { flex: 1; background: #F8FAFC; border-radius: 10px; padding: 10px 12px; }
.stall-name { font-size: 13px; font-weight: 600; color: #374151; }
.stall-items { display: block; font-size: 12px; color: #8A94A6; margin-top: 4px; white-space: pre-line; }

.right-col { flex: 1; display: flex; flex-direction: column; gap: 14px; overflow-y: auto; }
.panel { background: #fff; border-radius: 14px; padding: 16px; }
.p-title { font-size: 15px; font-weight: 700; }
.p-row { display: flex; justify-content: space-between; padding: 9px 0; }
.p-label { font-size: 13px; color: #8A94A6; }
.p-val { font-size: 14px; color: #1F2937; font-weight: 500; }
.remark-input {
  margin-top: 10px; width: 100%; min-height: 56px;
  border: 1.5px solid #E1E6EF; border-radius: 10px;
  padding: 10px 14px; font-size: 14px; box-sizing: border-box;
  background: #F8FAFC;
}
.switch-row { display: flex; align-items: center; justify-content: space-between; padding: 10px 0; }
.sw-name { font-size: 14px; font-weight: 600; }
.sw-sub { font-size: 12px; color: #8A94A6; margin-top: 2px; }

.footer {
  background: #fff; padding: 12px 20px;
  display: flex; align-items: center; justify-content: space-between;
}
.f-label { font-size: 12px; color: #8A94A6; }
.f-amount { font-size: 24px; font-weight: 700; color: #111827; }
.f-btn { padding: 13px 36px; }
.btn-primary.disabled { opacity: 0.6; }
</style>
