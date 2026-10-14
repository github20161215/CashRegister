<script>
import nr from '@/utils/netResolver.js'

// 旧版本把收银机 IP 硬编码进了首启配置（api_base 永远有值 → 运行时探测/自愈全被短路）。
// 迁移：种子地址降级为「候选」（断连时自愈会探测它），配置本身交还给运行时探测。
const LEGACY_SEED = 'http://192.168.1.10:8081'

export default {
  onLaunch() {
    let config = uni.getStorageSync('app_config')
    if (!config) {
      config = { machineCode: '', deviceName: '点餐宝' }
      uni.setStorageSync('app_config', config)
    }
    if (config && config.api_base === LEGACY_SEED) {
      try { nr.addCandidate(config.api_base) } catch (e) { /* 记账失败不阻塞启动 */ }
      delete config.api_base
      uni.setStorageSync('app_config', config)
    }
  }
}
</script>

<style>
/* ===== 全局样式（安卓平板横屏 1024×768 设计基准） ===== */
page {
  font-family: -apple-system, BlinkMacSystemFont, "PingFang SC", "Microsoft YaHei", sans-serif;
  background: #F4F6FA;
  color: #1F2937;
  font-size: 14px;
}

/* 通用卡片 */
.card {
  background: #fff;
  border-radius: 14px;
  padding: 16px;
}

/* 主按钮 / 次按钮 */
.btn-primary {
  background: linear-gradient(135deg, #2563EB, #1D4ED8);
  color: #fff;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
  font-weight: 600;
}
.btn-ghost {
  background: #EEF2F8;
  color: #475569;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
}

/* 状态徽标 */
.tag {
  display: inline-block;
  font-size: 11px;
  padding: 2px 8px;
  border-radius: 4px;
  line-height: 1.6;
}
.tag-blue   { background: #DBEAFE; color: #2563EB; }
.tag-green  { background: #CCFBF1; color: #0D9488; }
.tag-orange { background: #FED7AA; color: #EA580C; }
.tag-purple { background: #E9D5FF; color: #7C3AED; }
.tag-red    { background: #FEE2E2; color: #DC2626; }
.tag-gray   { background: #EEF2F8; color: #64748B; }

/* 输入框 */
.input {
  border: 1.5px solid #E1E6EF;
  border-radius: 10px;
  padding: 10px 14px;
  font-size: 15px;
  box-sizing: border-box;
}

/* 布局助手 */
.row { display: flex; align-items: center; }
.flex1 { flex: 1; }
.ellipsis { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }

/* 全屏切换按钮的固定落点：页面右上角。
   13 个页面的顶部栏右侧统一让出 100px，避免压住「转台 / 已点单 / 已同步」等内容。 */
/* #ifdef H5 */
.topbar,
.sa-nav {
  padding-right: 100px !important;
}
/* #endif */

/* ===== H5 横屏自适应 =====
   设计基准是安卓平板横屏（1024×768）。App 端由 manifest 的 screenOrientation
   原生锁横屏，无需处理；但 H5 在竖屏窗口下（如平板竖放、PC 窄窗口）会按竖屏
   渲染，三栏布局被挤成一团。
   处理办法：竖屏时把根容器旋转 90° 并交换宽高铺满视口，用户把设备横过来即为
   完整横向布局。等价的更优路径是点右上角「全屏」按钮后由 Screen Orientation
   API 真锁横屏，此时 orientation 变为 landscape，本段自然不生效。 */
/* #ifdef H5 */
@media screen and (orientation: portrait) {
  html,
  body {
    overflow: hidden;
  }
  /* 旋转后 #app 占满视口（宽=视口高、高=视口宽），再顺时针转 90° 并右移一屏 */
  #app {
    position: fixed;
    top: 0;
    left: 0;
    width: 100vh;
    height: 100vw;
    transform-origin: 0 0;
    transform: translateX(100vw) rotate(90deg);
    overflow: hidden;
  }
  /* 页面根容器原本写死 100vw×100vh，旋转后这两个值会指向未旋转的视口，
     必须以同样的方式交换，才能严丝合缝填满 #app（选择器优先级高于 scoped） */
  #app .page,
  #app .login-page,
  #app .sa-page {
    width: 100vh !important;
    height: 100vw !important;
  }
}
/* #endif */
</style>
