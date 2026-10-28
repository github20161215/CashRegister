<template>
  <view class="pe-page">
    <!-- 自定义导航 -->
    <view class="nav-bar">
      <text class="nb-cancel" @click="goBack">{{ $t('boss.promoEdit.cancel') }}</text>
      <text class="nb-title">{{ id > 0 ? $t('boss.promoEdit.editTitle') : $t('boss.promoEdit.addTitle') }}</text>
      <text class="nb-save" :class="{ dis: saving }" @click="save(true)">{{ $t('boss.promoEdit.save') }}</text>
    </view>

    <scroll-view scroll-y class="body">
      <!-- 活动类型 -->
      <view class="sec-label">{{ $t('boss.promoEdit.typeSection') }}</view>
      <view class="type-cards">
        <view
          v-for="t in typeMeta"
          :key="t.key"
          class="tp-card"
          :class="{ on: form.ptype === t.key, lock: id > 0 }"
          @click="pickType(t.key)"
        >
          <view class="tp-ic"><lsf-icon :name="t.icon" :size="20" /></view>
          <text class="tp-name">{{ typeLabel(t.key) }}</text>
        </view>
      </view>
      <view v-if="id > 0" class="tp-tip">{{ $t('boss.promoEdit.typeLocked') }}</view>

      <!-- 活动信息 -->
      <view class="sec-label">{{ $t('boss.promoEdit.infoSection') }}</view>
      <view class="card pad0">
        <view class="f-row split">
          <text class="f-label">{{ $t('boss.promoEdit.name') }}<text class="req">*</text></text>
          <input class="f-input ta-r" v-model="form.name" :placeholder="$t('boss.promoEdit.namePlaceholder')" placeholder-class="ph" />
        </view>

        <!-- 满减 -->
        <template v-if="form.ptype === '满减'">
          <view class="f-row split">
            <text class="f-label">{{ $t('boss.promoEdit.threshold') }}</text>
            <view class="f-val">{{ $t('boss.promoEdit.currencyPrefixFull') }} <input class="f-input num" type="digit" v-model="form.threshold" placeholder="200" placeholder-class="ph" /> {{ $t('boss.promoEdit.currencySuffix') }}</view>
          </view>
          <view class="f-row split">
            <text class="f-label">{{ $t('boss.promoEdit.amountOff') }}</text>
            <view class="f-val">{{ $t('boss.promoEdit.currencyPrefixOff') }} <input class="f-input num red" type="digit" v-model="form.offAmount" placeholder="20" placeholder-class="ph" /> {{ $t('boss.promoEdit.currencySuffix') }}</view>
          </view>
        </template>

        <!-- 折扣 -->
        <template v-if="form.ptype === '折扣'">
          <view class="f-row split">
            <text class="f-label">{{ $t('boss.promoEdit.discount') }}</text>
            <view class="f-val"><input class="f-input num red" type="digit" v-model="form.discountRate" placeholder="8.8" placeholder-class="ph" /> {{ $t('boss.promoEdit.discountSuffix') }}</view>
          </view>
          <view class="f-row">
            <text class="f-help">{{ $t('boss.promoEdit.discountHelp') }}</text>
          </view>
        </template>

        <!-- 优惠券 -->
        <template v-if="form.ptype === '优惠券'">
          <view class="f-row split">
            <text class="f-label">{{ $t('boss.promoEdit.couponAmount') }}</text>
            <view class="f-val">{{ $t('boss.promoEdit.currencyPrefixOff') }} <input class="f-input num red" type="digit" v-model="form.amount" placeholder="5" placeholder-class="ph" /> {{ $t('boss.promoEdit.currencySuffix') }}</view>
          </view>
          <view class="f-row split">
            <text class="f-label">{{ $t('boss.promoEdit.minConsume') }}</text>
            <view class="f-val">{{ $t('boss.promoEdit.currencyPrefixFull') }} <input class="f-input num" type="digit" v-model="form.minConsume" placeholder="0" placeholder-class="ph" /> {{ $t('boss.promoEdit.currencySuffix') }}{{ $t('boss.promoEdit.noThreshold') }}</view>
          </view>
          <view class="f-row split">
            <text class="f-label">{{ $t('boss.promoEdit.perLimit') }}</text>
            <view class="f-val"><input class="f-input num" type="number" v-model="form.perLimit" placeholder="1" placeholder-class="ph" /> {{ $t('boss.promoEdit.couponUnit') }}</view>
          </view>
          <view class="f-row split">
            <text class="f-label">{{ $t('boss.promoEdit.validDays') }}</text>
            <view class="f-val"><input class="f-input num" type="number" v-model="form.validDays" placeholder="30" placeholder-class="ph" /> {{ $t('boss.promoEdit.dayUnit') }}</view>
          </view>
        </template>

        <!-- 时间 -->
        <view class="f-row split">
          <text class="f-label">{{ $t('boss.promoEdit.startDate') }}</text>
          <picker mode="date" :value="form.dateStart" @change="e => form.dateStart = e.detail.value">
            <view class="f-picker">{{ form.dateStart || $t('boss.promoEdit.todayStart') }} <lsf-icon name="chev" :size="12" /></view>
          </picker>
        </view>
        <view class="f-row split">
          <text class="f-label">{{ $t('boss.promoEdit.endDate') }}</text>
          <view class="f-val">
            <switch v-if="id === 0" :checked="form.longTerm" color="#2563EB" style="transform: scale(.7)" @change="e => form.longTerm = e.detail.value" />
            <text v-if="form.longTerm" class="f-help">{{ $t('boss.promoEdit.longTerm') }}</text>
            <picker v-else mode="date" :value="form.dateEnd" @change="e => form.dateEnd = e.detail.value">
              <view class="f-picker">{{ form.dateEnd || $t('boss.promoEdit.selectDate') }} <lsf-icon name="chev" :size="12" /></view>
            </picker>
          </view>
        </view>
        <view class="f-row split">
          <text class="f-label">{{ $t('boss.promoEdit.dailyTime') }}</text>
          <view class="f-val">
            <picker mode="time" :value="form.timeStart" @change="e => form.timeStart = e.detail.value">
              <view class="f-picker">{{ form.timeStart || $t('boss.promoEdit.timeStart') }}</view>
            </picker>
            <text class="f-help">{{ $t('boss.promoEdit.timeTo') }}</text>
            <picker mode="time" :value="form.timeEnd" @change="e => form.timeEnd = e.detail.value">
              <view class="f-picker">{{ form.timeEnd || $t('boss.promoEdit.timeEnd') }}</view>
            </picker>
            <text v-if="form.timeStart || form.timeEnd" class="f-clear" @click="form.timeStart = ''; form.timeEnd = ''">×</text>
          </view>
        </view>
        <view class="f-row">
          <text class="f-label">{{ $t('boss.promoEdit.cycle') }}</text>
          <view class="weeks">
            <text class="wk all" :class="{ on: !form.weekDays.length }" @click="form.weekDays = []">{{ $t('boss.promoEdit.everyDay') }}</text>
            <text
              v-for="(n, i) in weekNames"
              :key="i"
              class="wk"
              :class="{ on: form.weekDays.indexOf(i + 1) >= 0 }"
              @click="toggleWeek(i + 1)"
            >{{ $t('boss.promoEdit.' + n) }}</text>
          </view>
        </view>
      </view>

      <!-- 适用范围 -->
      <view class="sec-label">{{ $t('boss.promoEdit.scopeSection') }}</view>
      <view class="card pad0">
        <view class="f-row split">
          <text class="f-label">{{ $t('boss.promoEdit.shop') }}</text>
          <text class="f-text">{{ shopName || $t('boss.promoEdit.thisShop') }} <lsf-icon name="chev" :size="12" /></text>
        </view>
        <view class="f-row">
          <text class="f-label">{{ $t('boss.promoEdit.dishes') }}</text>
          <view class="scope">
            <text class="wk all" :class="{ on: form.scopeType === '全店' }" @click="form.scopeType = '全店'">{{ $t('boss.promoEdit.allStore') }}</text>
            <text class="wk" :class="{ on: form.scopeType === '分类' }" @click="form.scopeType = '分类'">{{ $t('boss.promoEdit.byCategory') }}</text>
          </view>
        </view>
        <view v-if="form.scopeType === '分类'" class="f-row">
          <view class="cats">
            <text
              v-for="c in categories"
              :key="c"
              class="wk"
              :class="{ on: form.scopeValues.indexOf(c) >= 0 }"
              @click="toggleCat(c)"
            >{{ c }}</text>
            <text v-if="!categories.length" class="f-help">{{ $t('boss.promoEdit.categoriesLoading') }}</text>
          </view>
        </view>
        <view class="f-row split">
          <view class="f-label">{{ $t('boss.promoEdit.memberOnly') }}</view>
          <switch :checked="form.memberOnly" color="#2563EB" style="transform: scale(.8)" @change="e => form.memberOnly = e.detail.value" />
        </view>
        <view class="f-row split">
          <view class="f-label">{{ $t('boss.promoEdit.noStack') }}<text class="f-help blk">{{ $t('boss.promoEdit.noStackHelp') }}</text></view>
          <switch :checked="form.noStack" color="#2563EB" style="transform: scale(.8)" @change="e => form.noStack = e.detail.value" />
        </view>
      </view>
      <view class="pad-bottom"></view>
    </scroll-view>

    <!-- 底部操作 -->
    <view class="foot">
      <view class="btn ghost" :class="{ dis: saving }" @click="save(false)">{{ $t('boss.promoEdit.draft') }}</view>
      <view class="btn main" :class="{ dis: saving }" @click="save(true)">{{ id > 0 ? $t('boss.promoEdit.saveChanges') : $t('boss.promoEdit.saveEnable') }}</view>
    </view>
  </view>
</template>

<script>
import boss from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      id: 0,
      saving: false,
      shopName: '',
      categories: [],
      weekNames: ['weekMon', 'weekTue', 'weekWed', 'weekThu', 'weekFri', 'weekSat', 'weekSun'],
      typeMeta: [
        { key: '满减',   icon: 'promo' },
        { key: '折扣',   icon: 'pay' },
        { key: '优惠券', icon: 'star' }
      ],
      form: {
        ptype: '满减', name: '',
        threshold: '', offAmount: '',
        discountRate: '',
        amount: '', minConsume: '', perLimit: '1', validDays: '30',
        dateStart: '', dateEnd: '', longTerm: true,
        timeStart: '', timeEnd: '',
        weekDays: [],
        scopeType: '全店', scopeValues: [],
        memberOnly: false, noStack: false
      }
    }
  },
  onLoad(q) {
    this.id = parseInt(q.id || 0, 10) || 0
    this.loadBase()
  },
  methods: {
    goBack() {
      goBackOr('/pages/boss/promos/promos')
    },
    typeLabel(type) {
      const keys = { 满减: 'typeFullReduction', 折扣: 'typeDiscount', 优惠券: 'typeCoupon' }
      return keys[type] ? this.$t('boss.promoEdit.' + keys[type]) : type
    },
    pickType(k) {
      if (this.id > 0) {
        uni.showToast({ title: this.$t('boss.promoEdit.typeLockedToast'), icon: 'none' })
        return
      }
      this.form.ptype = k
    },
    toggleWeek(d) {
      const i = this.form.weekDays.indexOf(d)
      if (i >= 0) this.form.weekDays.splice(i, 1)
      else this.form.weekDays.push(d)
    },
    toggleCat(c) {
      const i = this.form.scopeValues.indexOf(c)
      if (i >= 0) this.form.scopeValues.splice(i, 1)
      else this.form.scopeValues.push(c)
    },
    async loadBase() {
      // 分类列表（适用范围用）
      try {
        const d = await boss.categoryList()
        this.categories = (d.list || []).map(c => c.name).filter(Boolean)
      } catch (e) { /* ignore */ }
      // 编辑模式：从列表数据取详情
      if (this.id > 0) {
        try {
          const d = await boss.promoList()
          const p = (d.list || []).find(x => x.id === this.id)
          if (!p) { uni.showToast({ title: this.$t('boss.promoEdit.notFound'), icon: 'none' }); setTimeout(() => this.goBack(), 900); return }
          this.shopName = p.shopName || ''
          this.form = {
            ptype: p.ptype,
            name: p.name,
            threshold: p.rule.threshold != null ? String(p.rule.threshold) : '',
            offAmount: p.rule.offAmount != null ? String(p.rule.offAmount) : '',
            discountRate: p.rule.discountRate != null ? String(p.rule.discountRate) : '',
            amount: p.rule.amount != null ? String(p.rule.amount) : '',
            minConsume: p.rule.minConsume != null ? String(p.rule.minConsume) : '',
            perLimit: p.rule.perLimit != null ? String(p.rule.perLimit) : '1',
            validDays: p.rule.validDays != null ? String(p.rule.validDays) : '30',
            dateStart: p.dateStart || '',
            dateEnd: p.dateEnd || '',
            longTerm: !p.dateEnd,
            timeStart: p.timeStart || '',
            timeEnd: p.timeEnd || '',
            weekDays: p.weekDays || [],
            scopeType: p.scopeType || '全店',
            scopeValues: p.scopeValues || [],
            memberOnly: !!p.memberOnly,
            noStack: !!p.noStack
          }
        } catch (e) { /* 401 由 request 层处理 */ }
      } else {
        try {
          const s = await boss.shopInfo()
          this.shopName = (s.shop && s.shop.name) || this.$t('boss.promoEdit.thisShop')
        } catch (e) { /* ignore */ }
      }
    },
    validate() {
      const f = this.form
      if (!f.name.trim()) return this.$t('boss.promoEdit.nameRequired')
      if (f.ptype === '满减') {
        const t = parseFloat(f.threshold), o = parseFloat(f.offAmount)
        if (!(t > 0)) return this.$t('boss.promoEdit.thresholdRequired')
        if (!(o > 0)) return this.$t('boss.promoEdit.amountRequired')
        if (o >= t) return this.$t('boss.promoEdit.amountTooLarge')
      } else if (f.ptype === '折扣') {
        const r = parseFloat(f.discountRate)
        if (!(r > 0 && r < 10)) return this.$t('boss.promoEdit.discountInvalid')
      } else {
        const a = parseFloat(f.amount)
        if (!(a > 0)) return this.$t('boss.promoEdit.couponAmountRequired')
      }
      if (!f.longTerm && f.dateStart && f.dateEnd && f.dateEnd < f.dateStart) return this.$t('boss.promoEdit.dateInvalid')
      if (f.timeStart && f.timeEnd && f.timeEnd <= f.timeStart) return this.$t('boss.promoEdit.timeInvalid')
      return ''
    },
    async save(enabled) {
      if (this.saving) return
      const err = this.validate()
      if (err) { uni.showToast({ title: err, icon: 'none' }); return }
      const f = this.form
      this.saving = true
      try {
        await boss.promoSave({
          id: this.id,
          ptype: f.ptype,
          name: f.name.trim(),
          threshold: parseFloat(f.threshold) || 0,
          offAmount: parseFloat(f.offAmount) || 0,
          discountRate: parseFloat(f.discountRate) || 0,
          amount: parseFloat(f.amount) || 0,
          minConsume: parseFloat(f.minConsume) || 0,
          perLimit: parseInt(f.perLimit, 10) || 1,
          validDays: parseInt(f.validDays, 10) || 0,
          dateStart: f.dateStart,
          dateEnd: f.longTerm ? '' : f.dateEnd,
          timeStart: f.timeStart,
          timeEnd: f.timeEnd,
          weekDays: f.weekDays,
          scopeType: f.scopeType,
          scopeValues: f.scopeValues,
          memberOnly: f.memberOnly,
          noStack: f.noStack,
          enabled
        })
        uni.showToast({ title: enabled ? this.$t('boss.promoEdit.savedEnabled') : this.$t('boss.promoEdit.savedDraft'), icon: 'success' })
        setTimeout(() => uni.navigateBack(), 800)
      } catch (e) {
        uni.showToast({ title: e.message || this.$t('boss.promoEdit.saveFailed'), icon: 'none' })
      }
      this.saving = false
    }
  }
}
</script>

<style scoped>
.pe-page {
  height: 100vh; display: flex; flex-direction: column;
  background: #F2F4F8;
}
.nav-bar {
  display: flex; align-items: center; justify-content: space-between;
  padding: 52px 16px 12px; background: #FFFFFF;
}
.nb-cancel { font-size: 15px; color: #6B7280; width: 60px; }
.nb-title { font-size: 17px; font-weight: 600; color: #1F2937; }
.nb-save { font-size: 15px; color: #2563EB; font-weight: 600; width: 60px; text-align: right; }
.nb-save.dis { color: #93B4F5; }

.body { flex: 1; min-height: 0; padding: 14px; box-sizing: border-box; }
.sec-label { font-size: 13px; color: #9CA3AF; margin: 4px 2px 8px; }

/* 类型卡 */
.type-cards { display: flex; gap: 10px; margin-bottom: 6px; }
.tp-card {
  flex: 1; background: #FFFFFF; border: 1.5px solid #E5E7EB; border-radius: 12px;
  padding: 14px 0 10px; display: flex; flex-direction: column; align-items: center; gap: 6px;
}
.tp-card.on { border-color: #2563EB; background: #EFF6FF; }
.tp-card.lock { opacity: .75; }
.tp-ic {
  width: 38px; height: 38px; border-radius: 10px; color: #9CA3AF;
  background: #F3F4F6; display: flex; align-items: center; justify-content: center;
}
.tp-card.on .tp-ic { color: #FFFFFF; background: #2563EB; }
.tp-name { font-size: 13px; color: #6B7280; }
.tp-card.on .tp-name { color: #2563EB; font-weight: 600; }
.tp-tip { font-size: 11px; color: #9CA3AF; margin: 0 2px 6px; }

/* 表单卡 */
.card { background: #FFFFFF; border-radius: 14px; margin-bottom: 14px; }
.pad0 { padding: 0 16px; }
.f-row { padding: 13px 0; min-height: 24px; }
.f-row.split { display: flex; align-items: center; justify-content: space-between; }
.f-row + .f-row { border-top: 1px solid #F3F4F6; }
.f-label { font-size: 14px; color: #374151; }
.req { color: #EF4444; margin-left: 2px; }
.f-input { font-size: 15px; color: #111827; text-align: right; }
.f-input.ta-r { flex: 1; margin-left: 16px; }
.f-input.num { width: 60px; text-align: center; font-weight: 600; }
.f-input.num.red { color: #DC2626; }
.f-val { display: flex; align-items: center; gap: 4px; font-size: 14px; color: #374151; }
.f-picker { font-size: 14px; color: #111827; display: flex; align-items: center; gap: 2px; }
.f-text { font-size: 14px; color: #111827; display: flex; align-items: center; gap: 2px; }
.f-help { font-size: 12px; color: #9CA3AF; }
.f-help.blk { display: block; margin-top: 2px; }
.f-clear { font-size: 16px; color: #9CA3AF; padding: 0 4px; }
.ph { color: #C7CDD6; }

/* 周几 / 分类 chips */
.weeks, .cats, .scope { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
.wk {
  font-size: 12px; color: #6B7280; background: #F3F4F6;
  padding: 5px 12px; border-radius: 8px;
}
.wk.on { color: #2563EB; background: #DBEAFE; font-weight: 600; }
.wk.all { color: #059669; background: #D1FAE5; }
.wk.all.on { color: #FFFFFF; background: #10B981; }

/* 底部 */
.foot {
  display: flex; gap: 12px; padding: 12px 16px calc(16px + env(safe-area-inset-bottom));
  background: #FFFFFF; border-top: 1px solid #EEF1F6;
}
.btn { flex: 1; height: 46px; border-radius: 23px; display: flex; align-items: center; justify-content: center; font-size: 16px; }
.btn.ghost { background: #F3F4F6; color: #374151; }
.btn.main { background: #2563EB; color: #FFFFFF; font-weight: 600; }
.btn.dis { opacity: .6; }
.pad-bottom { height: 20px; }
</style>
