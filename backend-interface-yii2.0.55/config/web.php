<?php

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';

$config = [
    'id' => 'basic',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log'],
    'container' => [
        'singletons' => [
            \yii\mail\MailerInterface::class => [
                'class' => \yii\symfonymailer\Mailer::class,
                // send all mails to a file by default.
                'useFileTransport' => true,
                'viewPath' => '@app/mail',
            ],
        ],
    ],
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
    ],
    'components' => [
        'request' => [
            // 用 COOKIE_VALIDATION_KEY 环境变量提供；缺省值仅供本地开发，部署时务必覆盖。
            // 本项目 enableSession=false、鉴权全走 header（见下方 user 组件说明），该值不参与业务鉴权。
            'cookieValidationKey' => getenv('COOKIE_VALIDATION_KEY') ?: 'dev-only-change-me-in-production',
        ],
        'cache' => [
            'class' => \yii\caching\FileCache::class,
        ],
        'user' => [
            'identityClass' => \app\models\User::class,
            // 纯无状态 API 模式（2026-10-06 安全修复固化）：
            // 鉴权全部走 AuthGate trait（Bearer header / X-Machine-Code / X-Kds-Token / JSON body orderKey），
            // 不使用 cookie/session。enableSession=false 禁止 Yii 启动会话下发 PHPSESSID，
            // 否则浏览器获得自动携带的凭据后，跨站表单 POST 即构成 CSRF 面（那时必须同步开 CSRF）。
            'enableSession' => false,
            'loginUrl' => null,
        ],
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],
        'mailer' => \yii\mail\MailerInterface::class,
        'log' => [
            'traceLevel' => YII_DEBUG ? 3 : 0,
            'targets' => [
                [
                    'class' => \yii\log\FileTarget::class,
                    'levels' => ['error', 'warning'],
                ],
				// ========== 新增：独立请求日志，只接收 request‑log 分类 ==========
				[
					'class' => 'yii\log\FileTarget',
					'levels' => ['info'],          // 只接收 info 级别
					'categories' => ['request-log'],// 只接收这个分类的日志
					'logFile' => '@runtime/logs/request.log', // 独立文件
					'logVars' => [],               // 不打印 $_SERVER $_POST 等多余全局变量
					'maxFileSize' => 512,          // 单文件大小MB
					'maxLogFiles' => 10,           // 保留轮转文件数
					'exportInterval' => 1,         // 每条日志立刻落盘，调试用；生产可改大
				],
            ],
        ],
        'db' => $db,
        /*
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
            ],
        ],
        */
		 /**/
		'redis' => [
			'class' => 'yii\redis\Connection',
			'hostname' => 'localhost',  // Redis服务器地址
			'port' => 6379,             // Redis服务器端口
			'database' => 0,            // Redis数据库索引号
		],
		
    ],
    'params' => $params,
];

if (YII_ENV_DEV) {
    // configuration adjustments for 'dev' environment
    $config['bootstrap'][] = 'debug';
    $config['modules']['debug'] = [
        'class' => \yii\debug\Module::class,
        // uncomment the following to add your IP if you are not connecting from localhost.
        //'allowedIPs' => ['127.0.0.1', '::1'],
    ];

    $config['bootstrap'][] = 'gii';
    $config['modules']['gii'] = [
        'class' => \yii\gii\Module::class,
        // uncomment the following to add your IP if you are not connecting from localhost.
        'allowedIPs' => ['127.0.0.1', '::1'],
    ];
}

return $config;
