param([switch]$Source, [string]$RestoreName)
. "$PSScriptRoot\php-runtime-common.ps1"

$target = Get-OffsidePhpTarget -Source:$Source -RestoreName $RestoreName
$local = Join-Path $target.Root '.local'
$directory = Join-Path $local 'php'
$ini = Join-Path $local 'php.ini'
$info = Get-OffsidePhpInfo $directory $ini
$response = Invoke-WebRequest -Uri "http://127.0.0.1:$($target.WebPort)/" -UseBasicParsing -TimeoutSec 25
if ($response.StatusCode -ne 200 -or $response.Content -notmatch 'name="offside-local" content="development"' -or
    $response.Headers['X-Robots-Tag'] -notmatch 'noindex') {
    throw 'Expected a healthy local Offside HTTP response with noindex.'
}
$listener = @(Get-NetTCPConnection -State Listen -LocalPort $target.WebPort -LocalAddress '127.0.0.1')
if ($listener.Count -ne 1) { throw 'Expected a single local web listener.' }
$process = Get-Process -Id $listener[0].OwningProcess
if ($process.Path -ne (Join-Path $directory 'php.exe') -or $process.MainModule.FileVersionInfo.ProductVersion -ne $info.version) {
    throw 'Listening process does not use the probed target PHP.'
}
$loaded = @{}
foreach ($module in $process.Modules) { $loaded[$module.ModuleName] = $module }
$runtimeFiles = @('php8.dll','libcrypto-3-x64.dll','libssl-3-x64.dll')
foreach ($extension in @('curl','fileinfo','gd','intl','mbstring','mysqli','openssl','pdo_mysql','zip')) {
    $runtimeFiles += "ext\php_$extension.dll"
}
$runtimeModules = foreach ($file in $runtimeFiles) {
    $name = Split-Path $file -Leaf
    if (!$loaded[$name] -or $loaded[$name].FileName -ne (Join-Path $directory $file)) {
        throw "Web listener did not load the bundled DLL: $name."
    }
    @{ name=$name; version=$loaded[$name].FileVersionInfo.ProductVersion }
}
if ($loaded['php8.dll'].FileVersionInfo.ProductVersion -ne $info.version) { throw 'Web listener PHP engine differs from CLI.' }
$report = @{ status='passed'; php=$info.version; sapi='cli-server'; pid=$process.Id; http=$response.StatusCode;
    web_modules=$runtimeModules; cli=$info }
$work = Join-Path $local 'php-update'
New-Item -ItemType Directory -Force $work | Out-Null
Write-Utf8 (Join-Path $work 'runtime-verification.json') ($report | ConvertTo-Json -Depth 5)
Write-Output "PASS: HTTP PHP $($info.version) NTS x64; $($runtimeModules.Count) bundled DLLs verified in the listening process."
Write-Output "CLI with the same runtime/config: $($info.openssl); cURL $($info.curl); TLS $($info.curl_tls); libxml $($info.libxml); ICU $($info.icu); zlib $($info.zlib); libzip $($info.libzip)."
