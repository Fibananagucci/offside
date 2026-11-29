param(
    [Parameter(Mandatory=$true)][string]$Backup,
    [switch]$Source,
    [string]$RestoreName
)
. "$PSScriptRoot\recovery-common.ps1"

if ([bool]$Source -eq [bool]$RestoreName) { throw 'Specify exactly one of -Source or -RestoreName.' }
$backupPath = (Resolve-Path -LiteralPath $Backup).Path
$manifest = Test-RecoveryBackup $backupPath
if ($manifest.source.project -ne $ProjectRoot -or $manifest.versions.mariadb -ne "$($MariaPackage.previous_version)-MariaDB") {
    throw 'The verified pre-upgrade backup must belong to this project and the previous MariaDB release.'
}
$root = $ProjectRoot
$webPort = 8080
$dbPort = 3307
$schema = 'offside_local'
if (!$Source) {
    $root = Get-RecoveryRoot $RestoreName
    $restore = Get-Content -LiteralPath (Join-Path $root '.local/restore.json') -Raw | ConvertFrom-Json
    if ($restore.name -ne $RestoreName -or $restore.source_project -ne $ProjectRoot -or
        $restore.backup -ne $backupPath -or $restore.db_port -in @(3307,8080) -or $restore.web_port -in @(3307,8080) -or
        $restore.db_port -eq $restore.web_port -or !(Test-Path -LiteralPath (Join-Path $root '.local/RESTORED'))) {
        throw 'Expected an isolated restore of this backup with separate ports.'
    }
    $webPort = [int]$restore.web_port
    $dbPort = [int]$restore.db_port
    $schema = 'offside_restore'
}
$local = Join-Path $root '.local'
$ini = Join-Path $local 'mariadb.ini'
$adminIni = Join-Path $local 'db-admin.ini'
$data = Assert-RecoveryChild (Join-Path $local 'data') $local
$work = Assert-RecoveryChild (Join-Path $local 'mariadb-update') $local
foreach ($path in @($root,$local,$ini,$adminIni,$data,$work)) {
    if ((Test-Path -LiteralPath $path) -and ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw 'A MariaDB upgrade path is a junction or symlink.'
    }
}
New-Item -ItemType Directory -Force $work | Out-Null
Set-RecoveryAcl $work
$lease = [IO.File]::Open((Join-Path $local 'run/recovery.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
try {
    if ((Test-LocalPort $dbPort) -or (Test-LocalPort $webPort) -or
        (Test-Path -LiteralPath (Join-Path $local 'run/recovery.pause'))) {
        throw 'Stop the selected project site and leave existing maintenance state undisturbed.'
    }
    $oldDir = Get-OffsideMariaRoot $local
    $oldExe = Join-Path $oldDir 'bin/mariadbd.exe'
    $oldVersion = & $oldExe --no-defaults --version
    if ($LASTEXITCODE -or $oldVersion -notmatch [regex]::Escape("$($MariaPackage.previous_version)-MariaDB")) {
        throw 'Unexpected installed MariaDB version.'
    }
    if (Get-Process -Name mariadbd,mysqld -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $oldExe }) {
        throw 'A process is still using the selected MariaDB package.'
    }
    $config = [IO.File]::ReadAllText($ini)
    $datadirLine = [regex]::Matches($config,'(?im)^datadir\s*=[ \t]*([^\r\n]+)')
    if ($datadirLine.Count -ne 1 -or [IO.Path]::GetFullPath($datadirLine[0].Groups[1].Value.Trim()) -ne $data -or
        $config -notmatch "(?im)^port[ \t]*=[ \t]*$dbPort[ \t]*\r?$" -or
        $config -notmatch '(?im)^bind-address[ \t]*=[ \t]*127\.0\.0\.1[ \t]*\r?$') {
        throw 'Expected the selected local datadir, loopback bind and port.'
    }

    $id = [guid]::NewGuid().ToString('N')
    $archive = Join-Path $LocalRoot "downloads/$($MariaPackage.archive)"
    if ((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash -ne $MariaPackage.sha256) {
        throw 'Official MariaDB archive checksum mismatch.'
    }
    $staging = Join-Path $work "package-$id"
    $active = Assert-RecoveryChild (Join-Path $local $MariaPackage.directory) $local
    if (Test-Path -LiteralPath $active) { throw 'The candidate runtime directory already exists.' }
    Expand-Archive -LiteralPath $archive -DestinationPath $staging
    $stagedPackage = Join-Path $staging $MariaPackage.directory
    $bin = Join-Path $active 'bin'
    $version = & (Join-Path $stagedPackage 'bin/mariadbd.exe') --no-defaults --version
    if ($LASTEXITCODE -or $version -notmatch ([regex]::Escape("$($MariaPackage.version)-MariaDB") + '.*Win64.*(?:AMD64|x86_64)')) {
        throw 'Expected the pinned Win64 x86_64 MariaDB server.'
    }
    foreach ($name in @('mariadbd.exe','mariadb.exe','mariadb-admin.exe','mariadb-check.exe','mariadb-upgrade.exe','mariadb-dump.exe','mariadb-install-db.exe')) {
        if (!(Test-Path -LiteralPath (Join-Path $stagedPackage "bin/$name") -PathType Leaf)) { throw "MariaDB package tool missing: $name" }
    }

    $trial = Join-Path $work "trial-data-$id"
    $cold = Join-Path $work "pre-update-data-$id"
    $oldIni = Join-Path $work "pre-update-$id.ini"
    $nextIni = Join-Path $work "candidate-$id.ini"
    $files = @(Get-ChildItem -LiteralPath $data -Force -Recurse)
    if ($files | Where-Object { $_.Attributes -band [IO.FileAttributes]::ReparsePoint }) {
        throw 'Project datadir contains a junction or symlink.'
    }
    Copy-Item -LiteralPath $data -Destination $trial -Recurse -Force
    $files = @($files | Where-Object { !$_.PSIsContainer })
    foreach ($file in $files) {
        $path = Join-Path $trial $file.FullName.Substring($data.Length + 1)
        if ((Get-FileHash -LiteralPath $file.FullName).Hash -ne (Get-FileHash -LiteralPath $path).Hash) {
            throw 'A file failed the cold datadir copy check.'
        }
    }
    $basedir = $active.Replace('\','/')
    $rewritten = [regex]::Replace($config,'(?im)^basedir[ \t]*=[^\r\n]*',"basedir=$basedir")
    Write-Utf8 $nextIni $rewritten
    if ((Test-LocalPort $dbPort) -or (Test-LocalPort $webPort)) { throw 'The selected project site was started during staging.' }

    $server = $null
    $movedOriginal = $false
    $movedTrial = $false
    $changedIni = $false
    $connect = @("--defaults-file=$adminIni",'--protocol=TCP','--host=127.0.0.1',"--port=$dbPort")
    $checkPath = Join-Path $work "check-$id.log"
    try {
        Move-Item -LiteralPath $stagedPackage -Destination $active
        Move-Item -LiteralPath $data -Destination $cold
        $movedOriginal = $true
        Move-Item -LiteralPath $trial -Destination $data
        $movedTrial = $true
        [IO.File]::Replace($nextIni,$ini,$oldIni)
        $changedIni = $true
        if ((Get-OffsideMariaRoot $local) -ne $active -or
            ((Get-Content -LiteralPath $ini | Where-Object {$_ -notmatch '^basedir='}) -join "`n") -ne
            ((Get-Content -LiteralPath $oldIni | Where-Object {$_ -notmatch '^basedir='}) -join "`n")) {
            throw 'MariaDB profile changed outside the selected package path.'
        }

        try {
            $server = Start-Process -FilePath (Join-Path $bin 'mariadbd.exe') -ArgumentList @("--defaults-file=`"$ini`"") -WindowStyle Hidden -PassThru
            for ($i=0; $i -lt 100 -and !$server.HasExited -and !(Test-LocalPort $dbPort); $i++) { Start-Sleep -Milliseconds 200 }
            $listener = @(Get-NetTCPConnection -State Listen -LocalPort $dbPort -ErrorAction SilentlyContinue)
            if ($server.HasExited -or $listener.Count -ne 1 -or $listener[0].OwningProcess -ne $server.Id -or $listener[0].LocalAddress -ne '127.0.0.1') {
                throw 'Candidate server did not listen on its assigned loopback port.'
            }
            $identity = & (Join-Path $bin 'mariadb.exe') @connect --batch --skip-column-names -e 'SELECT VERSION(), @@port, @@datadir, @@basedir, @@bind_address'
            if ($LASTEXITCODE -or @($identity).Count -ne 1) { throw 'Candidate MariaDB SQL identity unavailable.' }
            $values = $identity -split "`t"
            if ($values.Count -ne 5 -or $values[0] -ne "$($MariaPackage.version)-MariaDB" -or $values[1] -ne "$dbPort" -or
                [IO.Path]::GetFullPath($values[2]).TrimEnd('\','/') -ne $data -or
                [IO.Path]::GetFullPath($values[3]).TrimEnd('\','/') -ne $active -or $values[4] -ne '127.0.0.1') {
                throw 'Candidate MariaDB has the wrong SQL identity.'
            }
            $schemaUpgrade = Join-Path $bin 'mariadb-upgrade.exe'
            & $schemaUpgrade @connect --check-if-upgrade-is-needed *> $checkPath
            $needed = $LASTEXITCODE
            if ($needed -notin @(0,1)) { throw 'MariaDB upgrade need check failed.' }
            if ($needed -eq 0) {
                & $schemaUpgrade @connect *> (Join-Path $work "upgrade-$id.log")
                if ($LASTEXITCODE) { throw 'Required MariaDB system upgrade failed.' }
            }
            & $schemaUpgrade @connect --check-if-upgrade-is-needed *> (Join-Path $work "check-after-$id.log")
            if ($LASTEXITCODE -ne 1) { throw 'MariaDB still reports that a system upgrade is required or unavailable.' }
            & (Join-Path $bin 'mariadb-check.exe') @connect --check-upgrade --databases mysql $schema *> (Join-Path $work "tables-$id.log")
            if ($LASTEXITCODE) { throw 'A MariaDB system or project table did not pass the upgrade check.' }
        } finally {
            if ($server -and !$server.HasExited) {
                $owner = @(Get-NetTCPConnection -State Listen -LocalPort $dbPort -ErrorAction SilentlyContinue)
                if ($owner.Count -ne 1 -or $owner[0].OwningProcess -ne $server.Id) { throw 'Candidate DB shutdown identity could not be confirmed.' }
                & (Join-Path $bin 'mariadb-admin.exe') @connect shutdown | Out-Null
                if ($LASTEXITCODE -or !$server.WaitForExit(15000)) { throw 'Candidate MariaDB did not shut down gracefully.' }
            }
        }
        Write-Utf8 (Join-Path $work 'switch.json') (@{ status='passed'; version=$MariaPackage.version; backup=(Split-Path $backupPath -Leaf);
            cold_files=$files.Count; schema_upgrade_required=($needed -eq 0); tables_checked=$true } | ConvertTo-Json)
    } catch {
        if ((!$server -or $server.HasExited) -and !(Test-LocalPort $dbPort) -and !(Test-LocalPort $webPort)) {
            if ($changedIni) { [IO.File]::Replace($oldIni,$ini,(Join-Path $work "failed-$id.ini")) }
            if ($movedTrial) { Move-Item -LiteralPath $data -Destination (Join-Path $work "failed-data-$id") }
            if ($movedOriginal) { Move-Item -LiteralPath $cold -Destination $data }
            if (Test-Path -LiteralPath $active) { Move-Item -LiteralPath $active -Destination (Join-Path $staging $MariaPackage.directory) }
        }
        throw
    }
    Write-Output "MariaDB $($MariaPackage.version) passed system/project table checks and is stopped; upgrade needed=$($needed -eq 0)."
} finally {
    $lease.Dispose()
}
