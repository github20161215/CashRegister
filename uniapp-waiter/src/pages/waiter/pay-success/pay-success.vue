<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <text class="title">{{ $t('waiter.paySuccess.title') }}</text>
      <view class="sync-tag"><view class="sync-dot"></view><text>{{ $t('waiter.paySuccess.syncedCashier') }}</text></view>
    </view>

    <view class="main">
      <!-- 左：结果 -->
      <view class="left-col">
        <view class="success-row">
          <view class="ok-ball"><text class="ok-check">✓</text></view>
          <view class="col" style="margin-left: 16px;">
            <text class="ok-title">{{ $t('waiter.paySuccess.success') }}</text>
            <text class="ok-sub">{{ $t('waiter.paySuccess.summary', { table: tableNo, time: doneTime, name: user.name, employeeNo: user.employeeNo }) }}</text>
          </view>
        </view>

        <view class="amount-row">
          <view class="amt-card">
            <text class="amt-label">{{ $t('waiter.paySuccess.due') }}</text>
            <text class="amt-num">¥{{ money(payable) }}</text>
          </view>
          <view class="amt-card">
            <text class="amt-label">{{ $t('waiter.paySuccess.received') }}</text>
            <text class="amt-num green">¥{{ money(received) }}</text>
          </view>
          <view class="amt-card">
            <text class="amt-label">{{ $t('waiter.paySuccess.change') }}</text>
            <text class="amt-num muted">¥{{ money(change) }}</text>
          </view>
        </view>

        <text class="sec-title">{{ $t('waiter.paySuccess.printSync') }}</text>
        <view class="result-panel">
          <view class="r-row">
            <view class="r-ico ok"><text>✓</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">{{ $t('waiter.paySuccess.written') }}</text>
              <text class="r-sub">{{ $t('waiter.paySuccess.writtenHelp', { orderId }) }}</text>
            </view>
          </view>
          <view class="r-row">
            <view class="r-ico" :class="printIconClass"><text>{{ printIcon }}</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">{{ $t('waiter.paySuccess.frontTicket') }}</text>
              <text class="r-sub">{{ printMessage }}</text>
              <text class="r-sub" v-if="printDetail">{{ printDetail }}</text>
              <text class="r-sub" v-if="printPrinterName">{{ printPrinterName }}<text v-if="printRouteLabel"> · {{ printRouteLabel }}</text></text>
            </view>
            <view class="tag" :class="printTagClass">{{ printTagText }}</view>
          </view>
          <view class="r-row">
            <view class="r-ico wait"><text>⏱</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">{{ $t('waiter.paySuccess.kitchenTicket') }}</text>
              <text class="r-sub">{{ $t('waiter.paySuccess.kitchenQueuedHelp') }}</text>
            </view>
            <view class="tag tag-orange">{{ $t('waiter.paySuccess.queued') }}</view>
          </view>
          <view class="r-row" v-if="memberName">
            <view class="r-ico ok"><text>✓</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">{{ $t('waiter.paySuccess.memberDeducted') }}</text>
              <text class="r-sub">{{ $t('waiter.paySuccess.memberDeductedHelp', { name: memberName, amount: money(balanceUsed) }) }}</text>
            </view>
          </view>
        </view>
      </view>

      <!-- 右：小票预览 -->
      <view class="right-col">
        <text class="sec-title">{{ $t('waiter.paySuccess.preview') }}</text>
        <view class="receipt">
          <text class="rc-shop">{{ shopName }}</text>
          <text class="rc-type">{{ $t('waiter.paySuccess.billType') }}</text>
          <view class="rc-line"></view>
          <view class="rc-row"><text>{{ $t('waiter.paySuccess.table', { table: tableNo }) }}</text><text>{{ $t('waiter.paySuccess.people', { count: people }) }}</text></view>
          <view class="rc-row"><text>{{ $t('waiter.paySuccess.time', { time: doneTime }) }}</text></view>
          <view class="rc-line"></view>
          <view class="rc-row" v-for="(it, i) in items" :key="i">
            <text class="ellipsis" style="flex:1;">{{ it.name }}<text v-if="it.returnQty">{{ $t('waiter.paySuccess.returnedSuffix', { count: it.returnQty }) }}</text></text>
            <text>{{ it.effQty }}  {{ money(it.amount) }}</text>
          </view>
          <view class="rc-line"></view>
          <view class="rc-row"><text>{{ $t('waiter.paySuccess.total') }}</text><text>{{ money(subtotal) }}</text></view>
          <view class="rc-row" v-if="promoAmount > 0"><text>{{ $t('waiter.paySuccess.discount') }}</text><text>-{{ money(promoAmount) }}</text></view>
          <view class="rc-row strong"><text>{{ $t('waiter.paySuccess.dueShort') }}</text><text>{{ money(payable) }}</text></view>
          <view class="rc-row"><text>{{ methodLabel }}</text><text>{{ money(received) }}</text></view>
          <view class="rc-line"></view>
          <text class="rc-footer">{{ $t('waiter.paySuccess.thanks') }}</text>
        </view>

        <view class="row" style="gap: 14px; margin-top: 16px;">
          <view class="btn-ghost reprint" :class="{ disabled: reprintSubmitting }" @click="reprint">
            <text>{{ reprintSubmitting ? $t('waiter.paySuccess.reprintSubmitting') : $t('waiter.paySuccess.reprint') }}</text>
          </view>
          <view class="btn-primary reprint" @click="backToTables"><text>{{ $t('waiter.paySuccess.backTables') }}</text></view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { table, pay } from '@/api/index.js'
import { formatMoney } from '@/utils/money.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      tableId: 0, tableNo: '', orderId: 0, people: 2,
      payable: 0, received: 0, change: 0,
      subtotal: 0, promoAmount: 0,
      method: '', memberName: '', balanceUsed: 0,
      items: [],
      doneTime: '',
      printEventId: '',
      printState: 'checking',
      printDetail: '',
      printPrinterName: '',
      printRoute: '',
      printTaskId: 0,
      printPollTimer: null,
      printPollStartedAt: 0,
      printPollSeq: 0,
      reprintSubmitting: false
    }
  },
  computed: {
    user() { return storage.user.get() || {} },
    shopName() { return uni.getStorageSync('shop_name') || this.$t('waiter.common.shop') },
    printTerminal() {
      return ['done', 'failed', 'skipped_no_printer', 'skipped_front_doc_disabled', 'uncertain', 'timeout', 'not_available'].indexOf(this.printState) !== -1
    },
    printMessage() {
      const keys = {
        checking: 'printChecking',
        retrying: 'printNetworkRetry',
        queued: 'printQueued',
        printing: 'printPrinting',
        done: 'printDone',
        failed: 'printFailed',
        skipped_no_printer: 'printSkippedNoPrinter',
        skipped_front_doc_disabled: 'printSkippedFrontDocDisabled',
        uncertain: 'printUncertain',
        timeout: 'printTimeout',
        not_available: 'printNotAvailable'
      }
      return this.$t('waiter.paySuccess.' + (keys[this.printState] || 'printChecking'))
    },
    printIcon() {
      if (this.printState === 'done') return '✓'
      if (['queued', 'printing', 'checking', 'retrying'].indexOf(this.printState) !== -1) return '⏱'
      if (['failed', 'skipped_no_printer', 'skipped_front_doc_disabled'].indexOf(this.printState) !== -1) return '✕'
      if (['uncertain', 'timeout'].indexOf(this.printState) !== -1) return '!'
      return '—'
    },
    printIconClass() {
      if (this.printState === 'done') return 'ok'
      if (['queued', 'printing', 'checking', 'retrying'].indexOf(this.printState) !== -1) return 'wait'
      if (['failed', 'skipped_no_printer', 'skipped_front_doc_disabled'].indexOf(this.printState) !== -1) return 'bad'
      return 'uncertain'
    },
    printTagText() {
      const keys = {
        checking: 'checkingTag',
        retrying: 'checkingTag',
        queued: 'queued',
        printing: 'printingTag',
        done: 'doneTag',
        failed: 'failedTag',
        skipped_no_printer: 'failedTag',
        skipped_front_doc_disabled: 'failedTag',
        uncertain: 'uncertainTag',
        timeout: 'uncertainTag',
        not_available: 'failedTag'
      }
      return this.$t('waiter.paySuccess.' + (keys[this.printState] || 'checkingTag'))
    },
    printTagClass() {
      if (this.printState === 'done') return 'tag-green'
      if (['queued', 'printing', 'checking', 'retrying'].indexOf(this.printState) !== -1) return 'tag-orange'
      if (['failed', 'skipped_no_printer', 'skipped_front_doc_disabled'].indexOf(this.printState) !== -1) return 'tag-red'
      return 'tag-gray'
    },
    printRouteLabel() {
      if (this.printRoute === 'local') return this.$t('waiter.paySuccess.printRouteLocal')
      if (this.printRoute === 'net') return this.$t('waiter.paySuccess.printRouteNet')
      return ''
    },
    methodLabel() {
      const keys = {
        微信支付: 'waiter.settle.wechat',
        微信: 'waiter.settle.wechat',
        支付宝: 'waiter.settle.alipay',
        现金: 'waiter.settle.cash',
        银行卡: 'waiter.settle.bank',
        会员结账: 'waiter.memberPay.checkoutMethod',
        扫码支付: 'waiter.settle.scanPay'
      }
      return this.method ? (keys[this.method] ? this.$t(keys[this.method]) : this.method) : this.$t('waiter.paySuccess.defaultMethod')
    }
  },
  onLoad(options) {
    this.tableId = parseInt(options.tableId) || 0
    this.tableNo = options.tableNo || ''
    this.orderId = parseInt(options.orderId) || 0
    this.payable = parseFloat(options.payable) || 0
    this.received = parseFloat(options.received) || 0
    this.change = parseFloat(options.change) || 0
    this.method = decodeURIComponent(options.method || '')
    this.memberName = decodeURIComponent(options.memberName || '')
    this.balanceUsed = parseFloat(options.balanceUsed) || 0
    this.printEventId = decodeURIComponent(options.printEventId || '')
    const d = new Date()
    const p = n => String(n).padStart(2, '0')
    this.doneTime = `${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`
    this.loadDetail()
    this.startPrintPolling()
  },
  onUnload() {
    this.printPollSeq++
    this.stopPrintPolling()
  },
  methods: {
    money: formatMoney,
    startPrintPolling() {
      this.stopPrintPolling()
      this.printPollSeq++
      this.printPollStartedAt = Date.now()
      this.printDetail = ''
      this.printPrinterName = ''
      this.printRoute = ''
      this.printTaskId = 0
      if (this.orderId <= 0) {
        this.printState = 'not_available'
        return
      }
      this.printState = 'checking'
      this.pollPrintStatus(this.printPollSeq)
    },
    stopPrintPolling() {
      if (this.printPollTimer) {
        clearTimeout(this.printPollTimer)
        this.printPollTimer = null
      }
    },
    schedulePrintPoll(seq) {
      this.stopPrintPolling()
      if (seq !== this.printPollSeq || this.printTerminal) return
      const delay = this.printState === 'retrying' ? 2000 : 1750
      this.printPollTimer = setTimeout(() => {
        this.printPollTimer = null
        this.pollPrintStatus(seq)
      }, delay)
    },
    pollPrintStatus(seq) {
      if (seq !== this.printPollSeq || this.printTerminal) return
      if (Date.now() - this.printPollStartedAt > 30000) {
        this.printState = 'timeout'
        this.printDetail = ''
        return
      }
      pay.settlePrintStatus({ orderId: this.orderId, printEventId: this.printEventId }).then(res => {
        if (seq !== this.printPollSeq || this.printTerminal) return
        if (!res || !res.success) {
          this.printState = 'failed'
          this.printDetail = (res && res.message) || ''
          return
        }
        const d = res.data || {}
        this.printTaskId = d.frontPrintTaskId || 0
        this.printPrinterName = d.printerName || ''
        this.printRoute = d.route || ''
        const status = String(d.taskStatus || '')
        if (status === 'done') {
          this.printState = 'done'
          this.printDetail = ''
          return
        }
        if (status === 'uncertain') {
          this.printState = 'uncertain'
          this.printDetail = ''
          return
        }
        if (status === 'failed') {
          this.printState = 'failed'
          this.printDetail = d.message || ''
          return
        }
        if (status === 'skipped_no_printer') {
          this.printState = 'skipped_no_printer'
          this.printDetail = d.message || ''
          return
        }
        if (status === 'skipped_front_doc_disabled') {
          this.printState = 'skipped_front_doc_disabled'
          this.printDetail = ''
          return
        }
        this.printState = status === 'claimed' ? 'printing' : 'queued'
        this.printDetail = ''
        this.schedulePrintPoll(seq)
      }).catch(() => {
        if (seq !== this.printPollSeq || this.printTerminal) return
        // 网络抖动不等于打印失败：保留“重试”并继续轮询，绝不显示已打印。
        this.printState = 'retrying'
        this.printDetail = ''
        this.schedulePrintPoll(seq)
      })
    },
    async loadDetail() {
      try {
        const res = await table.orderDetail({ tableId: this.tableId, orderId: this.orderId })
        if (res && res.success) {
          const d = res.data || {}
          this.items = d.items || []
          this.subtotal = this.items.reduce((s, i) => s + i.amount, 0)
          this.people = (d.order && d.order.people) || 2
          if (d.shopName) uni.setStorageSync('shop_name', d.shopName)
        }
      } catch (e) { console.error(e) }
    },
    reprint() {
      if (this.reprintSubmitting) return
      if (this.orderId <= 0) {
        uni.showToast({ title: this.$t('waiter.paySuccess.reprintFailed'), icon: 'none' })
        return
      }
      this.reprintSubmitting = true
      const actionId = 'waiter-rpt-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 8)
      pay.settleReprint({ orderId: this.orderId, clientActionId: actionId }).then(res => {
        this.reprintSubmitting = false
        if (!res || !res.success) {
          uni.showToast({ title: (res && res.message) || this.$t('waiter.paySuccess.reprintFailed'), icon: 'none' })
          return
        }
        const d = res.data || {}
        if (d.printEventId) this.printEventId = d.printEventId
        uni.showToast({ title: this.$t('waiter.paySuccess.reprintSubmitted'), icon: 'none' })
        this.startPrintPolling()
      }).catch(err => {
        this.reprintSubmitting = false
        const body = err && err.data ? err.data : null
        const msg = body && body.message ? body.message : ''
        if (msg) uni.showToast({ title: msg, icon: 'none' })
      })
    },
    backToTables() {
      uni.reLaunch({ url: '/pages/waiter/table-overview/table-overview' })
    }
  }
}
</script>

<style scoped>
.page { width: 100vw; height: 100vh; display: flex; flex-direction: column; background: #F4F6FA; }
.topbar { background: #fff; padding: 12px 20px; display: flex; align-items: center; justify-content: space-between; }
.title { font-size: 18px; font-weight: 700; }
.sync-tag { display: flex; align-items: center; gap: 6px; font-size: 13px; color: #0D9488; }
.sync-dot { width: 8px; height: 8px; border-radius: 50%; background: #10B981; }

.main { flex: 1; display: flex; gap: 16px; padding: 16px 20px; overflow: hidden; }
.left-col { flex: 1.3; display: flex; flex-direction: column; overflow-y: auto; }
.success-row { display: flex; align-items: center; }
.ok-ball {
  width: 54px; height: 54px; border-radius: 50%; background: #D1FAE5;
  display: flex; align-items: center; justify-content: center;
}
.ok-check { color: #10B981; font-size: 26px; font-weight: 700; }
.ok-title { font-size: 22px; font-weight: 700; color: #111827; }
.ok-sub { font-size: 13px; color: #8A94A6; margin-top: 4px; }

.amount-row { display: flex; gap: 14px; margin-top: 20px; }
.amt-card { flex: 1; background: #fff; border-radius: 14px; padding: 16px; }
.amt-label { font-size: 12px; color: #8A94A6; }
.amt-num { display: block; font-size: 22px; font-weight: 700; color: #111827; margin-top: 8px; }
.amt-num.green { color: #10B981; }
.amt-num.muted { color: #B0BAC9; }

.sec-title { font-size: 14px; font-weight: 700; color: #111827; margin: 18px 0 8px; }
.result-panel { background: #fff; border-radius: 14px; padding: 6px 16px; }
.r-row { display: flex; align-items: center; gap: 12px; padding: 12px 0; border-bottom: 1px solid #F1F4F9; }
.r-row:last-child { border-bottom: none; }
.r-ico {
  width: 26px; height: 26px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; font-size: 13px;
}
.r-ico.ok { background: #D1FAE5; color: #10B981; }
.r-ico.wait { background: #FEF3C7; color: #F59E0B; }
.r-ico.bad { background: #FEE2E2; color: #DC2626; }
.r-ico.uncertain { background: #EEF2F8; color: #64748B; }
.r-name { font-size: 14px; font-weight: 600; }
.r-sub { font-size: 12px; color: #8A94A6; margin-top: 2px; }

.right-col { flex: 1; overflow-y: auto; }
.receipt { background: #fff; border-radius: 14px; padding: 18px 20px; }
.rc-shop { display: block; text-align: center; font-size: 16px; font-weight: 700; }
.rc-type { display: block; text-align: center; font-size: 12px; color: #8A94A6; margin-top: 4px; }
.rc-line { border-top: 1px dashed #E1E6EF; margin: 10px 0; }
.rc-row { display: flex; justify-content: space-between; font-size: 13px; color: #374151; padding: 3px 0; }
.rc-row.strong { font-weight: 700; color: #111827; }
.rc-footer { display: block; text-align: center; font-size: 12px; color: #8A94A6; margin-top: 8px; }
.reprint { flex: 1; height: 48px; }
.reprint.disabled { opacity: 0.55; }
</style>
