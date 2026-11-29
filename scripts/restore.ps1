param([Parameter(Mandatory=$true)][string]$Backup,[string]$Name='acceptance',[int]$WebPort=8081,[int]$DbPort=3308,[switch]$PrepareOnly)
. "$PSScriptRoot\recovery-common.ps1"
$m=Test-RecoveryBackup $Backup # Native validation before creating a target or executing copied code.
$target=Get-RecoveryRoot $Name
if(Test-Path -LiteralPath $target){throw 'Restore target already exists. Choose a new name; overwriting is forbidden.'}
if($WebPort -eq $DbPort -or $WebPort -in @(8080,3307) -or $DbPort -in @(8080,3307) -or $WebPort -lt 1024 -or $DbPort -lt 1024 -or $WebPort -gt 65535 -or $DbPort -gt 65535 -or (Test-LocalPort $WebPort) -or (Test-LocalPort $DbPort)){throw 'Ports must be free, distinct and separate from the source.'}
New-Item -ItemType Directory $target -Force|Out-Null;Set-RecoveryAcl $target
$payload=Join-Path ([IO.Path]::GetFullPath($Backup)) 'payload';$l=Join-Path $target '.local'
try {
    Copy-Item "$payload\project\*" $target -Recurse -Force
    New-Item -ItemType Directory -Force $l,"$l\logs","$l\run","$l\sessions"|Out-Null
    foreach($part in @('wordpress','private-media','php','mariadb','python-runtime')){Copy-Item -LiteralPath "$payload\$part" -Destination "$l\$part" -Recurse}
    $pythonParts=([string]$m.versions.python).Split('.')
    $stdlib="python$($pythonParts[0])$($pythonParts[1])"
    $pythonPath="$l\python-runtime\$stdlib._pth"
    if($m.python_layout -eq 'windows-embeddable'){
        if(!(Test-Path -LiteralPath "$l\python-runtime\$stdlib.zip" -PathType Leaf) -or
            [IO.File]::ReadAllText($pythonPath) -ne "$stdlib.zip`n.`nLib/site-packages`n"){
            throw 'Embedded Python paths do not match the verified local layout.'
        }
    } elseif(!$m.python_layout -or $m.python_layout -eq 'windows-venv'){
        Write-Utf8 $pythonPath ".`nDLLs`nLib`nLib/site-packages`nimport site`n"
    } else {throw 'Unknown backup Python layout.'}
    foreach($file in @('credentials.json','editorial-accounts.json','design-demo.json','design-retired-access.json')){if(Test-Path "$payload\config\$file"){Copy-Item -LiteralPath "$payload\config\$file" -Destination "$l\$file"}}
    if(Test-Path "$payload\config\mfa"){Copy-Item -LiteralPath "$payload\config\mfa" -Destination "$l\mfa" -Recurse}
    if ($m.mfa_key_storage -eq 'private-config-v1') {
        New-Item -ItemType Directory "$l\mfa-key" | Out-Null
        Set-RecoveryAcl "$l\mfa-key"
        Copy-Item -LiteralPath "$payload\config\mfa-key\encryption.key" -Destination "$l\mfa-key\encryption.key"
    }
    $c=Get-Content "$l\credentials.json" -Raw|ConvertFrom-Json;$c.db_name='offside_restore';$c.db_user='offside_restore';$c.db_password=New-RecoverySecret;$c.db_root_password=New-RecoverySecret
    foreach($key in @($c.salts.PSObject.Properties.Name)){$c.salts.$key=New-RecoverySecret}
    Write-Utf8 "$l\credentials.json" ($c|ConvertTo-Json -Depth 6)
    $origin="http://127.0.0.1:$WebPort"
    Write-Utf8 "$l\restore.json" (@{name=$Name;origin=$origin;web_port=$WebPort;db_port=$DbPort;backup=[IO.Path]::GetFullPath($Backup);source_origin=$m.source.origin;source_project=$m.source.project;source_media=$m.source.media_root}|ConvertTo-Json)
    $old=[string]$m.source.project;$unix=$target.Replace([char]92,[char]47);$oldUnix=$old.Replace([char]92,[char]47)
    $phpIni=[IO.File]::ReadAllText("$payload\config\php.ini").Replace($oldUnix,$unix).Replace($old,$target)
    Write-Utf8 "$l\php.ini" $phpIni
    $config=[IO.File]::ReadAllText("$l\wordpress\wp-config.php").Replace([string]$m.source.origin,$origin)
    $config=$config.Replace("'127.0.0.1:3307'","'127.0.0.1:$DbPort'").Replace("'/media-tools/Scripts/python.exe'","'/python-runtime/python.exe'")
    if($config -match "127\.0\.0\.1:3307|:8080|media-tools/Scripts"){throw 'Source endpoints remain in restore config.'}
    Write-Utf8 "$l\wordpress\wp-config.php" $config
    Write-Utf8 "$l\mariadb.ini" @"
[mysqld]
basedir=$unix/.local/mariadb
datadir=$unix/.local/data
port=$DbPort
bind-address=127.0.0.1
skip-name-resolve
character-set-server=utf8mb4
collation-server=utf8mb4_unicode_ci
innodb-buffer-pool-size=64M
max-connections=20
log-error=$unix/.local/logs/mariadb.log
pid-file=$unix/.local/run/mariadb.pid
"@
    Write-Utf8 "$l\db-admin.ini" @"
[client]
user=root
password=$($c.db_root_password)
host=127.0.0.1
port=$DbPort
"@
    Write-Utf8 "$l\run\bootstrap.sql" @"
ALTER USER 'root'@'localhost' IDENTIFIED BY '$($c.db_root_password)';
ALTER USER IF EXISTS 'root'@'127.0.0.1' IDENTIFIED BY '$($c.db_root_password)';
ALTER USER IF EXISTS 'root'@'::1' IDENTIFIED BY '$($c.db_root_password)';
DELETE FROM mysql.global_priv WHERE User='';
CREATE DATABASE offside_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'offside_restore'@'127.0.0.1' IDENTIFIED BY '$($c.db_password)';
GRANT ALL PRIVILEGES ON offside_restore.* TO 'offside_restore'@'127.0.0.1';
FLUSH PRIVILEGES;
"@
    & "$l\mariadb\bin\mariadb-install-db.exe" "--datadir=$l\data" "--port=$DbPort" > "$l\logs\initialize.log" 2>&1
    if($LASTEXITCODE -ne 0){throw 'Isolated MariaDB initialization failed.'}
    Start-RecoveryDatabase $target -Bootstrap
    Invoke-RecoveryPhp "$l\php\php.exe" "$l\php.ini" @((Join-Path $PSScriptRoot 'recovery-restore-db.php'),$target)
    Remove-Item -LiteralPath "$l\run\bootstrap.sql"
    & "$l\python-runtime\python.exe" -B "$PSScriptRoot\recovery-files.py" runtime $target $m.versions.python
    if($LASTEXITCODE -ne 0){throw 'Copied isolated Python dependencies could not load.'}
    if ($PrepareOnly) {
        Stop-RecoveryProcesses $target
        Write-Output "SUCCESS: prepared isolated restore in $target; web remains offline."
    } else {
        Start-RecoveryWeb $target
        Write-Output "SUCCESS: restored isolated site $origin in $target"
    }
    Write-Utf8 "$l/RESTORED" 'Isolated import complete; web startup and acceptance are separate checks.'
} catch {
    try{Stop-RecoveryProcesses $target}catch{}
    Write-Utf8 "$l\FAILED" 'Restore failed; source environment untouched. Inspect private diagnostics.'
    throw
}
