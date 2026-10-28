/**
 * 客户端动作幂等键核心判定（收银端 POS、顾客 H5、点餐宝 waiter、厨显 KDS 四端共用）
 *
 * 【为什么要有这个文件】
 * C40-03 把「幂等键何时清、何时留」统一成四端口径，但四端各写了一份内联判断，
 * 出现了两类分叉（codex C41-01/C41-02）：
 *   1) 收银端回执按全局 lastAction 推断属于下单还是催菜，两请求响应乱序时清错槽；
 *   2) KDS 的 HTTP 失败分支不透传 statusCode，5xx 带业务 body 时被误判成可清键。
 * 本模块把口径收敛成与 UI 框架无关的纯函数：
 *   - 不依赖 Vue、uni-app、DOM、任何第三方库；
 *   - 同时可用于「浏览器 <script> 直挂全局」和「uni-app / vite 打包」；
 *   - 四端副本由 `node tools/sync-idempotency-core.js` 生成，
 *     `node tools/idempotency-core-tests.js` 会校验四份文件字节一致，禁止直接改副本。
 *
 * 【统一口径（C40-03）】幂等键 = 用户动作的 ID，发起时生成、终结时更换：
 *   保留（原 ID 原样重试）：
 *     ① 网络异常 / 超时 / 非法响应（请求未到达或结果未确认）；
 *     ② HTTP 5xx（服务端临时故障）；
 *     ③ 409 E_ACTION_IN_FLIGHT（并发在途，退避重试）。
 *   清除（本次动作终结，下次动作换新 ID）：
 *     明确成功，或确定不可重试的失败（HTTP 4xx 且 ≠保留条件）。
 */

var IdempotencyCore = (function () {
    'use strict';

    /**
     * 判定收到（或合成）回执后是否应保留幂等键。
     *
     * @param {*} status         HTTP 状态码；无 HTTP 响应（网络异常）时传 0
     * @param {*} code           后端业务错误码（E_ACTION_IN_FLIGHT / E_ACTION_CONFLICT ...）
     * @param {*} networkError   是否网络异常合成回执（请求未到达 / 结果未确认 / 非 JSON）
     * @returns {boolean} true=保留原 ID 重试；false=本次动作终结，可换新 ID
     */
    function shouldKeepClientActionId(status, code, networkError) {
        if (networkError) return true;
        if (Number(status) >= 500) return true;          // 服务端临时故障 → 同 ID 原样重发
        return code === 'E_ACTION_IN_FLIGHT';            // 409 并发在途 → 退避重试
    }

    /**
     * 按动作类型分槽的幂等键管理（C40-06 槽隔离 + C41-01 乱序安全）。
     *
     * 清槽依据「回执自身携带的 actionKind」而不是「最近一次发起的动作」：
     * 下单与催菜两个请求同时在途、响应乱序到达时，各自只清自己的槽。
     *
     * @param {string[]} kinds 槽名列表，如 ['order','rush']
     */
    function createPendingActionSlots(kinds) {
        var slots = {};
        (kinds || []).forEach(function (k) { slots[k] = ''; });

        /** 取该槽当前的幂等键；为空则用 gen() 生成新的（同槽在途即复用同一 ID） */
        function take(kind, gen) {
            if (!(kind in slots)) return '';
            if (!slots[kind]) slots[kind] = (typeof gen === 'function') ? gen() : String(gen || '');
            return slots[kind];
        }

        /** 直接清槽（仅限明确终结的场景；常规路径请走 resolve） */
        function clear(kind) {
            if (kind in slots) slots[kind] = '';
        }

        /** 读取槽当前值（测试 / 调试用） */
        function peek(kind) { return (kind in slots) ? slots[kind] : ''; }

        /**
         * 回执处理：按回执携带的 actionKind 精确清槽。
         * @param {string} kind   回执自带的动作槽名（必须来自回执，不是发起方记忆）
         * @param {Object} result { success, httpStatus, code, networkError }
         * @returns {string} 处理后该槽的值
         */
        function resolve(kind, result) {
            if (!(kind in slots)) return '';
            var r = result || {};
            var keep = !r.success && shouldKeepClientActionId(r.httpStatus, r.code, r.networkError);
            if (!keep) slots[kind] = '';
            return slots[kind];
        }

        return { take: take, clear: clear, peek: peek, resolve: resolve };
    }

    /**
     * 混合催菜分区（WP-09 R-9.1/R-9.3）：
     * ticketId>0 → KDS 票分区；ticketId=0 且 lineId>0 → print-event 分区。
     * 同一 lineId 只出现一次，任何行不得同时进入两个分区。
     *
     * @param {Array<Object>} items 选中明细（支持 lineId 或 id，ticketId 可选）
     * @returns {{withTicket:Array<{lineId:number,ticketId:number}>, withoutTicket:Array<{lineId:number,ticketId:number}>}}
     */
    function partitionRushSelection(items) {
        var withTicket = [];
        var withoutTicket = [];
        var seen = {};
        (items || []).forEach(function (item) {
            var row = item || {};
            var lineId = Number(row.lineId != null ? row.lineId : row.id) || 0;
            if (lineId <= 0 || seen[lineId]) return;
            seen[lineId] = true;
            var ticketId = Number(row.ticketId) || 0;
            var out = { lineId: lineId, ticketId: ticketId > 0 ? ticketId : 0 };
            if (ticketId > 0) withTicket.push(out);
            else withoutTicket.push(out);
        });
        return { withTicket: withTicket, withoutTicket: withoutTicket };
    }

    return {
        shouldKeepClientActionId: shouldKeepClientActionId,
        createPendingActionSlots: createPendingActionSlots,
        partitionRushSelection: partitionRushSelection
    };
})();

// Node / AMD / 浏览器各自取用；收银端是 <script> 直挂，所以必须落到全局
if (typeof module === 'object' && module.exports) {
    module.exports = IdempotencyCore;
} else if (typeof define === 'function' && define.amd) {
    define(function () { return IdempotencyCore; });
} else if (typeof window !== 'undefined') {
    window.IdempotencyCore = IdempotencyCore;
} else if (typeof globalThis !== 'undefined') {
    globalThis.IdempotencyCore = IdempotencyCore;
}
// 注意：uni-app 侧的副本会由 tools/sync-idempotency-core.js 在末尾追加一行
// `export default IdempotencyCore`（打包器需要 ESM export），源文件本身不带 export，
// 否则 Node 的 require 会失败。

// ---- ESM wrapper（由 tools/sync-idempotency-core.js 生成，请勿手改）----
export default IdempotencyCore
