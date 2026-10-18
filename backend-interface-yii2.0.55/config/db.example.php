<?php

/**
 * 数据库连接配置模板
 *
 * 使用方式：
 *   cp config/db.example.php config/db.php
 * 然后按本机情况修改 config/db.php（该文件已在 .gitignore 中，不会被提交）。
 *
 * 也支持用环境变量覆盖，便于容器/CI 部署：
 *   DB_DSN   例：mysql:host=127.0.0.1;port=3306;dbname=CashRegister
 *   DB_USER  数据库账号
 *   DB_PASS  数据库密码
 */
$dsn  = getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=CashRegister';
$user = getenv('DB_USER') ?: 'YOUR_DB_USER';
$pass = getenv('DB_PASS') ?: 'YOUR_DB_PASSWORD';

return [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsn,
    'username' => $user,
    'password' => $pass,
    'charset' => 'utf8mb4',

    // Schema cache options (for production environment)
    //'enableSchemaCache' => true,
    //'schemaCacheDuration' => 60,
    //'schemaCache' => 'cache',
];
