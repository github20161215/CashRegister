<template>
  <view class="i18n-page">
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <text class="title">{{ $t('boss.i18n.title') }}</text>
      <view class="save" :class="{ dim: saving }" @click="saveAll">
        {{ saving ? $t('boss.i18n.saving') : $t('boss.i18n.save') }}
      </view>
    </view>

    <view class="toolbar">
      <picker :range="typeLabels" :value="typeIndex" @change="pickType">
        <view class="selector">{{ currentTypeName }}<text>⌄</text></view>
      </picker>
      <picker :range="localeLabels" :value="localeIndex" @change="pickLocale">
        <view class="selector">{{ currentLocaleLabel }}<text>⌄</text></view>
      </picker>
    </view>

    <view v-if="loading" class="state">{{ $t('boss.i18n.loading') }}</view>
    <view v-else-if="error" class="state error" @click="loadMatrix">{{ $t('boss.i18n.retrySuffix', { message: error }) }}</view>
    <scroll-view v-else scroll-y class="body">
      <view v-for="item in items" :key="item.id" class="entity-card">
        <view class="entity-id">#{{ item.id }}</view>
        <view v-for="field in item.fields" :key="field.field" class="field-row">
          <view class="field-head">
            <text class="field-label">{{ field.label }}</text>
            <text class="source-text">{{ field.source || '—' }}</text>
            <text v-if="field.status === 'inactive'" class="status">{{ $t('boss.i18n.stopped') }}</text>
          </view>
          <input
            v-model="field.translation"
            class="translation-input"
            :placeholder="$t('boss.i18n.translationPlaceholder', { locale: currentLocaleLabel })"
            maxlength="500"
          />
        </view>
      </view>
      <view v-if="!items.length" class="state">{{ $t('boss.i18n.empty') }}</view>
      <view class="bottom-space"></view>
    </scroll-view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

const TYPES = [
  ['product', 'typeProduct'],
  ['spec_group', 'typeSpecGroup'],
  ['spec_item', 'typeSpecItem'],
  ['addon_group', 'typeAddonGroup'],
  ['addon_item', 'typeAddonItem'],
  ['combo', 'typeCombo'],
  ['combo_group', 'typeComboGroup'],
  ['stall', 'typeStall']
]

export default {
  data() {
    return {
      locales: [],
      locale: 'en-US',
      type: 'product',
      items: [],
      loading: false,
      saving: false,
      error: ''
    }
  },
  computed: {
    typeLabels() { return TYPES.map(item => this.$t('boss.i18n.' + item[1])) },
    typeIndex() { return Math.max(0, TYPES.findIndex(item => item[0] === this.type)) },
    currentTypeName() { return this.$t('boss.i18n.' + TYPES[this.typeIndex][1]) },
    localeLabels() { return this.locales.map(item => item.nativeName || item.name) },
    localeIndex() {
      return Math.max(0, this.locales.findIndex(item => item.code === this.locale))
    },
    currentLocale() {
      return this.locales.find(item => item.code === this.locale) || { nativeName: this.locale }
    },
    currentLocaleLabel() { return this.currentLocale.nativeName || this.locale }
  },
  onLoad() { this.loadLocales() },
  methods: {
    async loadLocales() {
      try {
        const result = await boss.i18nLocales()
        this.locales = result.locales || []
        const saved = uni.getStorageSync('lsf_locale')
        if (saved && this.locales.some(item => item.code === saved)) this.locale = saved
        await this.loadMatrix()
      } catch (e) {
        this.error = (e && (e.message || e.errorCode)) || this.$t('boss.i18n.loadLocalesFailed')
      }
    },
    async loadMatrix() {
      if (this.loading || !this.locale) return
      this.loading = true
      this.error = ''
      try {
        const result = await boss.i18nMatrix(this.type, this.locale)
        this.items = result.items || []
      } catch (e) {
        this.error = (e && (e.message || e.errorCode)) || this.$t('boss.i18n.loadMatrixFailed')
      } finally {
        this.loading = false
      }
    },
    pickType(event) {
      this.type = TYPES[Number(event.detail.value)][0]
      this.loadMatrix()
    },
    pickLocale(event) {
      const target = this.locales[Number(event.detail.value)]
      if (!target) return
      this.locale = target.code
      this.loadMatrix()
    },
    async saveAll() {
      if (this.saving) return
      const rows = []
      for (const item of this.items) {
        for (const field of item.fields) {
          rows.push({
            entityType: this.type,
            entityId: item.id,
            field: field.field,
            locale: this.locale,
            value: String(field.translation || '').trim()
          })
        }
      }
      if (!rows.length) return
      this.saving = true
      try {
        await boss.i18nSave(rows)
        uni.showToast({ title: this.$t('boss.i18n.saved'), icon: 'none' })
        await this.loadMatrix()
      } catch (e) {
        uni.showModal({
          title: this.$t('boss.i18n.saveFailed'),
          content: (e && (e.message || e.errorCode)) || this.$t('boss.i18n.loginCheck'),
          showCancel: false
        })
      } finally {
        this.saving = false
      }
    },
    goBack() { goBackOr('/pages/boss/settings/settings') }
  }
}
</script>

<style scoped>
.i18n-page { height: 100vh; background: #f4f6fa; display: flex; flex-direction: column; }
.topbar { height: 56px; padding: 12px 16px 0; box-sizing: border-box; display: flex; align-items: center; justify-content: space-between; background: #fff; border-bottom: 1px solid #eef1f6; }
.back { width: 56px; font-size: 28px; color: #1f2937; }
.title { font-size: 17px; font-weight: 800; color: #111827; }
.save { width: 56px; text-align: right; color: #2563eb; font-size: 13px; }
.save.dim { opacity: .5; }
.toolbar { padding: 12px 14px; display: flex; gap: 10px; background: #fff; }
.toolbar picker { flex: 1; }
.selector { height: 38px; padding: 0 11px; border-radius: 9px; background: #f3f6fb; display: flex; align-items: center; justify-content: space-between; font-size: 13px; color: #1f2937; }
.body { flex: 1; min-height: 0; padding: 12px 14px 0; box-sizing: border-box; }
.entity-card { padding: 14px; margin-bottom: 12px; border-radius: 14px; background: #fff; }
.entity-id { color: #9ca3af; font-size: 11px; margin-bottom: 8px; }
.field-row { padding: 10px 0; border-top: 1px solid #f1f5f9; }
.field-head { display: flex; align-items: center; gap: 8px; margin-bottom: 7px; }
.field-label { font-size: 12px; font-weight: 700; color: #475569; }
.source-text { flex: 1; min-width: 0; color: #8b94a5; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.status { padding: 1px 5px; border-radius: 6px; background: #f1f5f9; color: #64748b; font-size: 10px; }
.translation-input { height: 38px; padding: 0 10px; border-radius: 9px; background: #f7f9fc; border: 1px solid #e8edf5; font-size: 13px; }
.state { margin: 20px 16px; padding: 24px; border-radius: 14px; background: #fff; text-align: center; color: #8b94a5; font-size: 13px; }
.state.error { color: #dc2626; }
.bottom-space { height: 24px; }
</style>
