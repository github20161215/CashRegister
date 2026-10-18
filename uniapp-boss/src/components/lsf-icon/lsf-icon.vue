<template>
  <svg
    class="lsf-icon"
    :width="size"
    :height="size"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    :stroke-width="stroke"
    stroke-linecap="round"
    stroke-linejoin="round"
    v-html="path"
  ></svg>
</template>

<script>
/**
 * 线性图标（与设计稿 01-老板助手APP 的图标库一致）
 * 用法：<lsf-icon name="store" :size="20" />
 * 说明：H5 平台用内联 SVG，颜色跟随父级 color（currentColor）。
 */
const ICONS = {
  phone: '<rect x="6.5" y="2.5" width="11" height="19" rx="2.6"/><path d="M10.5 18.6h3"/>',
  lock: '<rect x="4.5" y="10.5" width="15" height="10" rx="2.6"/><path d="M8.2 10.5V7.8a3.8 3.8 0 017.6 0v2.7"/>',
  shield: '<path d="M12 3l7.2 2.7v5.9c0 4.3-3 7.8-7.2 9.5-4.2-1.7-7.2-5.2-7.2-9.5V5.7z"/><path d="M9 12l2.2 2.2L15.4 10"/>',
  check: '<path d="M5 12.4l4.6 4.6L19 6.6"/>',
  store: '<path d="M4 9.5h16V19a1.5 1.5 0 01-1.5 1.5h-13A1.5 1.5 0 014 19V9.5z"/><path d="M2.8 6.2 4.4 3h15.2l1.6 3.2a3 3 0 01-5.8 1.1 3 3 0 01-5.8 0 3 3 0 01-5.8-1.1z"/><path d="M9.5 20.5v-5h5v5"/>',
  table: '<rect x="3" y="3.5" width="18" height="17" rx="2.6"/><path d="M3 9.5h18M9.5 9.5V20.5"/>',
  pay: '<rect x="2.5" y="5" width="19" height="14" rx="2.6"/><path d="M2.5 9.6h19M6 14.8h4.5"/>',
  cash: '<rect x="2.5" y="6" width="19" height="12" rx="2.2"/><circle cx="12" cy="12" r="2.6"/><path d="M6.2 12h.01M17.8 12h.01"/>',
  'add-c': '<circle cx="12" cy="12" r="8.6"/><path d="M12 8.2v7.6M8.2 12h7.6"/>',
  member: '<circle cx="9.5" cy="8.5" r="3.2"/><path d="M3.5 19.5c.6-3.3 3-5.1 6-5.1s5.4 1.8 6 5.1"/><path d="M16.8 8.2a2.7 2.7 0 010 5.2M18.5 19.5h2.4c-.3-2-1.3-3.4-2.8-4.1"/>',
  promo: '<path d="M20.6 12.4 12.4 20.6a2 2 0 01-2.8 0l-6.2-6.2a2 2 0 01-.6-1.5l.3-6a2 2 0 011.9-1.9l6-.3a2 2 0 011.5.6l6.1 6.1a2 2 0 010 2.8z"/><circle cx="8.6" cy="8.6" r="1.5"/>',
  scan: '<path d="M4 8.5V6a2 2 0 012-2h2.5M15.5 4H18a2 2 0 012 2v2.5M20 15.5V18a2 2 0 01-2 2h-2.5M8.5 20H6a2 2 0 01-2-2v-2.5"/><path d="M4 12h16"/>',
  qr: '<rect x="3.5" y="3.5" width="6.5" height="6.5" rx="1.6"/><rect x="14" y="3.5" width="6.5" height="6.5" rx="1.6"/><rect x="3.5" y="14" width="6.5" height="6.5" rx="1.6"/><path d="M14 14h3v3h-3zM20.5 14v3.2M17 20.5h3.5"/>',
  dish: '<circle cx="12" cy="12" r="8.6"/><circle cx="12" cy="12" r="3.8"/>',
  staff: '<rect x="2.8" y="5" width="18.4" height="14" rx="2.6"/><circle cx="9" cy="11" r="2.3"/><path d="M5.5 16.6c.5-1.7 1.9-2.7 3.5-2.7s3 1 3.5 2.7M15.5 10h3.2M15.5 13.6h3.2"/>',
  chev: '<path d="M9 5l7 7-7 7"/>',
  'arrow-right': '<path d="M9 5l7 7-7 7"/>',
  'arrow-up': '<path d="M12 19V5M5 12l7-7 7 7"/>',
  'arrow-down': '<path d="M12 5v14M5 12l7 7 7-7"/>',
  'chev-d': '<path d="M6 9.5l6 6 6-6"/>',
  back: '<path d="M15 5l-7 7 7 7"/>',
  eye: '<path d="M2.5 12S6 5.8 12 5.8 21.5 12 21.5 12 18 18.2 12 18.2 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="2.8"/>',
  exit: '<path d="M14 4.5H6a2 2 0 00-2 2v11a2 2 0 002 2h8"/><path d="M17.5 8.5 21 12l-3.5 3.5M10.5 12H21"/>',
  clock: '<circle cx="12" cy="12" r="8.6"/><path d="M12 7.4V12l3 2"/>',
  user: '<circle cx="12" cy="8" r="3.4"/><path d="M4.8 20.2c.7-3.6 3.7-5.7 7.2-5.7s6.5 2.1 7.2 5.7"/>',
  gear: '<path d="M19.4 13.6a7.7 7.7 0 000-3.2l1.7-1.3-1.4-2.4-2 .8a7.6 7.6 0 00-2.7-1.6l-.3-2.1h-2.8l-.3 2.1a7.6 7.6 0 00-2.7 1.6l-2-.8-1.4 2.4 1.7 1.3a7.7 7.7 0 000 3.2l-1.7 1.3 1.4 2.4 2-.8a7.6 7.6 0 002.7 1.6l.3 2.1h2.8l.3-2.1a7.6 7.6 0 002.7-1.6l2 .8 1.4-2.4z"/><circle cx="12" cy="12" r="2.9"/>',
  warn: '<path d="M12 4.2l8.4 15H3.6z"/><path d="M12 10v3.8M12 16.6v.2"/>',
  plus: '<path d="M12 5.5v13M5.5 12h13"/>',
  refresh: '<path d="M20.5 12a8.5 8.5 0 11-2.6-6.1"/><path d="M20.5 4.5V11h-6.4"/>',
  shop: '<path d="M4 8h16v12.5H4z"/><path d="M2.6 8 4.4 4h15.2L21.4 8z"/><path d="M9.5 20.5V15h5v5.5"/>',
  device: '<rect x="3" y="4.6" width="18" height="11.6" rx="2.2"/><path d="M8.6 20.2h6.8M12 16.2v4"/>',
  copy: '<rect x="9" y="9" width="11" height="11" rx="2.4"/><path d="M15.4 5.5H6.6a2.1 2.1 0 00-2.1 2.1v8.8"/>',
  close: '<path d="M6.6 6.6l10.8 10.8M17.4 6.6L6.6 17.4"/>',
  search: '<circle cx="11" cy="11" r="6.4"/><path d="M15.8 15.8 20.4 20.4"/>',
  log: '<path d="M3.9 12a8.1 8.1 0 1 0 2.4-5.8"/><path d="M3.6 4.5v4.2h4.2"/><path d="M12 8.4V12l2.7 1.8"/>',
  filter: '<path d="M3.5 5.5h17l-6.6 7.6v5.4l-3.8 2v-7.4z"/>',
  merge: '<rect x="3" y="3" width="11" height="11" rx="2"/><rect x="10" y="10" width="11" height="11" rx="2"/>',
  swap: '<path d="M4 8h13"/><path d="M14 4.5 17.5 8 14 11.5"/><path d="M20 16H7"/><path d="M10 12.5 6.5 16l3.5 3.5"/>',
  book: '<rect x="3.5" y="5" width="17" height="15.5" rx="2.4"/><path d="M3.5 9.5h17M8 3v4M16 3v4"/><path d="M8 14h4"/>',
  print: '<path d="M7 8.6V3.8h10v4.8"/><path d="M7 17.6H4.7A1.7 1.7 0 013 15.9v-5.6a1.7 1.7 0 011.7-1.7h14.6A1.7 1.7 0 0121 10.3v5.6a1.7 1.7 0 01-1.7 1.7H17"/><rect x="7" y="13.6" width="10" height="6.6" rx="1.3"/>',
  bell: '<path d="M18 10a6 6 0 10-12 0c0 4.2-1.6 5.8-2.4 6.6-.3.3-.1.9.4.9h16c.5 0 .7-.6.4-.9-.8-.8-2.4-2.4-2.4-6.6z"/><path d="M10 20.2a2.2 2.2 0 004 0"/>',
  home: '<path d="M4 11.2 12 4l8 7.2"/><path d="M6 9.6V20h12V9.6"/><path d="M10 20v-5.4h4V20"/>',
  chart: '<path d="M4 4v16h16"/><path d="M8.5 16.5v-6M13 16.5V7.5M17.5 16.5v-3.6"/>',
  doc: '<path d="M6 3.5h8.5L19 8v12.5H6z"/><path d="M14 3.5V8h5"/><path d="M9 12h7M9 15.6h7M9 19h4.4"/>'
}

export default {
  name: 'LsfIcon',
  props: {
    name: { type: String, required: true },
    size: { type: [Number, String], default: 20 },
    stroke: { type: [Number, String], default: 1.75 }
  },
  computed: {
    path() {
      return ICONS[this.name] || ''
    }
  }
}
</script>

<style scoped>
.lsf-icon {
  display: inline-block;
  flex: 0 0 auto;
  vertical-align: middle;
}
</style>
