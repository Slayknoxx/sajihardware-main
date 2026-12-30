@echo off
cd /d "%~dp0"

rem Another project's machine-wide PHP config can override extension_dir and
rem stop SQLite from loading. Point PHP at an empty scan directory so only
rem php-runtime.ini is used.
set "PHP_INI_SCAN_DIR=%~dp0php-conf.d"

rem Pick the first PHP build that can actually load SQLite. Checking the DLL
rem exists is not enough: a thread-safe PHP with non-thread-safe DLLs, or a
rem different build, fails at startup.
set "PHP_EXE="
for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHP_EXE call :try_php "%%P"
if not defined PHP_EXE call :try_php "C:\xampp\php\php.exe"
if not defined PHP_EXE call :try_php "C:\laragon\bin\php\php-8.3.0-Win32-vs16-x64\php.exe"
if not defined PHP_EXE for /d %%D in ("C:\wamp64\bin\php\php*") do if not defined PHP_EXE call :try_php "%%D\php.exe"

if not defined PHP_EXE (
  echo No PHP build with working SQLite was found.
  echo Install XAMPP, Laragon, WampServer, or PHP for Windows, then run this file again.
  pause
  exit /b 1
)

for %%I in ("%PHP_EXE%") do set "PHP_DIR=%%~dpI"
set "PHP_DIR=%PHP_DIR:~0,-1%"

netstat -ano | findstr /C:":8000 " | findstr /C:"LISTENING" >nul
if not errorlevel 1 (
  echo Port 8000 is already in use. Close the old Dukani POS Server window, then run this file again.
  pause
  exit /b 1
)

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
  echo session.name=DUKANIPOSID
  echo session.use_strict_mode=1
  echo session.cookie_httponly=1
  echo session.cookie_samesite=Lax
  echo display_errors=0
  echo log_errors=1
  echo error_reporting=E_ALL
) > php-runtime.ini

rem Point local licence check-ins at the local sales-site admin (port 8020)
rem unless .env already configures LICENSE_SERVER_URL.
findstr /B /R /C:"LICENSE_SERVER_URL=." ".env" >nul 2>nul
if errorlevel 1 if not defined LICENSE_SERVER_URL set "LICENSE_SERVER_URL=http://127.0.0.1:8020"

rem Always use php.exe: php-win.exe cannot host PHP's built-in web server.
start "Dukani POS Server" /min "%PHP_EXE%" -c "%~dp0php-runtime.ini" -S 127.0.0.1:8000 router.php
ping -n 3 127.0.0.1 >nul
start "" "http://127.0.0.1:8000"
exit /b 0

:try_php
rem Accept the first candidate whose SQLite extension actually loads.
if "%~1"=="" exit /b 0
if not exist "%~1" exit /b 0
for %%I in ("%~1") do set "TRY_DIR=%%~dpI"
set "TRY_DIR=%TRY_DIR:~0,-1%"
if not exist "%TRY_DIR%\ext\php_sqlite3.dll" exit /b 0
> "%TEMP%\dukani_php_probe.ini" (
  echo extension_dir="%TRY_DIR%\ext"
  echo extension=pdo_sqlite
  echo extension=sqlite3
)
"%~1" -c "%TEMP%\dukani_php_probe.ini" -r "exit(extension_loaded('pdo_sqlite')?0:1);" >nul 2>nul
if errorlevel 1 (
  del "%TEMP%\dukani_php_probe.ini" >nul 2>nul
  exit /b 0
)
del "%TEMP%\dukani_php_probe.ini" >nul 2>nul
set "PHP_EXE=%~1"
exit /b 0
