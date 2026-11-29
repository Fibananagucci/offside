param(
    [Parameter(Mandatory=$true)][string]$Backup,
    [switch]$Source,
    [string]$RestoreName,
    [switch]$Rollback
)
. "$PSScriptRoot\media-runtime-common.ps1"

if ([bool]$Source -eq [bool]$RestoreName) { throw 'Specify exactly one of -Source or -RestoreName.' }
$path = (Resolve-Path -LiteralPath $Backup).Path
$manifest = Test-RecoveryBackup $path
if ($manifest.source.project -ne $ProjectRoot -or $manifest.versions.python -ne $MediaRuntime.previous_version) {
    throw 'Expected the verified pre-update backup for this project.'
}
$local = $LocalRoot
$webPort = 8080
$dbPort = 3307
$directory = 'media-tools'
$executable = 'Scripts/python.exe'
if (!$Source) {
    $local = Join-Path (Get-RecoveryRoot $RestoreName) '.local'
    $restore = Get-Content -LiteralPath (Join-Path $local 'restore.json') -Raw | ConvertFrom-Json
    if ($restore.name -ne $RestoreName -or $restore.source_project -ne $ProjectRoot -or $restore.backup -ne $path -or
        $restore.web_port -in @(8080,3307) -or $restore.db_port -in @(8080,3307) -or
        $restore.web_port -eq $restore.db_port -or !(Test-Path -LiteralPath (Join-Path $local 'RESTORED'))) {
        throw 'Expected a successful isolated restore of this backup with separate ports.'
    }
    $webPort = [int]$restore.web_port
    $dbPort = [int]$restore.db_port
    $directory = 'python-runtime'
    $executable = 'python.exe'
}
$active = Assert-RecoveryChild (Join-Path $local $directory) $local
$work = Assert-RecoveryChild (Join-Path $local 'worker-update') $local
$previous = Assert-RecoveryChild (Join-Path $work 'previous') $work
$python = Join-Path $active $executable
foreach ($item in @((Split-Path $local -Parent),$local,$active,$work,$previous,$python)) {
    if ((Test-Path -LiteralPath $item) -and ((Get-Item -LiteralPath $item).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw 'A media worker upgrade path is a junction or symlink.'
    }
}
New-Item -ItemType Directory -Force $work | Out-Null
Set-RecoveryAcl $work
$lease = [IO.File]::Open((Join-Path $local 'run/recovery.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
try {
    if ((Test-LocalPort $webPort) -or (Test-LocalPort $dbPort) -or
        (Test-Path -LiteralPath (Join-Path $local 'run/recovery.pause')) -or
        (Get-Process -Name python,pythonw -ErrorAction SilentlyContinue | Where-Object Path -eq $python)) {
        throw 'Stop the selected site and its media worker before switching.'
    }
    $config = Join-Path $local 'wordpress/wp-config.php'
    $configHash = (Get-FileHash -LiteralPath $config).Hash
    $before = & $python --version
    if ($LASTEXITCODE) { throw 'Cannot identify the selected worker.' }
    $id = [guid]::NewGuid().ToString('N')
    if ($Rollback) {
        if ($before -ne "Python $($MediaRuntime.version)" -or !(Test-Path -LiteralPath (Join-Path $previous $executable))) {
            throw 'The verified new worker or retained old worker is missing.'
        }
        $incoming = $previous
        $retained = Join-Path $work "replaced-$id"
        $expected = $MediaRuntime.previous_version
    } else {
        if ($before -ne "Python $($MediaRuntime.previous_version)" -or (Test-Path -LiteralPath $previous)) {
            throw 'Expected the previous worker and an unused retention directory.'
        }
        $incoming = Join-Path $work "candidate-$id"
        $runtime = Split-Path (Join-Path $incoming $executable) -Parent
        New-OffsideMediaRuntime $runtime | Out-Null
        $retained = $previous
        $expected = $MediaRuntime.version
    }
    if ((Test-LocalPort $webPort) -or (Test-LocalPort $dbPort)) { throw 'The site started during staging.' }
    Move-Item -LiteralPath $active -Destination $retained
    $switched = $false
    try {
        Move-Item -LiteralPath $incoming -Destination $active
        $switched = $true
        $after = & $python --version
        if ($LASTEXITCODE -or $after -ne "Python $expected" -or (Get-FileHash -LiteralPath $config).Hash -ne $configHash) {
            throw 'Switched worker or unchanged WordPress configuration could not be verified.'
        }
        if (!$Rollback) { Test-OffsideMediaRuntime $python | Out-Null }
        Write-Utf8 (Join-Path $work "switch-$id.json") (@{status='passed';before=$before;after=$after;
            backup=(Split-Path $path -Leaf);rollback=[bool]$Rollback;wordPressConfigPreserved=$true} | ConvertTo-Json)
    } catch {
        if ($switched) { Move-Item -LiteralPath $active -Destination $incoming }
        Move-Item -LiteralPath $retained -Destination $active
        throw
    }
    Write-Output "$after selected at the existing project worker path. The site remains stopped."
} finally {
    $lease.Dispose()
}
