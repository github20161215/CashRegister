<script>
export default {
  onLaunch: function() {
    console.log('立收富 App Launch')
    // 初始化全局配置
    this.initApp()
  },
  onShow: function() {
    console.log('App Show')
  },
  onHide: function() {
    console.log('App Hide')
  },
  methods: {
    initApp() {
      // 后端基址由 request.js 运行时自动探测（同源优先，否则「当前主机名 + 8081」），
      // 这里只负责清掉老版本写死的 localhost 配置 —— 真实设备上那是设备自己，必然连不上。
      const config = uni.getStorageSync('app_config') || {}
      const legacy = String(config.api_base || '')
      if (/localhost|127\.0\.0\.1/i.test(legacy) || /:8080\/?$/.test(legacy)) {
        delete config.api_base
        uni.setStorageSync('app_config', config)
      }
    }
  }
}
</script>

<style>
/* 全局样式 */
page {
  background-color: #F4F6FA;
  font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'PingFang SC', 'Microsoft YaHei', sans-serif;
  color: #1F2937;
  font-size: 14px;
}

/* 通用容器 */
.container {
  padding: 16px;
}

/* 卡片 */
.card {
  background: #fff;
  border-radius: 12px;
  padding: 16px;
  margin-bottom: 12px;
}

/* 主按钮 */
.btn-primary {
  background: #2563EB;
  color: #fff;
  border-radius: 8px;
  padding: 12px 24px;
  font-size: 15px;
  font-weight: 500;
  text-align: center;
}

.btn-primary:active {
  background: #1D4ED8;
}

/* 文字颜色 */
.text-primary { color: #2563EB; }
.text-success { color: #0D9488; }
.text-warning { color: #EA580C; }
.text-danger { color: #DC2626; }
.text-muted { color: #8A94A6; }

/*  flex 工具 */
.flex { display: flex; }
.flex-center { display: flex; align-items: center; justify-content: center; }
.flex-between { display: flex; align-items: center; justify-content: space-between; }
.flex-1 { flex: 1; }
</style>
