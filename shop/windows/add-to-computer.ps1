<#
  Puts Pharmaco on another computer in the shop: the same icon and window
  the main computer has, opening the main computer's Pharmaco over the shop's
  network. Nothing is installed: no PHP, no database, no books. This computer
  only opens the main one.

  Run by "Add Pharmaco to this computer.bat". No administrator rights are
  needed: the shortcuts go on this person's own desktop and Start menu.

  A browser opens Pharmaco in a window of its own (--app), exactly as on the
  main computer: no address bar, no tabs, Pharmaco's icon on the taskbar.
  "Install app" in the browser's own menu is not offered for an address that
  is plain http and not this computer, which is why this script exists.
#>

$ErrorActionPreference = 'Stop'
# Not $PSScriptRoot, nor Invoke-WebRequest below: Windows 7 has neither.
$Kit = Split-Path -Parent $MyInvocation.MyCommand.Path
$Port = 8080

Write-Host ''
Write-Host 'Add Pharmaco to this computer' -ForegroundColor Green
Write-Host 'This computer will open Pharmaco from the shop''s main computer, over the network.'
Write-Host 'The main computer prints its address when Pharmaco is installed, for example 192.168.1.20'
Write-Host ''

# The main computer's address, as typed: 192.168.1.20, 192.168.1.20:8080 or
# http://192.168.1.20:8080 all mean the same.
do {
    $typed = (Read-Host 'Address of the main computer').Trim()
} while ($typed -eq '')

$typed = $typed -replace '^\s*https?://', '' -replace '/.*$', ''
if ($typed -notmatch ':\d+$') { $typed = "${typed}:$Port" }
$Address = "http://$typed"

# Checked before anything is made, so a mistyped address is said at once.
try {
    $request = [Net.WebRequest]::Create("$Address/login")
    $request.Timeout = 8000
    $request.GetResponse().Close()
    Write-Host "Found Pharmaco at $Address" -ForegroundColor Green
} catch {
    Write-Host ''
    Write-Host "Pharmaco did not answer at $Address." -ForegroundColor Yellow
    Write-Host '  Check that the main computer is on, that Pharmaco is open on it, that this computer'
    Write-Host '  is on the same network, and that the address is right.'
    $go = Read-Host 'Make the shortcuts anyway? (y/n)'
    if ($go -notmatch '^[yY]') { exit 1 }
}

# Where this computer keeps Pharmaco's icon and the windows' own profiles:
# the person's own folder, so nothing needs administrator rights.
$Home_ = Join-Path $env:LOCALAPPDATA 'Pharmaco'
New-Item -ItemType Directory -Force -Path $Home_ | Out-Null
Copy-Item (Join-Path $Kit 'Pharmaco.ico') (Join-Path $Home_ 'Pharmaco.ico') -Force

# Edge is on every Windows 10 and 11 computer; Chrome is used if it is there,
# as on the main computer.
$Browser = @(
    "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
    "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
    "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe",
    "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe",
    "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe"
) | Where-Object { $_ -and (Test-Path $_) } | Select-Object -First 1

$Desktop   = [Environment]::GetFolderPath('Desktop')
$StartMenu = Join-Path ([Environment]::GetFolderPath('Programs')) 'Pharmaco'
New-Item -ItemType Directory -Force -Path $StartMenu | Out-Null

function New-Shortcut($path, $arguments, $description) {
    $link = (New-Object -ComObject WScript.Shell).CreateShortcut($path)
    $link.TargetPath = $Browser
    $link.Arguments = $arguments
    $link.WorkingDirectory = $Home_
    $link.IconLocation = "$Home_\Pharmaco.ico,0"
    $link.Description = $description
    $link.Save()
}

if ($Browser) {
    # The same two windows as the main computer: Pharmaco, and the till,
    # which prints slips straight to the default printer with no preview.
    $App  = "--app=$Address --user-data-dir=`"$Home_\app-browser`" --no-first-run --start-maximized"
    $Till = "--app=$Address --kiosk-printing --user-data-dir=`"$Home_\till-browser`" --no-first-run --start-maximized"

    foreach ($folder in @($Desktop, $StartMenu)) {
        New-Shortcut "$folder\Pharmaco.lnk" $App 'Pharmaco, from the main computer'
        New-Shortcut "$folder\Pharmaco Till.lnk" $Till 'Pharmaco at the counter: slips print straight to the default printer'
    }
} else {
    # No Edge or Chrome at all (very unusual): a plain link with the icon.
    $url = @('[InternetShortcut]', "URL=$Address", "IconFile=$Home_\Pharmaco.ico", 'IconIndex=0')
    Set-Content -Path "$Desktop\Pharmaco.url" -Encoding ASCII -Value $url
    Set-Content -Path "$StartMenu\Pharmaco.url" -Encoding ASCII -Value $url
}

Write-Host ''
Write-Host 'Done.' -ForegroundColor Green
Write-Host "  Pharmaco and Pharmaco Till are on the desktop and in the Start menu, opening $Address"
if ($Browser) { Write-Host '  At a counter, use Pharmaco Till: slips print with no preview. Make the slip printer the default printer.' }
Write-Host '  To pin it: right-click the icon on the desktop -> Pin to taskbar.'
Write-Host '  If the main computer''s address changes, run this again with the new one.'
Write-Host '  (Give the main computer a fixed address on the router so it does not.)'

if ($Browser) { Start-Process "$Desktop\Pharmaco.lnk" }
