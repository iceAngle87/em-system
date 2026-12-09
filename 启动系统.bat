@echo off
title 弱电工程与库存管理系统
cd /d "%~dp0"
set "PHP=%~dp0_runtime\php\php.exe"
if not exist "%PHP%" (
    echo [错误] 未找到 _runtime\php\php.exe，请确认整个文件夹复制完整。
    pause
    exit /b 1
)
echo.
echo   弱电工程与库存管理系统
echo   本机访问： http://127.0.0.1:8080
echo   数据位置： data\app.db
echo.
start "EMS 服务" "%PHP%" -S 127.0.0.1:8080 -t "%~dp0"
timeout /t 2 >nul
start "" http://127.0.0.1:8080/index.php
echo   服务已在后台窗口（标题 EMS 服务）运行。
echo   关闭那个窗口即停止服务，本窗口可以直接关闭。
echo.
pause
