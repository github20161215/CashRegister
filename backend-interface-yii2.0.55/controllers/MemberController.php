<?php

namespace app\controllers;

use app\models\TblMembers;
use app\models\TblMemberLogs;
use app\models\TblMemberLevel;
use app\models\TblCredits;

/**
 * 会员管理控制器
 */
class MemberController extends \yii\web\Controller
{
    use AuthGate, LicenseGateTrait;

    // 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
    public $enableCsrfValidation = false;

    /** L2 必须登录令牌：充值/退卡直接动钱，必须登录 */
    protected function tokenRoutes()
    {
        return ['recharge'];
    }

    /**
     * 会员列表
     * GET /member/list?keyword=&level_id=&page=&pageSize=
     */
    public function actionList()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $keyword = \Yii::$app->request->get('keyword', '');
        $levelId = \Yii::$app->request->get('level_id', 0);
        $page = (int)\Yii::$app->request->get('page', 1);
        $pageSize = (int)\Yii::$app->request->get('pageSize', 20);

        $query = TblMembers::find();
        if ($keyword) {
            $query->andWhere(['or',
                ['like', 'name', $keyword],
                ['like', 'phone', $keyword],
                ['like', 'card_no', $keyword],
            ]);
        }
        if ($levelId) {
            $query->andWhere(['level' => $levelId]);
        }

        $total = $query->count();
        $list = $query->orderBy(['id' => SORT_DESC])
            ->offset(($page - 1) * $pageSize)
            ->limit($pageSize)
            ->asArray()
            ->all();

        return ['code' => 200, 'data' => ['list' => $list, 'total' => $total, 'page' => $page]];
    }

    /**
     * 会员详情
     * GET /member/detail?id= 或 /member/detail?phone=
     */
    public function actionDetail()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $id = \Yii::$app->request->get('id', 0);
        $phone = \Yii::$app->request->get('phone', '');

        if ($id) {
            $member = TblMembers::findOne($id);
        } elseif ($phone) {
            $member = TblMembers::findOne(['phone' => $phone]);
        } else {
            return ['code' => 400, 'message' => '参数错误'];
        }

        if (!$member) return ['code' => 404, 'message' => '会员不存在'];

        // 最近消费记录
        $logs = TblMemberLogs::find()
            ->where(['member_id' => $member->id])
            ->orderBy(['created_at' => SORT_DESC])
            ->limit(20)
            ->asArray()
            ->all();

        return ['code' => 200, 'data' => ['member' => $member, 'logs' => $logs]];
    }

    /**
     * 新增/编辑会员
     * POST /member/save
     * {id?, name, phone, card_no?, level?, balance?, points?, remark?}
     */
    public function actionSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $id = $data['id'] ?? null;
        if ($id) {
            $member = TblMembers::findOne($id);
            if (!$member) return ['code' => 404, 'message' => '会员不存在'];
        } else {
            $member = new TblMembers();
            $member->card_no = $data['card_no'] ?? 'C' . date('YmdHis') . rand(100, 999);
            $member->joined_at = date('Y-m-d H:i:s');
            $member->balance = 0;
            $member->points = 0;
            $member->total_consume = 0;
            $member->consume_count = 0;
        }

        $member->name = $data['name'] ?? $member->name;
        $member->phone = $data['phone'] ?? $member->phone;
        $member->level = $data['level'] ?? $member->level ?? '普通会员';
        $member->remark = $data['remark'] ?? $member->remark;

        if ($member->save()) {
            return ['code' => 200, 'message' => '保存成功', 'id' => $member->id];
        }
        return ['code' => 500, 'message' => '保存失败', 'errors' => $member->getErrors()];
    }

    /**
     * 会员储值
     * POST /member/recharge
     * {member_id, amount, gift?, pay_method, operator_id?, operator_name?}
     */
    public function actionRecharge()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $memberId = $data['member_id'] ?? 0;
        $amount = (float)($data['amount'] ?? 0);
        $gift = (float)($data['gift'] ?? 0);

        if (!$memberId || $amount <= 0) {
            return ['code' => 400, 'message' => '参数错误'];
        }

        $member = TblMembers::findOne($memberId);
        if (!$member) return ['code' => 404, 'message' => '会员不存在'];

        $member->balance += $amount + $gift;
        $member->save();

        // 记录日志
        $log = new TblMemberLogs();
        $log->member_id = $memberId;
        $log->type = 'recharge';
        $log->title = '会员储值';
        $log->amount = $amount;
        $log->pay_method = $data['pay_method'] ?? 'cash';
        $log->points_change = 0;
        $log->remark = $gift > 0 ? "充值{$amount}元，赠送{$gift}元" : "充值{$amount}元";
        $log->created_at = date('Y-m-d H:i:s');
        $log->save();

        return ['code' => 200, 'message' => '储值成功', 'balance' => (float)$member->balance];
    }

    /**
     * 会员等级列表
     * GET /member/levels
     */
    public function actionLevels()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $storeId = \Yii::$app->request->get('store_id', 1);
        $data = TblMemberLevel::getList($storeId);
        return ['code' => 200, 'data' => $data];
    }

    /**
     * 挂账列表
     * GET /member/credits
     */
    public function actionCredits()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $list = TblCredits::find()
            ->orderBy(['DueDate' => SORT_ASC])
            ->asArray()
            ->all();
        return ['code' => 200, 'data' => $list];
    }
}
