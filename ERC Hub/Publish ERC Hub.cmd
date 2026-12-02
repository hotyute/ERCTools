@echo off
setlocal
title Publish ERC Hub
powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -File "%~dp0deploy\Publish-ErcHub.ps1"
if errorlevel 1 (
  echo.
  echo Publishing failed. The live copy was left in, or restored to, a safe state.
) else (
  echo.
  echo Publishing completed successfully.
)
echo.
pause
