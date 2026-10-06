<?php

namespace app\controllers;

use app\models\TblTables;

/**
 * 桌台管理控制器
 */
class TableController extends \yii\web\Controller
{
    use AuthGate;

    // 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
    public $enableCsrfValidation = false;

    /** L2 必须登录令牌：删桌台属破坏性操作（乱开台/清台/合并是收银日常，走设备级） */
    protected function tokenRoutes()
    {
        return ['delete'];
    }

    /**
     * 桌台列表（按区域分组）
     * GET /table/list?store_id=&area=
     */
    public function actionList()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $storeId = \Yii::$app->request->get('store_id', 1);
        $area = \Yii::$app->request->get('area', '');

        $query = TblTables::find();
        if ($area) {
            $query->andWhere(['area' => $area]);
        }

        $tables = $query->orderBy(['area' => SORT_ASC, 'sort' => SORT_ASC, 'id' => SORT_ASC])
            ->asArray()
            ->all();

        // 按区域分组
        $grouped = [];
        foreach ($tables as $t) {
            $areaName = $t['area'] ?: '默认区域';
            if (!isset($grouped[$areaName])) {
                $grouped[$areaName] = ['area' => $areaName, 'tables' => []];
            }
            $grouped[$areaName]['tables'][] = $t;
        }

        return ['code' => 200, 'data' => array_values($grouped)];
    }

    /**
     * 桌台总览（状态统计）
     * GET /table/overview
     */
    public function actionOverview()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $tables = TblTables::find()->asArray()->all();

        $stats = ['total' => count($tables), 'free' => 0, 'occupied' => 0, 'cleaning' => 0, 'reserved' => 0];
        foreach ($tables as $t) {
            $status = $t['status'] ?? 'free';
            if ($status == 'free' || $status == '空闲') $stats['free']++;
            elseif ($status == 'occupied' || $status == '就餐中') $stats['occupied']++;
            elseif ($status == 'cleaning' || $status == '待清台') $stats['cleaning']++;
            elseif ($status == 'reserved' || $status == '已预订') $stats['reserved']++;
        }

        return ['code' => 200, 'data' => $stats];
    }

    /**
     * 开台
     * POST /table/open
     * {table_id, people_count?, operator_id?}
     */
    public function actionOpen()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $tableId = $data['table_id'] ?? 0;

        if (!$tableId) return ['code' => 400, 'message' => '参数错误'];

        $table = TblTables::findOne($tableId);
        if (!$table) return ['code' => 404, 'message' => '桌台不存在'];

        $table->status = 'occupied';
        $table->people_count = $data['people_count'] ?? $table->people_count ?? 0;
        $table->open_time = date('Y-m-d H:i:s');
        $table->save();

        return ['code' => 200, 'message' => '开台成功', 'table' => $table->toArray()];
    }

    /**
     * 清台
     * POST /table/close
     * {table_id}
     */
    public function actionClose()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $tableId = $data['table_id'] ?? 0;

        if (!$tableId) return ['code' => 400, 'message' => '参数错误'];

        $table = TblTables::findOne($tableId);
        if (!$table) return ['code' => 404, 'message' => '桌台不存在'];

        $table->status = 'free';
        $table->people_count = 0;
        $table->open_time = null;
        $table->save();

        return ['code' => 200, 'message' => '清台成功'];
    }

    /**
     * 换台
     * POST /table/transfer
     * {from_table_id, to_table_id}
     */
    public function actionTransfer()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $fromId = $data['from_table_id'] ?? 0;
        $toId = $data['to_table_id'] ?? 0;

        if (!$fromId || !$toId) return ['code' => 400, 'message' => '参数错误'];

        $fromTable = TblTables::findOne($fromId);
        $toTable = TblTables::findOne($toId);
        if (!$fromTable || !$toTable) return ['code' => 404, 'message' => '桌台不存在'];

        if ($toTable->status == 'occupied') {
            return ['code' => 400, 'message' => '目标桌台已占用'];
        }

        // 转移状态
        $toTable->status = $fromTable->status;
        $toTable->people_count = $fromTable->people_count;
        $toTable->open_time = $fromTable->open_time;
        $toTable->save();

        $fromTable->status = 'free';
        $fromTable->people_count = 0;
        $fromTable->open_time = null;
        $fromTable->save();

        return ['code' => 200, 'message' => '换台成功'];
    }

    /**
     * 并台
     * POST /table/merge
     * {table_ids: [1,2,3], main_table_id}
     */
    public function actionMerge()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $tableIds = $data['table_ids'] ?? [];
        $mainId = $data['main_table_id'] ?? 0;

        if (count($tableIds) < 2 || !$mainId) {
            return ['code' => 400, 'message' => '参数错误'];
        }

        // 主桌保持occupied，其他桌标记为merged
        foreach ($tableIds as $id) {
            if ($id == $mainId) continue;
            $table = TblTables::findOne($id);
            if ($table) {
                $table->status = 'merged';
                $table->merged_to = $mainId;
                $table->save();
            }
        }

        return ['code' => 200, 'message' => '并台成功'];
    }

    /**
     * 新增/编辑桌台
     * POST /table/save
     * {id?, name, area?, seats?, type?, min_charge?, sort?, status?}
     */
    public function actionSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $id = $data['id'] ?? null;
        if ($id) {
            $table = TblTables::findOne($id);
            if (!$table) return ['code' => 404, 'message' => '桌台不存在'];
        } else {
            $table = new TblTables();
            $table->status = 'free';
        }

        $table->name = $data['name'] ?? $table->name;
        $table->area = $data['area'] ?? $table->area;
        $table->seats = $data['seats'] ?? $table->seats ?? 4;
        $table->type = $data['type'] ?? $table->type ?? 'normal';
        $table->sort = $data['sort'] ?? $table->sort ?? 0;

        if ($table->save()) {
            return ['code' => 200, 'message' => '保存成功', 'id' => $table->id];
        }
        return ['code' => 500, 'message' => '保存失败', 'errors' => $table->getErrors()];
    }

    /**
     * 删除桌台
     * POST /table/delete
     * {id}
     */
    public function actionDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $id = $data['id'] ?? 0;

        $table = TblTables::findOne($id);
        if (!$table) return ['code' => 404, 'message' => '桌台不存在'];

        $table->delete();
        return ['code' => 200, 'message' => '已删除'];
    }

    /**
     * 区域列表
     * GET /table/areas
     */
    public function actionAreas()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $areas = TblTables::find()
            ->select(['area'])
            ->distinct()
            ->where(['not', ['area' => null]])
            ->asArray()
            ->column();

        return ['code' => 200, 'data' => $areas];
    }
}
