/**
 * 稳健的页面返回。
 *
 * 背景：uni-h5 的 uni.navigateBack() 内部就是 history.go(-delta)，
 * 永远 resolve、fail 回调永远不会触发。页面栈只有一层（直接打开
 * 链接 / 刷新后恢复）时，history.go(-1) 毫无反应 → 返回按钮"失效"。
 *
 * 规则：页面栈 > 1 才 navigateBack，否则 reLaunch 到兜底页
 *（兜底若是 tabBar 页也必须用 reLaunch，navigateTo/redirectTo 会被拒）。
 *
 * @param {string} fallbackUrl 兜底页面路径（全路径，如 '/pages/boss/settings/settings'）
 */
export function goBackOr(fallbackUrl) {
  const pages = getCurrentPages()
  if (pages && pages.length > 1) {
    uni.navigateBack()
  } else {
    uni.reLaunch({ url: fallbackUrl })
  }
}
