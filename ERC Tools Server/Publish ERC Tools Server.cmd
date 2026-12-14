@echo off
setlocal
title Publish ERC Tools Server
powershell.exe -NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "%~dp0deploy\Publish-ErcToolsServer.ps1" %*
exit /b %errorlevel%
