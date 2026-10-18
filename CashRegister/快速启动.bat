@echo off
chcp 65001 >nul
title 立收富收银系统 - 快速启动

echo ========================================
echo   立收富收银系统 - 快速启动
echo ========================================
echo.

:: 项目路径
set PROJECT_DIR=D:\htdocs\Trae-AI\CashRegisterSysCloud\CashRegister

:: 1. 杀掉旧进程
echo [1/3] 清理旧进程...
taskkill /f /im CashRegister.exe >nul 2>&1
timeout /t 1 /nobreak >nul

:: 2. 复制最新前端文件到输出目录
echo [2/3] 更新前端文件...
xcopy "%PROJECT_DIR%\wwwroot\*" "%PROJECT_DIR%\bin\Debug\net8.0-windows\wwwroot\" /Y /Q >nul

:: 3. 启动程序
echo [3/3] 启动程序...
start "" "%PROJECT_DIR%\bin\Debug\net8.0-windows\CashRegister.exe"

echo.
echo ✅ 程序已启动！
echo.
pause
