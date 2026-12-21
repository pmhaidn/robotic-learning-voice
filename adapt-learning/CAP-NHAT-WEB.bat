@echo off
chcp 65001 >nul
title Dua web TOAN THICH UNG len hosting
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0CAP-NHAT-WEB.ps1" %*
echo.
pause
