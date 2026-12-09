# Bản thử (staging): chép DB thật sang tiktok_auto_staging rồi chạy migrate của code đang sửa.
# Chỉ ĐỌC DB thật (pg_dump). Bản thử không nối hub, không Telegram, không có queue/scheduler -> không đăng bài thật.
# Chạy:  powershell -ExecutionPolicy Bypass -File tools\ban-thu\lam-moi.ps1
$ErrorActionPreference = 'Stop'
$root = Resolve-Path "$PSScriptRoot\..\.."
$pg = "$root\runtime\pgsql\bin"
$php = "$root\runtime\php\php.exe"
$live = 'tiktok_auto'
$db = 'tiktok_auto_staging'
$conn = @('-h', '127.0.0.1', '-p', '5433', '-U', 'postgres')
$env:PGPASSWORD = ((Get-Content "$root\.env" | Where-Object { $_ -match '^DB_PASSWORD=' }) -replace '^DB_PASSWORD=', '').Trim('"')

$envFile = "$root\.env.staging"
if (-not (Test-Path $envFile)) {
    $over = @{
        'APP_ENV' = 'staging'; 'APP_URL' = 'http://localhost:8020'; 'DB_DATABASE' = $db
        'FORK_HUB_URL' = 'http://127.0.0.1:9'; 'FORK_HUB_KEY' = ''; 'FORK_TELEGRAM_BOT_TOKEN' = ''
        'QUEUE_CONNECTION' = 'sync'
    }
    $lines = Get-Content "$root\.env" | ForEach-Object {
        $k = ($_ -split '=', 2)[0]
        if ($over.ContainsKey($k)) { "$k=$($over[$k])"; $over.Remove($k) } else { $_ }
    }
    $lines += $over.GetEnumerator() | ForEach-Object { "$($_.Key)=$($_.Value)" }
    [IO.File]::WriteAllLines($envFile, $lines)
    Write-Host "Đã tạo .env.staging"
}

$dump = Join-Path $env:TEMP 'tiktok_auto_staging.dump'
Write-Host "Chép DB thật ($live) ..."
& "$pg\pg_dump.exe" @conn -Fc -f $dump $live
if ($LASTEXITCODE) { throw 'pg_dump lỗi' }

& "$pg\psql.exe" @conn -d postgres -q -c "DROP DATABASE IF EXISTS $db WITH (FORCE);" -c "CREATE DATABASE $db;"
if ($LASTEXITCODE) { throw 'tạo DB bản thử lỗi' }

& "$pg\pg_restore.exe" @conn -d $db --no-owner $dump
if ($LASTEXITCODE) { throw 'pg_restore lỗi' }
Remove-Item $dump

Push-Location $root
try {
    $env:APP_ENV = 'staging'
    & $php artisan config:clear | Out-Null
    & $php artisan migrate --force
    if ($LASTEXITCODE) { throw 'migrate lỗi' }
} finally { Remove-Item Env:APP_ENV; Pop-Location }

Write-Host "Xong. Mở bản thử: tools\ban-thu\chay.cmd rồi vào http://localhost:8020"
