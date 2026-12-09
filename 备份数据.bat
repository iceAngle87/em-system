@echo off
title 备份数据库
cd /d "%~dp0"
set "PHP=%~dp0_runtime\php\php.exe"
if not exist "%PHP%" (
    echo [错误] 未找到 _runtime\php\php.exe
    pause
    exit /b 1
)
"%PHP%" "%~dp0bin\backup.php"
echo.
pause
