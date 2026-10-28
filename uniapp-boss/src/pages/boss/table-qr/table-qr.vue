<template>
  <view class="qr-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <text class="nb-title">{{ $t('boss.tableQr.title') }}</text>
      </view>
      <view class="nb-right"></view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 骨架屏 -->
      <view v-if="loading && !loaded" class="skeleton">
        <view class="sk-block sk-qr"></view>
        <view class="sk-block sk-card"></view>
      </view>

      <!-- 加载失败 -->
      <view v-else-if="error && !loaded" class="empty">
        <view class="empty-ic"><lsf-icon name="warn" :size="26" /></view>
        <view class="empty-title">{{ $t('boss.tableQr.loadFailed') }}</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="load"><text>{{ $t('boss.tableQr.reload') }}</text></view>
      </view>

      <!-- 空态 -->
      <view v-else-if="!allTables.length" class="empty">
        <view class="empty-ic blue"><lsf-icon name="qr" :size="26" /></view>
        <view class="empty-title">{{ $t('boss.tableQr.noTables') }}</view>
        <view class="empty-sub">{{ $t('boss.tableQr.noTablesHelp') }}</view>
      </view>

      <template v-else>
        <!-- ============ 单桌预览 ============ -->
        <view class="preview">
          <scroll-view class="tchips" scroll-x :show-scrollbar="false">
            <view
              v-for="t in allTables"
              :key="t.id"
              class="tchip"
              :class="{ on: cur.id === t.id }"
              @click="pick(t)"
            >{{ t.tableNo }}</view>
          </scroll-view>

          <view class="pv-card">
            <view class="pv-qr">
              <image v-if="curDataUrl" :src="curDataUrl" mode="aspectFit" class="pv-img" />
              <view v-else class="pv-ph">
                <text>{{ $t('boss.tableQr.generating') }}</text>
              </view>
            </view>
            <text class="pv-name">{{ $t('boss.tableQr.tableName', { table: cur.tableNo }) }}</text>
            <text class="pv-shop">{{ shopName }} · {{ cur.area }} · {{ dineText }}</text>
            <text class="pv-tip">{{ tipText }}</text>
          </view>

          <view class="pv-btns">
            <view class="pbtn ghost" @click="saveCur">
              <lsf-icon name="print" :size="15" />
              <text>{{ $t('boss.tableQr.saveImage') }}</text>
            </view>
            <view class="pbtn main" :class="{ dim: printing }" @click="printCur">
              <lsf-icon name="print" :size="15" />
              <text>{{ printing ? $t('boss.tableQr.sending') : $t('boss.tableQr.print') }}</text>
            </view>
            <view class="pbtn ghost danger" :class="{ dim: rotating }" @click="rotateCur">
              <lsf-icon name="refresh" :size="15" />
              <text>{{ rotating ? $t('boss.tableQr.rotating') : $t('boss.tableQr.rotate') }}</text>
            </view>
          </view>
        </view>

        <!-- ============ 按桌台批量下载 ============ -->
        <view class="sec-title">{{ $t('boss.tableQr.batchTitle') }}</view>
        <view class="card pad0">
          <view
            v-for="(a, i) in areas"
            :key="a.area"
            class="area-row"
            :class="{ split: i > 0 }"
            @click="flipArea(a.area)"
          >
            <view class="cb" :class="{ on: checked[a.area] }">
              <lsf-icon v-if="checked[a.area]" name="check" :size="13" />
            </view>
            <view class="ar-txt">
              <text class="ar-name">{{ $t('boss.tableQr.areaRange', { area: a.area, from: a.from, to: a.to }) }}</text>
              <text class="ar-sub">{{ $t('boss.tableQr.qrCount', { count: a.count }) }}</text>
            </view>
            <text class="ar-from">{{ $t('boss.tableQr.startsAt', { from: a.from }) }}</text>
          </view>
        </view>

        <view class="dl-btn" :class="{ dim: downloading }" @click="downloadChecked">
          <text>{{ downloading ? $t('boss.tableQr.generatingDownload') : $t('boss.tableQr.downloadSelected') }}</text>
        </view>

        <view class="tip">
          <lsf-icon name="warn" :size="13" />
          <text>{{ $t('boss.tableQr.tip') }}</text>
        </view>
      </template>
    </scroll-view>
  </view>
</template>

<script>
import QRCode from 'qrcode'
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
      printing: false,
      rotating: false,
      downloading: false,
      shopName: '',
      dineText: '',
      tipText: '',
      areas: [],
      checked: {},
      cur: { id: 0, tableNo: '', area: '', url: '' },
      curDataUrl: ''
    }
  },
  computed: {
    allTables() {
      const out = []
      this.areas.forEach(a => a.tables.forEach(t => out.push({ ...t, area: a.area })))
      return out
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
    goBack() { goBackOr('/pages/boss/dine-setting/dine-setting') },
    dineLabel(mode) {
      const keys = { 堂食: 'modeDine', 到店自取: 'modePickup', 外带: 'modeTakeaway' }
      return keys[mode] ? this.$t('boss.dineSetting.' + keys[mode]) : (mode || this.$t('boss.tableQr.defaultDine'))
    },

    async load() {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const d = await boss.tableQr()
        this.shopName = d.shopName || ''
        this.dineText = this.dineLabel(d.dineText || '堂食')
        this.tipText = d.tipText && d.tipText !== '扫码即可点餐'
          ? d.tipText
          : this.$t('boss.tableQr.defaultTip')
        this.areas = d.areas || []
        const ck = {}
        // 默认全选
        this.areas.forEach(a => { ck[a.area] = true })
        this.checked = ck
        this.loaded = true
        const first = this.allTables[0]
        if (first) this.pick(first)
      } catch (e) {
        if (e && e.code === 401) return
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.tableQr.networkError')
      } finally {
        this.loading = false
      }
    },

    async pick(t) {
      this.cur = t
      this.curDataUrl = ''
      try {
        this.curDataUrl = await QRCode.toDataURL(t.url, {
          width: 480,
          margin: 1,
          color: { dark: '#0F172A', light: '#FFFFFF' }
        })
      } catch (e) {
        uni.showToast({ title: this.$t('boss.tableQr.qrGenerateFailed'), icon: 'none' })
      }
    },

    /** 触发浏览器下载一张 PNG */
    downloadDataUrl(dataUrl, filename) {
      const a = document.createElement('a')
      a.href = dataUrl
      a.download = filename
      document.body.appendChild(a)
      a.click()
      setTimeout(() => document.body.removeChild(a), 80)
    },

    saveCur() {
      if (!this.curDataUrl) return
      this.downloadDataUrl(this.curDataUrl, `QR-${this.cur.tableNo}.png`)
      uni.showToast({ title: this.$t('boss.tableQr.saved'), icon: 'success' })
    },

    async printCur() {
      if (this.printing || !this.cur.id) return
      this.printing = true
      try {
        const res = await boss.tableQrPrint([this.cur.id])
        uni.showToast({ title: res.message || this.$t('boss.tableQr.print'), icon: 'none' })
      } catch (e) {
        if (e && e.code === 401) return
        uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.tableQr.printFailed'), icon: 'none' })
      } finally {
        this.printing = false
      }
    },

    rotateCur() {
      if (this.rotating || !this.cur.id) return
      uni.showModal({
        title: this.$t('boss.tableQr.rotateTitle'),
        content: this.$t('boss.tableQr.rotateConfirm'),
        success: async ({ confirm }) => {
          if (!confirm) return
          this.rotating = true
          try {
            await boss.tableQrRotate(this.cur.id)
            uni.showToast({ title: this.$t('boss.tableQr.rotated'), icon: 'none' })
            await this.load()
          } catch (e) {
            uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.tableQr.rotateFailed'), icon: 'none' })
          } finally {
            this.rotating = false
          }
        }
      })
    },

    flipArea(area) {
      this.$set(this.checked, area, !this.checked[area])
    },

    async downloadChecked() {
      if (this.downloading) return
      const list = []
      this.areas.forEach(a => {
        if (this.checked[a.area]) a.tables.forEach(t => list.push(t))
      })
      if (!list.length) {
        uni.showToast({ title: this.$t('boss.tableQr.selectArea'), icon: 'none' })
        return
      }
      this.downloading = true
      try {
        for (const t of list) {
          const url = await QRCode.toDataURL(t.url, {
            width: 480,
            margin: 1,
            color: { dark: '#0F172A', light: '#FFFFFF' }
          })
          this.downloadDataUrl(url, `QR-${t.tableNo}.png`)
          await new Promise(r => setTimeout(r, 250))
        }
        uni.showToast({ title: this.$t('boss.tableQr.downloaded', { count: list.length }), icon: 'success' })
      } catch (e) {
        uni.showToast({ title: this.$t('boss.tableQr.generateFailed'), icon: 'none' })
      } finally {
        this.downloading = false
      }
    }
  }
}
</script>

<style scoped>
.qr-page {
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
.nb-right { min-width: 34px; }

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
.sk-qr { height: 300px; margin-bottom: 14px; }
.sk-card { height: 140px; }
@keyframes shine {
  0% { background-position: 100% 0; }
  100% { background-position: 0 0; }
}

/* 桌台 chips */
.tchips { white-space: nowrap; width: 100%; }
.tchip {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 44px;
  padding: 6px 10px;
  border-radius: 9px;
  background: #fff;
  border: 1px solid #E8EDF5;
  font-size: 12.5px;
  color: #475569;
  font-family: 'SF Mono', Consolas, monospace;
  margin-right: 7px;
}
.tchip.on {
  background: #2563EB;
  border-color: #2563EB;
  color: #fff;
  font-weight: 500;
}

/* 预览卡 */
.preview { margin-top: 12px; }
.pv-card {
  margin-top: 12px;
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 16px;
  padding: 22px 18px 18px;
  display: flex;
  flex-direction: column;
  align-items: center;
}
.pv-qr {
  width: 190px;
  height: 190px;
  border-radius: 6px;
  overflow: hidden;
  background: #F6F8FB;
}
.pv-img { width: 100%; height: 100%; }
.pv-ph {
  width: 100%;
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 12.5px;
  color: #AEB8C6;
}
.pv-name {
  margin-top: 14px;
  font-size: 17px;
  font-weight: 600;
  color: #0F172A;
}
.pv-shop {
  margin-top: 5px;
  font-size: 12.5px;
  color: #8A94A6;
}
.pv-tip {
  margin-top: 3px;
  font-size: 12px;
  color: #B6C0CE;
}

/* 操作按钮 */
.pv-btns { display: flex; gap: 11px; margin-top: 14px; }
.pbtn {
  flex: 1;
  height: 46px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 7px;
  font-size: 15px;
  font-weight: 600;
}
.pbtn.ghost { background: #fff; border: 1px solid #2563EB; color: #2563EB; }
.pbtn.main { background: #2563EB; color: #fff; }
.pbtn.main.dim { opacity: 0.65; }
.pbtn.danger { color: #DC2626; border-color: #FCA5A5; }

/* 批量下载 */
.sec-title {
  font-size: 12.5px;
  color: #8A94A6;
  margin: 20px 2px 8px;
}
.card {
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
  padding: 2px 15px;
}
.card.pad0 { padding: 2px 15px; }

.area-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 14px 0;
}
.area-row.split { border-top: 1px solid #F1F5F9; }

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

.ar-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.ar-name { font-size: 14.5px; font-weight: 500; color: #0F172A; }
.ar-sub { font-size: 11.5px; color: #8A94A6; }
.ar-from { font-size: 13px; color: #94A3B8; flex: 0 0 auto; }

.dl-btn {
  margin-top: 13px;
  height: 46px;
  border-radius: 12px;
  background: #EFF6FF;
  color: #2563EB;
  font-size: 14.5px;
  font-weight: 600;
  display: flex;
  align-items: center;
  justify-content: center;
}
.dl-btn.dim { opacity: 0.6; }

/* 提示 */
.tip {
  display: flex;
  align-items: flex-start;
  gap: 7px;
  background: #EFF6FF;
  border: 1px solid #D7E8FF;
  border-radius: 11px;
  padding: 10px 13px;
  margin-top: 16px;
  font-size: 12px;
  color: #1D4ED8;
  line-height: 1.55;
}
.tip .lsf-icon { margin-top: 1.5px; flex: 0 0 auto; }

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
.empty-ic.blue { background: #E8F2FF; color: #2563EB; }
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
