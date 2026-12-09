# Bản thử (staging): chép DB thật sang tiktok_auto_staging + gương kho video + ảnh, rồi migrate code đang sửa.
# Chỉ ĐỌC dữ liệu thật. Bản thử không nối hub, không Telegram, không queue/scheduler -> không đăng bài thật.
# Chạy:  powershell -ExecutionPolicy Bypass -File tools\ban-thu\lam-moi.ps1
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path "$PSScriptRoot\..\..").Path
$pg = "$root\runtime\pgsql\bin"
$php = "$root\runtime\php\php.exe"
$live = 'tiktok_auto'
$db = 'tiktok_auto_staging'
$appThat = 'P:\TikTok Auto Kid'              # app thật đang chạy (ảnh, media bài đăng)
$hubThat = 'P:/TikTok Auto Kid Data'          # kho video thật
$hubThu = 'P:/TikTok Auto Kid Data - ban thu' # gương kho cho bản thử (hard link, không tốn chỗ)
$conn = @('-h', '127.0.0.1', '-p', '5433', '-U', 'postgres')
$env:PGPASSWORD = ((Get-Content "$root\.env" | Where-Object { $_ -match '^DB_PASSWORD=' }) -replace '^DB_PASSWORD=', '').Trim('"')

# 1. .env.staging = .env + các khoá cách ly (ghi lại mỗi lần để luôn đúng)
$over = [ordered]@{
    'APP_ENV' = 'staging'; 'APP_URL' = 'http://localhost:8020'; 'DB_DATABASE' = $db
    'FORK_HUB_PATH' = "`"$hubThu`""; 'FORK_HUB_URL' = 'http://127.0.0.1:9'; 'FORK_HUB_KEY' = ''
    'FORK_TELEGRAM_BOT_TOKEN' = ''; 'QUEUE_CONNECTION' = 'sync'
}
$left = [ordered]@{} + $over
$lines = Get-Content "$root\.env" | ForEach-Object {
    $k = ($_ -split '=', 2)[0]
    if ($left.Contains($k)) { "$k=$($left[$k])"; $left.Remove($k) } else { $_ }
}
$lines += $left.GetEnumerator() | ForEach-Object { "$($_.Key)=$($_.Value)" }
[IO.File]::WriteAllLines("$root\.env.staging", $lines)

# 2. DB
$dump = Join-Path $env:TEMP 'tiktok_auto_staging.dump'
Write-Host '[1/4] Chep DB that ...'
& "$pg\pg_dump.exe" @conn -Fc -f $dump $live
if ($LASTEXITCODE) { throw 'pg_dump loi' }
& "$pg\psql.exe" @conn -d postgres -q -c "DROP DATABASE IF EXISTS $db WITH (FORCE);" -c "CREATE DATABASE $db;"
if ($LASTEXITCODE) { throw 'tao DB ban thu loi' }
& "$pg\pg_restore.exe" @conn -d $db --no-owner $dump
if ($LASTEXITCODE) { throw 'pg_restore loi' }
Remove-Item $dump
# Video trỏ sang gương: bản thử dời / xoá video chỉ đụng gương.
& "$pg\psql.exe" @conn -d $db -q -c "UPDATE fork_auto_videos SET path = replace(path, '$hubThat/', '$hubThu/'), json_path = replace(json_path, '$hubThat/', '$hubThu/');"

# 3. Gương kho video (làm lại từ đầu để không giữ file thật đã xoá)
Write-Host '[2/4] Tao guong kho video (hard link) ...'
if (Test-Path $hubThu) { Remove-Item $hubThu -Recurse -Force }
& python "$PSScriptRoot\guong.py" $hubThat $hubThu
if ($LASTEXITCODE) { throw 'tao guong loi' }

# Kho riêng: mỗi thư mục anh theo dõi cũng dùng gương "<thư mục> - ban thu" (bản thử dời "Đã đăng" / xoá không đụng file thật).
$rieng = & "$pg\psql.exe" @conn -d $db -tA -c "SELECT path FROM fork_rieng_folders;"
foreach ($that in @($rieng | Where-Object { $_ -and (Test-Path $_) })) {
    $thu = ($that.TrimEnd('/', '\')) + ' - ban thu'
    if (Test-Path $thu) { Remove-Item $thu -Recurse -Force }
    & python "$PSScriptRoot\guong.py" $that $thu
    if ($LASTEXITCODE) { throw "tao guong Kho rieng loi: $that" }
    $a = $that.TrimEnd('/', '\').Replace("'", "''"); $b = $thu.Replace("'", "''")
    & "$pg\psql.exe" @conn -d $db -q -c "UPDATE fork_rieng_folders SET path = '$b' WHERE path = '$a' OR path = '$a/';" -c "UPDATE fork_auto_videos SET path = replace(path, '$a/', '$b/') WHERE source = 'rieng';"
}

# 4. Ảnh: chép thư mục nhỏ; media bài đăng (lớn) chỉ cho xem qua web (junction trong public\storage, app không xoá qua đường này)
Write-Host '[3/4] Chep anh ...'
foreach ($d in 'product-covers', 'rieng-covers', 'rieng-thumbs', 'public\avatars') {
    robocopy "$appThat\storage\app\$d" "$root\storage\app\$d" /MIR /NFL /NDL /NJH /NJS /NP | Out-Null
}
$pub = "$root\public\storage"
if (Test-Path $pub) {
    # Gỡ junction bằng rmdir (chỉ gỡ liên kết) TRƯỚC khi xoá thư mục: Remove-Item -Recurse có thể lần vào media thật.
    foreach ($j in "$pub\avatars", "$pub\medias") { if (Test-Path $j) { cmd /c rmdir "$j" | Out-Null } }
    if ((Get-Item $pub).Attributes.HasFlag([IO.FileAttributes]::ReparsePoint)) { cmd /c rmdir "$pub" | Out-Null }
    else { Remove-Item $pub -Recurse -Force }
}
New-Item -ItemType Directory $pub | Out-Null
cmd /c mklink /J "$pub\avatars" "$root\storage\app\public\avatars" | Out-Null
cmd /c mklink /J "$pub\medias" "$appThat\storage\app\public\medias" | Out-Null

# 5. Migrate code đang sửa
Write-Host '[4/4] Migrate ...'
Push-Location $root
try {
    $env:APP_ENV = 'staging'
    & $php artisan config:clear | Out-Null
    & $php artisan migrate --force
    if ($LASTEXITCODE) { throw 'migrate loi' }
} finally { Remove-Item Env:APP_ENV; Pop-Location }
if (Test-Path "$root\public\hot") { Remove-Item "$root\public\hot" }   # Vite dev cũ làm trang trắng

Write-Host 'Xong. Mo ban thu: tools\ban-thu\chay.cmd -> http://localhost:8020'
