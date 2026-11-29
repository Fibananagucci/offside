param(
    [Parameter(Mandatory=$true)][string]$Backup,
    [switch]$Source,
    [string]$RestoreName,
    [switch]$Rollback
)
. "$PSScriptRoot\php-runtime-common.ps1"

$target = Get-OffsidePhpTarget -Source:$Source -RestoreName $RestoreName
$local = Join-Path $target.Root '.local'
$backupPath = (Resolve-Path -LiteralPath $Backup).Path
$manifest = Test-RecoveryBackup $backupPath
if ($manifest.source.project -ne $ProjectRoot -or $manifest.versions.php -ne $OffsidePhpPackage.previous_version -or
    $manifest.versions.polylang -ne '3.9.2' -or ($target.Backup -and $target.Backup -ne $backupPath)) {
    throw 'Expected the verified pre-update PHP and post-DEP-01 recovery point for this target.'
}

$active = Assert-RecoveryChild (Join-Path $local 'php') $local
$work = Assert-RecoveryChild (Join-Path $local 'php-update') $local
$previous = Assert-RecoveryChild (Join-Path $work 'previous') $work
$ini = Join-Path $local 'php.ini'
New-Item -ItemType Directory -Force $work | Out-Null
foreach ($path in @($local, $work, $active, $previous)) {
    if ((Test-Path -LiteralPath $path) -and ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw 'PHP switch must not traverse a junction or symlink.'
    }
}
Set-RecoveryAcl $work
$lease = [IO.File]::Open((Join-Path $local 'run/recovery.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
try {
    if ((Test-LocalPort $target.WebPort) -or (Test-LocalPort $target.DbPort) -or
        (Test-Path -LiteralPath (Join-Path $local 'run/recovery.pause'))) {
        throw 'Stop the selected site and leave any existing maintenance marker undisturbed.'
    }
    $running = Get-Process -Name php,php-cgi -ErrorAction SilentlyContinue |
        Where-Object { $_.Path -and $_.Path.StartsWith($active + '\', [StringComparison]::OrdinalIgnoreCase) }
    if ($running) { throw 'A process is still using the selected PHP directory.' }
    $before = Get-OffsidePhpInfo $active $ini
    $iniHash = (Get-FileHash -LiteralPath $ini).Hash
    $id = [guid]::NewGuid().ToString('N')

    if ($Rollback) {
        if ($before.version -ne $OffsidePhpPackage.version -or !(Test-Path -LiteralPath $previous -PathType Container)) {
            throw 'The tested PHP is not active or the retained runtime is missing.'
        }
        $incoming = $previous
        $retained = Assert-RecoveryChild (Join-Path $work "replaced-$id") $work
        $expected = $OffsidePhpPackage.previous_version
    } else {
        if ($before.version -ne $OffsidePhpPackage.previous_version -or (Test-Path -LiteralPath $previous)) {
            throw 'Expected the pre-update runtime and an unused previous directory.'
        }
        $archive = Join-Path $LocalRoot "downloads/$($OffsidePhpPackage.archive)"
        if ((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash -ne $OffsidePhpPackage.sha256) {
            throw 'Official PHP archive checksum mismatch.'
        }
        $incoming = Assert-RecoveryChild (Join-Path $work "candidate-$id") $work
        Expand-Archive -LiteralPath $archive -DestinationPath $incoming
        $retained = $previous
        $expected = $OffsidePhpPackage.version
    }
    $candidate = Get-OffsidePhpInfo $incoming $ini -Staged
    if ($candidate.version -ne $expected -or (Compare-Object $before.modules $candidate.modules)) {
        throw 'Candidate PHP version or enabled module set differs from expectations.'
    }

    if ((Test-LocalPort $target.WebPort) -or (Test-LocalPort $target.DbPort)) {
        throw 'The selected site started during staging. Stop it before switching PHP.'
    }
    Move-Item -LiteralPath $active -Destination $retained
    $installed = $false
    try {
        Move-Item -LiteralPath $incoming -Destination $active
        $installed = $true
        $after = Get-OffsidePhpInfo $active $ini
        if ($after.version -ne $expected -or (Compare-Object $before.modules $after.modules) -or
            (Get-FileHash -LiteralPath $ini).Hash -ne $iniHash -or
            (Get-Acl -LiteralPath $active).AccessToString -ne (Get-Acl -LiteralPath $retained).AccessToString) {
            throw 'Switched PHP, php.ini or directory permissions failed validation.'
        }
        Write-Utf8 (Join-Path $work "switch-$id.json") (@{ backup=(Split-Path $backupPath -Leaf); before=$before.version; after=$after; ini_preserved=$true; acl_preserved=$true } | ConvertTo-Json -Depth 5)
    } catch {
        if ($installed) { Move-Item -LiteralPath $active -Destination $incoming }
        Move-Item -LiteralPath $retained -Destination $active
        throw
    }
    Write-Output "PHP $($after.version) selected. Previous runtime retained and service remains stopped."
} finally {
    $lease.Dispose()
}
