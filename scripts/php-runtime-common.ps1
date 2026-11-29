. "$PSScriptRoot\recovery-common.ps1"

$OffsidePhpPackage = Get-Content -LiteralPath (Join-Path $ProjectRoot 'config/php-package.json') -Raw | ConvertFrom-Json

function Get-OffsidePhpTarget([switch]$Source, [string]$RestoreName) {
    if ([bool]$Source -eq [bool]$RestoreName) { throw 'Specify exactly one of -Source or -RestoreName.' }
    if ($Source) { return @{ Root=$ProjectRoot; WebPort=8080; DbPort=3307 } }
    $root = Get-RecoveryRoot $RestoreName
    $local = Join-Path $root '.local'
    foreach ($path in @((Split-Path $root -Parent), $root, $local)) {
        if ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Restore target must not traverse a junction or symlink.' }
    }
    if (!(Test-Path -LiteralPath (Join-Path $local 'RESTORED'))) { throw 'No successfully restored instance with this name.' }
    $record = Get-Content -LiteralPath (Join-Path $local 'restore.json') -Raw | ConvertFrom-Json
    if ($record.name -ne $RestoreName -or $record.source_project -ne $ProjectRoot -or
        $record.web_port -in @(8080,3307) -or $record.db_port -in @(8080,3307) -or
        $record.web_port -eq $record.db_port -or $record.origin -ne "http://127.0.0.1:$($record.web_port)") {
        throw 'Restore identity or port mismatch.'
    }
    return @{ Root=$root; WebPort=[int]$record.web_port; DbPort=[int]$record.db_port; Backup=$record.backup }
}

function Get-OffsidePhpInfo([string]$Directory, [string]$Ini, [switch]$Staged) {
    $arguments = @('-c', $Ini, '-d', 'display_errors=stderr', '-d', 'display_startup_errors=1', '-d', 'log_errors=0')
    if ($Staged) { $arguments += @('-d', "extension_dir=$(Join-Path $Directory 'ext')") }
    $code = @'
$curl = extension_loaded('curl') ? curl_version() : [];
echo json_encode([
    'version' => PHP_VERSION, 'int_size' => PHP_INT_SIZE, 'os' => PHP_OS_FAMILY,
    'zts' => (bool) PHP_ZTS, 'ini' => php_ini_loaded_file(),
    'extension_dir' => ini_get('extension_dir'), 'modules' => get_loaded_extensions(),
    'openssl' => defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : null,
    'curl' => $curl['version'] ?? null, 'curl_tls' => $curl['ssl_version'] ?? null,
    'libxml' => defined('LIBXML_DOTTED_VERSION') ? LIBXML_DOTTED_VERSION : null,
    'icu' => defined('INTL_ICU_VERSION') ? INTL_ICU_VERSION : null,
    'libzip' => defined('ZipArchive::LIBZIP_VERSION') ? ZipArchive::LIBZIP_VERSION : null,
    'zlib' => defined('ZLIB_VERSION') ? ZLIB_VERSION : null,
], JSON_THROW_ON_ERROR);
'@
    $output = & (Join-Path $Directory 'php.exe') @arguments -r $code 2>&1
    if ($LASTEXITCODE -ne 0 -or @($output).Count -ne 1 -or $output -isnot [string]) { throw 'PHP runtime probe failed or reported a startup diagnostic.' }
    $info = $output | ConvertFrom-Json
    if ($info.os -ne 'Windows' -or $info.int_size -ne 8 -or $info.zts -or
        [IO.Path]::GetFullPath($info.ini) -ne [IO.Path]::GetFullPath($Ini) -or
        [IO.Path]::GetFullPath($info.extension_dir) -ne [IO.Path]::GetFullPath((Join-Path $Directory 'ext'))) {
        throw 'Expected Windows x64 NTS with the target configuration and extensions.'
    }
    foreach ($module in @('curl','dom','fileinfo','gd','intl','libxml','mbstring','mysqli','mysqlnd','openssl','pdo_mysql','SimpleXML','zip','zlib')) {
        if ($module -notin $info.modules) { throw "Required PHP module missing: $module." }
    }
    return $info
}
