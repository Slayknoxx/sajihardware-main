@echo off
setlocal EnableExtensions
cd /d "%~dp0"

rem Keep other machine-wide PHP configs from overriding the runtime ini.
set "PHP_INI_SCAN_DIR="

set "PORT=8020"
set "RUNTIME_INI=%TEMP%\dukani_site_runtime.ini"

rem Pick the first PHP build that can load SQLite, sodium and mbstring.
set "PHP_EXE="
for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHP_EXE call :try_php "%%P"
if not defined PHP_EXE call :try_php "C:\xampp\php\php.exe"
if not defined PHP_EXE for /d %%D in ("C:\laragon\bin\php\php*") do if not defined PHP_EXE call :try_php "%%D\php.exe"
if not defined PHP_EXE for /d %%D in ("C:\wamp64\bin\php\php*") do if not defined PHP_EXE call :try_php "%%D\php.exe"

if not defined PHP_EXE (
  echo No PHP build with SQLite, sodium and mbstring was found.
  echo Install PHP for Windows, or run-pos.bat once to locate it, then try again.
  pause
  exit /b 1
)

for %%I in ("%PHP_EXE%") do set "PHP_DIR=%%~dpI"
set "PHP_DIR=%PHP_DIR:~0,-1%"

(
  echo extension_dir="%PHP_DIR%\ext"
  echo extension=pdo_sqlite
  echo extension=sqlite3
  echo extension=openssl
  echo extension=curl
  echo extension=mbstring
  echo extension=sodium
  echo extension=gd
  echo extension=fileinfo
  echo extension=zip
  echo opcache.enable=0
  echo opcache.enable_cli=0
  echo date.timezone=Africa/Nairobi
  echo session.name=DUKANISITE
  echo session.use_strict_mode=1
  echo session.cookie_httponly=1
  echo session.cookie_samesite=Lax
  echo display_errors=0
  echo log_errors=1
  echo error_reporting=E_ALL
) > "%RUNTIME_INI%"

rem Create site/.env with local-only secrets the first time this runs.
if not exist "site\.env" (
  "%PHP_EXE%" -c "%RUNTIME_INI%" -r "if (!is_file('site/.env')) { file_put_contents('site/.env', 'SITE_URL=http://127.0.0.1:%PORT%' . PHP_EOL . 'SITE_DOMAIN=localhost' . PHP_EOL . 'ADMIN_TOKEN=' . bin2hex(random_bytes(32)) . PHP_EOL . 'SITE_SECRET=' . bin2hex(random_bytes(32)) . PHP_EOL . 'PAYMENT_MODE=demo' . PHP_EOL . 'ALLOW_DEMO=true' . PHP_EOL); }"
)

if not exist "tools\keys\private.key" (
  echo WARNING: tools\keys\private.key is missing. Licence keys cannot be generated
  echo until the POS signing key is restored.
)

set "ADMIN_TOKEN="
for /f "tokens=1,* delims==" %%A in ('findstr /B /C:"ADMIN_TOKEN=" "site\.env"') do set "ADMIN_TOKEN=%%B"

netstat -ano | findstr /C:":%PORT% " | findstr /C:"LISTENING" >nul
if not errorlevel 1 (
  echo The site is already running on port %PORT%.
  start "" "http://127.0.0.1:%PORT%/admin.php"
  echo Admin URL: http://127.0.0.1:%PORT%/admin.php
  if defined ADMIN_TOKEN (
    (echo|set /p="%ADMIN_TOKEN%") | clip >nul 2>nul
    echo Admin token: %ADMIN_TOKEN% ^(copied to clipboard^)
  )
  exit /b 0
)

start "Dukani Admin Server" /min "%PHP_EXE%" -c "%RUNTIME_INI%" -S 127.0.0.1:%PORT% -t site site\router.php
ping -n 3 127.0.0.1 >nul
start "" "http://127.0.0.1:%PORT%/admin.php"

echo.
echo Dukani site admin: http://127.0.0.1:%PORT%/admin.php
if defined ADMIN_TOKEN (
  (echo|set /p="%ADMIN_TOKEN%") | clip >nul 2>nul
  echo Admin token: %ADMIN_TOKEN%
  echo The token was copied to the clipboard - paste it into the login box.
) else (
  echo Could not read ADMIN_TOKEN from site\.env. Check that file before signing in.
)
echo.
echo Storefront: http://127.0.0.1:%PORT%/
echo Close the "Dukani Admin Server" window to stop the local server.
echo.
pause
exit /b 0

:try_php
if "%~1"=="" exit /b 0
if not exist "%~1" exit /b 0
for %%I in ("%~1") do set "TRY_DIR=%%~dpI"
set "TRY_DIR=%TRY_DIR:~0,-1%"
if not exist "%TRY_DIR%\ext\php_sqlite3.dll" exit /b 0
> "%TEMP%\dukani_site_php_probe.ini" (
  echo extension_dir="%TRY_DIR%\ext"
  echo extension=pdo_sqlite
  echo extension=sqlite3
  echo extension=sodium
  echo extension=mbstring
)
"%~1" -c "%TEMP%\dukani_site_php_probe.ini" -r "exit(extension_loaded('pdo_sqlite') && extension_loaded('sodium') && extension_loaded('mbstring') ? 0 : 1);" >nul 2>nul
if errorlevel 1 (
  del "%TEMP%\dukani_site_php_probe.ini" >nul 2>nul
  exit /b 0
)
del "%TEMP%\dukani_site_php_probe.ini" >nul 2>nul
set "PHP_EXE=%~1"
exit /b 0
