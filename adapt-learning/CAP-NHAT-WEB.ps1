# Cap nhat web len hosting qua FTP (chi gui tep moi hoac vua sua).
# Web TOAN THICH UNG (toanthichung.wuaze.com) - thong tin FTP rieng, khong lan voi cac web khac.
# Lan dau: chi can go mat khau FTP (= mat khau tai khoan hosting if0_43470936, xem trong InfinityFree > Account Details > Password).
# Mat khau duoc ma hoa bang Windows (chi tai khoan Windows nay giai ma duoc), luu ngoai thu muc web.
# Nhap lai thong tin FTP: chay  CAP-NHAT-WEB.bat -reset    Gui lai toan bo: CAP-NHAT-WEB.bat -all
$ErrorActionPreference = 'Stop'
try { [Console]::OutputEncoding = [Text.Encoding]::UTF8 } catch {}
$root = Split-Path -Parent $MyInvocation.MyCommand.Path
$cfgFile = Join-Path $env:APPDATA 'toanthichung-ftp.json'
$stateFile = Join-Path $env:APPDATA 'toanthichung-ftp-state.json'

if ($args -contains '-reset' -and (Test-Path $cfgFile)) { Remove-Item $cfgFile -Force }
if ($args -contains '-all' -and (Test-Path $stateFile)) { Remove-Item $stateFile -Force }

if (-not (Test-Path $cfgFile)) {
    Write-Host ''
    Write-Host '=== Lan dau: nhap mat khau FTP cua web TOAN THICH UNG ===' -ForegroundColor Cyan
    Write-Host 'May chu FTP: ftpupload.net   Tai khoan: if0_43470936   Thu muc: htdocs'
    Write-Host 'Mat khau: InfinityFree > tai khoan if0_43470936 > Account Details > Password (bam con mat de xem).'
    $h = 'ftpupload.net'; $u = 'if0_43470936'; $d = 'htdocs'
    $p = Read-Host 'FTP Password (go hoac dan xong bam Enter, chu se khong hien)' -AsSecureString
    [pscustomobject]@{ host = $h; user = $u; pass = (ConvertFrom-SecureString $p); dir = $d; ssl = $null } |
        ConvertTo-Json | Set-Content -Path $cfgFile -Encoding UTF8
}
$cfg = Get-Content $cfgFile -Raw -Encoding UTF8 | ConvertFrom-Json
$cred = New-Object System.Net.NetworkCredential($cfg.user, (ConvertTo-SecureString $cfg.pass))
$useSsl = if ($null -eq $cfg.ssl) { $true } else { [bool]$cfg.ssl }

function New-Req([string]$rel, [string]$method) {
    $parts = @($cfg.dir) + ($rel -split '/' | Where-Object { $_ -ne '' })
    $path = ($parts | ForEach-Object { [Uri]::EscapeDataString($_) }) -join '/'
    $r = [System.Net.FtpWebRequest]::Create([Uri]("ftp://$($cfg.host)/$path"))
    $r.Method = $method; $r.Credentials = $cred; $r.UsePassive = $true; $r.UseBinary = $true
    $r.KeepAlive = $true; $r.Timeout = 60000; $r.ReadWriteTimeout = 120000; $r.EnableSsl = $script:useSsl
    return $r
}

# Kiem tra ket noi (thu FTP co ma hoa truoc, khong duoc thi dung FTP thuong)
Write-Host "Dang ket noi $($cfg.host) ..."
$ok = $false
foreach ($try in @($useSsl, (-not $useSsl))) {
    $script:useSsl = $try
    try {
        $resp = (New-Req '' ([System.Net.WebRequestMethods+Ftp]::ListDirectory)).GetResponse(); $resp.Close()
        $ok = $true; break
    } catch {
        $msg = $_.Exception.Message
        if ($msg -match '530') { break }
    }
}
if (-not $ok) {
    Write-Host ''
    Write-Host "LOI: khong dang nhap duoc FTP. $msg" -ForegroundColor Red
    if ($msg -match '530') {
        Remove-Item $cfgFile -Force -ErrorAction SilentlyContinue
        Write-Host 'Sai ten dang nhap hoac mat khau FTP. Bam dup lai CAP-NHAT-WEB.bat de nhap lai.' -ForegroundColor Yellow
        Write-Host '(Tai khoan hosting moi tao co the can 5-10 phut moi dang nhap FTP duoc.)' -ForegroundColor Yellow
    } else {
        Write-Host 'Kiem tra lai mang roi bam dup lai CAP-NHAT-WEB.bat.' -ForegroundColor Yellow
    }
    exit 1
}
if ($cfg.ssl -ne $script:useSsl) {
    $cfg | Add-Member -NotePropertyName ssl -NotePropertyValue $script:useSsl -Force
    $cfg | ConvertTo-Json | Set-Content -Path $cfgFile -Encoding UTF8
}

# Chon tep can gui
$skipDirs = @('Hướng dẫn', 'Huong dan', 'Tai lieu', 'Tài liệu')
# Bo Python chay tren trinh duyet (chi dung cho mon Lap trinh) - web Toan khong can, bot 12 MB
$keepOnly = @{ 'config' = @('.htaccess', 'config.sample.php'); 'storage' = @('.htaccess', '.gitkeep'); 'uploads' = @('.htaccess', '.gitkeep') }
$files = @()
Get-ChildItem -Path $root -Recurse -File -Force | ForEach-Object {
    $rel = $_.FullName.Substring($root.Length).TrimStart('\', '/') -replace '\\', '/'
    $top = ($rel -split '/')[0]
    if ($rel -notmatch '/') {
        if ($_.Extension -in '.bat', '.ps1', '.md', '.zip', '.rar', '.log', '.txt', '.csv', '.xlsx', '.docx', '.pdf') { return }
    } elseif ($keepOnly.ContainsKey($top)) {
        $rest = $rel.Substring($top.Length + 1)
        if ($rest -match '/' -or $keepOnly[$top] -notcontains $rest) { return }
    }
    if ($rel -match '(^|/)(\.git|node_modules)/') { return }
    if ($rel -like 'assets/vendor/pyodide/*') { return }
    # Thư mục tài liệu nội bộ (hướng dẫn sử dụng, bàn giao...): không đưa lên web
    if ($top -in $skipDirs) { return }
    $files += [pscustomobject]@{ rel = $rel; full = $_.FullName; sig = "$($_.Length)|$($_.LastWriteTimeUtc.Ticks)" }
}

$stateKey = "$($cfg.host)/$($cfg.user)/$($cfg.dir)"
$state = @{}
if (Test-Path $stateFile) {
    $saved = Get-Content $stateFile -Raw -Encoding UTF8 | ConvertFrom-Json
    if ($saved.key -eq $stateKey) { $saved.files.PSObject.Properties | ForEach-Object { $state[$_.Name] = $_.Value } }
}
function Save-State {
    [pscustomobject]@{ key = $stateKey; files = $state } | ConvertTo-Json -Depth 3 | Set-Content -Path $stateFile -Encoding UTF8
}

$todo = @($files | Where-Object { $state[$_.rel] -ne $_.sig })
# Gui tep khoi dong sau cung de web khong loi giua chung khi dang cap nhat
$todo = @($todo | Sort-Object @{ Expression = { if ($_.rel -in 'index.php', 'app/bootstrap.php') { 1 } else { 0 } } }, @{ Expression = { $_.rel } })
if (-not $todo.Count) {
    Write-Host ''
    Write-Host 'Web tren mang da la ban moi nhat, khong co gi can gui.' -ForegroundColor Green
    exit 0
}
Write-Host "Can gui $($todo.Count) tep (tong $($files.Count) tep)."

$madeDirs = @{}
function Ensure-Dir([string]$relDir) {
    if (-not $relDir -or $madeDirs.ContainsKey($relDir)) { return }
    $parent = if ($relDir -match '/') { $relDir.Substring(0, $relDir.LastIndexOf('/')) } else { '' }
    Ensure-Dir $parent
    try { $r = (New-Req $relDir ([System.Net.WebRequestMethods+Ftp]::MakeDirectory)).GetResponse(); $r.Close() } catch {}
    $madeDirs[$relDir] = $true
}

$i = 0; $fail = 0
foreach ($f in $todo) {
    $i++
    $dir = if ($f.rel -match '/') { $f.rel.Substring(0, $f.rel.LastIndexOf('/')) } else { '' }
    Ensure-Dir $dir
    $done = $false
    for ($t = 1; $t -le 3 -and -not $done; $t++) {
        try {
            $bytes = [IO.File]::ReadAllBytes($f.full)
            $req = New-Req $f.rel ([System.Net.WebRequestMethods+Ftp]::UploadFile)
            $req.ContentLength = $bytes.Length
            $s = $req.GetRequestStream(); $s.Write($bytes, 0, $bytes.Length); $s.Close()
            $r = $req.GetResponse(); $r.Close()
            $done = $true
        } catch {
            if ($t -eq 2) { $madeDirs.Remove($dir); Ensure-Dir $dir }
            if ($t -eq 3) { Write-Host "  Loi: $($f.rel) - $($_.Exception.Message)" -ForegroundColor Red }
            Start-Sleep -Seconds 2
        }
    }
    if ($done) { $state[$f.rel] = $f.sig } else { $fail++ }
    Write-Progress -Activity 'Dang cap nhat web' -Status "$i/$($todo.Count)  $($f.rel)" -PercentComplete ([int](100 * $i / $todo.Count))
    if ($i % 25 -eq 0) { Save-State }
}
Save-State
Write-Progress -Activity 'Dang cap nhat web' -Completed
Write-Host ''
if ($fail) {
    Write-Host "Da gui $($todo.Count - $fail) tep, con $fail tep loi. Chay lai tep nay de gui not." -ForegroundColor Yellow
    exit 1
}
Write-Host "XONG! Da cap nhat $($todo.Count) tep len web." -ForegroundColor Green
