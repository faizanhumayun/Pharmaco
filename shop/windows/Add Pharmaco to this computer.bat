@echo off
rem Puts Pharmaco on another computer in the shop: the same icon and window as
rem the main computer, opening the main computer over the network. Double-click
rem to run. Nothing is installed and no administrator rights are needed.

powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0add-to-computer.ps1"
echo.
pause
