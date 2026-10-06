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
            // !!! insert a secret key in the following (if it is empty) - this is required by cookie validation
            'cookieValidationKey' => 'x9y8z7w6vi2h1g0f9e8d7c6b5a4z3y2x1w0v9u85u4t3s2r1q0p9o8n7m6l5k4j3',
        ],
        'cache' => [
            'class' => \yii\caching\FileCache::class,
        ],
        'user' => [
            'identityClass' => \app\models\User::class,
            'enableAutoLogin' => true,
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
