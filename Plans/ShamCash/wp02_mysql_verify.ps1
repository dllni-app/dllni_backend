# WP-02, WP-03 or WP-04 tests. Creates a disposable, password-protected loopback MySQL
# instance with its own datadir and port. Never changes the configured QA DB.
param([switch]$Commerce,[switch]$BaselineSchema,[switch]$Cleaning,[switch]$Refunds)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$base = 'C:\laragon\bin\mysql\mysql-8.4.7-winx64'
$bin = Join-Path $base 'bin'
$port = if ($Commerce) { 33318 } else { 33317 }
$database = if ($Commerce) { 'shamcash_wp03_test' } else { 'shamcash_wp02_test' }
if (Test-Path (Join-Path $root 'bootstrap\cache\config.php')) { throw 'BLOCKED: cached Laravel config' }
if ($BaselineSchema -and !$Commerce) { throw 'BaselineSchema is only for WP-03' }
if ($Cleaning -and !$Commerce) { throw 'Cleaning requires the isolated Commerce schema runner' }
if ($Refunds -and (!$Commerce -or $Cleaning)) { throw 'Refunds requires the isolated Commerce schema runner alone' }
if (Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) { throw 'BLOCKED: ephemeral port already in use' }
if (!(Test-Path (Join-Path $bin 'mysqld.exe'))) { throw 'BLOCKED: MySQL binary missing' }
$temp = Join-Path ([IO.Path]::GetTempPath()) ('dllni-shamcash-wp02-' + [guid]::NewGuid().ToString('N'))
$data = Join-Path $temp 'data'
$null = New-Item -ItemType Directory -Path $temp
$server = $null
$code = 1
$password = 'wp02_' + [guid]::NewGuid().ToString('N')
try {
    if ($BaselineSchema) {
        Set-Location -LiteralPath $root
        $fixture = Join-Path $temp 'schema-only.json'
        & php -d xdebug.mode=off Plans/ShamCash/wp03_schema_fixture.php export $fixture
        if ($LASTEXITCODE -ne 0) { throw 'Local read-only schema export failed' }
    }
    Write-Output 'Initializing isolated MySQL datadir'
    $init = Start-Process -FilePath (Join-Path $bin 'mysqld.exe') -ArgumentList @('--no-defaults','--initialize-insecure',(' --basedir="' + $base + '"').Trim(),(' --datadir="' + $data + '"').Trim(),'--console') -RedirectStandardOutput (Join-Path $temp 'init.out') -RedirectStandardError (Join-Path $temp 'init.err') -PassThru -WindowStyle Hidden
    $null = $init.Handle
    if (!$init.WaitForExit(90000)) { Stop-Process -Id $init.Id -Force; throw 'MySQL initialization timed out' }
    $init.Refresh()
    $initLog = Get-Content -LiteralPath (Join-Path $temp 'init.err') -Raw
    # Some Windows process wrappers lose ExitCode despite a completed process.
    # In that case require the initialization completion marker, system schema,
    # and no error. Server identity and authentication are checked next.
    if (($null -ne $init.ExitCode -and $init.ExitCode -ne 0) -or !(Test-Path (Join-Path $data 'mysql.ibd')) -or $initLog -notmatch 'MySQL Server Initialization - end' -or $initLog -match '\[ERROR\]') {
        Write-Output ('Initialization exit code: ' + $init.ExitCode)
        Get-Content -LiteralPath (Join-Path $temp 'init.err') -Tail 12 | ForEach-Object { $_.Replace($password,'[redacted]') }
        throw 'MySQL initialization failed'
    }
    $initSql = Join-Path $temp 'startup.sql'
    @("ALTER USER 'root'@'localhost' IDENTIFIED BY '$password';", "CREATE DATABASE $database CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;") | Set-Content -LiteralPath $initSql -Encoding ascii
    # This datadir is generated and discarded by this script. Avoid per-commit
    # disk flushes during hundreds of migrations; transaction locking and FK
    # enforcement remain enabled. This is not crash-durability certification.
    $server = Start-Process -FilePath (Join-Path $bin 'mysqld.exe') -ArgumentList @('--no-defaults',('--basedir="' + $base + '"'),('--datadir="' + $data + '"'),('--port=' + $port),'--bind-address=127.0.0.1','--mysqlx=0','--skip-log-bin','--innodb-flush-log-at-trx-commit=2','--innodb-doublewrite=OFF',('--init-file="' + $initSql + '"'),'--console') -RedirectStandardOutput (Join-Path $temp 'server.out') -RedirectStandardError (Join-Path $temp 'server.err') -PassThru -WindowStyle Hidden
    $env:MYSQL_PWD = $password
    $ready = $false
    for ($i = 0; $i -lt 40; $i++) {
        if ($server.HasExited) { throw 'Isolated MySQL server exited' }
        & (Join-Path $bin 'mysqladmin.exe') --protocol=tcp --host=127.0.0.1 "--port=$port" --user=root --silent ping 2>$null | Out-Null
        if ($LASTEXITCODE -eq 0) {
            $identity = & (Join-Path $bin 'mysql.exe') --protocol=tcp --host=127.0.0.1 "--port=$port" --user=root "--database=$database" --batch --raw --skip-column-names -e 'SELECT @@datadir' 2>$null
            if ($LASTEXITCODE -eq 0 -and $identity) {
                $actual = ([string]$identity).Trim().TrimEnd('\','/').Replace('\','/').ToLowerInvariant()
                $expected = $data.TrimEnd('\','/').Replace('\','/').ToLowerInvariant()
                if ($actual -ne $expected) { throw 'BLOCKED: isolated datadir mismatch' }
                $ready = $true
                break
            }
        }
        Start-Sleep -Seconds 1
    }
    if (!$ready) { throw 'Isolated MySQL did not become ready' }
    Remove-Item -LiteralPath $initSql -Force
    Write-Output 'Verified disposable MySQL server identity; running migration and lifecycle tests'
    Set-Location -LiteralPath $root
    $env:APP_ENV='testing'
    $env:DB_CONNECTION='mysql'
    $env:DB_HOST='127.0.0.1'
    $env:DB_PORT=[string]$port
    $env:DB_DATABASE=$database
    $env:DB_USERNAME='root'
    $env:DB_PASSWORD=$password
    $env:DB_URL=''
    $env:QUEUE_CONNECTION='sync'
    if ($Commerce) {
        $env:SHAM_CASH_WP03_EPHEMERAL='1'
        $env:SHAM_CASH_WP03_DATADIR=$data
    } else {
        $env:SHAM_CASH_WP02_EPHEMERAL='1'
        $env:SHAM_CASH_WP02_DATADIR=$data
    }
    if ($Commerce) {
        if ($BaselineSchema) {
            & php -d xdebug.mode=off Plans/ShamCash/wp03_schema_fixture.php import $fixture
            if ($LASTEXITCODE -ne 0) { throw 'Disposable schema-only import failed' }
            Remove-Item -LiteralPath $fixture -Force
        }
        & php -d xdebug.mode=off artisan migrate --force --no-interaction
        if ($LASTEXITCODE -ne 0) { throw 'MySQL migration verification failed' }
        $env:SHAM_CASH_WP03_PREPARED_SCHEMA='1'
        if ($Refunds) {
            & php -d xdebug.mode=off vendor/bin/pest --configuration=phpunit.xml --bootstrap=Plans/ShamCash/wp04_mysql_test_bootstrap.php tests/Feature/Payments/CommercePaymentIntegrationTest.php --filter='exhausted_paid_checkout_releases' --fail-on-risky --stop-on-error --stop-on-failure
            if ($LASTEXITCODE -ne 0) { throw 'MySQL refund compensation suite failed' }
            $env:SHAM_CASH_WP07_RACES='1'
            & php -d xdebug.mode=off Plans/ShamCash/wp02_mysql_races.php
            if ($LASTEXITCODE -ne 0) { throw 'MySQL refund execution race suite failed' }
        } elseif ($Cleaning) {
            & php -d xdebug.mode=off vendor/bin/pest --configuration=phpunit.xml --bootstrap=Plans/ShamCash/wp04_mysql_test_bootstrap.php tests/Feature/Cleaning/CleaningV3AdminCashPublicationTest.php --filter='Sham Cash cleaning' --fail-on-risky --stop-on-error --stop-on-failure
            if ($LASTEXITCODE -ne 0) { throw 'MySQL cleaning payment suite failed' }
            $env:SHAM_CASH_WP04_RACES='1'
            & php -d xdebug.mode=off Plans/ShamCash/wp02_mysql_races.php
            if ($LASTEXITCODE -ne 0) { throw 'MySQL cleaning race suite failed' }
        } else {
        & php -d xdebug.mode=off vendor/bin/pest --configuration=phpunit.xml tests/Feature/Payments/CommercePaymentIntegrationTest.php --compact --stop-on-error --stop-on-failure
        if ($LASTEXITCODE -ne 0) { throw 'MySQL commerce suite failed' }
        & php -d xdebug.mode=off Plans/ShamCash/wp02_mysql_races.php
        if ($LASTEXITCODE -ne 0) { throw 'MySQL commerce race suite failed' }
        }
    } else {
        & php -d xdebug.mode=off vendor/bin/pest --configuration=phpunit.xml tests/Feature/Payments/CustomerPaymentLifecycleTest.php --compact
        if ($LASTEXITCODE -ne 0) { throw 'MySQL lifecycle suite failed' }
        & php -d xdebug.mode=off Plans/ShamCash/wp02_mysql_races.php
        if ($LASTEXITCODE -ne 0) { throw 'MySQL race suite failed' }
    }
    $code = 0
} catch {
    Write-Output ('BLOCKED/FAIL: ' + $_.Exception.Message)
} finally {
    if ($server -and !$server.HasExited) {
        & (Join-Path $bin 'mysqladmin.exe') --protocol=tcp --host=127.0.0.1 "--port=$port" --user=root shutdown 2>$null | Out-Null
        if (!$server.WaitForExit(15000)) {
            Stop-Process -Id $server.Id -Force
            $null = $server.WaitForExit(10000)
        }
    }
    Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
    if (Test-Path -LiteralPath $temp) {
        # This exact path was generated and created above, never a user's DB.
        Remove-Item -LiteralPath $temp -Recurse -Force
    }
    Write-Output 'Disposable MySQL verification cleanup finished'
}
if ($Refunds) { Write-Output "WP07_EXIT_CODE=$code" } elseif ($Cleaning) { Write-Output "WP04_EXIT_CODE=$code" } elseif ($Commerce) { Write-Output "WP03_EXIT_CODE=$code" } else { Write-Output "WP02_EXIT_CODE=$code" }
exit $code
