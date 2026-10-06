@echo off
rem ============================================================
rem 启动后端 API（Yii2 内置服务器）
rem 绑定 [::1]:8081 —— 本机 0.0.0.0:8081 被 iphlpsvc 的
rem netsh portproxy 规则占用（0.0.0.0:8081 -> [::1]:8081），
rem IPv4 请求（127.0.0.1 / 局域网）由 portproxy 转发到 IPv6 回环。
rem ============================================================
chcp 65001 >nul
title CashRegisterSys Backend (8081)

cd /d "%~dp0"
echo [start] PHP 8.3 dev server  =>  http://localhost:8081  (docroot: web\)
C:\php83\php.exe -S [::1]:8081 -t web
pause
