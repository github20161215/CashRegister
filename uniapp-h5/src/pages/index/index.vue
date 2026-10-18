<template>
  <view class="page">
    <!-- 深色头部 -->
    <view class="masthead">
      <view class="in">
        <view class="statusbar"></view>
        <view class="shopline">
          <view class="shoplogo">店</view>
          <view class="grow">
            <view class="shopname">{{ st.shopName || '立收富 · 扫码点餐' }}</view>
            <view class="shopmeta">
              {{ st.hoursText }} · {{ st.isOpen ? '营业中' : '休息中' }}
            </view>
          </view>
        </view>
        <view class="pillrow">
          <view class="tablepill"><text class="pi">桌</text>桌号 <b>{{ st.tableNo || '—' }}</b></view>
          <view class="tablepill"><text class="pi">人</text>{{ st.tablePeople }} 人</view>
        </view>
      </view>
    </view>

    <!-- 内容 -->
    <view class="body">
      <view class="card pd">
        <view class="between">
          <view>
            <view class="lbl">当前桌台</view>
            <view class="bigtable">
              {{ st.tableNo ? st.tableNo + ' 桌' : '未识别桌台' }}
              <text v-if="st.tableArea" class="tag tag-orange ml9">{{ st.tableArea }}</text>
            </view>
          </view>
          <text class="change" @click="showPick = true">换桌</text>
        </view>
        <view class="warnline">
          <text class="wi">⚠</text>
          桌号来自二维码，如坐错桌请点「换桌」重新选择
        </view>
      </view>

      <view class="card mt pd">
        <view class="between">
          <view>
            <view class="ftitle">就餐人数</view>
            <view class="dim" style="margin-top: 4px;">方便安排餐具与上菜节奏</view>
          </view>
          <view class="stepper">
            <text class="sp" @click="changePeople(-1)">−</text>
            <text class="num">{{ st.tablePeople }}</text>
            <text class="sp plus" @click="changePeople(1)">+</text>
          </view>
        </view>
      </view>

      <view class="grp-t">今日招牌</view>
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
      <view v-else class="card pd dim">菜单加载中…</view>
    </view>

    <!-- 底部按钮 -->
    <view class="footbtn">
      <view v-if="st.isOpen" class="btn-orange" :class="{ off: starting }" @click="startOrder">
        {{ starting ? '正在安排…' : '开始点餐' }}
      </view>
      <view v-else class="btn-orange btn-plain" @click="goClosed">
        ⏰ 当前休息中 · 查看详情
      </view>
    </view>

    <!-- 换桌弹层 -->
    <view v-if="showPick" class="mask" @click="showPick = false"></view>
    <view v-if="showPick" class="sheet">
      <view class="shline"></view>
      <view class="shtitle">选择桌台</view>
      <scroll-view scroll-y class="picklist">
        <view class="pickgrid">
          <view
            v-for="t in pickables"
            :key="t.id"
            class="picktb"
            :class="{ on: Number(t.id) === st.tableId, used: t.state === 'dining' }"
            @click="pickTable(t)"
          >
            <view class="pickno">{{ t.tableNo }}</view>
            <view class="pickmeta">{{ t.area }} · {{ t.people }}人{{ t.state === 'dining' ? ' · 续点' : '' }}</view>
          </view>
        </view>
        <view v-if="!pickables.length" class="dim" style="padding: 20px; text-align: center;">暂无可用桌台</view>
      </scroll-view>
    </view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'
import { table as tableApi, goods as goodsApi, imgUrl } from '@/api/index.js'

export default {
  data() {
    return {
      starting: false,
      showPick: false,
      pickables: [],
      featured: [],
      queryShopCode: '',
      queryTableId: 0
    }
  },
  computed: {
    st() { return useOrderStore() }
  },
  onLoad(query) {
    // 二维码约定：?shopCode=SH-1027&tableId=38 （或 tableNo）
    this.queryShopCode = query.shopCode || ''
    this.queryTableId = Number(query.tableId) || 0
    if (query.people) this.st.tablePeople = Math.max(1, Number(query.people) || 2)
    this.boot()
  },
  methods: {
    async boot() {
      try { await this.st.loadShop(this.queryShopCode) } catch (e) { /* 店铺信息失败不阻塞 */ }
      try { await this.st.loadMenu() } catch (e) { /* ignore */ }
      this.buildFeatured()
      try {
        await this.st.loadTable(this.queryTableId)
        // 带的是桌号而非 id
        if (!this.st.tableId && this.queryTableNo) { /* 已在 loadTable 兜底 */ }
      } catch (e) { /* ignore */ }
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
    async openPick() {
      this.showPick = true
      try {
        const res = await tableApi.list()
        const list = (res && res.success && res.data && res.data.list) || []
        this.pickables = list.filter(t => t.state === 'idle' || t.state === 'dining')
      } catch (e) {
        this.pickables = []
      }
    },
    pickTable(t) {
      this.st.tableId = Number(t.id)
      this.st.tableNo = String(t.tableNo)
      this.st.tableArea = String(t.area)
      this.st.tablePeople = Number(t.people) || this.st.tablePeople
      this.st.tableState = String(t.state)
      this.st.orderId = Number(t.orderId) || 0
      this.showPick = false
    },
    async startOrder() {
      if (this.starting) return
      if (!this.st.tableId) {
        this.openPick()
        return
      }
      this.starting = true
      try {
        const r = await this.st.ensureOrder()
        this.starting = false
        if (!r.ok) {
          uni.showToast({ title: r.message || '开台失败', icon: 'none' })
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
