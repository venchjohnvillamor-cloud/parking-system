param(
    [string]$BaseUrl = '/'
)

$ErrorActionPreference = 'Stop'

$repositoryRoot = Split-Path -Parent $PSScriptRoot
$deployRoot = Join-Path $PSScriptRoot 'dist'
$htdocsRoot = Join-Path $deployRoot 'htdocs'
$privateRoot = Join-Path $htdocsRoot 'private'

$basePath = $BaseUrl.Trim()
if ($basePath -eq '') {
    $basePath = '/'
}
if ($basePath -notmatch '^/(?:[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*)?/?$' -or $basePath.StartsWith('//')) {
    throw 'BaseUrl must be / or a slash-prefixed path containing letters, numbers, dots, underscores, tildes, or hyphens.'
}
foreach ($segment in $basePath.Split('/')) {
    if ($segment -eq '.' -or $segment -eq '..') {
        throw 'BaseUrl cannot contain dot path segments.'
    }
}
$basePath = '/' + ($basePath.Trim('/'))
if ($basePath -eq '/') {
    $baseHref = '/'
} else {
    $baseHref = $basePath + '/'
}

if (Test-Path -LiteralPath $deployRoot) {
    Remove-Item -LiteralPath $deployRoot -Recurse -Force
}
New-Item -ItemType Directory -Path $htdocsRoot -Force | Out-Null
New-Item -ItemType Directory -Path $privateRoot -Force | Out-Null

$publicSource = Join-Path $repositoryRoot 'private-pages'
Get-ChildItem -LiteralPath $publicSource -Force | ForEach-Object {
    Copy-Item -LiteralPath $_.FullName -Destination $htdocsRoot -Recurse -Force
}

$publicAssetsSource = Join-Path $repositoryRoot 'public'
Get-ChildItem -LiteralPath $publicAssetsSource -Force | ForEach-Object {
    Copy-Item -LiteralPath $_.FullName -Destination $htdocsRoot -Recurse -Force
}

$privateItems = @(
    'app',
    'database',
    'tools',
    'config.example.php',
    'composer.json',
    'composer.lock'
)
foreach ($itemName in $privateItems) {
    $sourcePath = Join-Path $repositoryRoot $itemName
    if (Test-Path -LiteralPath $sourcePath) {
        Copy-Item -LiteralPath $sourcePath -Destination $privateRoot -Recurse -Force
    }
}

Copy-Item -LiteralPath (Join-Path $repositoryRoot '.htaccess') -Destination $htdocsRoot -Force
New-Item -ItemType Directory -Path (Join-Path $privateRoot 'logs') -Force | Out-Null
[System.IO.File]::WriteAllText(
    (Join-Path $privateRoot 'logs\.gitkeep'),
    '',
    (New-Object System.Text.UTF8Encoding($false))
)
[System.IO.File]::WriteAllText(
    (Join-Path $privateRoot '.htaccess'),
    "Require all denied`r`n",
    (New-Object System.Text.UTF8Encoding($false))
)

$configExamplePath = Join-Path $privateRoot 'config.example.php'
$configExample = [System.IO.File]::ReadAllText($configExamplePath)
$configExample = $configExample.Replace("'env' => 'local'", "'env' => 'production'")
$configExample = $configExample.Replace(
    "'base_url' => '/parking-system/public'",
    "'base_url' => '$basePath'"
)
$configExample = $configExample.Replace("'host' => '127.0.0.1'", "'host' => 'REPLACE_WITH_INFINITYFREE_DATABASE_HOST'")
$configExample = $configExample.Replace("'name' => 'parking_system'", "'name' => 'REPLACE_WITH_DATABASE_NAME'")
$configExample = $configExample.Replace("'username' => 'root'", "'username' => 'REPLACE_WITH_DATABASE_USERNAME'")
$configExample = $configExample.Replace("'password' => 'your-local-password'", "'password' => 'REPLACE_WITH_DATABASE_PASSWORD'")
[System.IO.File]::WriteAllText(
    $configExamplePath,
    $configExample,
    (New-Object System.Text.UTF8Encoding($false))
)

$htaccessPath = Join-Path $htdocsRoot '.htaccess'
$htaccess = [System.IO.File]::ReadAllText($htaccessPath)
$htaccess = $htaccess.Replace('PARKWISE_APP_ENV=local', 'PARKWISE_APP_ENV=production')
$errorDocumentBase = $basePath.TrimEnd('/')
$htaccess = $htaccess.TrimEnd() + "`r`nErrorDocument 404 $errorDocumentBase/errors/404.php`r`nErrorDocument 500 $errorDocumentBase/errors/500.php`r`n"
[System.IO.File]::WriteAllText(
    $htaccessPath,
    $htaccess,
    (New-Object System.Text.UTF8Encoding($false))
)

$errorPageBaseExpression = "(?s)\`$errorBaseHref = defined\('APP_BASE_URL'\).*?;"
$errorPageBaseReplacement = "`$errorBaseHref = '$baseHref';"
foreach ($errorPage in @('404.php', '500.php')) {
    $errorPagePath = Join-Path $htdocsRoot (Join-Path 'errors' $errorPage)
    $errorPageText = [System.IO.File]::ReadAllText($errorPagePath)
    $errorPageText = [regex]::Replace($errorPageText, $errorPageBaseExpression, $errorPageBaseReplacement)
    [System.IO.File]::WriteAllText(
        $errorPagePath,
        $errorPageText,
        (New-Object System.Text.UTF8Encoding($false))
    )
}

$seedScripts = Get-ChildItem -LiteralPath (Join-Path $privateRoot 'app\cli') -Filter 'seed_*.php' -File -ErrorAction SilentlyContinue
foreach ($seedScript in $seedScripts) {
    Remove-Item -LiteralPath $seedScript.FullName -Force
}
$defaultAccountMigration = Join-Path $privateRoot 'database\migrations\parkwise_default_test_accounts.sql'
if (Test-Path -LiteralPath $defaultAccountMigration) {
    Remove-Item -LiteralPath $defaultAccountMigration -Force
}

$composerCommand = Get-Command composer -ErrorAction SilentlyContinue
if ($null -eq $composerCommand) {
    throw 'Composer is required to build the production package.'
}
$composerArguments = @('install', '--no-dev', '--optimize-autoloader', "--working-dir=$privateRoot")
$phpModules = & php -m
if ($LASTEXITCODE -ne 0) {
    throw 'PHP is required to build the production package.'
}
if ($phpModules -notcontains 'gd') {
    Write-Warning "Local PHP lacks GD; ignoring only Composer's ext-gd platform check for the packaged build."
    $composerArguments += '--ignore-platform-req=ext-gd'
}
& composer @composerArguments
if ($LASTEXITCODE -ne 0) {
    throw "Composer install failed with exit code $LASTEXITCODE."
}

$vendorRoot = Join-Path $privateRoot 'vendor'
$pruneDirectories = Get-ChildItem -LiteralPath $vendorRoot -Directory -Recurse |
    Where-Object { $_.Name -in @('docs', 'tests', 'examples') } |
    Sort-Object { $_.FullName.Length } -Descending
foreach ($directory in $pruneDirectories) {
    Remove-Item -LiteralPath $directory.FullName -Recurse -Force
}

$unusedTcpdfFiles = @(
    'tecnickcom\tcpdf\fonts\cid0ct.php',
    'tecnickcom\tcpdf\fonts\cid0cs.php',
    'tecnickcom\tcpdf\fonts\cid0jp.php',
    'tecnickcom\tcpdf\fonts\cid0kr.php',
    'tecnickcom\tcpdf\fonts\freeserif.z'
)
foreach ($relativePath in $unusedTcpdfFiles) {
    $optionalFile = Join-Path $vendorRoot $relativePath
    if (Test-Path -LiteralPath $optionalFile) {
        Remove-Item -LiteralPath $optionalFile -Force
    }
}

$allItems = @(Get-ChildItem -LiteralPath $deployRoot -Force -Recurse)
$fileCount = @($allItems | Where-Object { -not $_.PSIsContainer }).Count
$folderCount = @($allItems | Where-Object { $_.PSIsContainer }).Count
Write-Output ("Deployment package: {0} files, {1} folders." -f $fileCount, $folderCount)
if ($fileCount + $folderCount -gt 25000) {
    Write-Warning 'Deployment package exceeds 25,000 total files and folders.'
}

$largeCodeFiles = Get-ChildItem -LiteralPath $deployRoot -File -Recurse |
    Where-Object {
        $_.Length -gt 1MB -and $_.Extension -match '^\.(php|js|html)$'
    } |
    Sort-Object FullName
if ($largeCodeFiles.Count -eq 0) {
    Write-Output 'PHP, JavaScript and HTML files over 1 MB: none.'
} else {
    Write-Output 'PHP, JavaScript and HTML files over 1 MB:'
    foreach ($file in $largeCodeFiles) {
        Write-Output ("{0} ({1:N2} MB)" -f $file.FullName, ($file.Length / 1MB))
    }
}
