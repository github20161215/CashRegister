@echo off
chcp 65001 >nul
title CashRegister Launcher

echo [1/3] Kill old process...
taskkill /f /im CashRegister.exe 2>nul
timeout /t 1 /nobreak >nul

echo [2/3] Copy web files...
xcopy "D:\htdocs\Trae-AI\CashRegisterSysCloud\CashRegister\wwwroot\*" "D:\htdocs\Trae-AI\CashRegisterSysCloud\CashRegister\bin\Debug\net8.0-windows\wwwroot\" /Y /Q /E /I >nul

echo [3/3] Start program...
start "" "D:\htdocs\Trae-AI\CashRegisterSysCloud\CashRegister\bin\Debug\net8.0-windows\CashRegister.exe"

echo Done!
timeout /t 2 /nobreak >nul
