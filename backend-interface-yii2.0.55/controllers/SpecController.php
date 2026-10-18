<?php

namespace app\controllers;

use app\models\TblGoodsSpecGroup;
use app\models\TblGoodsSpecItem;
use app\models\TblGoodsAddon;

/**
 * 规格与加料管理控制器
 */
class SpecController extends \yii\web\Controller
{
    use AuthGate;

    // 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
    public $enableCsrfValidation = false;

    /** L2 必须登录令牌：规格/加料写操作 */
    protected function tokenRoutes()
    {
        return ['group-save', 'group-delete', 'addon-save', 'addon-delete'];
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
        return ['code' => 200, 'data' => $data];
    }

    /**
     * 保存规格组（含规格项）
     * POST /spec/group-save
     * {id?, name, type, required, sort?, items:[{id?, name, name_en?, price_diff?, sort?}]}
     */
    public function actionGroupSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $groupId = $data['id'] ?? null;
        if ($groupId) {
            $group = TblGoodsSpecGroup::findOne($groupId);
            if (!$group) return ['code' => 404, 'message' => '规格组不存在'];
        } else {
            $group = new TblGoodsSpecGroup();
            $group->store_id = $data['store_id'] ?? 1;
        }

        $group->name = $data['name'] ?? $group->name;
        $group->type = $data['type'] ?? $group->type ?? 1;
        $group->required = $data['required'] ?? $group->required ?? 0;
        $group->sort = $data['sort'] ?? $group->sort ?? 0;
        $group->status = 1;

        if (!$group->save()) {
            return ['code' => 500, 'message' => '保存失败', 'errors' => $group->getErrors()];
        }

        // 保存规格项
        $items = $data['items'] ?? [];
        $existingIds = [];
        foreach ($items as $index => $item) {
            $itemId = $item['id'] ?? null;
            if ($itemId) {
                $specItem = TblGoodsSpecItem::findOne($itemId);
            } else {
                $specItem = new TblGoodsSpecItem();
                $specItem->group_id = $group->id;
            }
            $specItem->name = $item['name'] ?? '';
            $specItem->name_en = $item['name_en'] ?? null;
            $specItem->price_diff = $item['price_diff'] ?? 0;
            $specItem->sort = $index;
            $specItem->status = 1;
            $specItem->save();
            $existingIds[] = $specItem->id;
        }

        // 删除不在列表中的规格项
        if (!empty($existingIds)) {
            TblGoodsSpecItem::deleteAll(['and', ['group_id' => $group->id], ['not in', 'id', $existingIds]]);
        }

        return ['code' => 200, 'message' => '保存成功', 'id' => $group->id];
    }

    /**
     * 删除规格组
     * POST /spec/group-delete
     * {id}
     */
    public function actionGroupDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $id = $data['id'] ?? 0;

        $group = TblGoodsSpecGroup::findOne($id);
        if (!$group) return ['code' => 404, 'message' => '规格组不存在'];

        $group->status = 0;
        $group->save();
        TblGoodsSpecItem::updateAll(['status' => 0], ['group_id' => $id]);

        return ['code' => 200, 'message' => '已删除'];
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
        return ['code' => 200, 'data' => $data];
    }

    /**
     * 保存加料
     * POST /spec/addon-save
     * {id?, group_name?, name, name_en?, price?, sort?, status?}
     */
    public function actionAddonSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $id = $data['id'] ?? null;
        if ($id) {
            $model = TblGoodsAddon::findOne($id);
            if (!$model) return ['code' => 404, 'message' => '加料不存在'];
        } else {
            $model = new TblGoodsAddon();
            $model->store_id = $data['store_id'] ?? 1;
        }

        $model->group_name = $data['group_name'] ?? $model->group_name;
        $model->name = $data['name'] ?? $model->name;
        $model->name_en = $data['name_en'] ?? $model->name_en;
        $model->price = $data['price'] ?? $model->price ?? 0;
        $model->sort = $data['sort'] ?? $model->sort ?? 0;
        $model->status = $data['status'] ?? $model->status ?? 1;

        if ($model->save()) {
            return ['code' => 200, 'message' => '保存成功', 'id' => $model->id];
        }
        return ['code' => 500, 'message' => '保存失败', 'errors' => $model->getErrors()];
    }

    /**
     * 删除加料
     * POST /spec/addon-delete
     * {id}
     */
    public function actionAddonDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $id = $data['id'] ?? 0;

        $model = TblGoodsAddon::findOne($id);
        if (!$model) return ['code' => 404, 'message' => '加料不存在'];

        $model->status = 0;
        $model->save();
        return ['code' => 200, 'message' => '已删除'];
    }
}
