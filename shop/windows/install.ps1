<#
  Installs Pharmaco on this computer, or updates it.

  Everything it needs is in this kit: PHP, the MariaDB database and the
  application. Nothing is downloaded, so it installs with no internet.

  It puts everything in C:\Pharmaco, creates the database as a Windows service,
  and sets the application to start by itself whenever this computer is on.
  Run it again from a newer kit to update: the books and the settings are kept.

  The same script is in both Windows kits: the ordinary one (64-bit) and the
  one for 32-bit Windows 7. Windows 7 has PowerShell 2, so nothing newer than
  that may be used here outside an "if (-not $Windows7)".
#>

$ErrorActionPreference = 'Stop'

$Kit     = Split-Path -Parent $MyInvocation.MyCommand.Path
$Target  = 'C:\Pharmaco'
$Port    = 8080
# The name the shop types instead of "localhost": http://pharmaco:8080.
# Windows is told it means this computer, in its hosts file.
$HostName = 'pharmaco'
$Address  = "http://${HostName}:$Port"
$Hosts    = "$env:SystemRoot\System32\drivers\etc\hosts"
$DbPort  = 3307
$DbName  = 'pharmaco'
$Service = 'PharmacoDB'

function Say($message) { Write-Host "`n==> $message" -ForegroundColor Cyan }

# A program that must succeed. Its own output is shown; a failure stops here.
function Run($exe, [string[]]$arguments) {
    & $exe @arguments
    if ($LASTEXITCODE -ne 0) { throw "This step failed: $exe $($arguments -join ' ')" }
}

# Windows' own tools, where failing is fine (the thing was simply not there).
function Quietly($command) { cmd /c "$command >nul 2>&1" | Out-Null }

# A MariaDB program: the older one in the Windows 7 kit has only the old names.
function MariaTool($name, $oldName) {
    if (Test-Path "$Maria\$name.exe") { "$Maria\$name.exe" } else { "$Maria\$oldName.exe" }
}

# Which kit this is, and what it is being installed on.
$Kit32    = Test-Path "$Kit\runtime\vc_redist.x86.exe"
$Is64     = ($env:PROCESSOR_ARCHITECTURE -ne 'x86') -or [bool]$env:PROCESSOR_ARCHITEW6432
$Os       = [Environment]::OSVersion
$Windows7 = $Os.Version -lt [Version]'6.2'

# Windows 7 has no PowerShell commands for scheduled tasks, so there the task
# is described in a file and handed to Windows' own schtasks.
function Register-OldTask($name, $program, $triggers, $settings) {
    $file = "$Target\task.xml"
    Set-Content -Path $file -Encoding Unicode -Value @"
<?xml version="1.0" encoding="UTF-16"?>
<Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
  <Triggers>$triggers</Triggers>
  <Principals>
    <Principal id="Author"><UserId>S-1-5-18</UserId><RunLevel>HighestAvailable</RunLevel></Principal>
  </Principals>
  <Settings>
    <MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>
    <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>
    <StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>
    <StartWhenAvailable>true</StartWhenAvailable>
    $settings
  </Settings>
  <Actions Context="Author"><Exec><Command>$program</Command></Exec></Actions>
</Task>
"@
    Run 'schtasks.exe' @('/Create', '/F', '/TN', $name, '/XML', $file)
    Remove-Item $file -Force
}

try {
    if (-not (Test-Path "$Kit\app\artisan") -or -not (Test-Path "$Kit\runtime\php\php.exe")) {
        throw "The 'app' and 'runtime' folders must be beside this installer. Unzip the whole kit first, then run it from there."
    }

    # Said before anything is changed, rather than by a program failing to start.
    if (-not $Kit32 -and (-not $Is64 -or $Windows7)) {
        throw 'This kit is for 64-bit Windows 10 and 11, and this computer has an older or 32-bit Windows. Use the other kit instead: pharmaco-shop-windows7-32bit.zip'
    }
    if ($Os.Version -lt [Version]'6.1' -or ($Windows7 -and $Os.ServicePack -notmatch 'Service Pack 1')) {
        throw 'Pharmaco needs Windows 7 with Service Pack 1, or newer. Install Service Pack 1 from Windows Update, then run this again.'
    }

    $Updating = Test-Path "$Target\app\.env"
    $Php      = "$Target\runtime\php\php.exe"
    $Maria    = "$Target\runtime\mariadb\bin"

    Say $(if ($Updating) { "Updating Pharmaco in $Target" } else { "Installing Pharmaco into $Target" })

    # Not running while its files are replaced.
    Quietly 'schtasks /End /TN "Pharmaco Server"'
    # Ending the task can leave the server itself behind, still holding the
    # port and the old settings (and one started by hand in a window is not
    # the task's at all), so every PHP that is Pharmaco's own is stopped.
    Get-Process php -ErrorAction SilentlyContinue | Where-Object { $_.Path -like "$Target\*" } | Stop-Process -Force -ErrorAction SilentlyContinue

    Say 'Installing the Microsoft runtime that PHP needs'
    $Redist = $(if ($Kit32) { 'vc_redist.x86.exe' } else { 'vc_redist.x64.exe' })
    $setup = Start-Process "$Kit\runtime\$Redist" -ArgumentList '/install', '/quiet', '/norestart' -Wait -PassThru
    # 1638: a newer one is already here. 3010 and 1641: done, after a restart.
    if (@(0, 1638, 1641, 3010) -notcontains $setup.ExitCode) {
        throw "The Microsoft runtime could not be installed (code $($setup.ExitCode)). Restart this computer, install any waiting Windows updates, then run this again."
    }

    Say 'Copying files'
    New-Item -ItemType Directory -Force -Path $Target, "$Target\logs" | Out-Null

    # No database service means an earlier attempt stopped before there were any
    # books. The programs it left may be from the wrong kit, so they are replaced.
    if ((Test-Path "$Target\runtime") -and -not (Get-Service -Name $Service -ErrorAction SilentlyContinue)) {
        Remove-Item "$Target\runtime" -Recurse -Force
    }

    if (-not (Test-Path $Php)) {
        robocopy "$Kit\runtime" "$Target\runtime" /E /NFL /NDL /NJH /NJS /NP | Out-Null
        if ($LASTEXITCODE -ge 8) { throw 'The programs could not be copied.' }
    }

    # The settings and everything the shop has stored stay as they are.
    robocopy "$Kit\app" "$Target\app" /MIR /XF .env /XD "$Kit\app\storage" "$Target\app\storage" /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw 'The application could not be copied.' }

    if (-not (Test-Path "$Target\app\storage")) {
        robocopy "$Kit\app\storage" "$Target\app\storage" /E /NFL /NDL /NJH /NJS /NP | Out-Null
    }

    Copy-Item "$Kit\set-env.php" "$Target\set-env.php" -Force
    # Pharmaco's icon, for the desktop and Start menu shortcuts.
    Copy-Item "$Kit\Pharmaco.ico" "$Target\Pharmaco.ico" -Force

    # The certificates PHP checks a secure site against. Copied every time, so
    # an installation made from an older kit gets them on its next update.
    Copy-Item "$Kit\runtime\cacert.pem" "$Target\runtime\cacert.pem" -Force

    # PHP's settings: the extensions the application uses, and room for uploads.
    # A 32-bit program has far less room for the code kept ready in memory.
    $Opcache = $(if ($Kit32) { 96 } else { 192 })
    $ini = Get-Content "$Target\runtime\php\php.ini-production"
    $ini += @(
        '', '; --- added by the Pharmaco installer ---',
        'extension_dir = "ext"',
        'extension=curl', 'extension=fileinfo', 'extension=gd', 'extension=intl', 'extension=mbstring',
        'extension=openssl', 'extension=pdo_mysql', 'extension=sodium', 'extension=zip',
        'memory_limit = 512M', 'upload_max_filesize = 64M', 'post_max_size = 64M', 'max_execution_time = 300',
        "curl.cainfo = `"$Target\runtime\cacert.pem`"", "openssl.cafile = `"$Target\runtime\cacert.pem`"",
        # Keeps the application's code ready in memory instead of reading and
        # preparing every file again for every page: the difference between a
        # page in seconds and a page at once.
        'zend_extension=opcache', 'opcache.enable=1', 'opcache.enable_cli=0', "opcache.memory_consumption=$Opcache",
        'opcache.interned_strings_buffer=16', 'opcache.max_accelerated_files=20000', 'opcache.revalidate_freq=60',
        'realpath_cache_size=4096K', 'realpath_cache_ttl=600'
    )
    Set-Content -Path "$Target\runtime\php\php.ini" -Value $ini -Encoding ASCII

    # --- the database --------------------------------------------------------
    if (-not (Get-Service -Name $Service -ErrorAction SilentlyContinue)) {
        Say 'Creating the database'
        $DbPassword = -join ((48..57) + (97..122) | Get-Random -Count 24 | ForEach-Object { [char]$_ })
        Run (MariaTool 'mariadb-install-db' 'mysql_install_db') @("--datadir=$Target\data", "--service=$Service", "--port=$DbPort", "--password=$DbPassword")
    } elseif ($Updating) {
        $line = Get-Content "$Target\app\.env" | Where-Object { $_ -match '^DB_PASSWORD=' } | Select-Object -First 1
        $DbPassword = ($line -replace '^DB_PASSWORD=', '').Trim('"')
    } else {
        throw "A database service called $Service is already on this computer but Pharmaco's settings are not. Remove the service (sc delete $Service) and the folder $Target\data, then run this again."
    }

    Start-Service -Name $Service

    $ready = $false
    foreach ($try in 1..30) {
        # Through cmd: PowerShell would take "not ready yet" for a failure and stop.
        Quietly "$(MariaTool 'mariadb-admin' 'mysqladmin') -u root -p$DbPassword -h 127.0.0.1 -P $DbPort ping"
        if ($LASTEXITCODE -eq 0) { $ready = $true; break }
        Start-Sleep -Seconds 1
    }
    if (-not $ready) { throw 'The database did not start.' }

    Run (MariaTool 'mariadb' 'mysql') @('-u', 'root', "-p$DbPassword", '-h', '127.0.0.1', '-P', "$DbPort", '-e', "CREATE DATABASE IF NOT EXISTS $DbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")

    # --- the application's settings -----------------------------------------
    Set-Location "$Target\app"

    if (-not $Updating) {
        # The first (back office) login is built in. It is not asked for and
        # not shown here, so it is never on the screen in front of the shop's staff.
        Write-Host "`nTo keep a read-only copy online, paste the two values from the platform's back office (Shop copies)."
        Write-Host 'Leave both empty to set that up later.'
        $PushUrl   = Read-Host 'MIRROR_PUSH_URL'
        $PushToken = Read-Host 'MIRROR_PUSH_TOKEN'

        Run $Php @("$Target\set-env.php", "$Target\app",
            'APP_ENV=production', 'APP_DEBUG=false', "APP_URL=$Address", 'LOG_LEVEL=warning',
            'DB_HOST=127.0.0.1', "DB_PORT=$DbPort", "DB_DATABASE=$DbName", 'DB_USERNAME=root', "DB_PASSWORD=$DbPassword",
            "MIRROR_PUSH_URL=$PushUrl", "MIRROR_PUSH_TOKEN=$PushToken")

        Run $Php @('artisan', 'key:generate', '--force', '--no-interaction')
    }

    # Marks this installation as a shop's own computer (also on an update
    # from a kit made before the mark existed), and gives it its own address
    # (an update from a kit that used http://localhost moves it across).
    Run $Php @("$Target\set-env.php", "$Target\app", 'PHARMACO_SHOP=true', "APP_URL=$Address")

    # --- its own name: http://pharmaco:8080 ----------------------------------
    # One line in Windows' hosts file says "pharmaco" is this computer. Written
    # once; a line already there is left alone. localhost goes on working too.
    Say "Naming this computer '$HostName' for the browser"
    $lines = @(Get-Content -Path $Hosts -ErrorAction SilentlyContinue)
    if (-not ($lines | Where-Object { $_ -match "^\s*127\.0\.0\.1\s+$HostName(\s|$)" })) {
        Add-Content -Path $Hosts -Encoding ASCII -Value "`r`n127.0.0.1`t$HostName`t# Pharmaco"
        Quietly 'ipconfig /flushdns'
    }

    Say 'Preparing the books'
    Run $Php @('artisan', 'migrate', '--force', '--no-interaction')
    # Quietly: what it would print includes the first login's email.
    if (-not $Updating) { Run $Php @('artisan', 'db:seed', '--force', '--no-interaction', '--quiet') }
    Run $Php @('artisan', 'optimize:clear')
    # The routes and the screens, prepared once here rather than on every page.
    # The settings are left uncached on purpose, so a change to .env takes effect.
    Run $Php @('artisan', 'route:cache')
    Run $Php @('artisan', 'view:cache')

    # --- start by itself -----------------------------------------------------
    Say 'Setting it to start with this computer'

    Set-Content -Path "$Target\run-server.bat" -Encoding ASCII -Value @(
        '@echo off', "cd /d $Target\app",
        "`"$Php`" artisan serve --host=0.0.0.0 --port=$Port >> `"$Target\logs\server.log`" 2>&1")
    Set-Content -Path "$Target\run-scheduler.bat" -Encoding ASCII -Value @(
        '@echo off', "cd /d $Target\app",
        # The server is looked for every minute and started again if it is not
        # answering: a laptop that sleeps, or a start-up that missed it, mends itself.
        "netstat -ano | findstr /c:`":$Port `" | findstr LISTENING >nul || schtasks /run /tn `"Pharmaco Server`" >nul 2>&1",
        "`"$Php`" artisan schedule:run >> `"$Target\logs\scheduler.log`" 2>&1")

    if ($Windows7) {
        # The same two tasks, port and settings as below, the Windows 7 way.
        Register-OldTask 'Pharmaco Server' "$Target\run-server.bat" `
            '<BootTrigger><Enabled>true</Enabled></BootTrigger><LogonTrigger><Enabled>true</Enabled></LogonTrigger>' `
            '<RestartOnFailure><Interval>PT1M</Interval><Count>255</Count></RestartOnFailure><ExecutionTimeLimit>PT0S</ExecutionTimeLimit>'
        $start = (Get-Date).ToString('s')
        Register-OldTask 'Pharmaco Scheduler' "$Target\run-scheduler.bat" `
            "<TimeTrigger><Repetition><Interval>PT1M</Interval></Repetition><StartBoundary>$start</StartBoundary><Enabled>true</Enabled></TimeTrigger>" `
            '<ExecutionTimeLimit>PT30M</ExecutionTimeLimit>'
        Run 'schtasks.exe' @('/Run', '/TN', 'Pharmaco Server')

        Quietly 'netsh advfirewall firewall delete rule name=Pharmaco'
        Run 'netsh.exe' @('advfirewall', 'firewall', 'add', 'rule', 'name=Pharmaco', 'dir=in', 'action=allow', 'protocol=TCP', "localport=$Port")
    } else {
    # Never stopped for running too long, and started again if it ever stops.
    $always = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable

    Register-ScheduledTask -TaskName 'Pharmaco Server' -Force -User 'SYSTEM' -RunLevel Highest -Settings $always `
        -Action (New-ScheduledTaskAction -Execute "$Target\run-server.bat") `
        -Trigger @((New-ScheduledTaskTrigger -AtStartup), (New-ScheduledTaskTrigger -AtLogOn)) | Out-Null

    # Once a minute: the application decides what is due (sending the online copy, the nightly checks).
    $brief = New-ScheduledTaskSettingsSet -ExecutionTimeLimit (New-TimeSpan -Minutes 30) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances IgnoreNew

    Register-ScheduledTask -TaskName 'Pharmaco Scheduler' -Force -User 'SYSTEM' -RunLevel Highest -Settings $brief `
        -Action (New-ScheduledTaskAction -Execute "$Target\run-scheduler.bat") `
        -Trigger (New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 1)) | Out-Null

    Start-ScheduledTask -TaskName 'Pharmaco Server'

    # Other computers in the shop reach it over the network.
    Get-NetFirewallRule -DisplayName 'Pharmaco' -ErrorAction SilentlyContinue | Remove-NetFirewallRule
    New-NetFirewallRule -DisplayName 'Pharmaco' -Direction Inbound -Protocol TCP -LocalPort $Port -Action Allow | Out-Null
    }

    # --- Pharmaco as an application of its own --------------------------------
    # The shortcuts open Pharmaco in a window of its own: the browser in app
    # mode (--app), so there is no address bar, no tabs and no browser menus,
    # and Pharmaco's icon on the desktop, in the Start menu and on the
    # taskbar. It is the same Laravel application at $Address underneath.
    #
    # Each window keeps a profile folder of its own: it is a separate program
    # on the taskbar, apart from anyone's own browsing, and the device chip
    # remembers this computer's name in it.
    #
    # The till's window is also started with --kiosk-printing, so Print sends
    # the slip straight to the default printer with no preview. Only a
    # browser started fresh with that switch does it, hence its own profile.
    #
    # Edge is on every Windows 10 and 11 computer; Chrome is used if it is
    # there, as it was before.
    $Browser = @(
        "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
        "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
        "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe",
        "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe",
        "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe"
    ) | Where-Object { $_ -and (Test-Path $_) } | Select-Object -First 1

    $Desktop   = "$env:PUBLIC\Desktop"
    $StartMenu = "$env:ProgramData\Microsoft\Windows\Start Menu\Programs\Pharmaco"
    New-Item -ItemType Directory -Force -Path $StartMenu | Out-Null

    # What earlier kits put on the desktop: a plain web link, and the till
    # shortcut under its older name.
    Remove-Item "$Desktop\Pharmaco.url", "$Desktop\Pharmaco Till (prints directly).lnk" -Force -ErrorAction SilentlyContinue

    function New-Shortcut($path, $arguments, $description) {
        $link = (New-Object -ComObject WScript.Shell).CreateShortcut($path)
        $link.TargetPath = $Browser
        $link.Arguments = $arguments
        $link.WorkingDirectory = $Target
        $link.IconLocation = "$Target\Pharmaco.ico,0"
        $link.Description = $description
        $link.Save()
    }

    if ($Browser) {
        $App  = "--app=$Address --user-data-dir=`"$Target\app-browser`" --no-first-run --start-maximized"
        $Till = "--app=$Address --kiosk-printing --user-data-dir=`"$Target\till-browser`" --no-first-run --start-maximized"

        foreach ($folder in @($Desktop, $StartMenu)) {
            New-Shortcut "$folder\Pharmaco.lnk" $App 'Pharmaco'
            New-Shortcut "$folder\Pharmaco Till.lnk" $Till 'Pharmaco at the counter: slips print straight to the default printer'
        }
    } else {
        # No Edge or Chrome at all (very unusual): a plain link, opened by
        # whatever browser this computer has.
        Set-Content -Path "$Desktop\Pharmaco.url" -Encoding ASCII -Value @('[InternetShortcut]', "URL=$Address", "IconFile=$Target\Pharmaco.ico", 'IconIndex=0')
        Copy-Item "$Desktop\Pharmaco.url" "$StartMenu\Pharmaco.url" -Force
    }

    $found = $(if ($Windows7) {
        Get-WmiObject Win32_NetworkAdapterConfiguration -Filter 'IPEnabled=TRUE' | ForEach-Object { $_.IPAddress }
    } else {
        Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue | ForEach-Object { $_.IPAddress }
    })
    $addresses = @($found | Where-Object { $_ -match '^\d+\.\d+\.\d+\.\d+$' -and $_ -notmatch '^(127\.|169\.254\.)' } | ForEach-Object { "http://${_}:$Port" })

    Start-Sleep -Seconds 4

    Write-Host "`nPharmaco is $(if ($Updating) { 'updated' } else { 'installed' })." -ForegroundColor Green
    Write-Host "  To open it:             the Pharmaco icon on the desktop or in the Start menu (it opens in its own window)"
    if (-not $Browser) { Write-Host "  Install Google Chrome, then run this installer again: Internet Explorer cannot show Pharmaco." -ForegroundColor Yellow }
    if ($Browser) { Write-Host "  At the counter:         the Pharmaco Till icon prints slips with no preview; make the slip printer the default printer." }
    Write-Host "  On this computer:       $Address   (http://localhost:$Port works too)"
    Write-Host "  From other computers:   $($addresses -join '   or   ')"
    Write-Host "                          (for the same icon and window there: copy this kit to that computer and double-click"
    Write-Host "                           'Add Pharmaco to this computer', then type this computer's address)"
    Write-Host "  Sign in at:             $Address/back-office/login"
    Write-Host "`nThe books are in $Target\data. Backups are written to $Target\app\storage\app\private\mirror\out"

    # Opened through Explorer, so the window runs as the person signed in to
    # Windows and not as the administrator this installer runs as (a profile
    # folder made by an administrator's browser is not theirs to write).
    if ($Browser) {
        Start-Process explorer.exe "`"$StartMenu\Pharmaco.lnk`""
    } else {
        Start-Process $Address
    }
}
catch {
    Write-Host "`nSTOPPED: $($_.Exception.Message)" -ForegroundColor Red
    Write-Host 'Nothing else was changed after this point. Fix the cause and run the installer again.'
    exit 1
}
