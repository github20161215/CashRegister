<?php

namespace app\controllers;

use app\models\TblGoodsSpecGroup;
use app\models\TblGoodsAddon;

/**
 * 规格与加料管理控制器（旧接口，已停用写入）
 *
 * 【Deprecated 2026-10-25】
 * 本控制器是改造成「按 ID 关联 + SKU 组合」之前的旧实现：
 *   - 租户维度用 store_id，不是 shop_code，与新接口的隔离口径不同；
 *   - 没有菜品-规格组 / 菜品-加料组的 ID 关系，也没有 SKU 组合、库存、条码、上下限；
 *   - 保存规格项时会物理删除不在请求中的旧项，会打断 SKU 组合与历史订单的引用。
 *
 * 新接口（统一走 shop_code + ID 关系表，并对未保留项做软删除）：
 *   - tblgoods/boss-spec-list   / tblgoods/boss-spec-save
 *   - tblgoods/boss-addon-list  / tblgoods/boss-addon-save
 *   - tblgoods/boss-sku-*（SKU 组合）
 *
 * 全仓库已确认无页面调用 /spec/* 写接口：uniapp-boss/src/api/goods.js 里的旧封装
 * （getSpecGroups / saveSpecGroup / deleteSpecGroup / getAddons / saveAddon / deleteAddon）
 * 无任何调用方，已按冗余验收要求删除；新页面统一用 api/boss.js 的 specList/specSave/
 * addonList/addonSave。
 * 为避免旧客户端或外部集成静默写坏新数据，写操作一律拒绝并返回明确停用提示；
 * 读操作保留一个版本周期后删除。
 */
class SpecController extends \yii\web\Controller
{
    use AuthGate, LicenseGateTrait;

    // 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
    public $enableCsrfValidation = false;

    /** L2 必须登录令牌：规格/加料写操作 */
    protected function tokenRoutes()
    {
        return ['group-save', 'group-delete', 'addon-save', 'addon-delete'];
    }

    /**
     * 旧写接口统一停用提示。
     * 不做任何写入：旧口径的保存（尤其「物理删除未提交的规格项」）会破坏
     * SKU 组合与历史订单引用，宁可明确报错也不能静默执行。
     */
    private function deprecated($newApi)
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        return [
            'code'       => 410,
            'deprecated' => true,
            'message'    => '该接口已停用，请改用老板端新接口 ' . $newApi,
        ];
    }

    /**
     * 获取全部规格组（含规格项）
     * GET /spec/groups
     */
    public function actionGroups()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $storeId = \Yii::$app->request->get('store_id', 1);
        $data = TblGoodsSpecGroup::getAllWithItems($storeId);
        // 只读保留一个版本周期；新页面请用 tblgoods/boss-spec-list
        return ['code' => 200, 'deprecated' => true, 'data' => $data];
    }

    /**
     * 保存规格组（含规格项）
     * POST /spec/group-save
     * {id?, name, type, required, sort?, items:[{id?, name, name_en?, price_diff?, sort?}]}
     */
    public function actionGroupSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        return $this->deprecated('tblgoods/boss-spec-save');
    }

    /**
     * 删除规格组
     * POST /spec/group-delete
     * 【已停用】一律返回 410，不再写表
     */
    public function actionGroupDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        return $this->deprecated('tblgoods/boss-spec-save');
    }

    /**
     * 加料列表（按分组）
     * GET /spec/addons
     */
    public function actionAddons()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $storeId = \Yii::$app->request->get('store_id', 1);
        $data = TblGoodsAddon::getListByGroup($storeId);
        // 只读保留一个版本周期；数据来自旧表 tbl_goods_addon，新配置请用 tblgoods/boss-addon-list
        return ['code' => 200, 'deprecated' => true, 'data' => $data];
    }

    /**
     * 保存加料
     * POST /spec/addon-save
     * 【已停用】一律返回 410，不再写表
     */
    public function actionAddonSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        return $this->deprecated('tblgoods/boss-addon-save');
    }

    /**
     * 删除加料
     * POST /spec/addon-delete
     * 【已停用】一律返回 410，不再写表
     */
    public function actionAddonDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        return $this->deprecated('tblgoods/boss-addon-save');
    }
}
