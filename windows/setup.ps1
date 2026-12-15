<#
  Wrecklog on Windows Server (2019/2022/2025): IIS + PHP + scheduled tasks.
  Run in PowerShell as Administrator, from the wrecklog folder:
      powershell -ExecutionPolicy Bypass -File .\windows\setup.ps1
  Before running: PHP 8.3 (x64, Non Thread Safe) unzipped to C:\php, and the Visual C++ 2015-2022 x64 runtime installed.
  Safe to run again: it updates what is already there.
  -Unattended: no questions, the site keeps the port it has, and the output goes to data\logs\setup.log. Wrecklog
  runs it this way by itself (as SYSTEM) after an update that changes this file, so nobody has to.
#>
param(
    [string]$Root = (Resolve-Path "$PSScriptRoot\..").Path,
    [string]$Php  = "C:\php",
    [int]$Port    = 8080,
    [string]$SiteUrl = "https://kb.gurista.co.uk",
    [switch]$NoPrompt,   # don't ask for settings; fill in src\config.php yourself
    [switch]$Unattended  # run by Wrecklog after an update: no questions, keep the site's port, write a log
)
$ErrorActionPreference = "Stop"
function Step($t) { Write-Host "`n== $t" -ForegroundColor Cyan }
if ($Unattended) {
    $NoPrompt = $true
    New-Item -ItemType Directory -Force -Path "$Root\data\logs" | Out-Null
    Start-Transcript -Path "$Root\data\logs\setup.log" -Force | Out-Null
    Write-Host "Run by Wrecklog after an update, $(Get-Date -Format 'yyyy-MM-dd HH:mm')"
}

if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw "Run this in PowerShell opened with 'Run as administrator'."
}
if (-not (Test-Path "$Php\php-cgi.exe")) { throw "PHP not found in $Php. Unzip PHP 8.3 x64 Non Thread Safe there first (see the guide)." }
if (-not (Test-Path "$Root\public\index.php")) { throw "This doesn't look like the wrecklog folder: $Root" }

Step "IIS with CGI (FastCGI) support"
Install-WindowsFeature -Name Web-Server, Web-CGI, Web-Default-Doc, Web-Static-Content, Web-Http-Errors, Web-Mgmt-Console | Out-Null

Step "IIS URL Rewrite (clean page addresses like /kill/123)"
if (Test-Path "$env:windir\system32\inetsrv\rewrite.dll") { Write-Host "  Already installed." }
else {
    $msi = Join-Path $env:TEMP 'rewrite_amd64_en-US.msi'
    Invoke-WebRequest 'https://download.microsoft.com/download/1/2/8/128E2E22-C1B9-44A4-BE2A-5859ED1D4592/rewrite_amd64_en-US.msi' -OutFile $msi
    $rc = (Start-Process msiexec.exe -ArgumentList "/i `"$msi`" /qn /norestart" -Wait -PassThru).ExitCode
    if ($rc -ne 0 -and $rc -ne 3010) { throw "URL Rewrite didn't install (msiexec exit code $rc). Install it from https://www.iis.net/downloads/microsoft/url-rewrite and run this again." }
    Write-Host "  Installed." -ForegroundColor Green
}

Step "php.ini"
$ini = "$Php\php.ini"
if (-not (Test-Path $ini)) { Copy-Item "$Php\php.ini-production" $ini }
if (-not (Test-Path "$Php\cacert.pem")) {
    # certificate list so PHP can make HTTPS calls to ESI, zKillboard and EVE Ref
    Invoke-WebRequest -UseBasicParsing -Uri "https://curl.se/ca/cacert.pem" -OutFile "$Php\cacert.pem"
}
$text = Get-Content $ini -Raw
foreach ($ext in "curl","openssl","mbstring","pdo_sqlite","sqlite3","bz2","fileinfo","gd") {
    $text = $text -replace "(?m)^;\s*extension\s*=\s*$ext\s*$", "extension=$ext"
    if ($text -notmatch "(?m)^extension\s*=\s*$ext\s*$") { $text += "`r`nextension=$ext" }
}
$set = @{
    "extension_dir" = "`"$Php\ext`""
    "curl.cainfo" = "`"$Php\cacert.pem`""
    "openssl.cafile" = "`"$Php\cacert.pem`""
    "memory_limit" = "512M"
    "max_execution_time" = "60"
    "date.timezone" = "UTC"
    "expose_php" = "Off"
    "display_errors" = "Off"
    "display_startup_errors" = "Off"
    "log_errors" = "On"
    "cgi.fix_pathinfo" = "1"
    "fastcgi.impersonate" = "1"
    "opcache.enable" = "1"
    "zend_extension" = "opcache"
}
# From PHP 8.5, OPcache is built in: loading it as an extension fails with a warning on every run
$phpId = [int](& "$Php\php.exe" -n -r "echo PHP_VERSION_ID;")
if ($phpId -ge 80500) {
    $set.Remove("zend_extension")
    $text = [regex]::Replace($text, '(?m)^[ \t]*zend_extension[ \t]*=[ \t]*"?(php_)?opcache(\.dll)?"?[ \t]*\r?\n?', '')
}
foreach ($k in $set.Keys) {
    $pattern = "(?m)^;?\s*" + [regex]::Escape($k) + "\s*=.*$"
    if ($text -match $pattern) { $text = [regex]::Replace($text, $pattern, "$k = $($set[$k])", 1) }
    else { $text += "`r`n$k = $($set[$k])" }
}
Set-Content -Path $ini -Value $text -Encoding ASCII
& "$Php\php.exe" -r "foreach (['curl','openssl','mbstring','pdo_sqlite','bz2'] as `$e) if (!extension_loaded(`$e)) { echo 'missing '.`$e.PHP_EOL; exit(1); } echo 'PHP extensions OK'.PHP_EOL;"
if ($LASTEXITCODE -ne 0) { throw "PHP is missing an extension (above). Check that $Php\ext exists and the Visual C++ runtime is installed." }

Step "IIS site 'Wrecklog' on 127.0.0.1:$Port (only the tunnel reaches it)"
Import-Module WebAdministration
# run again without -Port: the site keeps the port it was set up on (someone who used -Port 8090 keeps 8090)
if (-not $PSBoundParameters.ContainsKey('Port') -and (Test-Path "IIS:\Sites\Wrecklog")) {
    $b = (Get-WebBinding -Name "Wrecklog" -Protocol http | Select-Object -First 1).bindingInformation
    if ($b -match ':(\d+):') { $Port = [int]$Matches[1] }
}
$appcmd = "$env:windir\System32\inetsrv\appcmd.exe"
$cgi = "$Php\php-cgi.exe"
$exists = & $appcmd list config -section:system.webServer/fastCgi | Select-String -SimpleMatch $cgi
if (-not $exists) {
    & $appcmd set config -section:system.webServer/fastCgi "/+[fullPath='$cgi',maxInstances='8',instanceMaxRequests='10000',activityTimeout='120',requestTimeout='120']" /commit:apphost | Out-Null
    & $appcmd set config -section:system.webServer/fastCgi "/+[fullPath='$cgi'].environmentVariables.[name='PHP_FCGI_MAX_REQUESTS',value='10000']" /commit:apphost | Out-Null
}
if (-not (Test-Path "IIS:\AppPools\Wrecklog")) { New-WebAppPool -Name "Wrecklog" | Out-Null }
Set-ItemProperty "IIS:\AppPools\Wrecklog" -Name managedRuntimeVersion -Value ""
Set-ItemProperty "IIS:\AppPools\Wrecklog" -Name startMode -Value "AlwaysRunning"
# another program on the port stops IIS starting the site ("being used by another process"); IIS itself shows as process 4
$other = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue | Where-Object { $_.OwningProcess -ne 4 } | Select-Object -First 1
if ($other) {
    $pn = (Get-Process -Id $other.OwningProcess -ErrorAction SilentlyContinue).ProcessName
    throw "Port $Port is already in use by '$pn' (process $($other.OwningProcess)). Run the setup again with a free port, for example:  -Port 8090"
}
if (-not (Test-Path "IIS:\Sites\Wrecklog")) {
    New-Website -Name "Wrecklog" -PhysicalPath "$Root\public" -ApplicationPool "Wrecklog" -IPAddress "127.0.0.1" -Port $Port | Out-Null
} else {
    Set-ItemProperty "IIS:\Sites\Wrecklog" -Name physicalPath -Value "$Root\public"
    Set-ItemProperty "IIS:\Sites\Wrecklog" -Name bindings -Value @{ protocol = "http"; bindingInformation = "127.0.0.1:${Port}:" }
}
# PHP goes first in the handler list, ahead of IIS's catch-all static file handler
$h = & $appcmd list config "Wrecklog" -section:system.webServer/handlers | Select-String -SimpleMatch "PHP-FastCGI"
if (-not $h) {
    & $appcmd set config "Wrecklog" -section:system.webServer/handlers "/+[@start,name='PHP-FastCGI',path='*.php',verb='GET,HEAD,POST',modules='FastCgiModule',scriptProcessor='$cgi',resourceType='Either']" /commit:apphost | Out-Null
}
try { Start-Website -Name "Wrecklog" -ErrorAction Stop }
catch {
    if ((Get-Website -Name "Wrecklog").State -ne "Started") {
        throw "IIS could not start the Wrecklog site on 127.0.0.1:$Port. Another IIS site may already use that port: check IIS Manager > Sites, or run the setup again with  -Port 8090.  ($($_.Exception.Message))"
    }
}
# new php.ini settings (extensions) apply once the PHP processes behind the site restart
Restart-WebAppPool -Name "Wrecklog" -ErrorAction SilentlyContinue
Write-Host "  Site 'Wrecklog' is running on http://127.0.0.1:$Port"

Step "Folder permissions"
New-Item -ItemType Directory -Force -Path "$Root\data" | Out-Null
icacls "$Root\data" /grant "IIS_IUSRS:(OI)(CI)M" /T /Q | Out-Null
# with fastcgi.impersonate on, PHP touches files as the anonymous visitor account (IUSR), which isn't in IIS_IUSRS:
# without this, every page that writes (logins, sessions, counting) fails with "attempt to write a readonly database"
icacls "$Root\data" /grant "IUSR:(OI)(CI)M" /T /Q | Out-Null
icacls "$Root" /grant "IIS_IUSRS:(OI)(CI)RX" /Q | Out-Null

Step "Background jobs (Task Scheduler, run as SYSTEM)"
$principal = New-ScheduledTaskPrincipal -UserId "SYSTEM" -LogonType ServiceAccount -RunLevel Highest
# Each task is ended once it runs well past its own time (a hung run otherwise keeps the next ones out: a task that's
# still running is skipped), and tried again if it couldn't start. The jobs also start each other when one is late,
# and Site admin › Server has Run now, so nothing needs starting by hand.
$jobs = @(
    @{ Name = "Wrecklog feed";    Script = "cron\feed.php 55";    Every = 1;  Limit = 15 },
    @{ Name = "Wrecklog history"; Script = "cron\history.php 55"; Every = 1;  Limit = 120 },   # a downtime import runs ~55 min at a time
    @{ Name = "Wrecklog sync";    Script = "cron\sync.php";       Every = 15; Limit = 60 }
)
foreach ($j in $jobs) {
    $settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes $j.Limit) -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1) -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries
    $action = New-ScheduledTaskAction -Execute "$Php\php.exe" -Argument "$($j.Script)" -WorkingDirectory $Root
    # repeat for 10 years (each run of this script starts that again): some Windows versions repeat for only a day when no duration is given
    $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes $j.Every) -RepetitionDuration (New-TimeSpan -Days 3650)
    $boot = New-ScheduledTaskTrigger -AtStartup
    Register-ScheduledTask -TaskName $j.Name -Action $action -Trigger @($trigger, $boot) -Principal $principal -Settings $settings -Force | Out-Null
    Write-Host "  $($j.Name): every $($j.Every) min"
}

Step "Settings (src\config.php)"
$cfg = "$Root\src\config.php"
if (Test-Path $cfg) {
    Write-Host "  Already there; left as it is."
} else {
    $text = Get-Content "$Root\src\config.sample.php" -Raw
    # set one 'name' => '...' line; values are written as PHP strings
    function Set-Cfg([string]$name, [string]$value, [switch]$Number) {
        $v = if ($Number) { [string][int64]$value } else { "'" + ($value -replace "\\", "\\" -replace "'", "\'") + "'" }
        $re = [regex]"(?m)^(\s*'$name'\s*=>\s*)[^,]*,"
        $script:text = $re.Replace($script:text, [Text.RegularExpressions.MatchEvaluator]{ param($m) $m.Groups[1].Value + $v + "," }, 1)
    }
    $bytes = New-Object byte[] 32
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    Set-Cfg 'app_key' (($bytes | ForEach-Object { $_.ToString('x2') }) -join '')
    Set-Cfg 'site_url' $SiteUrl.TrimEnd('/')
    Set-Cfg 'owner_id' '825291091' -Number
    if (-not $NoPrompt) {
        Write-Host "  A few answers for src\config.php. They are written on this server only. Press Enter to skip one and fill it in later."
        $a = Read-Host "  Public address [$SiteUrl]";                         if ($a) { Set-Cfg 'site_url' $a.Trim().TrimEnd('/') }
        $a = Read-Host "  EVE application Client ID";                         if ($a) { Set-Cfg 'eve_client_id' $a.Trim() }
        $sec = Read-Host "  EVE application Secret Key (hidden)" -AsSecureString
        $a = [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec)); if ($a) { Set-Cfg 'eve_client_secret' $a.Trim() }
        $a = Read-Host "  Contact for CCP and zKillboard (email or character name)"; if ($a) { Set-Cfg 'contact' $a.Trim() }
        $a = Read-Host "  Character ID that owns Site admin [825291091]";      if ($a -match '^\d+$') { Set-Cfg 'owner_id' $a -Number }
    }
    # UTF-8 without a byte order mark: PHP would send a BOM ahead of every page
    [IO.File]::WriteAllText($cfg, $text, (New-Object Text.UTF8Encoding $false))
    Write-Host "  Created, with a new random app_key." -ForegroundColor Green
}

Step "Check"
try {
    $r = Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:$Port/api.php?a=me" -TimeoutSec 20
    Write-Host "  Site answers on http://127.0.0.1:$Port ($($r.StatusCode))" -ForegroundColor Green
} catch { Write-Host "  The site did not answer on http://127.0.0.1:$Port yet: $($_.Exception.Message)" -ForegroundColor Yellow }
Push-Location $Root
& "$Php\php.exe" "cron\check.php"
Pop-Location
if ($Unattended) { Stop-Transcript | Out-Null; return }
Write-Host "`nNext: point the Cloudflare tunnel at http://127.0.0.1:$Port (see WINDOWS-SERVER.md), then run the check again any time:" -ForegroundColor Green
Write-Host "  $Php\php.exe $Root\cron\check.php"
