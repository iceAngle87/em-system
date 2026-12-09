@echo off
title 弱电工程与库存管理系统（局域网）
cd /d "%~dp0"
set "PHP=%~dp0_runtime\php\php.exe"
if not exist "%PHP%" (
    echo [错误] 未找到 _runtime\php\php.exe，请确认整个文件夹复制完整。
    pause
    exit /b 1
)
echo.
echo   局域网模式：同一网段的电脑、手机都能访问
echo   本机地址：  http://127.0.0.1:8080
echo   同事访问：  http://本机局域网IP:8080  （下方找 IPv4 地址）
echo.
ipconfig | findstr /i "IPv4"
echo.
start "EMS 服务" "%PHP%" -S 0.0.0.0:8080 -t "%~dp0"
timeout /t 2 >nul
start "" http://127.0.0.1:8080/index.php
echo   服务已启动。首次访问若被 Windows 防火墙拦截，请选择“允许访问”。
echo   关闭 EMS 服务窗口即停止服务。
echo.
pause
