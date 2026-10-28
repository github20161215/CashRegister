<template>
  <view class="page">
    <!-- 深色头部 -->
    <view class="masthead">
      <view class="in">
        <view class="statusbar"></view>
        <view class="shopline">
          <view class="shoplogo">店</view>
          <view class="grow">
            <view class="shopname">{{ st.shopName || '立收富 · ' + $t('nav.customer') }}</view>
            <view class="shopmeta">
              {{ st.hoursText }} · {{ st.isOpen ? $t('customer.openNow') : $t('customer.resting') }}
            </view>
          </view>
        </view>
        <view class="pillrow">
          <view class="tablepill"><text class="pi">{{ $t('customer.table') }}</text><b>{{ st.tableNo || '—' }}</b></view>
          <view class="tablepill"><text class="pi">{{ $t('customer.people') }}</text>{{ st.tablePeople }}</view>
          <locale-picker compact class="locale-chip" />
        </view>
      </view>
    </view>

    <!-- 内容 -->
    <view class="body">
      <view class="card pd">
        <view class="between">
          <view>
            <view class="lbl">{{ $t('customer.currentTable') }}</view>
            <view class="bigtable">
              {{ st.tableNo ? st.tableNo + ' ' + $t('customer.table') : '—' }}
              <text v-if="st.tableArea" class="tag tag-orange ml9">{{ st.tableArea }}</text>
            </view>
          </view>
          <text class="change">{{ $t('customer.qrBound') }}</text>
        </view>
        <view class="warnline">
          <text class="wi">⚠</text>
          {{ $t('customer.tableHint') }}
        </view>
      </view>

      <view class="card mt pd">
        <view class="between">
          <view>
            <view class="ftitle">{{ $t('customer.diners') }}</view>
            <view class="dim" style="margin-top: 4px;">{{ $t('customer.dinersHint') }}</view>
          </view>
          <view class="stepper">
            <text class="sp" @click="changePeople(-1)">−</text>
            <text class="num">{{ st.tablePeople }}</text>
            <text class="sp plus" @click="changePeople(1)">+</text>
          </view>
        </view>
      </view>

      <view class="grp-t">{{ $t('customer.featured') }}</view>
      <view v-if="featured.length" class="featrow">
        <view v-for="g in featured" :key="g.id" class="featcard">
          <view class="featimg" :style="g.image ? 'background-image:url(' + g.image + ')' : ''">
            <text v-if="!g.image">🍽</text>
          </view>
          <view class="featinfo">
            <view class="featname">{{ g.name }}</view>
            <view class="featprice">¥{{ g.price }}</view>
          </view>
        </view>
      </view>
      <view v-else class="card pd dim">{{ $t('customer.menuLoading') }}</view>
    </view>

    <!-- 底部按钮 -->
    <view class="footbtn">
      <view v-if="st.isOpen" class="btn-orange" :class="{ off: starting }" @click="startOrder">
        {{ starting ? $t('customer.arranging') : $t('customer.startOrder') }}
      </view>
      <view v-else class="btn-orange btn-plain" @click="goClosed">
        ⏰ {{ $t('customer.closedDetails') }}
      </view>
    </view>

  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'
import { imgUrl } from '@/api/index.js'
import LocalePicker from '@/components/locale-picker.vue'

export default {
  components: { LocalePicker },
  data() {
    return {
      starting: false,
      featured: [],
      qrToken: ''
    }
  },
  computed: {
    st() { return useOrderStore() }
  },
  onLoad(query) {
    // 二维码只允许携带不可枚举凭据；门店和桌台由后端解析。
    this.qrToken = (query && query.qrToken) || ''
    if (query.people) this.st.tablePeople = Math.max(1, Number(query.people) || 2)
    this.boot()
  },
  methods: {
    async boot() {
      const session = await this.st.initializeSession(this.qrToken)
      if (!session.ok) {
        uni.showModal({
          title: '无法进入点餐',
          content: session.message || this.$t('customer.rescan'),
          showCancel: false
        })
        return
      }
      try { await this.st.loadShop(this.st.shopCode) } catch (e) { /* 店铺信息失败不阻塞 */ }
      try { await this.st.loadMenu() } catch (e) { /* ignore */ }
      this.buildFeatured()
      // 休息中 → 直接进 09 屏
      if (!this.st.isOpen) {
        uni.redirectTo({ url: '/pages/h5/closed/closed' })
      }
    },
    buildFeatured() {
      const live = this.st.menu.filter(g => !g.soldout)
      const tagged = live.filter(g => /招牌|新品|推荐/.test(g.category + g.name))
      const bySales = live.slice().sort((a, b) => b.sales - a.sales)
      const pool = tagged.length >= 3 ? tagged : bySales
      this.featured = pool.slice(0, 3).map(g => ({
        id: g.id, name: g.name, price: g.price,
        // 兜底再解析一次：后端存相对路径，必须补后端基址才能显示
        image: imgUrl(g.image)
      }))
    },
    changePeople(d) {
      const v = this.st.tablePeople + d
      if (v < 1 || v > 30) return
      this.st.tablePeople = v
    },
    async startOrder() {
      if (this.starting) return
      if (!this.st.tableId) {
        uni.showToast({ title: this.$t('customer.sessionInvalid'), icon: 'none' })
        return
      }
      this.starting = true
      try {
        const r = await this.st.ensureOrder()
        this.starting = false
        if (!r.ok) {
          uni.showToast({ title: r.message || this.$t('customer.openFailed'), icon: 'none' })
          return
        }
        uni.navigateTo({ url: '/pages/h5/menu/menu' })
      } catch (e) {
        this.starting = false
      }
    },
    goClosed() {
      uni.navigateTo({ url: '/pages/h5/closed/closed' })
    }
  }
}
</script>

<style scoped>
.page { display: flex; flex-direction: column; min-height: 100vh; background: #F6F7FA; }
.masthead {
  flex: 0 0 auto;
  background: linear-gradient(150deg, #1E3A8A, #0B1220 62%);
  color: #fff;
  padding: 0 0 40px;
}
.masthead .in { padding: 0 20px; }
.statusbar { height: 26px; }
.shopline { display: flex; align-items: center; gap: 11px; padding: 6px 0 18px; }
.shopname { font-size: 18px; font-weight: 600; letter-spacing: -0.3px; }
.shopmeta { font-size: 12px; color: rgba(255,255,255,0.6); margin-top: 4px; }
.pillrow { display: flex; align-items: center; gap: 9px; }
.tablepill {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  background: rgba(255,255,255,0.13);
  border: 1px solid rgba(255,255,255,0.2);
  border-radius: 99px;
  padding: 6px 14px;
  font-size: 13px;
  color: #fff;
}
.tablepill b { font-weight: 600; font-size: 15px; }
.tablepill .pi { font-size: 11px; opacity: 0.75; }
.locale-chip { margin-left: auto; }
.locale-chip :deep(.lsf-locale-picker) {
  color: #fff;
  border-color: rgba(255,255,255,0.2);
  background: rgba(255,255,255,0.13);
}
.locale-chip :deep(.lsf-locale-icon) { color: #fff; }
.locale-chip :deep(.lsf-locale-arrow) { color: rgba(255,255,255,0.7); }

.body { flex: 1; padding: 0 18px; }
.pd { padding: 16px; }
.lbl { font-size: 12.5px; color: #8A94A6; }
.bigtable { font-size: 26px; font-weight: 700; letter-spacing: -1px; color: #0F172A; margin-top: 5px; }
.ml9 { margin-left: 9px; vertical-align: 5px; }
.change { font-size: 13px; color: #EA580C; font-weight: 500; }
.warnline {
  margin-top: 14px;
  padding-top: 13px;
  border-top: 1px solid #F1F5F9;
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12.5px;
  color: #475569;
}
.wi { font-size: 13px; }
.ftitle { font-size: 14.5px; font-weight: 500; color: #0F172A; }

.grp-t { font-size: 12.5px; color: #8A94A6; margin: 18px 0 9px 4px; font-weight: 500; }
.featrow { display: flex; gap: 11px; }
.featcard {
  flex: 1;
  background: #fff;
  border-radius: 14px;
  border: 1px solid #E8EDF5;
  overflow: hidden;
}
.featimg {
  height: 78px;
  background: linear-gradient(140deg, #FEF0E1, #FBD9B5);
  background-size: cover;
  background-position: center;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #E0A56A;
  font-size: 26px;
}
.featinfo { padding: 10px 11px; }
.featname { font-size: 12.5px; color: #0F172A; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.featprice { font-size: 13px; font-weight: 700; color: #EA580C; margin-top: 4px; }

.footbtn { flex: 0 0 auto; padding: 10px 18px 20px; }

.mask { position: fixed; left: 0; right: 0; top: 0; bottom: 0; background: rgba(11,18,32,0.42); z-index: 20; }
.sheet {
  position: fixed;
  left: 0; right: 0; bottom: 0;
  background: #fff;
  border-radius: 20px 20px 0 0;
  box-shadow: 0 -8px 30px rgba(16,24,40,0.14);
  padding: 8px 16px 22px;
  z-index: 21;
}
.shline { width: 38px; height: 4.5px; border-radius: 99px; background: #E2E8F0; margin: 0 auto 14px; }
.shtitle { font-size: 16px; font-weight: 600; color: #0F172A; text-align: center; margin-bottom: 12px; }
.picklist { max-height: 52vh; }
.pickgrid { display: flex; flex-wrap: wrap; gap: 10px; }
.picktb {
  width: calc((100% - 20px) / 3);
  background: #fff;
  border: 1.5px solid #E8EDF5;
  border-radius: 13px;
  padding: 12px 8px;
  text-align: center;
  box-sizing: border-box;
}
.picktb.on { border-color: #F97316; background: #FFF7ED; }
.picktb.used { opacity: 0.75; }
.pickno { font-size: 15px; font-weight: 600; color: #0F172A; }
.pickmeta { font-size: 11px; color: #8A94A6; margin-top: 3px; }
</style>
