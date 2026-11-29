. "$PSScriptRoot\media-runtime-common.ps1"
$active = Join-Path $LocalRoot 'media-tools'
$python = Join-Path $active 'Scripts/python.exe'
if (Test-Path -LiteralPath $active) {
    if (!(Test-Path -LiteralPath $python) -or (& $python --version) -ne "Python $($MediaRuntime.version)") {
        throw 'Existing worker preserved. For an upgrade, use update-media-worker.ps1 with a verified backup.'
    }
    $result = Test-OffsideMediaRuntime $python
} else {
    $stage = Join-Path $LocalRoot "media-tools-staging-$([guid]::NewGuid().ToString('N'))"
    $result = New-OffsideMediaRuntime (Join-Path $stage 'Scripts') -Download
    Move-Item -LiteralPath $stage -Destination $active
}
Write-Output "Project media worker ready: CPython $($result.python) x64, Pillow $($result.packages.pillow), pikepdf $($result.packages.pikepdf)."
