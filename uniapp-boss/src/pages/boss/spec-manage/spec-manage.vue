<template>
  <view class="spec-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">规格管理</text>
      <view class="nav-plus" @click="newGroup">
        <lsf-icon name="plus" :size="20" color="#1F2430" />
      </view>
    </view>

    <view class="spec-list">
      <view class="spec-card" v-for="g in list" :key="g.id">
        <view class="spec-head">
          <view class="sh-l">
            <text class="spec-name">{{ g.name }}</text>
            <text class="spec-badge" :class="g.multi ? 'blue' : 'orange'">
              {{ g.multi ? '多选' : '必选 1 项' }}
            </text>
            <text class="spec-badge green" v-if="g.inSku">参与 SKU</text>
          </view>
          <view class="spec-pen" @click="editGroup(g)">
            <lsf-icon name="doc" :size="16" color="#8A94A6" />
          </view>
        </view>

        <view class="opt-list" v-if="!g.multi">
          <view class="opt-row" v-for="it in g.items" :key="it.id">
            <text class="opt-name">{{ it.name }}</text>
            <text class="opt-price" :class="{ up: it.priceDiff > 0, down: it.priceDiff < 0 }">
              {{ it.priceDiff > 0 ? '+ ¥' + fmt(it.priceDiff) : (it.priceDiff < 0 ? '− ¥' + fmt(-it.priceDiff) : '不加价') }}
            </text>
          </view>
        </view>

        <view class="opt-tags" v-else>
          <text class="opt-tag" v-for="it in g.items" :key="it.id">{{ it.name }}</text>
        </view>

        <text class="spec-foot">已关联 {{ g.relate }} 个菜品{{ g.multi ? '' : ' · 收银点餐时必选其一' }}{{ g.inSku ? ' · 菜品可按此规格分别定价' : '' }}{{ (g.minSel || g.maxSel) ? ' · 选 ' + (g.minSel || 0) + '~' + (g.maxSel || '不限') : '' }}</text>
      </view>

      <view class="empty" v-if="!loading && list.length === 0">
        <text class="empty-icon">🧂</text>
        <text class="empty-text">暂无规格组，点右上角 + 新增</text>
      </view>
    </view>

    <!-- 底部提示 -->
    <view class="warn-bar" v-if="list.length">
      <text class="warn-text">⚠ 一旦规格组被多个菜品引用，修改加价将影响所有引用菜品</text>
    </view>

    <!-- 编辑弹窗 -->
    <view class="mask" v-if="showEdit" @click="showEdit = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ editId ? '编辑规格组' : '新增规格组' }}</text>
        <view class="m-row">
          <text class="m-label">规格组名称</text>
          <input class="m-ipt" v-model="editForm.name" placeholder="如：辣度 / 份量" placeholder-class="ph" maxlength="10" />
        </view>
        <view class="m-row">
          <view class="m-label-col">
            <text class="m-label">必选</text>
            <text class="m-sub">点餐时必须选择</text>
          </view>
          <switch :checked="editForm.required" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (editForm.required = e.detail.value)" />
        </view>
        <view class="m-row">
          <view class="m-label-col">
            <text class="m-label">多选</text>
            <text class="m-sub">如温度：常温/加冰可多选</text>
          </view>
          <switch :checked="editForm.multi" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (editForm.multi = e.detail.value)" />
        </view>
        <view class="m-row" v-if="!editForm.multi">
          <view class="m-label-col">
            <text class="m-label">参与 SKU 组合</text>
            <text class="m-sub">菜品可勾此组，按规格分别定价/管库存</text>
          </view>
          <switch :checked="editForm.inSku" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (editForm.inSku = e.detail.value)" />
        </view>
        <view class="m-row">
          <text class="m-label">最少选择数</text>
          <input class="m-ipt" type="number" v-model="editForm.minSel" placeholder="0=不限" placeholder-class="ph" />
        </view>
        <view class="m-row">
          <text class="m-label">最多选择数</text>
          <input class="m-ipt" type="number" v-model="editForm.maxSel" placeholder="0=不限" placeholder-class="ph" />
        </view>

        <view class="m-label" style="margin: 10px 0 6px">规格项（名称 + 加价 + 默认项）</view>
        <view class="m-item" v-for="(it, i) in editForm.items" :key="i">
          <view class="m-item-pic" @click="pickItemImage(i)">
            <image v-if="it.image" :src="imgUrl(it.image)" class="m-pic" mode="aspectFill" />
            <text v-else class="m-pic-add">图</text>
          </view>
          <input class="m-item-name" v-model="it.name" placeholder="项名称" placeholder-class="ph" maxlength="10" />
          <input class="m-item-price" type="digit" v-model="it.priceDiff" placeholder="加价" placeholder-class="ph" />
          <view class="m-item-def" :class="{ on: it.isDefault }" @click="setDefault(i)">默认</view>
          <text class="m-item-del" @click="editForm.items.splice(i, 1)">✕</text>
        </view>
        <view class="m-add" @click="editForm.items.push({ id: 0, name: '', priceDiff: '0', image: '', isDefault: false })">＋ 添加规格项</view>

        <view class="modal-acts">
          <view class="m-btn ghost" @click="showEdit = false">取消</view>
          <view class="m-btn primary" @click="saveGroup">保存</view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
/**
 * 规格管理（设计稿 20-规格管理）
 * 数据：boss-spec-list / boss-spec-save
 */
import boss from '@/api/boss.js'
import { imgUrl } from '@/api/request.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      list: [],
      loading: false,
      showEdit: false,
      editId: 0,
      editForm: { name: '', required: false, multi: false, inSku: false, minSel: '0', maxSel: '0', items: [] }
    }
  },
  onLoad() {
  },
  onShow() {
    this.load()
  },
  onNavigationBarButtonTap() {
    this.newGroup()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/goods/goods') },
    newGroup() {
      this.editId = 0
      this.editForm = {
        name: '', required: true, multi: false, inSku: false, minSel: '0', maxSel: '0',
        items: [{ id: 0, name: '', priceDiff: '0', image: '', isDefault: false }]
      }
      this.showEdit = true
    },
    imgUrl,
    fmt(v) {
      const n = Number(v || 0)
      return n % 1 === 0 ? String(n) : n.toFixed(2)
    },
    /** 规格项图片：复用菜品上传接口，服务端只存相对路径 */
    pickItemImage(i) {
      const it = this.editForm.items[i]
      if (!it) return
      uni.chooseImage({
        count: 1,
        sizeType: ['compressed'],
        success: (res) => {
          const path = res.tempFilePaths && res.tempFilePaths[0]
          if (!path) return
          uni.getFileSystemManager().readFile({
            filePath: path,
            encoding: 'base64',
            success: (r) => {
              const ext = String(path).toLowerCase().indexOf('.png') >= 0 ? 'png' : 'jpeg'
              boss.goodsUpload(`data:image/${ext};base64,${r.data}`)
                .then((up) => { it.image = up.url || up.path || '' })
                .catch(() => uni.showToast({ title: '图片上传失败', icon: 'none' }))
            },
            fail: () => uni.showToast({ title: '读取图片失败', icon: 'none' })
          })
        }
      })
    },
    /** 默认项：单选组内只允许一个 */
    setDefault(i) {
      this.editForm.items.forEach((it, k) => { it.isDefault = k === i })
    },
    load() {
      this.loading = true
      boss.specList()
        .then((res) => { this.list = res.list || [] })
        .catch(() => uni.showToast({ title: '加载失败', icon: 'none' }))
        .finally(() => { this.loading = false })
    },
    editGroup(g) {
      this.editId = g.id
      this.editForm = {
        name: g.name,
        required: !!g.required,
        multi: !!g.multi,
        inSku: !!g.inSku,
        minSel: String(g.minSel || 0),
        maxSel: String(g.maxSel || 0),
        // 带 id 回传 → 服务端复用同一批规格项 ID，SKU 组合键与历史订单引用不会失效
        items: (g.items || []).map((it) => ({
          id: it.id || 0,
          name: it.name,
          priceDiff: String(it.priceDiff),
          image: it.image || '',
          isDefault: !!it.isDefault
        }))
      }
      this.showEdit = true
    },
    saveGroup() {
      const name = String(this.editForm.name || '').trim()
      if (!name) return uni.showToast({ title: '请填写规格组名称', icon: 'none' })
      const items = (this.editForm.items || []).filter((it) => String(it.name || '').trim())
      if (!items.length) return uni.showToast({ title: '请至少添加一个规格项', icon: 'none' })
      const minSel = parseInt(this.editForm.minSel, 10) || 0
      const maxSel = parseInt(this.editForm.maxSel, 10) || 0
      if (maxSel > 0 && minSel > maxSel) {
        return uni.showToast({ title: '最少选择数不能大于最多选择数', icon: 'none' })
      }
      boss.specSave({
        id: this.editId,
        name,
        required: !!this.editForm.required,
        multi: !!this.editForm.multi,
        inSku: !this.editForm.multi && !!this.editForm.inSku,
        minSel,
        maxSel,
        items: items.map((it) => ({
          id: it.id || 0,
          name: String(it.name).trim(),
          priceDiff: parseFloat(it.priceDiff) || 0,
          image: it.image || '',
          isDefault: !!it.isDefault
        }))
      })
        .then(() => {
          this.showEdit = false
          uni.showToast({ title: '已保存', icon: 'none' })
          this.load()
        })
        .catch((e) => uni.showToast({ title: (e && e.message) || '保存失败', icon: 'none' }))
    }
  }
}
</script>

<style scoped>
.spec-page {
  min-height: 100vh;
  background: #f5f6fa;
  padding: 0 12px 60px;
}
.navbar {
  display: flex;
  align-items: center;
  padding: calc(env(safe-area-inset-top) + 14px) 4px 12px;
}
.nav-back {
  width: 34px;
  height: 34px;
  display: flex;
  align-items: center;
}
.nav-title {
  flex: 1;
  font-size: 17px;
  font-weight: 600;
  color: #0f172a;
}
.nav-plus {
  width: 34px;
  height: 34px;
  display: flex;
  align-items: center;
  justify-content: flex-end;
}
.spec-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.spec-card {
  background: #fff;
  border-radius: 12px;
  padding: 14px;
}
.spec-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}
.sh-l {
  display: flex;
  align-items: center;
  gap: 8px;
}
.spec-name {
  font-size: 15px;
  font-weight: 600;
  color: #1f2430;
}
.spec-badge {
  padding: 2px 8px;
  border-radius: 5px;
  font-size: 10px;
}
.spec-badge.orange {
  color: #c47d10;
  background: #fdf3e0;
}
.spec-badge.blue {
  color: #2563eb;
  background: #eaf0fe;
}
.spec-badge.green {
  color: #1c9a5e;
  background: #e6f6ee;
}
.m-item-pic {
  width: 36px;
  height: 36px;
  border-radius: 8px;
  background: #f5f6fa;
  overflow: hidden;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.m-pic {
  width: 36px;
  height: 36px;
}
.m-pic-add {
  font-size: 11px;
  color: #a8b0c0;
}
.m-item-def {
  width: 40px;
  height: 36px;
  line-height: 36px;
  text-align: center;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 12px;
  color: #8a94a6;
  flex-shrink: 0;
}
.m-item-def.on {
  background: #eaf0fe;
  color: #2563eb;
  font-weight: 600;
}
.spec-pen {
  padding: 4px;
}
.opt-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin-bottom: 8px;
}
.opt-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 12px;
  border-radius: 8px;
  background: #f7f8fc;
}
.opt-name {
  font-size: 14px;
  color: #1f2430;
}
.opt-price {
  font-size: 13px;
  color: #8a94a6;
}
.opt-price.up {
  color: #e5484d;
  font-weight: 600;
}
.opt-price.down {
  color: #1c9a5e;
  font-weight: 600;
}
.opt-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 8px;
}
.opt-tag {
  padding: 7px 14px;
  border-radius: 8px;
  background: #f7f8fc;
  font-size: 13px;
  color: #3d4452;
}
.spec-foot {
  font-size: 11px;
  color: #a8b0c0;
}
.empty {
  padding: 60px 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}
.empty-icon {
  font-size: 36px;
}
.empty-text {
  font-size: 13px;
  color: #a8b0c0;
}
.warn-bar {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  padding: 10px 16px calc(10px + env(safe-area-inset-bottom));
  background: #fdf9e8;
}
.warn-text {
  font-size: 11px;
  color: #c47d10;
}
.mask {
  position: fixed;
  inset: 0;
  background: rgba(31, 36, 48, 0.45);
  z-index: 30;
  display: flex;
  align-items: center;
  justify-content: center;
}
.modal {
  width: 320px;
  max-height: 80vh;
  overflow-y: auto;
  background: #fff;
  border-radius: 14px;
  padding: 18px 16px 14px;
}
.modal-title {
  display: block;
  font-size: 16px;
  font-weight: 600;
  color: #1f2430;
  text-align: center;
  margin-bottom: 12px;
}
.m-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 44px;
  border-bottom: 1px solid #f0f2f7;
}
.m-label {
  font-size: 14px;
  color: #1f2430;
}
.m-label-col {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.m-sub {
  font-size: 11px;
  color: #a8b0c0;
}
.m-ipt {
  flex: 1;
  margin-left: 12px;
  height: 34px;
  padding: 0 10px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 14px;
  text-align: right;
}
.m-item {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}
.m-item-name {
  flex: 1;
  height: 36px;
  padding: 0 10px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 13px;
}
.m-item-price {
  width: 80px;
  height: 36px;
  padding: 0 10px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 13px;
}
.m-item-del {
  width: 24px;
  height: 24px;
  line-height: 24px;
  text-align: center;
  border-radius: 50%;
  background: #fdeeee;
  color: #e5484d;
  font-size: 10px;
}
.m-add {
  padding: 9px 0;
  text-align: center;
  border: 1px dashed #c7cfde;
  border-radius: 8px;
  font-size: 13px;
  color: #2563eb;
  margin-bottom: 14px;
}
.modal-acts {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}
.m-btn {
  min-width: 76px;
  height: 36px;
  line-height: 36px;
  text-align: center;
  border-radius: 18px;
  font-size: 13px;
  padding: 0 14px;
}
.m-btn.ghost {
  background: #f0f2f7;
  color: #3d4452;
}
.m-btn.primary {
  background: #2563eb;
  color: #fff;
}
.ph {
  color: #a8b0c0;
}
</style>
