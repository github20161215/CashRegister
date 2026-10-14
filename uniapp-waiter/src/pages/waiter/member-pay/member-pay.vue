<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <text class="title">会员结账</text>
      <view class="search-wrap">
        <text class="s-ico">🔍</text>
        <input class="s-input" v-model="phone" placeholder="手机号 / 会员卡号 / 姓名" @confirm="doLookup" />
        <view class="s-btn" @click="doLookup"><text>搜索</text></view>
      </view>
    </view>

    <view class="main">
      <!-- 左：会员匹配 -->
      <view class="left-col">
        <text class="sec-title">匹配到的会员</text>
        <scroll-view scroll-y class="member-list">
          <view v-for="m in members" :key="m.id"
                class="m-card" :class="{ chosen: selected && selected.id === m.id }"
                @click="selectMember(m)">
            <view class="row" style="justify-content: space-between;">
              <view class="row">
                <view class="m-avatar" :style="{ background: m.levelColor || '#2563EB' }">{{ m.name ? m.name[0] : '?' }}</view>
                <view class="col" style="margin-left: 12px;">
                  <view class="row" style="gap: 8px;">
                    <text class="m-name">{{ m.name }}</text>
                    <view class="tag" :style="{ background: (m.levelColor || '#2563EB') + '22', color: m.levelColor || '#2563EB' }">{{ m.level }}</view>
                  </view>
                  <text class="m-phone">{{ m.phone }} · {{ m.consumeCount || 0 }} 次消费</text>
                </view>
              </view>
              <view class="tag" :class="selected && selected.id === m.id ? 'tag-blue' : 'tag-gray'">
                {{ selected && selected.id === m.id ? '已选' : '选择' }}
              </view>
            </view>
            <view class="m-stats">
              <view class="m-stat">
                <text class="ms-num">{{ money(m.balance) }}</text>
                <text class="ms-label">储值余额</text>
              </view>
              <view class="m-stat">
                <text class="ms-num orange">{{ m.points || 0 }}</text>
                <text class="ms-label">可用积分</text>
              </view>
              <view class="m-stat">
                <text class="ms-num">{{ money(m.totalConsume) }}</text>
                <text class="ms-label">累计消费</text>
              </view>
            </view>
          </view>
          <view v-if="!members.length" class="empty">
            <text>{{ searched ? '未找到该手机号对应的会员' : '输入手机号查询会员' }}</text>
          </view>
        </scroll-view>
      </view>

      <!-- 右：结算明细 -->
      <view class="right-col">
        <view class="panel">
          <text class="p-title">结算明细</text>
          <view class="p-row"><text class="p-label">应收金额</text><text class="p-val strong">¥{{ money(payable) }}</text></view>
          <view class="p-row">
            <text class="p-label">会员等级折扣</text>
            <text class="p-val" :class="{ green: levelDiscount > 0 }">
              {{ levelDiscount > 0 ? '- ¥' + money(levelDiscount) : '无折扣' }}
            </text>
          </view>
          <view class="p-row">
            <text class="p-label">积分抵扣</text>
            <text class="p-val muted">未使用（{{ selected ? selected.points || 0 : 0 }} 分）</text>
          </view>
        </view>

        <view class="panel" v-if="selected">
          <view class="switch-row">
            <view class="col">
              <text class="sw-name">使用余额抵扣</text>
              <text class="sw-sub">余额 ¥{{ money(selected.balance) }}，可全额抵扣</text>
            </view>
            <switch :checked="useBalance" @change="e => useBalance = e.detail.value" color="#2563EB" />
          </view>
          <view class="member-pay-box">
            <text class="mp-label">会员应付</text>
            <text class="mp-num">¥{{ money(memberPayable) }}</text>
            <text class="mp-sub" v-if="useBalance">余额剩余 ¥{{ money(balanceLeft) }}</text>
          </view>
        </view>

        <view class="panel">
          <text class="p-title">打印</text>
          <view class="switch-row">
            <view class="col">
              <text class="sw-name">打印前台小票</text>
              <text class="sw-sub">同步到主收银前台打印机</text>
            </view>
            <switch :checked="printFront" @change="e => printFront = e.detail.value" color="#2563EB" />
          </view>
          <view class="switch-row">
            <view class="col">
              <text class="sw-name">短信通知会员</text>
              <text class="sw-sub">发送消费与余额变动提醒</text>
            </view>
            <switch :checked="notifySms" @change="e => notifySms = e.detail.value" color="#2563EB" />
          </view>
        </view>

        <view class="btn-primary confirm-btn" :class="{ disabled: !selected || submitting }" @click="confirmMemberPay">
          <text>{{ submitting ? '结账中…' : '确认会员结账' }}</text>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { member, pay } from '@/api/index.js'
import { formatMoney } from '@/utils/money.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      tableId: 0, tableNo: '', orderId: 0,
      payable: 0, subtotal: 0,
      promoId: 0, promoName: '', promoAmount: 0,
      phone: '', members: [], selected: null, searched: false,
      useBalance: true, printFront: true, notifySms: false,
      submitting: false
    }
  },
  computed: {
    user() { return storage.user.get() || {} },
    levelDiscount() {
      if (!this.selected || !this.selected.levelRate || this.selected.levelRate >= 1) return 0
      return Math.round(this.subtotal * (1 - this.selected.levelRate) * 100) / 100
    },
    memberPayable() {
      if (!this.selected) return this.payable
      const afterLevel = Math.max(0, Math.round((this.payable - this.levelDiscount) * 100) / 100)
      if (this.useBalance) return Math.max(0, Math.round((afterLevel - this.selected.balance) * 100) / 100)
      return afterLevel
    },
    balanceLeft() {
      if (!this.selected) return 0
      const afterLevel = Math.max(0, Math.round((this.payable - this.levelDiscount) * 100) / 100)
      const used = Math.min(this.selected.balance, afterLevel)
      return Math.round((this.selected.balance - used) * 100) / 100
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
  },
  methods: {
    money: formatMoney,
    async doLookup() {
      if (!this.phone.trim()) {
        uni.showToast({ title: '请输入手机号/卡号/姓名', icon: 'none' })
        return
      }
      try {
        const res = await member.lookup(this.phone.trim())
        this.searched = true
        if (res && res.success) {
          this.members = (res.data && res.data.members) || []
          if (!this.members.length) uni.showToast({ title: '未找到对应会员', icon: 'none' })
          else if (!this.selected) this.selected = this.members[0]
        } else {
          this.members = []
          uni.showToast({ title: (res && res.message) || '查询失败', icon: 'none' })
        }
      } catch (e) { /* toast 已由请求层提示 */ }
    },
    selectMember(m) { this.selected = m },
    confirmMemberPay() {
      if (!this.selected || this.submitting) return
      const afterLevel = Math.max(0, Math.round((this.payable - this.levelDiscount) * 100) / 100)
      const balanceUsed = this.useBalance ? Math.min(this.selected.balance, afterLevel) : 0
      const cashNeed = Math.round((afterLevel - balanceUsed) * 100) / 100

      const doPay = (cashPart, payMethod) => {
        this.submitting = true
        // 1) 会员余额抵扣（先收）
        const tasks = []
        if (balanceUsed > 0) {
          tasks.push(pay.orderPay({
            orderId: this.orderId, method: '会员余额', amount: balanceUsed,
            memberId: this.selected.id, balanceUsed,
            promoId: this.promoId, promoName: this.promoName, promoAmount: this.promoAmount,
            remark: `会员${this.selected.name}余额抵扣`
          }))
        }
        if (cashPart > 0) {
          tasks.push(pay.orderPay({
            orderId: this.orderId, method: payMethod, amount: cashPart,
            promoId: balanceUsed > 0 ? 0 : this.promoId,
            promoName: balanceUsed > 0 ? '' : this.promoName,
            promoAmount: balanceUsed > 0 ? 0 : this.promoAmount,
            remark: this.remark
          }))
        }
        Promise.all(tasks).then(results => {
          this.submitting = false
          const last = results[results.length - 1] || {}
          const d = last.data || {}
          if (last.success && d.settled) {
            uni.redirectTo({
              url: `/pages/waiter/pay-success/pay-success?tableId=${this.tableId}&tableNo=${this.tableNo}&orderId=${this.orderId}`
                + `&payable=${d.total || this.payable}&received=${d.received}&method=${encodeURIComponent('会员结账')}`
                + `&memberName=${encodeURIComponent(this.selected.name)}&balanceUsed=${d.balanceUsed || balanceUsed}&change=0`
            })
          } else if (last.success) {
            uni.showToast({ title: last.message || '已收一笔，还有剩余', icon: 'none' })
          } else {
            uni.showToast({ title: last.message || '结账失败', icon: 'none' })
          }
        }).catch(e => {
          this.submitting = false
          uni.showToast({ title: '结账中途失败，请到收银机核对收款进度', icon: 'none' })
        })
      }

      if (cashNeed <= 0.001) {
        doPay(0, '')
      } else {
        // 余额不够：剩余部分用微信收款
        uni.showModal({
          title: '余额不足部分',
          content: `余额抵扣 ¥${balanceUsed.toFixed(2)}，剩余 ¥${cashNeed.toFixed(2)} 将用微信收款，确定吗？`,
          success: (res) => { if (res.confirm) doPay(cashNeed, '扫码支付') }
        })
      }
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
.search-wrap {
  margin-left: auto; display: flex; align-items: center;
  background: #F4F6FA; border-radius: 20px; padding: 6px 8px 6px 14px; width: 380px;
}
.s-ico { font-size: 13px; margin-right: 8px; }
.s-input { flex: 1; font-size: 14px; }
.s-btn { background: #2563EB; color: #fff; border-radius: 14px; padding: 6px 16px; font-size: 13px; }

.main { flex: 1; display: flex; gap: 14px; padding: 14px 20px; overflow: hidden; }
.left-col { flex: 1.2; display: flex; flex-direction: column; overflow: hidden; }
.sec-title { font-size: 14px; font-weight: 700; color: #111827; margin-bottom: 8px; }
.member-list { flex: 1; }
.m-card { background: #fff; border-radius: 14px; padding: 16px; margin-bottom: 10px; border: 1.5px solid transparent; }
.m-card.chosen { border-color: #2563EB; }
.m-avatar {
  width: 42px; height: 42px; border-radius: 12px;
  color: #fff; font-size: 17px; font-weight: 700;
  display: flex; align-items: center; justify-content: center;
}
.m-name { font-size: 16px; font-weight: 700; }
.m-phone { font-size: 12px; color: #8A94A6; margin-top: 3px; }
.m-stats { display: flex; gap: 10px; margin-top: 14px; }
.m-stat { flex: 1; background: #F8FAFC; border-radius: 10px; padding: 10px 12px; }
.ms-num { display: block; font-size: 17px; font-weight: 700; color: #2563EB; }
.ms-num.orange { color: #EA580C; }
.ms-label { font-size: 11px; color: #8A94A6; margin-top: 3px; }
.empty { padding: 60px 0; text-align: center; color: #8A94A6; font-size: 14px; }

.right-col { flex: 1; overflow-y: auto; }
.panel { background: #fff; border-radius: 14px; padding: 16px; margin-bottom: 12px; }
.p-title { font-size: 15px; font-weight: 700; }
.p-row { display: flex; justify-content: space-between; padding: 9px 0; }
.p-label { font-size: 13px; color: #8A94A6; }
.p-val { font-size: 14px; font-weight: 500; }
.p-val.strong { font-size: 16px; font-weight: 700; }
.p-val.green { color: #DC2626; }
.p-val.muted { color: #B0BAC9; }
.switch-row { display: flex; align-items: center; justify-content: space-between; padding: 8px 0; }
.sw-name { font-size: 14px; font-weight: 600; }
.sw-sub { font-size: 12px; color: #8A94A6; margin-top: 2px; }
.member-pay-box {
  margin-top: 8px; background: #EFF5FF; border-radius: 12px; padding: 14px 16px;
  display: flex; flex-direction: column;
}
.mp-label { font-size: 13px; color: #2563EB; }
.mp-num { font-size: 30px; font-weight: 700; color: #2563EB; margin-top: 4px; }
.mp-sub { font-size: 12px; color: #8A94A6; margin-top: 4px; }
.confirm-btn { height: 52px; }
.btn-primary.disabled { opacity: 0.55; }
</style>
