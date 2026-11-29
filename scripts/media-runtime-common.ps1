. "$PSScriptRoot\recovery-common.ps1"
$MediaRuntimeLock = Join-Path $ProjectRoot 'config/media-runtime.json'
$MediaRuntime = Get-Content -LiteralPath $MediaRuntimeLock -Raw | ConvertFrom-Json

function New-OffsideMediaRuntime([string]$Directory, [switch]$Download) {
    $cache = Join-Path $LocalRoot 'downloads'
    New-Item -ItemType Directory -Force $cache | Out-Null
    foreach ($pkg in (@($MediaRuntime) + @($MediaRuntime.wheels))) {
        $file = Join-Path $cache $pkg.archive
        if ($Download -and !(Test-Path -LiteralPath $file)) {
            $temp = "$file.$([guid]::NewGuid().ToString('N')).partial"
            Invoke-WebRequest -UseBasicParsing $pkg.url -OutFile $temp
            if ((Get-FileHash -LiteralPath $temp -Algorithm SHA256).Hash -ne $pkg.sha256) {
                throw "Downloaded archive failed SHA-256: $($pkg.archive)"
            }
            Move-Item -LiteralPath $temp -Destination $file
        }
        if ((Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash -ne $pkg.sha256) {
            throw "Archive failed SHA-256: $($pkg.archive)"
        }
    }
    if (Test-Path -LiteralPath $Directory) { throw 'Refusing to install into an existing Python directory.' }
    Expand-Archive -LiteralPath (Join-Path $cache $MediaRuntime.archive) -DestinationPath $Directory
    $version = ([string]$MediaRuntime.version).Split('.')
    $stdlib = "python$($version[0])$($version[1])"
    if (!(Test-Path -LiteralPath (Join-Path $Directory "$stdlib.zip"))) { throw 'Embedded standard library is missing.' }
    Write-Utf8 (Join-Path $Directory "$stdlib._pth") "$stdlib.zip`n.`nLib/site-packages`n"
    $python = Join-Path $Directory 'python.exe'
    & $python -B (Join-Path $PSScriptRoot 'media-runtime.py') install $MediaRuntimeLock $cache
    if ($LASTEXITCODE) { throw 'Pinned media wheel installation failed.' }
    Test-OffsideMediaRuntime $python
}

function Test-OffsideMediaRuntime([string]$Python) {
    $output = & $Python -B (Join-Path $PSScriptRoot 'media-runtime.py') inspect $MediaRuntimeLock
    if ($LASTEXITCODE -or @($output).Count -ne 1) { throw 'Media runtime inspection failed.' }
    return ($output | ConvertFrom-Json)
}
