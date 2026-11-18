<template>
  <view class="md-page">
    <!-- 顶部导航（深色区域） -->
    <view class="hero">
      <view class="navbar">
        <view class="nav-back" @click="goBack">
          <lsf-icon name="back" :size="18" />
        </view>
        <text class="nav-title">{{ $t('boss.memberDetail.title') }}</text>
        <view class="nav-right"></view>
      </view>
      <view class="hero-user">
        <view class="avatar">{{ (m.name || '?').slice(0, 1) }}</view>
        <view class="hu-mid">
          <view class="hu-name-row">
            <text class="hu-name">{{ m.name }}</text>
            <view class="hu-level">{{ m.level }}</view>
          </view>
          <text class="hu-sub">{{ m.phone || '—' }} · {{ $t('boss.memberDetail.joinedAt', { date: m.joinedAt }) }}</text>
        </view>
      </view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 余额面板 -->
      <view class="panel">
        <view class="p-balance">
          <view class="p-left">
            <text class="p-label">{{ $t('boss.memberDetail.balance') }}</text>
            <text class="p-val">{{ fmt(m.balance) }}</text>
            <text class="p-sub" v-if="m.balanceGift > 0">{{ $t('boss.memberDetail.giftIncluded', { amount: fmt(m.balanceGift) }) }}</text>
          </view>
          <view class="p-right">
            <text class="p-label">{{ $t('boss.memberDetail.points') }}</text>
            <text class="p-points">{{ m.points }}</text>
          </view>
        </view>
        <view class="p-tabs">
          <view class="p-tab" :class="{ active: seg === 'card' }" @click="seg = 'card'"><text>{{ $t('boss.memberDetail.memberCard') }}</text></view>
          <view class="p-tab" :class="{ active: seg === 'logs' }" @click="seg = 'logs'"><text>{{ $t('boss.memberDetail.consumeLogs') }}</text></view>
        </view>
      </view>

      <!-- 三统计卡 -->
      <view class="stat-row">
        <view class="stat-card">
          <text class="v">{{ m.consumeCount }}</text>
          <text class="l">{{ $t('boss.memberDetail.consumeCount') }}</text>
        </view>
        <view class="stat-card">
          <text class="v">{{ fmtShort(m.totalConsume) }}</text>
          <text class="l">{{ $t('boss.memberDetail.totalSpend') }}</text>
        </view>
        <view class="stat-card">
          <text class="v">{{ fmtShort(m.avgConsume) }}</text>
          <text class="l">{{ $t('boss.memberDetail.avgSpend') }}</text>
        </view>
      </view>

      <!-- 会员卡明细 -->
      <view class="card" v-if="seg === 'card'">
        <text class="card-title">{{ $t('boss.memberDetail.cardInfo') }}</text>
        <view class="kv"><text class="k">{{ $t('boss.memberDetail.cardNo') }}</text><text class="v">{{ m.cardNo }}</text></view>
        <view class="kv"><text class="k">{{ $t('boss.memberDetail.level') }}</text><text class="v">{{ m.level }}</text></view>
        <view class="kv"><text class="k">{{ $t('boss.memberDetail.baseBalance') }}</text><text class="v">¥{{ fmt(m.balanceBase) }}</text></view>
        <view class="kv"><text class="k">{{ $t('boss.memberDetail.giftBalance') }}</text><text class="v">¥{{ fmt(m.balanceGift) }}</text></view>
        <view class="kv"><text class="k">{{ $t('boss.memberDetail.availableBalance') }}</text><text class="v strong">¥{{ fmt(m.balance) }}</text></view>
        <view class="kv"><text class="k">{{ $t('boss.memberDetail.totalRecharge') }}</text><text class="v">¥{{ fmt(m.rechargeTotal) }}</text></view>
        <view class="kv"><text class="k">{{ $t('boss.memberDetail.totalGift') }}</text><text class="v">¥{{ fmt(m.giftTotal) }}</text></view>
        <view class="kv"><text class="k">{{ $t('boss.memberDetail.status') }}</text><text class="v">{{ m.status }}</text></view>
      </view>

      <!-- 消费记录 -->
      <view class="card" v-if="seg === 'logs'">
        <text class="card-title">{{ $t('boss.memberDetail.recent') }}</text>
        <view class="log-row" v-for="l in m.logs" :key="l.id">
          <view class="log-ico" :class="logCls(l.type)"><lsf-icon :name="logIcon(l.type)" :size="15" /></view>
          <view class="log-mid">
            <text class="log-title">{{ l.title }}</text>
            <text class="log-time">{{ shortTime(l.createdAt) }}<template v-if="l.remark"> · {{ l.remark.slice(0, 18) }}</template></text>
          </view>
          <text class="log-amount" :class="{ plus: l.amount > 0 }">
            {{ l.amount > 0 ? '+' : '' }}{{ l.amount !== 0 ? '¥' + fmt(Math.abs(l.amount)) : $t('boss.memberDetail.pointsChange', { count: l.pointsChange }) }}
          </text>
        </view>
        <view class="empty-logs" v-if="!(m.logs || []).length"><text>{{ $t('boss.memberDetail.noLogs') }}</text></view>
      </view>

      <view class="bottom-pad"></view>
    </scroll-view>

    <!-- 底部操作 -->
    <view class="footer">
      <view class="f-btn ghost" @click="openEdit"><text>{{ $t('boss.memberDetail.editProfile') }}</text></view>
      <view class="f-btn primary" @click="openRecharge"><text>{{ $t('boss.memberDetail.recharge') }}</text></view>
      <view class="f-btn ghost" @click="openLevel"><text>{{ $t('boss.memberDetail.adjustLevel') }}</text></view>
    </view>

    <!-- 编辑资料弹窗 -->
    <view class="mask" v-if="showEdit" @click="showEdit = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ $t('boss.memberDetail.editProfile') }}</text>
        <view class="form-row"><text class="f-label">{{ $t('boss.memberDetail.name') }}</text><input class="f-ipt" v-model="editForm.name" :placeholder="$t('boss.memberDetail.namePlaceholder')" /></view>
        <view class="form-row"><text class="f-label">{{ $t('boss.memberDetail.phone') }}</text><input class="f-ipt" v-model="editForm.phone" type="number" maxlength="11" :placeholder="$t('boss.memberDetail.phonePlaceholder')" /></view>
        <view class="form-row"><text class="f-label">{{ $t('boss.memberDetail.gender') }}</text>
          <view class="seg-group">
            <view class="seg" :class="{ on: editForm.gender === '男' }" @click="editForm.gender = '男'"><text>{{ $t('boss.memberDetail.male') }}</text></view>
            <view class="seg" :class="{ on: editForm.gender === '女' }" @click="editForm.gender = '女'"><text>{{ $t('boss.memberDetail.female') }}</text></view>
            <view class="seg" :class="{ on: editForm.gender === '保密' }" @click="editForm.gender = '保密'"><text>{{ $t('boss.memberDetail.secret') }}</text></view>
          </view>
        </view>
        <view class="form-row"><text class="f-label">{{ $t('boss.memberDetail.birthday') }}</text>
          <picker mode="date" :value="editForm.birthday || '2000-01-01'" @change="e => editForm.birthday = e.detail.value">
            <text class="f-picker">{{ editForm.birthday || $t('boss.memberDetail.selectDate') }}</text>
          </picker>
        </view>
        <view class="modal-btns">
          <view class="f-btn ghost" @click="showEdit = false"><text>{{ $t('boss.memberDetail.cancel') }}</text></view>
          <view class="f-btn primary" @click="saveProfile"><text>{{ $t('boss.memberDetail.save') }}</text></view>
        </view>
      </view>
    </view>

    <!-- 调整等级弹窗 -->
    <view class="mask" v-if="showLevel" @click="showLevel = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ $t('boss.memberDetail.adjustLevel') }}</text>
        <view class="level-list">
          <view
            v-for="lv in m.levels" :key="lv"
            class="level-item" :class="{ on: levelPick === lv }"
            @click="levelPick = lv"
          >
            <text>{{ lv }}</text>
            <lsf-icon v-if="levelPick === lv" name="check" :size="15" />
          </view>
        </view>
        <view class="modal-btns">
          <view class="f-btn ghost" @click="showLevel = false"><text>{{ $t('boss.memberDetail.cancel') }}</text></view>
          <view class="f-btn primary" @click="saveLevel"><text>{{ $t('boss.memberDetail.confirmAdjust') }}</text></view>
        </view>
      </view>
    </view>

    <!-- 储值充值弹窗 -->
    <view class="mask" v-if="showRecharge" @click="closeRecharge">
      <view class="modal recharge-modal" @click.stop>
        <text class="modal-title">{{ $t('boss.memberDetail.rechargeTitle') }}</text>
        <view class="rc-member">
          <text>{{ m.name }} · {{ m.cardNo }}</text>
          <text>{{ $t('boss.memberDetail.availableBalance') }} ¥{{ fmt(m.balance) }}</text>
        </view>
        <view class="form-row">
          <text class="f-label">{{ $t('boss.memberDetail.principal') }}</text>
          <input class="f-ipt" v-model="rc.amount" type="digit" :placeholder="$t('boss.memberDetail.amountPlaceholder')" @input="onRcAmountInput" />
        </view>
        <view class="rc-rules" v-if="rc.quote && rc.quote.plans && rc.quote.plans.length">
          <text class="f-label">{{ $t('boss.memberDetail.availablePlans') }}</text>
          <view
            v-for="p in rc.quote.plans" :key="p.promoId"
            class="rc-plan" :class="{ on: rc.promoId === p.promoId, dim: !p.qualified }"
            @click="pickPlan(p)"
          >
            <text class="rcp-name">{{ p.name }}</text>
            <text class="rcp-rule">{{ $t('boss.memberDetail.planRule', { threshold: fmt(p.threshold), gift: fmt(p.giftAmount), credit: fmt(p.creditAmount) }) }}</text>
          </view>
        </view>
        <view class="rc-calc" v-if="rc.quote">
          <view class="kv"><text class="k">{{ $t('boss.memberDetail.principal') }}</text><text class="v">¥{{ fmt(rc.quote.principal) }}</text></view>
          <view class="kv"><text class="k">{{ $t('boss.memberDetail.gift') }}</text><text class="v">+¥{{ fmt(rc.quote.gift) }}</text></view>
          <view class="kv"><text class="k">{{ $t('boss.memberDetail.credit') }}</text><text class="v strong">¥{{ fmt(rc.quote.creditAmount) }}</text></view>
        </view>
        <view class="form-row">
          <text class="f-label">{{ $t('boss.memberDetail.payMethod') }}</text>
          <view class="seg-group">
            <view class="seg" :class="{ on: rc.payMethod === '扫码支付' }" @click="rc.payMethod = '扫码支付'"><text>{{ $t('cashier.member.scanPay') }}</text></view>
            <view class="seg" :class="{ on: rc.payMethod === '现金' }" @click="rc.payMethod = '现金'"><text>{{ $t('cashier.member.cash') }}</text></view>
            <view class="seg" :class="{ on: rc.payMethod === '银行卡' }" @click="rc.payMethod = '银行卡'"><text>{{ $t('cashier.member.bankCard') }}</text></view>
          </view>
        </view>
        <view class="rc-result" v-if="rc.result">
          <view class="kv"><text class="k">{{ $t('boss.memberDetail.thisPrincipal') }}</text><text class="v">¥{{ fmt(rc.result.amount) }}</text></view>
          <view class="kv"><text class="k">{{ $t('boss.memberDetail.thisGift') }}</text><text class="v">+¥{{ fmt(rc.result.gift) }}</text></view>
          <view class="kv"><text class="k">{{ $t('boss.memberDetail.credit') }}</text><text class="v">¥{{ fmt(rc.result.creditAmount) }}</text></view>
          <view class="kv"><text class="k">{{ $t('boss.memberDetail.balanceAfter') }}</text><text class="v strong">¥{{ fmt(rc.result.balance) }}</text></view>
        </view>
        <view class="modal-btns">
          <view class="f-btn ghost" @click="closeRecharge"><text>{{ $t('boss.memberDetail.close') }}</text></view>
          <view class="f-btn primary" :class="{ disabled: rc.submitting }" @click="submitRecharge"><text>{{ $t('boss.memberDetail.confirmRecharge') }}</text></view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      id: 0,
      m: { logs: [], levels: [] },
      seg: 'card',
      showEdit: false,
      showLevel: false,
      editForm: { name: '', phone: '', gender: '保密', birthday: '' },
      levelPick: '',
      showRecharge: false,
      rc: {
        amount: '', promoId: 0, payMethod: '扫码支付',
        quote: null, result: null, submitting: false, clientActionId: ''
      }
    }
  },
  onLoad(q) {
    this.id = parseInt(q.id || 0)
    this.loadData()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/members/members') },
    fmt(n) {
      return Number(n || 0).toLocaleString(this.$i18n.locale || 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    },
    fmtShort(n) {
      return Number(n || 0).toLocaleString(this.$i18n.locale || 'en-US', { maximumFractionDigits: 0 })
    },
    shortTime(t) {
      const s = String(t || '')
      return s.length >= 16 ? s.slice(5, 16) : s
    },
    logIcon(type) {
      return type === '储值' ? 'pay' : (type === '积分' ? 'promo' : 'dish')
    },
    logCls(type) {
      return type === '储值' ? 'recharge' : (type === '积分' ? 'point' : 'consume')
    },
    async loadData() {
      try {
        const res = await boss.memberDetail(this.id)
        this.m = res || {}
        this.levelPick = this.m.level
      } catch (e) { /* request 层已 toast */ }
    },
    openEdit() {
      this.editForm = {
        name: this.m.name || '',
        phone: this.m.phone || '',
        gender: this.m.gender || '保密',
        birthday: this.m.birthday || ''
      }
      this.showEdit = true
    },
    openLevel() {
      this.levelPick = this.m.level
      this.showLevel = true
    },
    newRechargeActionId() {
      return 'rc-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12)
    },
    openRecharge() {
      if (this.m.status && this.m.status !== '正常') {
        return uni.showToast({ title: this.$t('boss.memberDetail.cannotRecharge'), icon: 'none' })
      }
      this.rc = {
        amount: '', promoId: 0, payMethod: '扫码支付',
        quote: null, result: null, submitting: false,
        clientActionId: this.newRechargeActionId()
      }
      this.showRecharge = true
    },
    closeRecharge() {
      if (this.rc.submitting) return
      this.showRecharge = false
    },
    onRcAmountInput() {
      this.rc.promoId = 0
      this.rc.result = null
      this.loadQuote()
    },
    async loadQuote() {
      const amount = Number(this.rc.amount)
      if (!(amount > 0)) {
        this.rc.quote = null
        return
      }
      try {
        this.rc.quote = await boss.memberRechargeQuote({
          memberId: this.id, amount, promoId: this.rc.promoId
        })
      } catch (e) {
        this.rc.quote = null
      }
    },
    pickPlan(p) {
      if (!p || !p.qualified) return
      this.rc.promoId = p.promoId
      this.rc.amount = String(p.threshold)
      this.rc.result = null
      this.loadQuote()
    },
    async submitRecharge() {
      if (this.rc.submitting) return
      const amount = Number(this.rc.amount)
      if (!(amount > 0)) {
        return uni.showToast({ title: this.$t('boss.memberDetail.enterAmount'), icon: 'none' })
      }
      this.rc.submitting = true
      try {
        const res = await boss.memberRecharge({
          memberId: this.id,
          amount,
          promoId: this.rc.promoId,
          payMethod: this.rc.payMethod,
          clientActionId: this.rc.clientActionId
        })
        this.rc.result = res || null
        uni.showToast({ title: this.$t('boss.memberDetail.rechargeSuccess'), icon: 'success' })
        this.loadData()
      } catch (e) { /* request 层已 toast */ }
      finally { this.rc.submitting = false }
    },
    async saveProfile() {
      if (!this.editForm.name || !this.editForm.name.trim()) {
        return uni.showToast({ title: this.$t('boss.memberDetail.enterName'), icon: 'none' })
      }
      try {
        await boss.memberSave({
          id: this.id, action: 'profile',
          name: this.editForm.name.trim(),
          phone: (this.editForm.phone || '').trim(),
          gender: this.editForm.gender,
          birthday: this.editForm.birthday
        })
        uni.showToast({ title: this.$t('boss.memberDetail.profileSaved'), icon: 'success' })
        this.showEdit = false
        this.loadData()
      } catch (e) { /* request 层已 toast */ }
    },
    async saveLevel() {
      try {
        await boss.memberSave({ id: this.id, action: 'level', level: this.levelPick })
        uni.showToast({ title: this.$t('boss.memberDetail.levelAdjusted'), icon: 'success' })
        this.showLevel = false
        this.loadData()
      } catch (e) { /* request 层已 toast */ }
    }
  }
}
</script>

<style lang="scss" scoped>
.md-page {
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: #F1F5F9;
}

/* ===== 深色头部 ===== */
.hero {
  background: linear-gradient(160deg, #0B1739 0%, #10214D 70%, #142A66 100%);
  padding-bottom: 46px;
}
.navbar {
  display: flex;
  align-items: center;
  padding: calc(env(safe-area-inset-top) + 14px) 16px 12px;
  .nav-back { width: 34px; height: 34px; display: flex; align-items: center; color: #fff; }
  .nav-title { flex: 1; font-size: 17px; font-weight: 600; color: #fff; }
  .nav-right { width: 34px; }
}
.hero-user {
  display: flex;
  align-items: center;
  gap: 13px;
  padding: 8px 20px 0;
  .avatar {
    width: 50px; height: 50px;
    border-radius: 50%;
    background: rgba(255, 255, 255, .14);
    color: #fff;
    display: flex; align-items: center; justify-content: center;
    font-size: 20px; font-weight: 600;
  }
  .hu-name-row { display: flex; align-items: center; gap: 8px; }
  .hu-name { font-size: 19px; font-weight: 700; color: #fff; }
  .hu-level {
    font-size: 10px;
    padding: 2px 8px;
    border-radius: 6px;
    background: rgba(245, 158, 11, .2);
    color: #FBBF24;
  }
  .hu-sub { display: block; margin-top: 5px; font-size: 12px; color: #94A3B8; }
}

.body { flex: 1; height: 0; margin-top: -34px; }

/* ===== 余额面板 ===== */
.panel {
  margin: 0 16px;
  background: #fff;
  border-radius: 16px;
  padding: 16px;
  .p-balance { display: flex; }
  .p-left { flex: 1; }
  .p-label { display: block; font-size: 12px; color: #94A3B8; }
  .p-val {
    display: block;
    margin-top: 6px;
    font-size: 30px;
    font-weight: 700;
    color: #0F172A;
  }
  .p-sub { display: block; margin-top: 2px; font-size: 11px; color: #D97706; }
  .p-right {
    width: 40%;
    text-align: right;
    .p-points {
      display: block;
      margin-top: 6px;
      font-size: 22px;
      font-weight: 700;
      color: #D97706;
    }
  }
  .p-tabs {
    display: flex;
    gap: 10px;
    margin-top: 16px;
    .p-tab {
      flex: 1;
      text-align: center;
      padding: 10px 0;
      border-radius: 11px;
      background: #F1F5F9;
      font-size: 14px;
      color: #475569;
      &.active {
        background: #EFF6FF;
        color: #2563EB;
        font-weight: 600;
        border: 1px solid #BFDBFE;
      }
    }
  }
}

/* ===== 三统计卡 ===== */
.stat-row {
  display: flex; gap: 10px;
  margin: 12px 16px 0;
  .stat-card {
    flex: 1;
    background: #fff;
    border-radius: 14px;
    padding: 14px 16px;
    .v { display: block; font-size: 21px; font-weight: 700; color: #0F172A; }
    .l { display: block; margin-top: 4px; font-size: 11px; color: #94A3B8; }
  }
}

/* ===== 通用卡片 ===== */
.card {
  margin: 12px 16px 0;
  background: #fff;
  border-radius: 14px;
  padding: 16px;
  .card-title { display: block; font-size: 15px; font-weight: 600; color: #0F172A; margin-bottom: 10px; }
}
.kv {
  display: flex;
  justify-content: space-between;
  padding: 9px 0;
  border-bottom: 1px dashed #EEF2F7;
  &:last-child { border-bottom: none; }
  .k { font-size: 13px; color: #94A3B8; }
  .v {
    font-size: 13px;
    color: #0F172A;
    font-weight: 500;
    &.strong { font-weight: 700; }
  }
}

/* 消费记录 */
.log-row {
  display: flex;
  align-items: center;
  gap: 11px;
  padding: 10px 0;
  border-bottom: 1px dashed #EEF2F7;
  &:last-child { border-bottom: none; }
  .log-ico {
    width: 34px; height: 34px;
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    &.consume { background: #F1F5F9; color: #64748B; }
    &.recharge { background: #EFF6FF; color: #2563EB; }
    &.point { background: #FFF7E6; color: #D97706; }
  }
  .log-mid { flex: 1; }
  .log-title { display: block; font-size: 14px; color: #0F172A; font-weight: 500; }
  .log-time {
    display: block;
    margin-top: 3px;
    font-size: 11px;
    color: #94A3B8;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 200px;
  }
  .log-amount {
    font-size: 14px;
    font-weight: 700;
    color: #0F172A;
    &.plus { color: #059669; }
  }
}
.empty-logs { text-align: center; padding: 30px 0; font-size: 13px; color: #94A3B8; }

/* ===== 底部操作 ===== */
.footer {
  display: flex;
  gap: 12px;
  padding: 12px 16px calc(env(safe-area-inset-bottom) + 14px);
  background: #fff;
  border-top: 1px solid #EEF2F7;
}
.f-btn {
  flex: 1;
  text-align: center;
  padding: 13px 0;
  border-radius: 12px;
  font-size: 15px;
  font-weight: 600;
  &.ghost { background: #fff; border: 1px solid #E2E8F0; color: #2563EB; }
  &.primary { background: #2563EB; color: #fff; }
}

/* ===== 弹窗 ===== */
.mask {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, .45);
  z-index: 30;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 32px;
}
.modal {
  width: 100%;
  background: #fff;
  border-radius: 18px;
  padding: 22px 20px 18px;
  .modal-title { display: block; font-size: 17px; font-weight: 700; color: #0F172A; margin-bottom: 16px; }
  .form-row {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 0;
    .f-label { width: 52px; font-size: 13px; color: #64748B; }
    .f-ipt {
      flex: 1;
      background: #F8FAFC;
      border-radius: 10px;
      padding: 10px 12px;
      font-size: 14px;
      color: #0F172A;
    }
    .f-picker { font-size: 14px; color: #0F172A; }
    .seg-group { display: flex; gap: 6px; flex: 1; }
    .seg {
      flex: 1;
      text-align: center;
      padding: 8px 0;
      border-radius: 9px;
      background: #F8FAFC;
      font-size: 13px;
      color: #475569;
      &.on { background: #EFF6FF; color: #2563EB; font-weight: 600; }
    }
  }
  .level-list {
    display: flex;
    flex-wrap: wrap;
    gap: 9px;
    margin-bottom: 6px;
    .level-item {
      display: flex;
      align-items: center;
      gap: 6px;
      padding: 10px 18px;
      border-radius: 11px;
      background: #F8FAFC;
      font-size: 14px;
      color: #475569;
      &.on {
        background: #EFF6FF;
        color: #2563EB;
        font-weight: 600;
        border: 1px solid #BFDBFE;
      }
    }
  }
  .modal-btns { display: flex; gap: 10px; margin-top: 14px; }
  .rc-member {
    display: flex;
    justify-content: space-between;
    font-size: 12.5px;
    color: #64748B;
    margin-bottom: 4px;
  }
  .rc-rules {
    margin: 6px 0 8px;
    .f-label { display: block; font-size: 13px; color: #64748B; margin-bottom: 6px; }
    .rc-plan {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 9px 12px;
      border-radius: 10px;
      background: #F8FAFC;
      margin-bottom: 6px;
      &.on { background: #EFF6FF; border: 1px solid #BFDBFE; }
      &.dim { opacity: .55; }
      .rcp-name { font-size: 13px; color: #0F172A; font-weight: 600; }
      .rcp-rule { font-size: 12px; color: #64748B; }
    }
  }
  .rc-calc {
    background: #F8FAFC;
    border-radius: 12px;
    padding: 10px 12px;
    margin: 8px 0;
  }
  .rc-result {
    background: #ECFDF5;
    border-radius: 12px;
    padding: 10px 12px;
    margin: 8px 0;
  }
  .f-btn.disabled { opacity: .5; }
}

.bottom-pad { height: 20px; }
</style>
