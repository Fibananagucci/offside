param(
    [Parameter(Mandatory=$true)][string]$Backup,
    [switch]$Source,
    [string]$RestoreName
)
. "$PSScriptRoot\recovery-common.ps1"
if ([bool]$Source -eq [bool]$RestoreName) { throw 'Choose one source or isolated target.' }
$backupPath = (Resolve-Path -LiteralPath $Backup).Path
$m = Test-RecoveryBackup $backupPath
if ($m.source.project -ne $ProjectRoot -or $m.mfa_key_storage -eq 'private-config-v1') {
    throw 'Expected a verified pre-migration backup of this project.'
}
$root = $ProjectRoot
$web = 8080
$dbPort = 3307
if (!$Source) {
    $root = Get-RecoveryRoot $RestoreName
    $local = Join-Path $root '.local'
    $record = Get-Content -LiteralPath (Join-Path $local 'restore.json') -Raw | ConvertFrom-Json
    if ($record.name -ne $RestoreName -or $record.backup -ne $backupPath -or $record.source_project -ne $ProjectRoot -or
        $record.web_port -in @(8080,3307) -or $record.db_port -in @(8080,3307) -or $record.web_port -eq $record.db_port -or
        !(Test-Path -LiteralPath (Join-Path $local 'RESTORED'))) { throw 'Expected the independent restore of this backup.' }
    $web = [int]$record.web_port
    $dbPort = [int]$record.db_port
}
$local = Join-Path $root '.local'
$cfg = Join-Path $local 'wordpress/wp-config.php'
$work = Join-Path $local 'mfa-key-update'
$keyDir = Join-Path $local 'mfa-key'
foreach ($path in @($root,$local,(Split-Path $cfg -Parent),$cfg,(Join-Path $local 'run'))) {
    if ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint) {
        throw 'A migration path is a junction or symlink.'
    }
}
if (!(Test-LocalPort $web) -or !(Test-LocalPort $dbPort)) { throw 'Start the selected local site before migration.' }
$uri = "http://127.0.0.1:$web/"
$siteResponse = Invoke-WebRequest -UseBasicParsing $uri -TimeoutSec 20
if ($siteResponse.Content -notmatch 'name="offside-local" content="development"' -or $siteResponse.Headers['X-Robots-Tag'] -notmatch 'noindex') {
    throw 'Local web identity mismatch.'
}
$pause = Join-Path $local 'run/recovery.pause'
$lease = [IO.File]::Open((Join-Path $local 'run/recovery.lock'),'OpenOrCreate','ReadWrite','None')
$paused = $false
$canRelease = $true
$changed = $false
try {
    if ((Test-Path -LiteralPath $pause) -or (Test-Path -LiteralPath $work) -or (Test-Path -LiteralPath $keyDir)) {
        throw 'Existing maintenance or key migration state requires review.'
    }
    New-Item -ItemType Directory $work,$keyDir | Out-Null
    Set-RecoveryAcl $work
    Set-RecoveryAcl $keyDir
    if (!$Source) {
        Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'mfa-key-bootstrap.php') -Destination (Join-Path $root 'scripts/mfa-key-bootstrap.php')
    }
    Write-Utf8 $pause '{"purpose":"offside-mfa-key-move"}'
    $paused = $true
    $drained = $false
    try { Invoke-WebRequest -UseBasicParsing ($uri + '?offside-recovery-drain=1') -TimeoutSec 45 | Out-Null }
    catch { $drained = [int]$_.Exception.Response.StatusCode -eq 503 }
    if (!$drained) { throw 'Local web maintenance/drain did not respond as expected.' }
    $php = Join-Path $local 'php/php.exe'
    $ini = Join-Path $local 'php.ini'
    $script = Join-Path $PSScriptRoot 'mfa-key-migration.php'
    function Invoke-KeyStep([string]$Step) {
        & $php -c $ini $script $Step $root *> (Join-Path $work "$Step.log")
        if ($LASTEXITCODE) { throw "MFA key step failed: $Step." }
    }
    try {
        if ($Source) {
            & $php -c $ini (Join-Path $PSScriptRoot 'verify-source-recovery.php') $backupPath *> (Join-Path $work 'source-backup.log')
            if ($LASTEXITCODE -or
                (Get-FileHash -LiteralPath $cfg).Hash -ne
                (Get-FileHash -LiteralPath (Join-Path $backupPath 'payload/wordpress/wp-config.php')).Hash) {
                throw 'The database, media or WordPress configuration differs from the pre-migration backup.'
            }
        }
        Invoke-KeyStep stage
        $candidate = Join-Path $work 'candidate.php'
        & $php -c $ini -l $candidate *> (Join-Path $work 'lint.log')
        if ($LASTEXITCODE) { throw 'Managed WordPress configuration did not parse.' }
        [IO.File]::Replace($candidate,$cfg,(Join-Path $work 'original.php'))
        $changed = $true
        Invoke-KeyStep reactivate
        Invoke-KeyStep ready
        Invoke-KeyStep cutover
        Invoke-KeyStep verify
        Write-Utf8 (Join-Path $work 'accepted.json') (@{status='passed';old_option_removed=$true;
            backup=(Split-Path $backupPath -Leaf);storage='private-config-v1'} | ConvertTo-Json)
        Write-Output 'Original MFA key loaded from private configuration, existing factors verified, and database fallback removed.'
    } catch {
        if (Test-Path -LiteralPath (Join-Path $work 'state.json')) {
            $canRelease = $false
            Invoke-KeyStep recover
            if ($changed) { [IO.File]::Replace((Join-Path $work 'original.php'),$cfg,(Join-Path $work 'failed.php')) }
            Invoke-KeyStep legacy-check
            Move-Item -LiteralPath (Join-Path $keyDir 'encryption.key') -Destination (Join-Path $work 'recovered-staged.key')
            $canRelease = $true
        }
        throw
    }
} finally {
    if ($paused -and $canRelease) { Remove-Item -LiteralPath $pause }
    $lease.Dispose()
}
