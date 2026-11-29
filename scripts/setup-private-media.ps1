. "$PSScriptRoot\common.ps1"
$mediaRoot = Join-Path $LocalRoot 'private-media'
$legacyRoot = Join-Path $WebRoot 'wp-content\uploads'
$backupRoot = Join-Path $LocalRoot ('backups\uploads-before-private-' + (Get-Date -Format 'yyyyMMddHHmmss'))
$workspaceFull = [IO.Path]::GetFullPath($ProjectRoot).TrimEnd('\') + '\'
foreach($target in @($mediaRoot,$legacyRoot,$backupRoot)) {
    if(![IO.Path]::GetFullPath($target).StartsWith($workspaceFull,[StringComparison]::OrdinalIgnoreCase)){throw 'Media migration target outside this project'}
}
New-Item -ItemType Directory -Force $mediaRoot | Out-Null
$copied = 0
if(Test-Path -LiteralPath $legacyRoot) {
    $files = Get-ChildItem -LiteralPath $legacyRoot -Recurse -File | Where-Object { $_.Name -ne '.htaccess' }
    foreach($file in $files) {
        $relative = $file.FullName.Substring($legacyRoot.Length).TrimStart('\')
        $target = Join-Path $mediaRoot $relative
        New-Item -ItemType Directory -Force (Split-Path $target -Parent) | Out-Null
        if(Test-Path -LiteralPath $target) {
            if((Get-FileHash -LiteralPath $target).Hash -ne (Get-FileHash -LiteralPath $file.FullName).Hash){throw 'Existing private media differs; refusing to overwrite'}
        } else { Copy-Item -LiteralPath $file.FullName -Destination $target }
        if((Get-FileHash -LiteralPath $target).Hash -ne (Get-FileHash -LiteralPath $file.FullName).Hash){throw 'Media copy verification failed'}
        $copied++
    }
    if($copied -gt 0){ Move-Item -LiteralPath $legacyRoot -Destination $backupRoot }
}
New-Item -ItemType Directory -Force $legacyRoot | Out-Null
Write-Utf8 (Join-Path $legacyRoot '.htaccess') "Require all denied`n"
$configPath = Join-Path $WebRoot 'wp-config.php'
$config = [IO.File]::ReadAllText($configPath)
if($config -notmatch "define\( 'OFFSIDE_MEDIA_ROOT'") {
    $marker = "if ( ! defined( 'ABSPATH' ) )"
    if(!$config.Contains($marker)){throw 'Unknown local wp-config format; no overwrite performed'}
    $config = $config.Replace($marker, "define( 'OFFSIDE_MEDIA_ROOT', dirname( __DIR__ ) . '/private-media' );`n$marker")
    Write-Utf8 $configPath $config
}
Sync-Source
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'setup-private-media.php'))
Write-Output "Verified $copied media files; preserved legacy copy outside webroot. No files deleted."
