@echo off
rem Inno Setup SignTool wrapper: receives the file to sign as the first argument.
powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "%~dp0sign-file.ps1" -File "%~1"
exit /b %errorlevel%
