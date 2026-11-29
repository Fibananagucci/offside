@echo off
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\setup-demo.ps1"
if errorlevel 1 (
  echo Demo setup stopped. Existing data was preserved. See the message above.
  pause
  exit /b 1
)
pause
