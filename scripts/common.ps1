$ErrorActionPreference = 'Stop'
$ProjectRoot = Split-Path $PSScriptRoot -Parent
$LocalRoot = Join-Path $ProjectRoot '.local'
$Php = Join-Path $LocalRoot 'php\php.exe'
$MariaPackage = Get-Content -LiteralPath (Join-Path $ProjectRoot 'config/mariadb-package.json') -Raw | ConvertFrom-Json
$WebRoot = Join-Path $LocalRoot 'wordpress'
$Utf8 = New-Object System.Text.UTF8Encoding($false)
if (Test-Path -LiteralPath (Join-Path $LocalRoot 'restore.json')) { throw 'Isolated restore: do not use the standard 8080/3307 scripts here. Use start-restored.ps1 / stop-restored.ps1 from the recovery controller project.' }
function Get-OffsideMariaRoot([string]$Local) {
    $ini = Join-Path $Local 'mariadb.ini'
    if (!(Test-Path -LiteralPath $ini)) { return Join-Path $Local $MariaPackage.directory }
    $entries = [regex]::Matches([IO.File]::ReadAllText($ini), '(?im)^basedir[ \t]*=[ \t]*([^\r\n]+)')
    if ($entries.Count -ne 1) { throw 'Expected one MariaDB basedir in the project configuration.' }
    $directory = [IO.Path]::GetFullPath($entries[0].Groups[1].Value.Trim())
    $leaf = Split-Path $directory -Leaf
    $allowed = @("mariadb-$($MariaPackage.previous_version)-winx64", $MariaPackage.directory)
    if (Test-Path -LiteralPath (Join-Path $Local 'restore.json')) { $allowed += 'mariadb' }
    if ($leaf -notin $allowed -or (Split-Path $directory -Parent) -ne $Local -or
        ((Get-Item -LiteralPath $directory).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw 'MariaDB basedir must be a project-owned runtime directory.'
    }
    return $directory
}
$MariaRoot = Get-OffsideMariaRoot $LocalRoot
function Write-Utf8($Path, $Value) { [IO.File]::WriteAllText($Path, $Value, $Utf8) }
function Invoke-LocalPhp([string[]]$Arguments) {
    & $Php -c (Join-Path $LocalRoot 'php.ini') @Arguments
    if ($LASTEXITCODE -ne 0) { throw "PHP failed (exit $LASTEXITCODE). See .local/logs." }
}
function Test-LocalPort([int]$Port) {
    $client = New-Object Net.Sockets.TcpClient
    try { $client.Connect('127.0.0.1', $Port); return $true } catch { return $false } finally { $client.Dispose() }
}
function Sync-Source {
    foreach ($item in @('themes\offside', 'plugins\offside-core')) {
        $target = Join-Path $WebRoot "wp-content\$item"
        New-Item -ItemType Directory -Force $target | Out-Null
        # Copy without deleting local files. Tracked source is authoritative.
        Copy-Item (Join-Path $ProjectRoot "wp-content\$item\*") $target -Recurse -Force
    }
}
