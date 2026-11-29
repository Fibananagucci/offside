param([ValidateSet('Plan','Apply','Rollback')][string]$Mode='Plan',[string]$Name,[string]$Generation)
. "$PSScriptRoot\recovery-common.ps1"
$target = if ($Name) { Get-RecoveryRoot $Name } else { $ProjectRoot }
$local = Join-Path $target '.local'
$port = 8080
$dbPort = 3307
if ($Name) {
    if (!(Test-Path -LiteralPath "$local\RESTORED")) { throw 'A verified isolated restore is required.' }
    $restore = Get-Content -LiteralPath "$local/restore.json" -Raw | ConvertFrom-Json
    $port = $restore.web_port
    $dbPort = $restore.db_port
    if ($port -eq 8080 -or $dbPort -eq 3307) { throw 'Invalid isolated target ports.' }
}
$parent = Join-Path $local 'backups\sec-05'
New-Item -ItemType Directory -Force $parent | Out-Null
Set-RecoveryAcl $parent
if ($Mode -eq 'Plan') {
    if ($Generation) { throw 'Plan always creates a new generation.' }
    $Generation = Join-Path $parent ((Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ') + '-' + [guid]::NewGuid().ToString('N').Substring(0,8))
    New-Item -ItemType Directory $Generation | Out-Null
    Set-RecoveryAcl $Generation
} else {
    if (!$Generation) { throw 'Provide the reviewed private generation.' }
    $Generation = Assert-RecoveryChild $Generation $parent
}
$pause = "$local\run\recovery.pause"
$lease = $null
$paused = $false
$dbStarted = $false
try {
    $lease = [IO.File]::Open("$local\run\recovery.lock",'OpenOrCreate','ReadWrite','None')
    if (Test-Path -LiteralPath $pause) { throw 'An existing maintenance marker is active.' }
    Write-Utf8 $pause '{"purpose":"offside-sec-05-repair"}'
    $paused = $true
    if ($Name -and !(Test-LocalPort $port)) {
        if (!(Test-LocalPort $dbPort)) {
            $dbStarted = $true
            Start-RecoveryDatabase $target
        }
    } else {
        $drained = $false
        try { Invoke-WebRequest -UseBasicParsing "http://127.0.0.1:$port/?offside-recovery-drain=1" -TimeoutSec 45 | Out-Null }
        catch { if ([int]$_.Exception.Response.StatusCode -eq 503) { $drained = $true } }
        if (!$drained) { throw 'The local HTTP maintenance drain could not be confirmed.' }
    }
    $arguments = @((Join-Path $PSScriptRoot 'repair-sec-05.php'),$Mode.ToLowerInvariant(),$Generation)
    if ($Name) { $arguments += $target }
    & "$local/php/php.exe" -c "$local/php.ini" @arguments
    if ($LASTEXITCODE -ne 0) { throw 'The SEC-05 operation was rejected.' }
    Write-Output "$Mode completed: $Generation"
} finally {
    try { if ($dbStarted) { Stop-RecoveryProcesses $target } }
    finally {
        if ($paused) { Remove-Item -LiteralPath $pause }
        if ($lease) { $lease.Dispose() }
    }
}
