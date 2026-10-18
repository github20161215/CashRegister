<?php

declare(strict_types=1);

namespace app\controllers;

use Yii;
use app\models\ContactForm;
use app\models\LoginForm;
use yii\captcha\CaptchaAction;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\base\Security;
use yii\mail\MailerInterface;
use yii\web\Controller;
use yii\web\ErrorAction;
use yii\web\Response;

/**

use app\models\User;

echo  \yii\helpers\Json::encode(['code'=>200,'data'=>$list]);
//$arr = \yii\helpers\Json::decode($jsonStr,true); // true=返回数组，不是对象

//列表
    public function actionIndex()
    {
        return User::find()->asArray()->all();
		
		$user = User::findOne(1); //按主键id
		$user = User::findOne(['name'=>'张三']);

		//条件查询
		$user = User::find()->where(['phone'=>'13800138000'])->one();

		//多条列表
		$list = User::find()->where(['status'=>1])->all();

		//分页
		$data = User::find()->where(['status'=>1])
			->offset(0)
			->limit(10)
			->asArray() //返回数组，不是对象，接口开发必加
			->all();

		//count统计
		$total = User::find()->where(['status'=>1])->count();
		
		$list = User::find()
		->where(['like','name','张'])
		->andWhere(['like','phone','138'])
		->asArray()
		->all();
		
		
		$list = User::find()
		->where([
			'or',
			['like','name','张'],
			['like','nick','张']
		])
		->asArray()
		->all();
		
    }

    //新增
    public function actionCreate()
    {
        $model = new User();
        $model->load(Yii::$app->request->post(),'');
        if(!$model->save()){
            return $model->getErrors();
        }
        return ['code'=>0,'msg'=>'ok','id'=>$model->id];
		
		
		$model = new User();
		$model->name = '张三';
		$model->phone = '13800138000';
		if($model->save()){
			echo $model->id; //新增后主键id
		}else{
			var_dump($model->getErrors());//打印验证错误
		}

		//方式2 批量赋值
		$model = new User();
		$model->load(['name'=>'李四','phone'=>'13900001111'],'');
		$model->save();
		
    }

    //修改
    public function actionUpdate($id)
    {
        $model = User::findOne($id);
        if(!$model) return ['code'=>404,'msg'=>'不存在'];
        $model->load(Yii::$app->request->post(),'');
        $model->save();
        return ['code'=>0];
		
		//方式1：先查再改
		$model = User::findOne(1);
		if($model){
			$model->name = '新名字';
			$model->save();
		}

		//方式2：直接更新(不触发验证事件，快)
		User::updateAll(['name'=>'批量改名'],['id'=>[1,2,3]]);

		//单字段更新
		User::updateAllCounters(['num' => 1],['id'=>1]); //num +=1
    }

    //删除
    public function actionDelete($id)
    {
        $model = User::findOne($id);
        if($model) $model->delete();
        return ['code'=>0];
    }


$model = new User();
$model->load(Yii::$app->request->post(), '');

//手动执行验证
if (!$model->validate()) {
    print_r($model->getErrors());
}

//save内部会调用validate
if (!$model->save()) {
    print_r($model->getErrors());
}

use Yii;
class HaircutController extends \yii\web\Controller
{
	// 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
	public $enableCsrfValidation = false;
	
	
	//  http://localhost:8080/index.php?r=haircut
    public function actionIndex()
    {
		$redis = Yii::$app->redis;

        //设置key，30秒过期
        $redis->setex('test:name',30,'张三');

        //读取
        $val = $redis->get('test:name');
		echo $val ;
		$list = TblHaircut::find()->all();
		print_r( ['code'=>200,'data'=>$list] );
		exit();
        return $this->render('index');
    }

}



		$rawBody = Yii::$app->request->getRawBody();
        $post = Yii::$app->request->post();
        $get = Yii::$app->request->getQueryParams();

        // 写入日志 @runtime/logs/app.log
        Yii::info([
            'action' => 'action-index',
            'GET参数' => $get,
            'POST参数' => $post,
            '原始body' => $rawBody
        ], 'request-log');
		
		
		
		
*/


class SiteController extends Controller
{
    public function __construct(
        $id,
        $module,
        private readonly MailerInterface $mailer,
        private readonly Security $security,
        $config = [],
    ) {
        parent::__construct($id, $module, $config);
    }

    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'only' => ['logout'],
                'rules' => [
                    [
                        'actions' => ['logout'],
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'logout' => ['post'],
                ],
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function actions(): array
    {
        return [
            'error' => [
                'class' => ErrorAction::class,
            ],
            'captcha' => [
                'class' => CaptchaAction::class,
                'fixedVerifyCode' => YII_ENV_TEST ? 'testme' : null,
                'transparent' => true,
            ],
        ];
    }

    /**
     * Displays homepage.
     *
     * @return string
     */
    public function actionIndex(): string
    {
        return $this->render('index');
    }

    /**
     * Login action.
     *
     * @return Response|string
     */
    public function actionLogin(): Response|string
    {
        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $model = new LoginForm($this->security);

        if ($model->load($this->request->post()) && $model->login()) {
            return $this->goBack();
        }

        $model->password = '';

        return $this->render('login', ['model' => $model]);
    }

    /**
     * Logout action.
     *
     * @return Response
     */
    public function actionLogout(): Response
    {
        Yii::$app->user->logout();

        return $this->goHome();
    }

    /**
     * Displays contact page.
     *
     * @return Response|string
     */
    public function actionContact(): Response|string
    {
        $model = new ContactForm();

        $contact = $model->load($this->request->post()) && $model->contact(
            $this->mailer,
            Yii::$app->params['adminEmail'],
            Yii::$app->params['senderEmail'],
            Yii::$app->params['senderName'],
        );

        if ($contact) {
            Yii::$app->session->setFlash(
                'success',
                'Thank you for contacting us. We will respond to you as soon as possible.',
            );

            return $this->refresh();
        }

        return $this->render('contact', ['model' => $model]);
    }

    /**
     * Displays about page.
     *
     * @return string
     */
    public function actionAbout(): string
    {
        return $this->render('about');
    }
}
