@echo off
setlocal
set "PROJECT_ROOT=%~dp0.."
if defined MYINVOICE_PHP_BIN (set "PHP_BIN=%MYINVOICE_PHP_BIN%") else (set "PHP_BIN=php")
set "ENTRYPOINT=%PROJECT_ROOT%\api\bin\cron-purchase-cloud-inbox.php"
if not "%~1"=="" goto interactive

if defined MYINVOICE_DATA_DIR (set "LOG_DIR=%MYINVOICE_DATA_DIR%\log\cron") else (set "LOG_DIR=%PROJECT_ROOT%\log\cron")
if not exist "%LOG_DIR%" mkdir "%LOG_DIR%"
for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd"') do set "TODAY=%%i"
"%PHP_BIN%" "%ENTRYPOINT%" >> "%LOG_DIR%\purchase-cloud-inbox-%TODAY%.log" 2>&1
exit /b %ERRORLEVEL%

:interactive
"%PHP_BIN%" "%ENTRYPOINT%" %*
exit /b %ERRORLEVEL%
