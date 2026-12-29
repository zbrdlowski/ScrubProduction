@echo off
setlocal DisableDelayedExpansion
"%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe" -NoLogo -NoProfile -STA -ExecutionPolicy Bypass -File "%~dp0import_local_dump.ps1"
set "importExitCode=%ERRORLEVEL%"
if not "%importExitCode%"=="0" pause
exit /b %importExitCode%
