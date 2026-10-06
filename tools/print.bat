@echo off
rem ============================================================
rem  Network thermal printer - quick print
rem  (keep this file ASCII-only: cmd reads .bat as ANSI/GBK)
rem
rem  Usage:
rem    print.bat "TITLE" "BODY"
rem    print.bat "TITLE" "line1\nline2"
rem    print.bat "TITLE"                       (title only)
rem    print.bat --ip=192.168.1.143:9100 "TITLE" "BODY"
rem
rem  Paper: 80mm -> --cols=48 (default) ; 58mm -> --cols=32
rem ============================================================
setlocal
set "PHP_EXE=C:\php83\php.exe"
set "PRINT_SCRIPT=%~dp0print.php"

if not exist "%PHP_EXE%" (
  echo [ERROR] PHP not found: %PHP_EXE%
  echo         Edit PHP_EXE in this file.
  exit /b 1
)

chcp 65001 >nul
"%PHP_EXE%" "%PRINT_SCRIPT%" %*
set "CODE=%ERRORLEVEL%"
chcp 936 >nul

if not "%CODE%"=="0" echo [FAIL] exit code %CODE%
exit /b %CODE%
