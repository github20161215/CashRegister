/**
 * 规格 / SKU 核心算法（收银端、H5、点餐宝三端共用）
 *
 * 【为什么要有这个文件】
 * 以前同样的算法在 `CashRegister/wwwroot/diancan.js`、`uniapp-h5/.../dish.vue`、
 * `uniapp-waiter/.../goods-detail.vue` 里各写了一份，组合键、组合命中、单价累加、
 * 必选/上下限校验、购物车合并键都有细微差异（例如会员价：点餐宝要求菜品会员价和
 * SKU 会员价同时存在才生效，H5 只看 SKU 会员价；又比如点餐宝有「文本规格」老数据
 * 不参与 ID 上送）。结果是同一份选择在三端算出的组合、价格和购物车行数不相同。
 *
 * 本模块是与 UI 框架无关的纯函数：
 *   - 不依赖 Vue、uni-app、DOM、任何第三方库；
 *   - 同时可用于「浏览器 <script> 直挂全局」和「uni-app / webpack 打包」；
 *   - 所有金额计算只用于**展示**，服务端仍会独立重算价格与校验，绝不信任前端结果。
 *
 * 【唯一数据源】`shared/spec-sku-core.js`
 * 三端各自的副本由 `node tools/sync-spec-core.js` 生成，
 * `node tools/spec-core-tests.js` 会校验四份文件字节一致，禁止直接改副本。
 *
 * 【数据形状】（与后端 bossGoodsList / goods-list 下发保持一致）
 *   product = {
 *     id, name, price, memberPrice,
 *     skuMode | priceMode === 'sku',          // 是否按 SKU 组合定价
 *     specGroups:  [{ id, name, multi, required, minSel, maxSel, inSku, legacy?,
 *                     items: [{ id, name, priceDiff, isDefault? }] }],
 *     addonGroups: [{ id, name, multi, required, minSel, maxSel,
 *                     items: [{ id, name, price }] }],
 *     skus: [{ id, comboKey, specItemIds, name, price, memberPrice, useStock, stockQty }]
 *   }
 *   selection = { 'spec:<groupId>': itemId | [itemId, ...],
 *                 'addon:<groupId>': itemId | [itemId, ...] }
 *
 * 规格组和加料组来自不同数据表，组 ID 可以相同（例如「辣度」和「加料」都是 2）。
 * 新代码应使用 buildContext() 生成带类型前缀的选择映射；核心函数仍兼容旧调用方
 * 直接传裸 groupId 映射，但旧调用方自己合并两张表时无法避免同号覆盖。
 */
// 三种宿主：Node/require（统一测试用）、AMD、浏览器全局（收银端 <script> 直挂）
var SpecSkuCore = (function () {
    'use strict';

    /** 取有限数值，非法值回退默认值 */
    function num(v, def) {
        var n = Number(v);
        return isFinite(n) ? n : (def === undefined ? 0 : def);
    }

    /** 金额统一按分取整，避免浮点误差（0.1+0.2 那类问题） */
    function money(v) {
        return Math.round(num(v, 0) * 100) / 100;
    }

    /**
     * 选择值 → 有效 ID 数组（兼容「单个数字」和「数组」两种写法）。
     * 0 与空值表示「没选」，会被滤掉；负数故意保留 ——
     * 点餐宝给「老文本规格」合成的是负 ID（没有真实规格项 ID），它同样是有效选择。
     */
    function idsOf(v) {
        if (v === null || v === undefined || v === '') return [];
        var arr = Array.isArray(v) ? v : [v];
        var ids = [];
        for (var i = 0; i < arr.length; i++) {
            var n = Number(arr[i]);
            if (!isFinite(n) || n === 0) continue;
            ids.push(n);
        }
        return ids;
    }

    /**
     * 某个组「自己」的选项 ID 集合（负 ID 的老文本规格同样算合法选项）。
     *
     * 为什么必须按组建表：如果把所有组的 ID 混成一张表，那么把 B 组的选项塞进 A 组的
     * selection 也会通过校验；SKU 模式下还会拼出不属于本组的组合键，误命中别的组合。
     * 服务端仍会按自己的 itemToGroup 再校验一遍，但前端必须先拦住。
     */
    function itemIdSet(g) {
        var set = {};
        (g.items || []).forEach(function (it) { if (it.id) set[it.id] = true; });
        return set;
    }

    /** 选择映射键：规格/加料属于不同表，必须把组类型纳入键空间，避免同号覆盖。 */
    function selectionKey(type, id) {
        return (type === 'addon' ? 'addon:' : 'spec:') + (Number(id) || 0);
    }

    /** 优先读带类型前缀的新键；保留裸 groupId 回退，兼容未迁移的三端旧调用。 */
    function selectionValue(selection, g) {
        if (!selection) return null;
        var key = selectionKey(g.type, g.id);
        if (Object.prototype.hasOwnProperty.call(selection, key)) return selection[key];
        return Object.prototype.hasOwnProperty.call(selection, g.id) ? selection[g.id] : null;
    }

    /** 升序排序后的 ID 字符串（多端口径必须一致，否则同样的选择会算出不同的键） */
    function sortedKey(ids) {
        var copy = ids.slice().map(function (x) { return Number(x); });
        copy.sort(function (a, b) { return a - b; });
        return copy.join(',');
    }

    /** 菜品是否按 SKU 组合定价：兼容两种字段名 */
    function isSkuMode(product) {
        return !!(product && (product.skuMode || product.priceMode === 'sku'));
    }

    /**
     * 把菜品上的规格组 + 加料组归一化成一个数组，统一字段与「加价字段」。
     * 规格组加价读 priceDiff，加料组读 price —— 以前三端各自记这个区别，容易漏。
     * @return {Array} [{ id, name, type:'spec'|'addon', multi, required, minSel, maxSel,
     *                    inSku, legacy, items:[{ id, name, price }] }]
     */
    function normalizeGroups(product) {
        var out = [];
        if (!product) return out;
        var push = function (arr, type) {
            (arr || []).forEach(function (g) {
                if (!g) return;
                var items = [];
                (g.items || []).forEach(function (it) {
                    if (!it) return;
                    items.push({
                        id: Number(it.id) || 0,
                        name: String(it.name || ''),
                        price: money(type === 'spec' ? it.priceDiff : it.price),
                        inSku: !!g.inSku
                    });
                });
                out.push({
                    id: Number(g.id) || 0,
                    key: selectionKey(type, g.id),
                    name: String(g.name || ''),
                    type: type,
                    multi: !!g.multi,
                    required: !!g.required,
                    minSel: Number(g.minSel) || 0,
                    maxSel: Number(g.maxSel) || 0,
                    inSku: !!g.inSku,
                    // 老数据里的「文本规格」没有真实规格项 ID，只用于展示，不参与 ID 上送
                    legacy: !!g.legacy,
                    items: items
                });
            });
        };
        push(product.specGroups, 'spec');
        push(product.addonGroups, 'addon');
        return out;
    }

    /**
     * ① 组合键：把「参与 SKU 定价」的规格组里已选的规格项拼成 comboKey。
     * 只有 inSku 的组参与，顺序必须升序 —— 否则同一种选择会拼出不同的键，命中不了组合。
     * @param {object} product  菜品
     * @param {object} selection 选择映射 { [groupId]: itemId | [itemId] }
     * @return {string} 如 '12-35'；没有任何参与项时返回 ''
     */
    function buildSkuComboKey(product, selection) {
        var groups = normalizeGroups(product).filter(function (g) { return g.type === 'spec' && g.inSku; });
        var ids = [];
        groups.forEach(function (g) {
            // 只认属于本组的选项：跨组 ID 直接丢弃，不参与组合键，避免误命中别的组
            var set = itemIdSet(g);
            var arr = idsOf(selectionValue(selection, g)).filter(function (id) { return !!set[id]; });
            if (arr.length) ids.push(arr[0]);
        });
        return ids.slice().sort(function (a, b) { return a - b; }).join('-');
    }

    /**
     * ② 命中 SKU 组合：非 SKU 定价模式或还没选齐时返回 null。
     * 「没命中」不等于「可以原价卖」—— SKU 模式下 callers 必须提示组合未定价。
     */
    function findSelectedSku(product, selection) {
        if (!isSkuMode(product)) return null;
        var key = buildSkuComboKey(product, selection);
        if (!key) return null;
        var list = product.skus || [];
        for (var i = 0; i < list.length; i++) {
            if (String(list[i].comboKey) === key) return list[i];
        }
        return null;
    }

    /**
     * ③ 必选 / 单选 / 上下限 / 归属校验。
     * 前端这一层只是让用户早点看到提示，**服务端必须独立再校验一遍**。
     * @param {Array}  groups     normalizeGroups() 的结果
     * @param {object} selection  选择映射
     * @param {object} [opt]      { skuMode:boolean, sku:object|null, messages:object }
     * @return {{ok:boolean, message:string}} ok=false 时 message 可直接提示给用户
     */
    function validateSelections(groups, selection, opt) {
        opt = opt || {};
        var messages = opt.messages || {};
        var messageOf = function (key, params, fallback) {
            var formatter = messages[key];
            return typeof formatter === 'function' ? formatter(params || {}) : fallback;
        };
        for (var i = 0; i < (groups || []).length; i++) {
            var g = groups[i];
            var ids = idsOf(selectionValue(selection, g));
            // 归属：选到的项必须属于「这个组自己」（防止构造请求绕过计价）。
            // 负 ID（点餐宝老文本规格）同样在该组集合内，不会被误判成越权。
            var set = itemIdSet(g);
            for (var k = 0; k < ids.length; k++) {
                if (!set[ids[k]]) {
                    return {
                        ok: false,
                        message: messageOf('invalidOption', { name: g.name },
                            '「' + g.name + '」包含无效的选项，请重新选择')
                    };
                }
            }
            var n = ids.length;
            if (g.required && n === 0) {
                return {
                    ok: false,
                    message: messageOf('required', { name: g.name }, '请选择「' + g.name + '」')
                };
            }
            if (n === 0) continue;
            if (!g.multi && n > 1) {
                return {
                    ok: false,
                    message: messageOf('single', { name: g.name }, '「' + g.name + '」只能选一项')
                };
            }
            if (g.maxSel > 0 && n > g.maxSel) {
                return {
                    ok: false,
                    message: messageOf('max', { name: g.name, max: g.maxSel },
                        '「' + g.name + '」最多选 ' + g.maxSel + ' 项')
                };
            }
            if (g.minSel > 0 && n < g.minSel) {
                return {
                    ok: false,
                    message: messageOf('min', { name: g.name, min: g.minSel },
                        '「' + g.name + '」最少选 ' + g.minSel + ' 项')
                };
            }
        }

        if (opt.skuMode && opt.sku === null) {
            return {
                ok: false,
                message: messageOf('unavailable', {}, '该规格组合暂不可点，请换个规格')
            };
        }
        return { ok: true, message: '' };
    }

    /**
     * ④ 显示单价。任务要求：`calculateDisplayPrice(product, selection, member)`。
     * selection 既可以直接传选择映射，也可以传 buildContext() 的结果（带 groups）。
     *
     * 口径：
     *   - 命中 SKU 组合 → 基数是组合售价；参与定价的规格组加价已含在组合价里，不重复累加；
     *   - 未命中 → 基数是菜品价（含未参与定价的规格组加价）；
     *   - 加料无论哪种模式都单独加钱；
     *   - 会员价只看「当前实际生效的那一档」（SKU 会员价优先），没有则回落普通价。
     *
     * @return {{unitPrice:number, base:number, extra:number, memberUsed:boolean,
     *           skuId:number, skuName:string}}
     */
    function calculateDisplayPrice(product, selection, member) {
        // 允许两种写法：calc(p, ctx) / calc(ctx) / calc(p, selectionMap, member)
        // —— 收银端、H5、点餐宝各有自己的调用习惯，这里统一兜住，避免又写出分叉。
        if (product && product.product && product.groups) {
            if (selection === undefined || typeof selection === 'boolean') {
                member = selection;
            }
            selection = product;
            product = product.product;
        }
        var groups, map = selection;
        if (selection && selection.groups) {
            groups = selection.groups;
            map = selection.selection || {};
        }
        if (!groups) groups = normalizeGroups(product);
        map = map || {};

        var sku = findSelectedSku(product, map);
        var skuMode = isSkuMode(product);

        var base = 0, memberUsed = false;
        if (sku) {
            if (member && sku.memberPrice !== null && sku.memberPrice !== undefined) {
                base = num(sku.memberPrice, num(sku.price, 0));
                memberUsed = true;
            } else {
                base = num(sku.price, 0);
            }
        } else if (member && product && product.memberPrice !== null && product.memberPrice !== undefined) {
            base = num(product.memberPrice, num(product.price, 0));
            memberUsed = true;
        } else {
            base = num(product && product.price, 0);
        }

        var extra = 0;
        (groups || []).forEach(function (g) {
            // SKU 模式下，参与定价的规格组加价已计入组合售价
            if (skuMode && g.inSku && g.type === 'spec') return;
            idsOf(selectionValue(map, g)).forEach(function (id) {
                for (var i = 0; i < g.items.length; i++) {
                    if (g.items[i].id === id) extra += num(g.items[i].price, 0);
                }
            });
        });

        return {
            unitPrice: money(money(base) + money(extra)),
            base: money(base),
            extra: money(extra),
            memberUsed: memberUsed,
            skuId: sku ? Number(sku.id) || 0 : 0,
            skuName: sku ? String(sku.name || '') : ''
        };
    }

    /**
     * ⑤ 购物车键：决定「哪些选择算同一行」。
     * 同一菜品 + 同一 SKU + 同一组规格项 + 同一组加料 + 同一份做法 → 合并；
     * 任何一项不同 → 各占一行（否则顾客点的「加辣」会莫名其妙并到「不辣」那行）。
     * 套餐行按「选菜清单」分组。
     */
    function buildCartKey(item) {
        var it = item || {};
        if (it.comboId) return 'C' + it.comboId + '|' + (it.spec || '');
        return 'P' + (Number(it.productId) || 0)
            + '|' + (Number(it.skuId) || 0)
            + '|' + sortedKey(idsOf(it.specItemIds))
            + '|' + sortedKey(idsOf(it.addonItemIds))
            + '|' + (it.specExtra || '');
    }

    /**
     * ⑥ 收集本次选择的 ID 与名称，用于上送与票面文案。
     * 老数据（legacy 组）没有真实 ID，只出名字、不上送 ID。
     * @return {{specItemIds:number[], specNames:string[],
     *           addonItemIds:number[], addonNames:string[]}}
     */
    function collectSelectionIds(groups, selection) {
        var res = { specItemIds: [], specNames: [], addonItemIds: [], addonNames: [] };
        (groups || []).forEach(function (g) {
            var key = g.type === 'addon' ? 'addon' : 'spec';
            var ids = idsOf(selectionValue(selection, g));
            g.items.forEach(function (it) {
                if (ids.indexOf(it.id) < 0) return;
                res[key + 'Names'].push(it.name);
                if (!g.legacy && it.id > 0) res[key + 'ItemIds'].push(it.id);
            });
        });
        return res;
    }

    /** 一次性构造上下文，避免每个函数都重复 normalize */
    function buildContext(product, specSel, addonSel) {
        var groups = normalizeGroups(product);
        var selection = {};
        groups.forEach(function (g) {
            var src = g.type === 'addon' ? addonSel : specSel;
            if (src && Object.prototype.hasOwnProperty.call(src, g.id)) {
                selection[g.key] = src[g.id];
            }
        });
        return {
            product: product,
            groups: groups,
            selection: selection
        };
    }

    /**
     * 某规格项对应的所有 SKU 组合都售罄时置灰，避免顾客选完才发现没货。
     * @return {object} { [itemId]: true }
     */
    function skuSoldoutMap(product) {
        var out = {};
        if (!isSkuMode(product)) return out;
        var list = product.skus || [];
        normalizeGroups(product).forEach(function (g) {
            if (g.type !== 'spec' || !g.inSku) return;
            g.items.forEach(function (it) {
                var hit = 0, allOut = true;
                list.forEach(function (s) {
                    if (idsOf(s && s.specItemIds).indexOf(it.id) < 0) return;
                    hit++;
                    if (!(s.useStock && Number(s.stockQty) <= 0)) allOut = false;
                });
                if (hit && allOut) out[it.id] = true;
            });
        });
        return out;
    }

    /**
     * 库存口径：SKU 自管库存优先，否则看菜品级。
     * @return {{on:boolean, left:number}}
     */
    function stockLimitOf(product, selection) {
        var sku = findSelectedSku(product, selection);
        if (sku && sku.useStock) return { on: true, left: Number(sku.stockQty) };
        if (product && product.useStock) return { on: true, left: Number(product.stockQty) };
        return { on: false, left: Infinity };
    }

    return {
        // 任务要求的六个核心函数
        buildSkuComboKey: buildSkuComboKey,
        findSelectedSku: findSelectedSku,
        validateSelections: validateSelections,
        calculateDisplayPrice: calculateDisplayPrice,
        buildCartKey: buildCartKey,
        collectSelectionIds: collectSelectionIds,
        // 支撑函数
        normalizeGroups: normalizeGroups,
        buildContext: buildContext,
        skuSoldoutMap: skuSoldoutMap,
        stockLimitOf: stockLimitOf,
        // 工具
        idsOf: idsOf,
        money: money,
        isSkuMode: isSkuMode
    };
})();

// Node / AMD / 浏览器各自取用；收银端是 <script> 直挂，所以必须落到全局
if (typeof module === 'object' && module.exports) {
    module.exports = SpecSkuCore;
} else if (typeof define === 'function' && define.amd) {
    define(function () { return SpecSkuCore; });
} else if (typeof window !== 'undefined') {
    window.SpecSkuCore = SpecSkuCore;
} else if (typeof globalThis !== 'undefined') {
    globalThis.SpecSkuCore = SpecSkuCore;
}
// 注意：uni-app 侧的副本会由 tools/sync-spec-core.js 在末尾追加一行
// `export default SpecSkuCore`（打包器需要 ESM export），源文件本身不带 export，
// 否则 Node 的 require 会失败。

// ---- ESM wrapper（由 tools/sync-spec-core.js 生成，请勿手改）----
export default SpecSkuCore
