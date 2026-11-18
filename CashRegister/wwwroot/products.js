/* 商品管理（真实菜品库 tbl_products）——分页每页 15 条 */
(function () {
    'use strict';

    var PAGE_SIZE = 15;
    var state = {
        page: 1,
        total: 0,
        pageSize: PAGE_SIZE,
        category: '全部',
        keyword: '',
        list: [],
        categories: [],      // [{name, count}]
        stats: { onSale: 0, offSale: 0, tempPrice: 0 },
        loading: false,
        // 弹窗上下文
        priceId: 0, priceRow: null,
        stockId: 0, stockRow: null,
        batchMode: 'percent',
        // 菜品表单（抽屉）
        dishId: 0,           // 0=新建
        dishImage: '',       // 当前表单图片 URL（''=无）
        dishImageDirty: false, // 表单期间是否动过图片
        dishUploading: false,
        dishUnit: '份',
        dishTaxType: '价内含税',
        dishTag: '',
        busy: false,
        // 规格组 / 加料组
        groupOptions: { specGroups: [], addonGroups: [] },
        dishSpecIds: [],
        dishAddonIds: [],
        groupCreateKind: 'spec',
        pendingGroup: null
    };

    function $(id) { return document.getElementById(id); }
    function money(n) { return (Number(n) || 0).toFixed(2); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function statusLabel(status) {
        var map = {
            '在售': 'statusOnSale',
            '临时价': 'statusTemp',
            '即将售罄': 'statusLow',
            '已沽清': 'statusSoldOut',
            '已停售': 'statusOff'
        };
        return map[status] ? T('cashier.products.' + map[status], null, status) : status;
    }
    function taxNameLabel(name) {
        var map = {
            '免税': 'taxFree',
            '小规模征收率': 'taxSmall',
            '餐饮服务费': 'taxCatering',
            '农产品销售': 'taxProduce',
            '货物销售': 'taxGoods'
        };
        return map[name] ? T('cashier.products.' + map[name], null, name) : name;
    }

    // ===================== 数据加载 =====================
    function load(page) {
        if (state.loading) return;
        state.loading = true;
        App.post({
            action: 'loadProductPage',
            data: { page: page || state.page, category: state.category, keyword: state.keyword }
        });
    }

    function onProductPageResult(d) {
        state.loading = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.products.loadFailed', null, '加载商品失败'), 'error');
            return;
        }
        var data = d.data || {};
        state.page = data.page || 1;
        state.total = data.total || 0;
        state.pageSize = data.pageSize || PAGE_SIZE;
        state.list = data.list || [];
        state.categories = data.categories || [];
        state.stats = data.stats || state.stats;
        renderStats();
        renderTabs();
        renderTable();
        renderPageBar();
    }

    function reload() { load(state.page); }

    // ===================== 顶栏 =====================
    function renderStats() {
        $('statOnSale').textContent = state.stats.onSale;
        $('statOffSale').textContent = state.stats.offSale;
        $('statTemp').textContent = state.stats.tempPrice;
    }

    // ===================== 分类 tabs =====================
    function renderTabs() {
        // 「全部」用全店总数（onSale+offSale 不受分类/搜索过滤影响），state.total 是当前过滤后的数量
        var tabs = [{ name: '全部', count: (state.stats.onSale || 0) + (state.stats.offSale || 0) }].concat(state.categories);
        // 「停售」tab 计数
        var html = tabs.map(function (c) {
            var on = c.name === state.category ? ' active' : '';
            return '<button class="cat-tab' + on + '" data-cat="' + esc(c.name) + '">' +
                esc(c.name === '全部' ? T('cashier.products.all', null, '全部') : c.name) + ' ' + c.count + '</button>';
        }).join('');
        html += '<button class="cat-tab' + (state.category === '停售' ? ' active' : '') +
            '" data-cat="停售">' + T('cashier.products.offSale', null, '停售') + ' ' + state.stats.offSale + '</button>';
        $('categoryTabs').innerHTML = html;
        Array.prototype.forEach.call($('categoryTabs').querySelectorAll('.cat-tab'), function (b) {
            b.onclick = function () {
                state.category = b.dataset.cat;
                load(1);
            };
        });
    }

    // ===================== 表格 =====================
    function statusBadge(st) {
        var map = {
            '在售': 'st-on',
            '临时价': 'st-temp',
            '即将售罄': 'st-low',
            '已沽清': 'st-out',
            '已停售': 'st-off'
        };
        return '<span class="status-badge ' + (map[st] || 'st-on') + '">' + esc(statusLabel(st)) + '</span>';
    }

    function renderTable() {
        var tbody = $('productTableBody');
        if (!state.list.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="empty-cell">' +
                T('cashier.products.noProducts', null, '暂无商品') + '</td></tr>';
            return;
        }
        tbody.innerHTML = state.list.map(function (p) {
            // 名称列：图片缩略（有图用图，无图用色点）+ 标签 + 副标题
            // 后端只回相对路径（uploads/products/...），用 App.imgUrl 补上后端基址
            var thumb = p.image
                ? '<img class="p-thumb" src="' + esc(App.imgUrl(p.image)) + '" alt="">'
                : '<span class="p-dot"></span>';
            var tag = '';
            if (p.tag === '招牌') tag = '<span class="tag-badge tag-sign">' +
                T('cashier.products.tagSignatureShort', null, '招牌') + '</span>';
            else if (p.tag === '新品') tag = '<span class="tag-badge tag-new">' +
                T('cashier.products.tagNewShort', null, '新品') + '</span>';
            else if (p.tag) tag = '<span class="tag-badge tag-new">' + esc(p.tag) + '</span>';

            var subBits = [];
            if (p.code) subBits.push(T('cashier.products.codeLabel', { code: p.code }, '编号 ' + p.code));
            if (p.spec) subBits.push(T('cashier.products.specLabel', { spec: p.spec }, '规格：' + p.spec));
            else if (p.status === '已沽清') subBits.push(T('cashier.products.soldOutToday', null, '今日已沽清'));
            else if (p.status === '已停售') subBits.push(T('cashier.products.suspended', null, '暂停销售'));
            var sub = subBits.join(' · ');

            // 售价列：临时价显示现价 + 划线原价；有会员价附小字
            var priceHtml;
            if (p.status === '临时价' && p.origPrice != null) {
                priceHtml = '<span class="price-temp">¥' + money(p.price) + '</span>' +
                    '<span class="price-orig">' +
                    T('cashier.products.tempOrigPrice', { amount: '¥' + money(p.origPrice) }, '原价¥' + money(p.origPrice)) +
                    '</span>';
            } else {
                priceHtml = '<span class="price-main">¥' + money(p.price) + '</span>';
            }
            if (p.memberPrice != null) {
                priceHtml += '<div class="price-member">' +
                    T('cashier.products.memberPriceDisplay', { amount: '¥' + money(p.memberPrice) }, '会员 ¥' + money(p.memberPrice)) +
                    '</div>';
            }

            // 库存列：启用库存的按预警值标红，否则 0 / ≤5 红色
            var stockLow = p.useStock ? (p.stockQty < (p.alertQty || 0)) : (p.stockQty <= 5);
            var stockHtml = (stockLow || p.stockQty <= 0)
                ? '<span class="stock-danger">' + p.stockQty + '</span>'
                : String(p.stockQty);

            // 操作列
            var ops = '<span class="action-link" onclick="openDishForm(' + p.id + ')">' +
                T('cashier.products.detail', null, '详情') + '</span>' +
                '<span class="action-link" onclick="openPriceModal(' + p.id + ')">' +
                T('cashier.products.changePrice', null, '改价') + '</span>';
            if (p.status === '已停售') {
                ops += '<span class="action-link" onclick="toggleProduct(' + p.id + ',false)">' +
                    T('cashier.products.restoreSale', null, '恢复在售') + '</span>';
            } else if (p.status === '已沽清') {
                ops += '<span class="action-link" onclick="openStockModal(' + p.id + ')">' +
                    T('cashier.products.restock', null, '补货') + '</span>';
            } else {
                ops += '<span class="action-link" onclick="openStockModal(' + p.id + ')">' +
                    T('cashier.products.editStock', null, '改库存') + '</span>';
            }
            if (p.status === '临时价') {
                ops += '<span class="action-link ok" onclick="confirmPrice(' + p.id + ')">' +
                    T('cashier.products.makePermanent', null, '转正式价') + '</span>';
            }

            return '<tr>' +
                '<td class="col-name"><div class="product-name" title="' +
                esc(T('cashier.products.clickToEdit', null, '点击编辑')) +
                '" onclick="openDishForm(' + p.id + ')">' +
                thumb + esc(p.name) + tag + '</div>' +
                (sub ? '<div class="product-spec">' + esc(sub) + '</div>' : '') + '</td>' +
                '<td>' + esc(p.category) + '</td>' +
                '<td>' + priceHtml + '</td>' +
                '<td>' + stockHtml + '</td>' +
                '<td>' + statusBadge(p.status) + '</td>' +
                '<td class="col-ops">' + ops + '</td>' +
                '</tr>';
        }).join('');
    }

    function findRow(id) {
        for (var i = 0; i < state.list.length; i++) {
            if (state.list[i].id === id) return state.list[i];
        }
        return null;
    }

    // ===================== 分页 =====================
    function pageCount() {
        return Math.max(1, Math.ceil(state.total / state.pageSize));
    }

    function renderPageBar() {
        var pages = pageCount();
        var html = '<span class="page-info">' +
            esc(T('cashier.products.pageInfo', {
                total: state.total,
                page: state.page,
                pages: pages
            }, '共 ' + state.total + ' 条 · 第 ' + state.page + '/' + pages + ' 页')) + '</span>' +
            '<div class="page-btns">';
        html += '<button class="pg-btn"' + (state.page <= 1 ? ' disabled' : '') + ' onclick="goPage(' + (state.page - 1) + ')">‹</button>';
        var nums = pageNumbers(state.page, pages);
        nums.forEach(function (n) {
            if (n === '...') {
                html += '<span class="pg-dots">…</span>';
            } else {
                html += '<button class="pg-btn' + (n === state.page ? ' on' : '') + '" onclick="goPage(' + n + ')">' + n + '</button>';
            }
        });
        html += '<button class="pg-btn"' + (state.page >= pages ? ' disabled' : '') + ' onclick="goPage(' + (state.page + 1) + ')">›</button>';
        html += '</div>';
        $('pageBar').innerHTML = html;
    }

    function pageNumbers(cur, total) {
        if (total <= 7) {
            var all = [];
            for (var i = 1; i <= total; i++) all.push(i);
            return all;
        }
        var set = [1, 2, cur - 1, cur, cur + 1, total - 1, total]
            .filter(function (n) { return n >= 1 && n <= total; })
            .sort(function (a, b) { return a - b; });
        var out = [], prev = 0;
        set.forEach(function (n) {
            if (n - prev > 1) out.push('...');
            if (out.indexOf(n) === -1) out.push(n);
            prev = n;
        });
        return out;
    }

    function goPage(n) {
        if (n < 1 || n > pageCount() || n === state.page) return;
        load(n);
    }

    // ===================== 新建 / 修改菜品（抽屉表单，图34） =====================
    // 税率方案：value=税率，name=方案名
    var TAX_PRESETS = [
        { r: 0, n: '免税' },
        { r: 1, n: '小规模征收率' },
        { r: 3, n: '小规模征收率' },
        { r: 6, n: '餐饮服务费' },
        { r: 9, n: '农产品销售' },
        { r: 13, n: '货物销售' }
    ];

    function renderTaxOptions() {
        $('dishTax').innerHTML = TAX_PRESETS.map(function (t) {
            return '<option value="' + t.r + '">' + t.r + '% · ' + esc(taxNameLabel(t.n)) + '</option>';
        }).join('');
    }

    /** seg 单选控件：data-v 值选中高亮，返回当前值 */
    function segValue(id) {
        var on = $(id).querySelector('button.on');
        return on ? on.dataset.v : '';
    }
    function segSet(id, v) {
        $(id).querySelectorAll('button').forEach(function (b) {
            b.classList.toggle('on', b.dataset.v === v);
        });
    }

    function openDishForm(id) {
        state.dishId = id || 0;
        var p = id ? findRow(id) : null;
        $('dishTitle').textContent = id
            ? T('cashier.products.editDishTitle', null, '修改菜品')
            : T('cashier.products.newDishTitle', null, '新建菜品');
        renderTaxOptions();

        // 分类下拉
        var names = state.categories.map(function (c) { return c.name; });
        if (p && p.category && names.indexOf(p.category) === -1) names.unshift(p.category);
        $('dishCategory').innerHTML = names.map(function (n) {
            return '<option value="' + esc(n) + '"' + (p && p.category === n ? ' selected' : '') + '>' + esc(n) + '</option>';
        }).join('');

        $('dishCode').value = p ? (p.code || '') : '';
        $('dishName').value = p ? p.name : '';
        $('dishPrice').value = p ? p.price : '';
        $('dishMemberPrice').value = p && p.memberPrice != null ? p.memberPrice : '';
        $('dishTax').value = p ? String(p.taxRate != null ? p.taxRate : 6) : '6';
        $('dishSpec').value = p ? (p.spec || '') : '';
        $('dishStock').value = p ? p.stockQty : '';
        $('dishAlertQty').value = p ? (p.alertQty != null ? p.alertQty : 10) : 10;
        $('dishUseStock').checked = p ? !!p.useStock : false;
        segSet('dishUnit', p ? (p.unit || '份') : '份');
        segSet('dishTaxType', p ? (p.taxType || '价内含税') : '价内含税');
        segSet('dishTag', p ? (p.tag || '') : '');
        $('dishMemberDiscount').checked = p ? !!p.memberDiscount : true;
        $('dishPromoDiscount').checked = p ? !!p.promoDiscount : true;
        state.dishSpecIds = p && p.specGroupIds ? p.specGroupIds.map(Number) : [];
        state.dishAddonIds = p && p.addonGroupIds ? p.addonGroupIds.map(Number) : [];
        renderGroupPickers();

        state.dishImage = p ? (p.image || '') : '';
        state.dishImageDirty = false;
        renderDishImage();
        $('dishTip').textContent = id
            ? T('cashier.products.editTip', null, '改价请在列表点「改价」，保留原价便于恢复。')
            : '';
        $('dishOverlay').hidden = false;
        setTimeout(function () { $('dishName').focus(); }, 50);
    }

    function closeDishForm() {
        if (state.dishUploading) {
            App.toast(T('cashier.products.uploadBusy', null, '图片正在上传，请稍候'), 'warn');
            return;
        }
        $('dishOverlay').hidden = true;
    }

    function renderDishImage() {
        var img = $('dishImgPreview'), ph = $('dishImgPh');
        if (state.dishImage) {
            // state.dishImage 存的是后端相对路径，展示时补基址
            img.src = App.imgUrl(state.dishImage);
            img.hidden = false;
            ph.hidden = true;
        } else {
            img.hidden = true;
            img.removeAttribute('src');
            ph.hidden = false;
        }
    }

    function pickDishImage() { $('dishFile').click(); }

    function removeDishImage() {
        if (!state.dishImage && !(state.dishId && findRow(state.dishId) && findRow(state.dishId).image)) {
            App.toast(T('cashier.products.imageMissing', null, '该菜品还没有图片'), 'warn');
            return;
        }
        state.dishImage = '';
        state.dishImageDirty = true;
        renderDishImage();
    }

    function onDishFileChosen(file) {
        if (!file) return;
        if (!/^image\/(jpeg|png)$/.test(file.type)) {
            App.toast(T('cashier.products.imageType', null, '仅支持 JPG / PNG 图片'), 'warn');
            return;
        }
        if (file.size > 2 * 1024 * 1024) {
            App.toast(T('cashier.products.imageSize', null, '图片不能超过 2MB，请压缩后再传'), 'warn');
            return;
        }
        var reader = new FileReader();
        reader.onload = function () {
            var dataUrl = String(reader.result || '');
            var idx = dataUrl.indexOf('base64,');
            if (idx < 0) {
                App.toast(T('cashier.products.imageReadFailed', null, '图片读取失败'), 'error');
                return;
            }
            var b64 = dataUrl.substring(idx + 7);
            var ext = file.type === 'image/png' ? 'png' : 'jpg';
            state.dishUploading = true;
            App.post({ action: 'uploadProductImage', data: { base64: b64, ext: ext } });
        };
        reader.readAsDataURL(file);
    }

    function onProductImageResult(d) {
        state.dishUploading = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.products.imageUploadFailed', null, '图片上传失败'), 'error');
            return;
        }
        state.dishImage = d.url || '';
        state.dishImageDirty = true;
        renderDishImage();
        App.toast(T('cashier.products.imageUploaded', null, '图片已上传'), 'success');
    }

    function saveDish() {
        if (state.busy || state.dishUploading) return;
        var name = $('dishName').value.trim();
        var category = $('dishCategory').value;
        var price = parseFloat($('dishPrice').value);
        var stock = parseFloat($('dishStock').value || '0');
        var memberRaw = $('dishMemberPrice').value.trim();
        var memberPrice = memberRaw === '' ? null : parseFloat(memberRaw);
        var taxRate = parseFloat($('dishTax').value);
        var taxName = '餐饮服务费';
        TAX_PRESETS.forEach(function (t) { if (t.r === taxRate) taxName = t.n; });

        if (!name) {
            App.toast(T('cashier.products.dishNameRequired', null, '请填写菜品名称'), 'warn');
            return;
        }
        if (!category) {
            App.toast(T('cashier.products.categoryRequiredToast', null, '请选择所属分类'), 'warn');
            return;
        }
        if (isNaN(price) || price <= 0) {
            App.toast(T('cashier.products.priceRequired', null, '请填写正确的售价'), 'warn');
            return;
        }
        if (isNaN(stock) || stock < 0) {
            App.toast(T('cashier.products.stockRequired', null, '请填写正确的库存'), 'warn');
            return;
        }
        if (memberPrice != null && (isNaN(memberPrice) || memberPrice < 0)) {
            App.toast(T('cashier.products.memberPriceNegative', null, '会员价不能为负数'), 'warn');
            return;
        }
        if (memberPrice != null && memberPrice > price) {
            App.toast(T('cashier.products.memberPriceTooHigh', null, '会员价不能高于售价'), 'warn');
            return;
        }

        state.busy = true;
        $('dishSaveBtn').disabled = true;
        var data = {
            id: state.dishId,
            name: name,
            category: category,
            price: Math.round(price * 100) / 100,
            stock: Math.round(stock * 100) / 100,
            spec: $('dishSpec').value.trim(),
            unit: segValue('dishUnit') || '份',
            taxRate: taxRate,
            taxName: taxName,
            taxType: segValue('dishTaxType') || '价内含税',
            tag: segValue('dishTag'),
            memberPrice: memberPrice,
            memberDiscount: $('dishMemberDiscount').checked,
            promoDiscount: $('dishPromoDiscount').checked,
            useStock: $('dishUseStock').checked,
            alertQty: Math.max(0, parseFloat($('dishAlertQty').value || '10') || 0),
            specGroupIds: pickedGroupIds('dishSpecGroups'),
            addonGroupIds: pickedGroupIds('dishAddonGroups'),
            operatorNo: App.operatorNo()
        };
        // 图片：表单期间动过才上报（''=清除，URL=设置；不动=后端保持原值）
        if (state.dishImageDirty) data.image = state.dishImage;
        App.post({ action: 'productSave', data: data });
    }

    function onProductSaveResult(d) {
        state.busy = false;
        $('dishSaveBtn').disabled = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.products.saveFailed', null, '保存失败'), 'error', 3000);
            return;
        }
        App.toast(d.message || T('cashier.products.saved', null, '已保存'), 'success');
        $('dishOverlay').hidden = true;
        reload();
    }

    // ===================== 改价 =====================
    function openPriceModal(id) {
        var p = findRow(id);
        if (!p) return;
        state.priceId = id;
        state.priceRow = p;
        $('priceCurInfo').innerHTML = esc(p.name) + '　' +
            T('cashier.products.currentPrice', null, '当前售价') + ' <b>¥' + money(p.price) + '</b>' +
            (p.origPrice != null && p.status === '临时价'
                ? '　<span class="muted">' + T('cashier.products.originalPrice', null, '原价') +
                    ' ¥' + money(p.origPrice) + '</span>'
                : '');
        $('priceInput').value = p.price;
        var isTemp = (p.origPrice != null && p.status === '临时价');
        $('priceRestoreBtn').hidden = !isTemp;
        $('priceConfirmBtn').hidden = !isTemp;
        $('priceOverlay').hidden = false;
        setTimeout(function () { $('priceInput').select(); }, 50);
    }

    function submitPrice() {
        if (state.busy) return;
        var price = parseFloat($('priceInput').value);
        if (isNaN(price) || price <= 0) {
            App.toast(T('cashier.products.priceInvalid', null, '请输入正确的售价'), 'warn');
            return;
        }
        state.busy = true;
        App.post({
            action: 'productPrice',
            data: { id: state.priceId, price: Math.round(price * 100) / 100, restore: false }
        });
    }

    function restorePrice() {
        if (state.busy) return;
        state.busy = true;
        App.post({ action: 'productPrice', data: { id: state.priceId, restore: true } });
    }

    /**
     * 转正式价：把当前「临时价」采纳为长期标准售价（原价不再保留）
     * 列表行直接调用（传 id）或在改价弹窗内调用（取 state.priceId）
     */
    function confirmPrice(id) {
        var pid = id || state.priceId;
        var p = findRow(pid);
        if (!p) return;
        if (p.origPrice == null || p.status !== '临时价') {
            App.toast(T('cashier.products.notTempPrice', null, '该商品不是临时价'), 'warn');
            return;
        }
        var msg = T('cashier.products.confirmPermanent', {
            name: p.name,
            price: '¥' + money(p.price),
            original: '¥' + money(p.origPrice)
        }, '把「' + p.name + '」的当前售价 ¥' + money(p.price) +
            ' 转为正式价？\n原价 ¥' + money(p.origPrice) + ' 将不再保留，不能再「恢复原价」。');
        if (!App.confirm(msg)) return;
        if (state.busy) return;
        state.busy = true;
        App.post({ action: 'productPrice', data: { id: pid, confirm: true } });
    }

    // ===================== 改库存 =====================
    function openStockModal(id) {
        var p = findRow(id);
        if (!p) return;
        state.stockId = id;
        state.stockRow = p;
        $('stockCurInfo').innerHTML = esc(p.name) + '　' +
            T('cashier.products.currentStock', null, '当前库存') + ' <b>' + p.stockQty + '</b>';
        $('stockInput').value = p.stockQty;
        $('stockOverlay').hidden = false;
        setTimeout(function () { $('stockInput').select(); }, 50);
    }

    function stockQuick(delta) {
        var cur = parseFloat($('stockInput').value || '0') || 0;
        var v = delta === 0 ? 0 : Math.max(0, cur + delta);
        $('stockInput').value = Math.round(v * 100) / 100;
    }

    function submitStock() {
        if (state.busy) return;
        var stock = parseFloat($('stockInput').value);
        if (isNaN(stock) || stock < 0) {
            App.toast(T('cashier.products.stockInvalid', null, '请输入正确的库存'), 'warn');
            return;
        }
        state.busy = true;
        App.post({ action: 'productStock', data: { id: state.stockId, stock: Math.round(stock * 100) / 100 } });
    }

    // ===================== 停售 / 恢复 =====================
    function toggleProduct(id, soldout) {
        var p = findRow(id);
        if (!p) return;
        var msg = soldout
            ? T('cashier.products.confirmSuspend', { name: p.name },
                '确定停售「' + p.name + '」吗？点餐端将立即不可点。')
            : T('cashier.products.confirmRestore', { name: p.name },
                '确定恢复「' + p.name + '」在售吗？');
        if (!App.confirm(msg)) return;
        if (state.busy) return;
        state.busy = true;
        App.post({ action: 'productToggle', data: { id: id, soldout: !!soldout } });
    }

    // ===================== 批量改价 =====================
    function openBatchModal() {
        $('batchCategory').innerHTML = '<option value="全部">' +
            T('cashier.products.allCategories', null, '全部分类（在售）') + '</option>' +
            state.categories.map(function (c) {
                return '<option value="' + esc(c.name) + '">' +
                    esc(T('cashier.products.categoryOnSale', { category: c.name }, c.name + '（在售）')) + '</option>';
            }).join('');
        $('batchValue').value = '';
        $('batchPermanent').checked = false;
        $('batchOverlay').hidden = false;
    }

    function submitBatch() {
        if (state.busy) return;
        var value = parseFloat($('batchValue').value);
        if (isNaN(value) || value === 0) {
            App.toast(T('cashier.products.batchValueRequired', null, '请输入调整幅度（可为负数）'), 'warn');
            return;
        }
        var cat = $('batchCategory').value;
        var unit = state.batchMode === 'percent'
            ? '%'
            : T('cashier.products.currencySuffix', null, ' 元');
        var perm = $('batchPermanent').checked
            ? T('cashier.products.permanentMode', null, '（直接作为正式价）')
            : T('cashier.products.temporaryMode', null, '（记为临时价，可恢复原价）');
        var action = value > 0
            ? T('cashier.products.increase', null, '上调')
            : T('cashier.products.decrease', null, '下调');
        var catLabel = cat === '全部' ? T('cashier.products.all', null, '全部') : cat;
        if (!App.confirm(T('cashier.products.batchConfirm', {
            category: catLabel,
            action: action,
            value: Math.abs(value),
            unit: unit,
            mode: perm
        }, '确定把「' + catLabel + '」的在售商品统一' + (value > 0 ? '上调 ' : '下调 ') +
            Math.abs(value) + unit + perm + '吗？'))) return;
        state.busy = true;
        App.post({
            action: 'productBatchPrice',
            data: { category: cat, mode: state.batchMode, value: value, permanent: $('batchPermanent').checked }
        });
    }

    // ===================== 分类管理 =====================
    function openCategoryModal() {
        renderCatList();
        $('catNewName').value = '';
        $('catOverlay').hidden = false;
    }

    function renderCatList() {
        if (!state.categories.length) {
            $('catList').innerHTML = '<div class="cat-empty">' +
                T('cashier.products.categoryEmpty', null, '暂无分类') + '</div>';
            return;
        }
        $('catList').innerHTML = state.categories.map(function (c) {
            return '<div class="cat-row"><span class="cat-name">' + esc(c.name) + '</span>' +
                '<span class="cat-count">' + esc(T('cashier.products.categoryCount', { count: c.count },
                    c.count + ' 个商品')) + '</span>' +
                '<span class="action-link" onclick="renameCategory(\'' + esc(c.name) + '\')">' +
                    T('cashier.products.rename', null, '重命名') + '</span>' +
                '<span class="action-link danger" onclick="deleteCategory(\'' + esc(c.name) + '\')">' +
                    T('cashier.products.delete', null, '删除') + '</span></div>';
        }).join('');
    }

    function addCategory() {
        if (state.busy) return;
        var name = $('catNewName').value.trim();
        if (!name) {
            App.toast(T('cashier.products.categoryNameRequired', null, '请填写分类名称'), 'warn');
            return;
        }
        state.busy = true;
        App.post({ action: 'categoryAdd', data: { name: name } });
    }

    function renameCategory(from) {
        var to = window.prompt(T('cashier.products.renamePrompt', { from: from },
            '将「' + from + '」重命名为：'), from);
        if (to === null) return;
        to = to.trim();
        if (!to || to === from) return;
        if (state.busy) return;
        state.busy = true;
        App.post({ action: 'categoryRename', data: { from: from, to: to } });
    }

    function deleteCategory(name) {
        if (!App.confirm(T('cashier.products.deleteCategoryConfirm', { name: name },
            '确定删除分类「' + name + '」吗？（仅当分类下没有商品时可删）'))) return;
        if (state.busy) return;
        state.busy = true;
        App.post({ action: 'categoryDelete', data: { name: name } });
    }

    // ===================== 操作结果统一处理 =====================
    function onActionResult(d, op) {
        state.busy = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.products.operationFailed', null, '操作失败'), 'error', 3000);
            return;
        }
        App.toast(d.message || T('cashier.products.operationSuccess', null, '操作成功'), 'success');
        if (op === 'price') $('priceOverlay').hidden = true;
        if (op === 'stock') $('stockOverlay').hidden = true;
        if (op === 'batch') $('batchOverlay').hidden = true;
        if (op === 'categoryAdd') $('catNewName').value = '';
        if (op === 'categoryAdd' || op === 'categoryRename' || op === 'categoryDelete') {
            // 分类变了，当前分类 tab 可能已不存在
            var names = ['全部', '停售'];
            state.categories.forEach(function (c) { names.push(c.name); });
            if (names.indexOf(state.category) === -1) state.category = '全部';
        }
        reload();
    }

    // ===================== 规格组 / 加料组 =====================
    function onGroupOptions(d) {
        if (!d || !d.success) return;
        state.groupOptions = d.data || { specGroups: [], addonGroups: [] };
        if (state.pendingGroup) {
            var pid = Number(state.pendingGroup.id) || 0;
            var list = state.pendingGroup.kind === 'spec' ? state.dishSpecIds : state.dishAddonIds;
            if (pid && list.indexOf(pid) === -1) list.push(pid);
            state.pendingGroup = null;
        }
        renderGroupPickers();
    }

    function renderGroupPickers() {
        renderGroupColumn('dishSpecGroups', state.groupOptions.specGroups || [], state.dishSpecIds, 'spec');
        renderGroupColumn('dishAddonGroups', state.groupOptions.addonGroups || [], state.dishAddonIds, 'addon');
    }

    function renderGroupColumn(elId, groups, checkedIds, kind) {
        var box = $(elId);
        if (!box) return;
        if (!groups.length) {
            box.innerHTML = '<span class="group-empty">暂无' + (kind === 'spec' ? '规格组' : '加料组') + '</span>';
            return;
        }
        box.innerHTML = groups.map(function (g) {
            var on = checkedIds.map(Number).indexOf(Number(g.id)) >= 0 ? ' checked' : '';
            return '<label class="group-pick"><input type="checkbox" data-kind="' + kind +
                '" value="' + Number(g.id) + '"' + on + '> ' + esc(g.name) + '</label>';
        }).join('');
    }

    function pickedGroupIds(elId) {
        var out = [];
        var box = $(elId);
        if (!box) return out;
        box.querySelectorAll('input[type="checkbox"]').forEach(function (c) {
            if (c.checked) out.push(Number(c.value));
        });
        return out;
    }

    window.openGroupCreate = function (kind) {
        state.groupCreateKind = kind === 'addon' ? 'addon' : 'spec';
        $('groupModalTitle').textContent = state.groupCreateKind === 'spec' ? '新增规格组' : '新增加料组';
        $('groupName').value = '';
        $('groupItems').value = '';
        $('groupSaveBtn').disabled = false;
        $('groupOverlay').hidden = false;
        setTimeout(function () { $('groupName').focus(); }, 50);
    };

    window.closeGroupCreate = function () {
        $('groupOverlay').hidden = true;
    };

    window.saveGroupCreate = function () {
        var name = $('groupName').value.trim();
        if (!name) { App.toast('请填写组名称', 'warn'); return; }
        var lines = ($('groupItems').value || '').split(/\r?\n/).map(function (s) { return s.trim(); })
            .filter(function (s) { return s !== ''; });
        var items = lines.map(function (line) {
            // 支持「大份 +5」或「大份+5」；没有 +价格时按 0 加价
            var m = line.match(/^(.*?)\s*\+\s*(\d+(?:\.\d+)?)\s*$/);
            return m ? { name: m[1].trim(), price: parseFloat(m[2]) } : { name: line, price: 0 };
        }).filter(function (x) { return x.name !== ''; });
        if (!items.length) { App.toast('请至少填写一个选项', 'warn'); return; }
        $('groupSaveBtn').disabled = true;
        App.post({
            action: 'saveProductGroup',
            data: {
                kind: state.groupCreateKind,
                name: name,
                items: items,
                operatorNo: App.operatorNo()
            }
        });
    };

    function onGroupSaveResult(d) {
        $('groupSaveBtn').disabled = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || '保存失败', 'error', 3000);
            return;
        }
        var dd = d.data || {};
        state.pendingGroup = { kind: dd.kind || state.groupCreateKind, id: Number(dd.id) || 0 };
        closeGroupCreate();
        App.toast(d.message || '已新增', 'success');
        // 重新拉选项；回来后自动勾选新建的组
        App.post({ action: 'loadProductGroups' });
    }

    // ===================== 其它 =====================
    function openCombo() { App.navTo('combo'); }
    function syncCloud() {
        App.toast(T('cashier.products.synced', null, '已同步云端最新数据'), 'success');
        load(1);
    }
    function goBack() { App.back(); }
    function closeModal(id) { $(id).hidden = true; }

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event.data || {};
        if (msg.action === 'productPageResult') {
            onProductPageResult(msg.data || {});
        } else if (msg.action === 'productSaveResult') {
            onProductSaveResult(msg.data || {});
        } else if (msg.action === 'productGroupOptionsResult') {
            onGroupOptions(msg.data || {});
        } else if (msg.action === 'productGroupSaveResult') {
            onGroupSaveResult(msg.data || {});
        } else if (msg.action === 'productImageResult') {
            onProductImageResult(msg.data || {});
        } else if (msg.action === 'productActionResult') {
            onActionResult(msg.data || {}, msg.op || '');
        }
    });

    // ===================== 事件绑定 & 启动 =====================
    var searchTimer = null;
    $('searchInput').addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            state.keyword = $('searchInput').value.trim();
            load(1);
        }, 300);
    });
    $('batchMode').querySelectorAll('button').forEach(function (b) {
        b.onclick = function () {
            state.batchMode = b.dataset.m;
            $('batchMode').querySelectorAll('button').forEach(function (x) { x.classList.remove('on'); });
            b.classList.add('on');
        };
    });
    // 菜品表单 seg 单选（单位/计税方式/标签）
    ['dishUnit', 'dishTaxType', 'dishTag'].forEach(function (id) {
        $(id).querySelectorAll('button').forEach(function (b) {
            b.onclick = function () { segSet(id, b.dataset.v); };
        });
    });
    // 图片选择
    $('dishFile').addEventListener('change', function () {
        onDishFileChosen(this.files && this.files[0]);
        this.value = '';   // 允许重复选择同一文件
    });
    // 点遮罩关弹窗
    document.querySelectorAll('.modal-overlay, .drawer-overlay').forEach(function (ov) {
        ov.addEventListener('click', function (e) {
            if (e.target !== ov) return;
            if (ov.id === 'dishOverlay') closeDishForm();
            else ov.hidden = true;
        });
    });
    // Esc 关弹窗
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.modal-overlay').forEach(function (ov) { ov.hidden = true; });
            if (!$('dishOverlay').hidden) closeDishForm();
        }
    });

    window.openDishForm = openDishForm;
    window.closeDishForm = closeDishForm;
    window.saveDish = saveDish;
    window.pickDishImage = pickDishImage;
    window.removeDishImage = removeDishImage;
    window.openPriceModal = openPriceModal;
    window.openStockModal = openStockModal;
    window.openBatchModal = openBatchModal;
    window.openCategoryModal = openCategoryModal;
    window.submitPrice = submitPrice;
    window.restorePrice = restorePrice;
    window.confirmPrice = confirmPrice;
    window.submitStock = submitStock;
    window.stockQuick = stockQuick;
    window.submitBatch = submitBatch;
    window.addCategory = addCategory;
    window.renameCategory = renameCategory;
    window.deleteCategory = deleteCategory;
    window.toggleProduct = toggleProduct;
    window.goPage = goPage;
    window.closeModal = closeModal;
    window.openCombo = openCombo;
    window.syncCloud = syncCloud;
    window.goBack = goBack;

    // 规格/加料组选项：页面打开即拉取，菜品抽屉打开时直接渲染
    App.post({ action: 'loadProductGroups' });
    load(1);
})();
