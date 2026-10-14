<template>
  <!-- #ifdef H5 -->
  <view v-if="supported" class="fs-btn" :class="{ on: isFull }" @click="toggle">
    <view class="fs-ico" :class="isFull ? 'exit' : 'enter'">
      <view class="c tl"></view>
      <view class="c tr"></view>
      <view class="c bl"></view>
      <view class="c br"></view>
    </view>
    <text class="fs-txt">{{ isFull ? '退出全屏' : '全屏' }}</text>
  </view>
  <!-- #endif -->
</template>

<script>
/**
 * 全屏切换按钮（仅 H5 渲染）
 *
 * 为什么要有它：点餐宝在安卓平板上是原生横屏 App，但同一套代码编成 H5
 * 放到浏览器里跑时，浏览器窗口是竖的（或不够宽），三栏布局会被挤变形。
 * 这里给出一个沉浸式入口：进入浏览器全屏并争取把方向锁到横屏。
 *
 * 两级保障：
 *   ① 浏览器支持 Screen Orientation API → 全屏后 lock('landscape')，真横屏；
 *   ② 不支持 / 被拒绝（iOS Safari、非全屏状态等）→ 由 App.vue 的竖屏旋转
 *      样式兜底，仍然得到横向布局。
 *
 * 状态同步：监听 fullscreenchange，用户按 Esc、F11 或浏览器手势退出全屏时，
 * 按钮会自动变回「全屏」，不会与实际状态脱节。
 *
 * 注意：按钮用 position: fixed 定位在页面右上角，各页顶部栏已为它预留了
 * 右侧留白（见 App.vue 全局样式），因此不会压住「转台 / 已点单」等按钮。
 */
export default {
  name: 'FullscreenBtn',
  data() {
    return {
      isFull: false,
      supported: false
    }
  },
  mounted() {
    // #ifdef H5
    this.supported = !!(document.fullscreenEnabled || document.webkitFullscreenEnabled)
    this._onFsChange = () => {
      const el = document.fullscreenElement || document.webkitFullscreenElement
      this.isFull = !!el
    }
    document.addEventListener('fullscreenchange', this._onFsChange)
    document.addEventListener('webkitfullscreenchange', this._onFsChange)
    this._onFsChange()
    // #endif
  },
  beforeUnmount() {
    // #ifdef H5
    if (this._onFsChange) {
      document.removeEventListener('fullscreenchange', this._onFsChange)
      document.removeEventListener('webkitfullscreenchange', this._onFsChange)
    }
    // #endif
  },
  methods: {
    async toggle() {
      // #ifdef H5
      const el = document.fullscreenElement || document.webkitFullscreenElement
      try {
        if (!el) {
          const root = document.documentElement
          const req = root.requestFullscreen || root.webkitRequestFullscreen
          if (!req) {
            uni.showToast({ title: '当前浏览器不支持全屏', icon: 'none' })
            return
          }
          await req.call(root)
          this.lockLandscape()
        } else {
          this.unlockOrientation()
          const exit = document.exitFullscreen || document.webkitExitFullscreen
          if (exit) await exit.call(document)
        }
      } catch (e) {
        // 非用户手势触发、或浏览器策略拒绝时走到这里，提示后由旋转样式兜底
        uni.showToast({ title: '全屏切换失败，可尝试按 F11', icon: 'none' })
      }
      // #endif
    },
    lockLandscape() {
      // #ifdef H5
      try {
        const so = screen.orientation
        if (so && so.lock) {
          const p = so.lock('landscape')
          if (p && p.catch) p.catch(() => {})
        }
      } catch (e) { /* 不支持则忽略，交给 App.vue 的旋转兜底 */ }
      // #endif
    },
    unlockOrientation() {
      // #ifdef H5
      try {
        const so = screen.orientation
        if (so && so.unlock) so.unlock()
      } catch (e) { /* 忽略 */ }
      // #endif
    }
  }
}
</script>

<style scoped>
.fs-btn {
  position: fixed;
  top: 10px;
  right: 12px;
  z-index: 9990;
  height: 30px;
  padding: 0 10px;
  display: flex;
  align-items: center;
  gap: 6px;
  border-radius: 8px;
  border: 1.5px solid #E1E6EF;
  background: rgba(255, 255, 255, 0.94);
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.08);
  color: #2563EB;
  font-size: 12px;
  line-height: 1;
  cursor: pointer;
  -webkit-tap-highlight-color: transparent;
}
.fs-btn.on {
  background: #2563EB;
  border-color: #2563EB;
  color: #fff;
}
.fs-txt { font-weight: 600; }

/* 图标：四个直角用 border 拼，进入全屏角朝外、退出全屏角朝内 */
.fs-ico { position: relative; width: 15px; height: 15px; flex: none; }
.fs-ico .c { position: absolute; width: 7px; height: 7px; box-sizing: border-box; }

.enter .tl { top: 0; left: 0; border-top: 2px solid currentColor; border-left: 2px solid currentColor; }
.enter .tr { top: 0; right: 0; border-top: 2px solid currentColor; border-right: 2px solid currentColor; }
.enter .bl { bottom: 0; left: 0; border-bottom: 2px solid currentColor; border-left: 2px solid currentColor; }
.enter .br { bottom: 0; right: 0; border-bottom: 2px solid currentColor; border-right: 2px solid currentColor; }

.exit .tl { top: 3px; left: 3px; border-bottom: 2px solid currentColor; border-right: 2px solid currentColor; }
.exit .tr { top: 3px; right: 3px; border-bottom: 2px solid currentColor; border-left: 2px solid currentColor; }
.exit .bl { bottom: 3px; left: 3px; border-top: 2px solid currentColor; border-right: 2px solid currentColor; }
.exit .br { bottom: 3px; right: 3px; border-top: 2px solid currentColor; border-left: 2px solid currentColor; }
</style>
