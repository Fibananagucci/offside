. "$PSScriptRoot\common.ps1"
function Set-RecoveryAcl([string]$Path) {
    $sid = [Security.Principal.WindowsIdentity]::GetCurrent().User
    $acl = Get-Acl -LiteralPath $Path
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($rule in @($acl.Access)) { $acl.RemoveAccessRuleSpecific($rule) }
    foreach ($allowed in @($sid, (New-Object Security.Principal.SecurityIdentifier('S-1-5-18')))) {
        $acl.AddAccessRule((New-Object Security.AccessControl.FileSystemAccessRule($allowed,'FullControl','ContainerInherit,ObjectInherit','None','Allow')))
    }
    $directory = Get-Item -LiteralPath $Path
    if ($PSVersionTable.PSEdition -eq 'Core') {
        [IO.FileSystemAclExtensions]::SetAccessControl($directory, $acl)
    } else {
        $directory.SetAccessControl($acl)
    }
}
function Assert-RecoveryChild([string]$Path,[string]$Parent) {
    $full = [IO.Path]::GetFullPath($Path).TrimEnd([char]92)
    $base = [IO.Path]::GetFullPath($Parent).TrimEnd([char]92) + [char]92
    if (!$full.StartsWith($base,[StringComparison]::OrdinalIgnoreCase)) { throw 'Recovery path escapes the intended directory.' }
    return $full
}
function New-RecoverySecret {
    $data = New-Object byte[] 32; $rng=[Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($data) } finally { $rng.Dispose() }
    return ([BitConverter]::ToString($data)).Replace('-','').ToLowerInvariant()
}
function Invoke-RecoveryPhp([string]$Runtime,[string]$Ini,[string[]]$Arguments) {
    & $Runtime -c $Ini @Arguments
    if ($LASTEXITCODE -ne 0) { throw 'Recovery PHP operation failed; see its private diagnostic log. No source data was overwritten.' }
}
function Test-RecoveryBackup([string]$Path) {
    $root=[IO.Path]::GetFullPath($Path); $manifest=Join-Path $root 'manifest.json'; $marker=Join-Path $root 'COMPLETE'
    if(Test-Path -LiteralPath (Join-Path $root 'INVALID')){throw 'Backup rejected by an actual restore test; see its private INVALID note.'}
    if (!(Test-Path -LiteralPath $manifest) -or !(Test-Path -LiteralPath $marker)) { throw 'Incomplete backup: manifest or COMPLETE missing.' }
    if ((Get-Content -LiteralPath $marker -Raw).Trim() -ne (Get-FileHash -LiteralPath $manifest -Algorithm SHA256).Hash) { throw 'Manifest checksum mismatch.' }
    $m=Get-Content -LiteralPath $manifest -Raw | ConvertFrom-Json
    if ($m.format -ne 'offside-recovery-v1' -or $m.status -ne 'complete') { throw 'Unsupported/incomplete backup format.' }
    $seen=@{}
    foreach ($f in $m.files) {
        if ($f.path -notmatch '^payload/' -or $f.path -match '(^|/)\.\.(/|$)|:|\\') { throw 'Unsafe backup path.' }
        $p=Assert-RecoveryChild (Join-Path $root $f.path) $root
        if ($seen.ContainsKey($f.path)) { throw 'Duplicate backup path.' }; $seen[$f.path]=$true
        if (!(Test-Path -LiteralPath $p -PathType Leaf)) { throw "Missing backup file: $($f.path)" }
        if ((Get-Item -LiteralPath $p).Length -ne $f.bytes -or (Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash -ne $f.sha256) { throw "Backup checksum mismatch: $($f.path)" }
    }
    $actual=@(Get-ChildItem -LiteralPath (Join-Path $root 'payload') -Recurse -Force)
    if (@($actual | Where-Object { $_.Attributes -band [IO.FileAttributes]::ReparsePoint }).Count) { throw 'Reparse points are not supported.' }
    if (@($actual | Where-Object { !$_.PSIsContainer }).Count -ne $seen.Count) { throw 'Unexpected backup payload files.' }
    foreach ($required in @('payload/database.sql','payload/snapshot.json','payload/wordpress/wp-config.php','payload/config/credentials.json','payload/config/php.ini','payload/php/php.exe','payload/mariadb/bin/mariadbd.exe','payload/python-runtime/python.exe','payload/project/scripts/router.php')) { if (!$seen.ContainsKey($required)) { throw 'Required recovery component absent.' } }
    if ($m.mfa_key_storage -eq 'private-config-v1') {
        foreach ($required in @('payload/config/mfa-key/encryption.key','payload/project/scripts/mfa-key-bootstrap.php','payload/project/scripts/mfa-key-readonly.php')) {
            if (!$seen.ContainsKey($required)) { throw 'Required managed MFA recovery component absent.' }
        }
    } elseif ($m.mfa_key_storage -and $m.mfa_key_storage -ne 'native-db') {
        throw 'Unknown MFA key storage mode.'
    }
    return $m
}
function Get-RecoveryRoot([string]$Name) {
    if ($Name -notmatch '^[a-z0-9][a-z0-9-]{2,39}$') { throw 'Restore name must be 3-40 lowercase letters/digits/hyphens.' }
    return Assert-RecoveryChild (Join-Path $LocalRoot "restores\$Name") (Join-Path $LocalRoot 'restores')
}
function Start-RecoveryDatabase([string]$Root,[switch]$Bootstrap) {
    $l=Join-Path $Root '.local'; $s=Get-Content -LiteralPath "$l\restore.json" -Raw | ConvertFrom-Json
    $database=Get-OffsideMariaRoot $l
    if (Test-LocalPort $s.db_port) { throw 'Restore database port is occupied; no process was touched.' }
    $args=@("--defaults-file=`"$l\mariadb.ini`"")
    if ($Bootstrap) { $args += "--init-file=`"$l\run\bootstrap.sql`"" }
    # Native log-error file avoids PowerShell redirect workers holding the launcher open.
    $exe=Join-Path $database 'bin\mariadbd.exe'
    $p=Start-Process -FilePath $exe -ArgumentList $args -WindowStyle Hidden -PassThru
    Write-Utf8 "$l\run\db-process.json" (@{id=$p.Id;ticks=$p.StartTime.ToUniversalTime().Ticks.ToString();exe=$exe}|ConvertTo-Json)
    for($n=0;$n -lt 100 -and !(Test-LocalPort $s.db_port);$n++){if($p.HasExited){throw 'Isolated MariaDB failed to start; inspect its private log.'};Start-Sleep -Milliseconds 200}
    if (!(Test-LocalPort $s.db_port)) { throw 'Isolated MariaDB startup timeout.' }
}
function Start-RecoveryWeb([string]$Root) {
    $l=Join-Path $Root '.local'; $s=Get-Content -LiteralPath "$l\restore.json" -Raw | ConvertFrom-Json
    if(Test-LocalPort $s.web_port){throw 'Restore web port is occupied; no process was touched.'}
    if (Test-Path -LiteralPath "$l/run/recovery.pause") { throw 'Restore is paused for maintenance.' }
    Invoke-RecoveryPhp "$l/php/php.exe" "$l/php.ini" @((Join-Path $ProjectRoot 'scripts/recovery-preflight.php'),$Root)
    # PHP error_log is configured inside this target; no parent-owned redirect threads.
    $p=Start-Process -FilePath "$l\php\php.exe" -ArgumentList @('-c',"`"$l\php.ini`"",'-S',"127.0.0.1:$($s.web_port)",'-t',"`"$l\wordpress`"","`"$Root\scripts\router.php`"") -WindowStyle Hidden -PassThru
    Write-Utf8 "$l\run\web-process.json" (@{id=$p.Id;ticks=$p.StartTime.ToUniversalTime().Ticks.ToString();exe=[IO.Path]::GetFullPath("$l\php\php.exe")}|ConvertTo-Json)
    for($n=0;$n -lt 60 -and !(Test-LocalPort $s.web_port);$n++){if($p.HasExited){throw 'Restore web server failed to start.'};Start-Sleep -Milliseconds 200}
    if(!(Test-LocalPort $s.web_port)){throw 'Restore web startup timeout.'}
}
function Stop-RecoveryProcesses([string]$Root) {
    $l=Join-Path $Root '.local'
    foreach($kind in @('web','db')) {
        $path="$l\run\$kind-process.json"; if(!(Test-Path -LiteralPath $path)){continue}
        $state=Get-Content -LiteralPath $path -Raw|ConvertFrom-Json; $p=Get-Process -Id $state.id -ErrorAction SilentlyContinue
        if($p){if($p.Path -ne $state.exe -or $p.StartTime.ToUniversalTime().Ticks.ToString() -ne $state.ticks -or !$p.Path.StartsWith($Root,[StringComparison]::OrdinalIgnoreCase)){throw 'Restore PID identity mismatch; unrelated process left untouched.'}
            if($kind -eq 'db'){$admin=Join-Path (Split-Path $state.exe -Parent) 'mariadb-admin.exe';& $admin "--defaults-file=$l\db-admin.ini" shutdown | Out-Null;if($LASTEXITCODE -ne 0){throw 'Could not gracefully stop restore DB.'}}else{Stop-Process -Id $p.Id}
            if(!$p.WaitForExit(15000)){throw 'Isolated process did not stop within 15 seconds.'}
        }
    }
}
