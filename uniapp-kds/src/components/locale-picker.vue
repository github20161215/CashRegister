<template>
  <picker :range="labels" :value="selectedIndex" @change="change">
    <view class="lsf-locale-picker" :class="{ compact }">
      <text class="lsf-locale-icon">文</text>
      <text class="lsf-locale-name">{{ current.nativeName || current.name }}</text>
      <text v-if="showStatus && current.status === 'draft'" class="lsf-locale-status">Draft</text>
      <text class="lsf-locale-arrow">›</text>
    </view>
  </picker>
</template>

<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { i18nBundle, localeMetadata, setLocale } from '@/i18n/runtime.js'

const props = defineProps({
  compact: { type: Boolean, default: false },
  showStatus: { type: Boolean, default: true }
})

const { locale } = useI18n()
const labels = i18nBundle.locales.map(item => item.nativeName || item.name)
const current = computed(() => localeMetadata(locale.value) || i18nBundle.locales[0])
const selectedIndex = computed(() => Math.max(0, i18nBundle.locales.findIndex(
  item => item.code === locale.value
)))

function change(event) {
  const index = Number(event.detail.value)
  const target = i18nBundle.locales[index]
  if (target) setLocale({ global: { locale } }, target.code)
}
</script>

<style scoped>
.lsf-locale-picker {
  min-height: 44px;
  padding: 0 12px;
  display: flex;
  align-items: center;
  gap: 8px;
  border: 1px solid #e5e7eb;
  border-radius: 10px;
  background: #fff;
  color: #111827;
  box-sizing: border-box;
}
.lsf-locale-picker.compact { min-height: 34px; padding: 0 9px; border-radius: 8px; }
.lsf-locale-icon { color: #2563eb; font-size: 13px; font-weight: 700; }
.lsf-locale-name { flex: 1; min-width: 0; font-size: 13px; }
.lsf-locale-status { padding: 1px 5px; border-radius: 8px; background: #fef3c7; color: #b45309; font-size: 9px; }
.lsf-locale-arrow { color: #9ca3af; }
</style>
