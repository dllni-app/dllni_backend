param([string]$RunId = (Get-Date -Format 'yyyyMMdd-HHmmss'), [string[]]$Only)
$ErrorActionPreference = 'Stop'
$workspace = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
$logs = Join-Path $workspace ('Dllni_backend\storage\logs\wp08-builds-' + $RunId)
if (Test-Path $logs) { throw 'Build evidence directory already exists' }
$null = New-Item -ItemType Directory -Path $logs
$apps = @('dllni-user-app','dllni_cleaning_owner_app','dllni_supervisor_app','dllni_resturant_owner_app','dllni_supermarket_owner_app','delievery_app_new')
if ($Only) {
    if ($Only.Where({$_ -notin $apps}).Count -gt 0) { throw 'Unknown application' }
    $apps = @($apps | Where-Object {$_ -in $Only})
}
# Constrain Gradle in this process only, rather than change repository settings.
$env:GRADLE_OPTS = '-Dorg.gradle.jvmargs="-Xmx1536m -XX:MaxMetaspaceSize=512m -XX:ReservedCodeCacheSize=256m" -Dorg.gradle.workers.max=1 -Dorg.gradle.daemon=false'
$results = @()
foreach ($repo in $apps) {
    Set-Location -LiteralPath (Join-Path $workspace $repo)
    $out = Join-Path $logs ($repo + '.log')
    $err = Join-Path $logs ($repo + '.err')
    $apk = Join-Path (Get-Location) 'build\app\outputs\flutter-apk\app-debug.apk'
    $started = [DateTime]::UtcNow
    $base = 'http://10.0.2.2:8000'
    $args = @('build','apk','--debug','--no-pub')
    if ($repo -eq 'delievery_app_new') {
        $args += @("--dart-define=API_BASE_URL=$base/api/v1","--dart-define=DRIVER_API_BASE_URL=$base/api/v1/delivery/driver")
    } else {
        $args += "--dart-define=API_BASE_URL=$base"
    }
    if ($repo -eq 'dllni-user-app') {
        $args += @('--dart-define=SHAM_CASH_CUSTOMER_UI=true','--dart-define=ENABLE_CLEANING_V3_RENDERER=true')
    }
    Write-Output ('BUILD START ' + $repo)
    # Windows PowerShell treats native stderr warnings as terminating
    # errors when ErrorActionPreference=Stop. Capture real process status.
    $flutter = (Get-Command flutter.bat -ErrorAction Stop).Source
    $command = '/d /s /c ""' + $flutter + '" ' + ($args -join ' ') + '"'
    $process = Start-Process -FilePath $env:ComSpec -ArgumentList $command -WorkingDirectory (Get-Location).Path -RedirectStandardOutput $out -RedirectStandardError $err -WindowStyle Hidden -PassThru
    $null = $process.Handle
    $process.WaitForExit()
    $exitCode = $process.ExitCode
    $file = Get-Item -LiteralPath $apk -ErrorAction SilentlyContinue
    $fresh = $exitCode -eq 0 -and $file -and $file.LastWriteTimeUtc -ge $started.AddSeconds(-2)
    $results += [pscustomobject]@{
        repo = $repo; exitCode = $exitCode; freshApk = [bool]$fresh
        path = if ($fresh) { $file.FullName } else { $null }
        bytes = if ($fresh) { $file.Length } else { $null }
        sha256 = if ($fresh) { (Get-FileHash -Algorithm SHA256 $apk).Hash } else { $null }
    }
    ConvertTo-Json -InputObject @($results) -Depth 4 | Set-Content -LiteralPath (Join-Path $logs 'manifest.json') -Encoding UTF8
    Write-Output ('BUILD RESULT ' + $repo + ' exit=' + $exitCode + ' fresh=' + $fresh)
}
if ($results.Where({!$_.freshApk}).Count -gt 0) { exit 1 }
exit 0
