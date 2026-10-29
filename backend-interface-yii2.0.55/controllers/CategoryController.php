<?php

namespace app\controllers;

use app\models\TblGoodsCategory;
use yii\helpers\Json;

/**
 * 菜品分类管理控制器
 */
class CategoryController extends \yii\web\Controller
{
    use AuthGate, LicenseGateTrait;

    // 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
    public $enableCsrfValidation = false;

    /** L2 必须登录令牌：分类写操作 */
    protected function tokenRoutes()
    {
        return ['save', 'delete', 'sort'];
    }

    /**
     * 分类列表
     * GET /category/list
     */
    public function actionList()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $storeId = \Yii::$app->request->get('store_id', 1);

        $list = TblGoodsCategory::find()
            ->where(['store_id' => $storeId])
            ->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])
            ->asArray()
            ->all();

        return ['code' => 200, 'data' => $list];
    }

    /**
     * 新增/编辑分类
     * POST /category/save
     * {id?, name, name_en?, sort?, status?}
     */
    public function actionSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $id = $data['id'] ?? null;
        if ($id) {
            $model = TblGoodsCategory::findOne($id);
            if (!$model) return ['code' => 404, 'message' => '分类不存在'];
        } else {
            $model = new TblGoodsCategory();
            $model->store_id = $data['store_id'] ?? 1;
        }

        $model->name = $data['name'] ?? $model->name;
        $model->name_en = $data['name_en'] ?? $model->name_en;
        $model->sort = $data['sort'] ?? $model->sort ?? 0;
        $model->status = $data['status'] ?? $model->status ?? 1;

        if ($model->save()) {
            return ['code' => 200, 'message' => '保存成功', 'id' => $model->id];
        }
        return ['code' => 500, 'message' => '保存失败', 'errors' => $model->getErrors()];
    }

    /**
     * 删除分类
     * POST /category/delete
     * {id}
     */
    public function actionDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $id = $data['id'] ?? 0;

        $model = TblGoodsCategory::findOne($id);
        if (!$model) return ['code' => 404, 'message' => '分类不存在'];

        $model->status = 0;
        if ($model->save()) {
            return ['code' => 200, 'message' => '已删除'];
        }
        return ['code' => 500, 'message' => '删除失败'];
    }

    /**
     * 排序
     * POST /category/sort
     * {ids: [1,2,3]}
     */
    public function actionSort()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $ids = $data['ids'] ?? [];

        foreach ($ids as $index => $id) {
            TblGoodsCategory::updateAll(['sort' => $index], ['id' => $id]);
        }
        return ['code' => 200, 'message' => '排序成功'];
    }
}
