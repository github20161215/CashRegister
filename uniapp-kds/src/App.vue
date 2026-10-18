<script>
export default {
  onLaunch: function() {
    // 后端基址由 request.js 运行时自动探测；这里清理老版本写死的 localhost 配置
    const config = uni.getStorageSync('app_config') || {}
    const legacy = String(config.api_base || '')
    if (/localhost|127\.0\.0\.1/i.test(legacy)) {
      delete config.api_base
      uni.setStorageSync('app_config', config)
    }
  },
  onShow: function() {},
  onHide: function() {}
}
</script>

<style>
page {
  background-color: #EEF1F6;
  font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'PingFang SC', 'Microsoft YaHei', sans-serif;
  color: #1F2937;
  font-size: 14px;
}
/* KDS 横屏工作台：占满视口，禁止滚动由内部区域滚动 */
page, uni-page-body, #app {
  height: 100%;
  overflow: hidden;
}
/* [hidden] 全局兜底（防 flex 布局盖掉） */
[hidden] { display: none !important; }

/* 通用按钮 */
.kds-btn {
  display: inline-flex; align-items: center; justify-content: center; gap: 6px;
  border-radius: 12px; font-size: 15px; font-weight: 600;
  border: none; line-height: 1;
}
.kds-btn::after { border: none; }
.kds-btn-primary { background: #2563EB; color: #fff; }
.kds-btn-ghost { background: #F3F4F6; color: #374151; }

/* 弹窗通用 */
.kds-mask {
  position: fixed; left: 0; top: 0; right: 0; bottom: 0;
  background: rgba(11, 18, 32, 0.55); z-index: 90;
  display: flex; align-items: center; justify-content: center;
}
.kds-modal {
  background: #fff; border-radius: 16px; padding: 22px 24px;
  width: 460px; max-width: 92vw; max-height: 86vh; overflow: auto;
  box-shadow: 0 18px 50px rgba(11, 18, 32, 0.25);
}
.kds-modal-title { font-size: 17px; font-weight: 700; color: #111827; margin-bottom: 16px; }
.kds-modal-foot { display: flex; gap: 12px; margin-top: 20px; }
.kds-modal-foot .kds-btn { flex: 1; height: 46px; font-size: 15px; }
</style>
