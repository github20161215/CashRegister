<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <text class="title">{{ $t('waiter.settle.title', { table: tableNo }) }}</text>
      <text class="right-hint" @click="goMember">{{ $t('waiter.settle.memberCheckout') }}</text>
    </view>

    <view class="main">
      <!-- 左：应收与金额 -->
      <view class="left-col">
        <view class="hero-card">
          <text class="hc-label">{{ $t('waiter.settle.due') }}</text>
          <text class="hc-num">{{ money(payable) }}</text>
          <text class="hc-sub">{{ $t('waiter.settle.dishAmount', { amount: money(subtotal) }) }}<text v-if="promoAmount > 0">{{ $t('waiter.settle.promoPart', { amount: money(promoAmount) }) }}</text><text v-if="memberDiscount > 0">{{ $t('waiter.settle.memberPart', { amount: money(memberDiscount) }) }}</text></text>
        </view>

        <text class="sec-title">{{ $t('waiter.settle.quickAmount') }}</text>
        <view class="quick-row">
          <view class="quick-amt" v-for="(q, i) in quickAmounts" :key="i"
                :class="{ on: received === q }" @click="received = q">
            <text>¥{{ q }}</text>
          </view>
        </view>

        <text class="sec-title">{{ $t('waiter.settle.received') }}</text>
        <view class="recv-box">
          <text class="recv-ico">💰</text>
          <input class="recv-input" type="digit" v-model="receivedText" placeholder="0.00" />
          <text class="recv-clear" @click="receivedText = ''">{{ $t('waiter.settle.clear') }}</text>
        </view>

        <view class="combo-tip" v-if="payParts.length > 1">
          <text class="ct-ico">⚠️</text>
          <text class="ct-text">{{ $t('waiter.settle.comboTip', { count: payParts.length, remain: money(remainAfterParts) }) }}</text>
        </view>

        <text class="sec-title">{{ $t('waiter.settle.remark') }}</text>
        <input class="remark-input" v-model="remark" :placeholder="$t('waiter.settle.remarkPlaceholder')" />
      </view>

      <!-- 右：支付方式 -->
      <view class="right-col">
        <text class="sec-title">{{ $t('waiter.settle.chooseMethod') }}</text>
        <view class="pay-grid">
          <view v-for="m in methods" :key="m.key"
                class="pay-cell" :class="{ on: currentMethod === m.key, disabled: m.disabled }"
                @click="selectMethod(m)">
            <text class="pm-ico">{{ m.icon }}</text>
            <text class="pm-name">{{ methodName(m) }}</text>
          </view>
        </view>

        <view class="panel">
          <text class="p-title">{{ $t('waiter.settle.paymentDetails') }}</text>
          <view class="p-row" v-for="(p, i) in payParts" :key="i">
            <text class="p-label">{{ paymentMethodLabel(p.label || p.method) }}</text>
            <text class="p-val">¥{{ money(p.amount) }}</text>
          </view>
          <view class="p-row" style="border-top: 1px solid #F1F4F9; margin-top: 4px; padding-top: 12px;">
            <text class="p-label strong">{{ $t('waiter.settle.pendingTotal') }}</text>
            <text class="p-val strong blue">¥{{ money(payable - remainAfterParts) }}</text>
          </view>
        </view>

        <view class="panel qrcode-panel" v-if="currentMethod === 'wechat' || currentMethod === 'alipay'">
          <text class="p-title">{{ $t('waiter.settle.qrcode') }}</text>
          <view class="qrcode"><text class="qr-tip">{{ $t('waiter.settle.qrTip') }}</text></view>
        </view>
      </view>
    </view>

    <!-- 底部 -->
    <view class="footer">
      <text class="f-info">{{ $t('waiter.settle.footerInfo', { method: currentMethodName, received: money(currentAmount), change: money(changeAmount) }) }}</text>
      <view class="row" style="gap: 14px;">
        <view class="btn-ghost f-btn" @click="goBack"><text>{{ $t('waiter.settle.cancel') }}</text></view>
        <view class="btn-primary f-btn" :class="{ disabled: submitting }" @click="confirmPay">
          <text>{{ submitting ? $t('waiter.settle.receiving') : (remainAfterParts <= 0.001 ? $t('waiter.settle.confirmCheckout') : $t('waiter.settle.recordPayment')) }}</text>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { pay } from '@/api/index.js'
import { formatMoney } from '@/utils/money.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      tableId: 0, tableNo: '', orderId: 0,
      payable: 0, subtotal: 0,
      promoId: 0, promoName: '', promoAmount: 0,
      memberId: 0, memberDiscount: 0,
      remark: '',
      receivedText: '',
      payActionId: '',          // 收款幂等键：失败重试复用，成功后释放
      currentMethod: 'wechat',
      // 服务端仅支持：现金 / 扫码支付 / 银行卡 / 会员余额
      methods: [
        { key: 'wechat', nameKey: 'wechat', icon: '💬', server: '扫码支付' },
        { key: 'alipay', nameKey: 'alipay', icon: '🅰️', server: '扫码支付' },
        { key: 'member', nameKey: 'memberBalance', icon: '👤', server: '会员余额' },
        { key: 'cash', nameKey: 'cash', icon: '💵', server: '现金' },
        { key: 'bank', nameKey: 'bank', icon: '💳', server: '银行卡' },
        { key: 'hold', nameKey: 'hold', icon: '📖', disabled: true },
        { key: 'combo', nameKey: 'split', icon: '⊕' },
        { key: 'custom', nameKey: 'custom', icon: '＋', disabled: true }
      ],
      payParts: [],
      submitting: false
    }
  },
  computed: {
    user() { return storage.user.get() || {} },
    received() { return parseFloat(this.receivedText) || 0 },
    currentMethodObj() { return this.methods.find(m => m.key === this.currentMethod) || {} },
    currentMethodName() { return this.methodName(this.currentMethodObj) },
    currentAmount() {
      if (this.currentMethod === 'combo') return this.received
      return this.received || this.payable
    },
    changeAmount() {
      // 现金时实收-应收为找零（仅当单笔收款）
      if (this.currentMethod === 'cash' && this.received > this.payable && !this.payParts.length) {
        return Math.round((this.received - this.payable) * 100) / 100
      }
      return 0
    },
    partsTotal() { return this.payParts.reduce((s, p) => s + p.amount, 0) },
    remainAfterParts() {
      return Math.max(0, Math.round((this.payable - this.partsTotal) * 100) / 100)
    },
    quickAmounts() {
      const base = this.payable
      const set = new Set([Math.ceil(base)])
      ;[300, 500].forEach(v => { if (v >= base) set.add(v) })
      if (base + 100 <= 9999) set.add(Math.ceil(base / 100) * 100)
      return [...set].slice(0, 4)
    }
  },
  onLoad(options) {
    this.tableId = parseInt(options.tableId) || 0
    this.tableNo = options.tableNo || ''
    this.orderId = parseInt(options.orderId) || 0
    this.payable = parseFloat(options.payable) || 0
    this.subtotal = parseFloat(options.subtotal) || 0
    this.promoId = parseInt(options.promoId) || 0
    this.promoName = decodeURIComponent(options.promoName || '')
    this.promoAmount = parseFloat(options.promoAmount) || 0
    this.memberId = parseInt(options.memberId) || 0
    this.memberDiscount = parseFloat(options.memberDiscount) || 0
    this.remark = decodeURIComponent(options.remark || '')
    this.receivedText = String(this.payable)
  },
  methods: {
    money: formatMoney,
    methodName(method) {
      return method && method.nameKey ? this.$t('waiter.settle.' + method.nameKey) : ''
    },
    paymentMethodLabel(label) {
      const keys = {
        扫码支付: 'scanPay',
        会员余额: 'memberBalance',
        现金: 'cash',
        银行卡: 'bank',
        挂账: 'hold'
      }
      return keys[label] ? this.$t('waiter.settle.' + keys[label]) : label
    },
    selectMethod(m) {
      if (m.disabled) {
        uni.showToast({ title: this.$t('waiter.settle.methodUnavailable'), icon: 'none' })
        return
      }
      if (m.key === 'member') { this.goMember(); return }
      this.currentMethod = m.key
    },
    // 组合支付：把当前这笔加入明细
    addPart() {
      if (this.currentAmount <= 0) return false
      const remain = this.remainAfterParts
      if (this.currentMethod !== 'cash' && this.currentAmount > remain + 0.001) {
        uni.showToast({ title: this.$t('waiter.settle.amountExceedsRemain', { remain: remain.toFixed(2) }), icon: 'none' })
        return false
      }
      this.payParts.push({
        method: this.currentMethodObj.server,
        key: this.currentMethod,
        amount: Math.min(this.currentAmount, remain)
      })
      this.receivedText = this.remainAfterParts > 0 ? String(this.remainAfterParts) : ''
      return true
    },
    buildPayload(amount, change) {
      const isMember = this.currentMethod === 'member'
      if (!this.payActionId) {
        this.payActionId = 'waiter-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10)
      }
      return {
        orderId: this.orderId,
        method: this.currentMethodObj.server || '扫码支付',
        amount,
        changeAmount: change,
        clientActionId: this.payActionId,
        memberId: isMember ? this.memberId : (this.memberId || 0),
        balanceUsed: isMember ? amount : 0,
        promoId: this.promoId,
        promoName: this.promoName,
        promoAmount: this.promoAmount,
        remark: this.remark
      }
    },
    confirmPay() {
      if (this.submitting) return
      const remain = this.remainAfterParts
      if (this.currentMethod === 'combo') {
        // 组合支付：先记一笔，再提示继续
        if (this.currentAmount <= 0) {
          uni.showToast({ title: this.$t('waiter.settle.enterPartAmount'), icon: 'none' })
          return
        }
        const amount = Math.min(this.currentAmount, remain)
        this.submitPart(amount, false)
        return
      }
      const isLast = !this.payParts.length || remain <= this.currentAmount + 0.001
      const amount = this.payParts.length
        ? Math.min(this.currentAmount, remain)
        : (this.currentMethod === 'cash' ? this.currentAmount : this.payable)
      if (amount <= 0) {
        uni.showToast({ title: this.$t('waiter.settle.enterReceived'), icon: 'none' })
        return
      }
      const change = this.changeAmount
      if (!isLast && this.currentAmount < remain - 0.001) {
        // 不够收清：记一笔（组合支付的另一种形态）
        this.submitPart(amount, false)
        return
      }
      this.submitPart(amount, true, change)
    },
    submitPart(amount, last, change = 0) {
      this.submitting = true
      pay.orderPay(this.buildPayload(amount, change)).then(res => {
        this.submitting = false
        if (res.success) {
          const d = res.data || {}
          this.payActionId = ''   // 本笔成功后释放幂等键，下一笔生成新键
          if (d.settled) {
            // 已收齐 → 结账成功页
            uni.redirectTo({
              url: `/pages/waiter/pay-success/pay-success?tableId=${this.tableId}&tableNo=${this.tableNo}&orderId=${this.orderId}`
                + `&payable=${d.total || this.payable}&received=${(Number(d.received) || 0) + (Number(d.receivedBalance) || 0)}&method=${encodeURIComponent(d.payMethod || '')}`
                + `&memberName=${encodeURIComponent(d.memberName || '')}&balanceUsed=${d.balanceUsed || 0}&change=${d.changeAmount || 0}`
                + `&printEventId=${encodeURIComponent(d.printEventId || '')}`
            })
          } else {
            uni.showToast({ title: this.$t('waiter.settle.receivedOne', { remain: d.remain || 0 }), icon: 'success' })
            this.payParts.push({ label: d.payMethod || this.$t('waiter.settle.paymentReceived'), amount })
            this.receivedText = String(d.remain || '')
          }
        } else {
          uni.showToast({ title: res.message || this.$t('waiter.settle.paymentFailed'), icon: 'none' })
        }
      }).catch(() => { this.submitting = false })
    },
    goMember() {
      uni.navigateTo({
        url: `/pages/waiter/member-pay/member-pay?tableId=${this.tableId}&tableNo=${this.tableNo}&orderId=${this.orderId}&payable=${this.payable}`
          + `&subtotal=${this.subtotal}&promoId=${this.promoId}&promoName=${encodeURIComponent(this.promoName)}&promoAmount=${this.promoAmount}`
      })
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
.right-hint { margin-left: auto; font-size: 14px; color: #2563EB; }

.main { flex: 1; display: flex; gap: 16px; padding: 14px 20px; overflow: hidden; }
.left-col { flex: 1; display: flex; flex-direction: column; overflow-y: auto; }
.hero-card {
  background: linear-gradient(135deg, #0B1526, #142B4E);
  border-radius: 16px; padding: 22px 24px; color: #fff;
}
.hc-label { font-size: 13px; color: #8FA5C5; }
.hc-num { display: block; font-size: 40px; font-weight: 700; margin-top: 6px; }
.hc-sub { display: block; font-size: 13px; color: #8FA5C5; margin-top: 6px; }

.sec-title { font-size: 14px; font-weight: 600; color: #374151; margin: 16px 0 8px; }
.quick-row { display: flex; gap: 10px; }
.quick-amt {
  flex: 1; background: #fff; border: 1.5px solid #E1E6EF; border-radius: 10px;
  padding: 12px 0; text-align: center; font-size: 15px; font-weight: 600; color: #374151;
}
.quick-amt.on { border-color: #2563EB; background: #EFF5FF; color: #2563EB; }
.recv-box {
  display: flex; align-items: center; background: #fff;
  border: 1.5px solid #2563EB; border-radius: 12px; padding: 4px 16px; height: 54px;
}
.recv-ico { font-size: 16px; margin-right: 10px; }
.recv-input { flex: 1; font-size: 22px; font-weight: 700; }
.recv-clear { color: #8A94A6; font-size: 13px; }
.combo-tip { background: #EFF5FF; border-radius: 10px; padding: 10px 14px; display: flex; gap: 8px; margin-top: 14px; }
.ct-ico { font-size: 13px; }
.ct-text { font-size: 13px; color: #1E50A0; line-height: 1.5; }
.remark-input {
  background: #fff; border: 1.5px solid #E1E6EF; border-radius: 10px;
  padding: 12px 14px; font-size: 14px;
}

.right-col { flex: 1.2; overflow-y: auto; }
.pay-grid { display: flex; flex-wrap: wrap; gap: 12px; }
.pay-cell {
  width: calc(33.33% - 8px); background: #fff;
  border: 1.5px solid #E1E6EF; border-radius: 14px;
  padding: 20px 0; display: flex; flex-direction: column; align-items: center; gap: 8px;
  box-sizing: border-box;
}
.pay-cell.on { border-color: #2563EB; background: #EFF5FF; }
.pay-cell.disabled { opacity: 0.5; }
.pm-ico { font-size: 24px; }
.pm-name { font-size: 14px; color: #374151; }
.pay-cell.on .pm-name { color: #2563EB; font-weight: 600; }

.panel { background: #fff; border-radius: 14px; padding: 16px; margin-top: 14px; }
.p-title { font-size: 15px; font-weight: 700; }
.p-row { display: flex; justify-content: space-between; padding: 7px 0; }
.p-label { font-size: 13px; color: #8A94A6; }
.p-label.strong { color: #374151; font-weight: 700; font-size: 14px; }
.p-val { font-size: 14px; font-weight: 500; }
.p-val.strong { font-size: 16px; font-weight: 700; }
.p-val.blue { color: #2563EB; }
.qrcode-panel { display: flex; flex-direction: column; }
.qrcode {
  margin-top: 10px; height: 120px; background: #F8FAFC;
  border: 1.5px dashed #D9E1EC; border-radius: 12px;
  display: flex; align-items: center; justify-content: center;
}
.qr-tip { font-size: 13px; color: #8A94A6; text-align: center; white-space: pre-line; line-height: 1.8; }

.footer { background: #fff; padding: 12px 20px; display: flex; align-items: center; justify-content: space-between; }
.f-info { font-size: 13px; color: #64748B; }
.f-btn { padding: 13px 34px; }
.btn-primary.disabled { opacity: 0.6; }
</style>
