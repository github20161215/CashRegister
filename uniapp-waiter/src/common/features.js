/**
 * 点餐宝功能开关（预留）。
 *
 * WAITER_CHECKOUT_ENABLED = false：
 *   当前门店统一到收银台 / 吧台结账，服务员端隐藏「去结账」按钮。
 *   点餐、加菜、退菜、换台 / 并台、打印等能力不受影响。
 *
 * 「预留隐藏」口径：
 *   - 结账单、结算、会员结账、结账完成页面代码与 api/index.js 收款接口全部保留；
 *   - 恢复时把本开关改为 true 并重新构建即可，无需恢复任何代码。
 */
export const WAITER_CHECKOUT_ENABLED = false
