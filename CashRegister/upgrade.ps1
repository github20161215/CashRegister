# 门店本地升级脚本（不联外网也能用）
# 用法：把新包 zip 放到安装目录（或直接拖到 一键升级.bat 上），双击 bat 即可。
# 逻辑：停程序 -> 备份 server.json -> 解压覆盖 -> 还原 server.json -> 启动
param(
    [string]$ZipPath = "",
    [string]$InstallDir = "",
    [switch]$NoLaunch,
    [switch]$Force,
    [switch]$Silent,
    [switch]$ShortcutOnly,
    [string]$TestDir = "",
    [string]$LogPath = "",
    [int]$OriginalPid = 0,
    [switch]$Elevated
)

$ErrorActionPreference = "Stop"

if ([string]::IsNullOrWhiteSpace($LogPath)) {
    $logDir = Join-Path ([Environment]::GetFolderPath("LocalApplicationData")) "CashRegister\Logs"
    $LogPath = Join-Path $logDir "upgrade-last.log"
}
$logDir = Split-Path -Parent $LogPath
if (-not (Test-Path $logDir)) { New-Item -ItemType Directory -Path $logDir -Force | Out-Null }
$statusPath = Join-Path $logDir "upgrade-status.json"

function Write-UpgradeStatus($state, $message, $version = "") {
    try {
        $safeMessage = ([string]$message).Replace('\', '\\').Replace('"', '\"').Replace("`r", ' ').Replace("`n", ' ')
        $json = '{"state":"' + [string]$state + '","message":"' + $safeMessage + '","version":"' + [string]$version + '","time":"' + (Get-Date -Format "yyyy-MM-dd HH:mm:ss") + '","log":"' + $LogPath.Replace('\', '\\').Replace('"', '\"') + '"}'
        Set-Content -Path $statusPath -Value $json -Encoding UTF8
    } catch {}
}

function Say($msg, $color = "Gray") {
    Write-Host $msg -ForegroundColor $color
    try { Add-Content -Path $LogPath -Value ("[" + (Get-Date -Format "HH:mm:ss") + "] " + $msg) -Encoding UTF8 } catch {}
}

function Restart-OldApp {
    if ($NoLaunch) { return }
    $target = Join-Path $InstallDir "CashRegister.exe"
    if (-not (Test-Path $target)) { return }

    if ($OriginalPid -gt 0) {
        $deadline = (Get-Date).AddSeconds(12)
        while ((Get-Date) -lt $deadline) {
            if (-not (Get-Process -Id $OriginalPid -ErrorAction SilentlyContinue)) { break }
            Start-Sleep -Milliseconds 300
        }
    }
    $running = @(Get-Process -Name "CashRegister" -ErrorAction SilentlyContinue)
    if ($running.Count -eq 0) {
        try { Start-Process -FilePath $target -WorkingDirectory $InstallDir | Out-Null } catch {}
    }
}

# 建立/修复快捷方式：桌面 + 开始菜单。纯 zip 部署没有安装程序，靠这里补，
# 省得门店自己右键「发送到桌面」。已有快捷方式会按当前安装路径重写。
function EnsureShortcuts($dir, $exe, $testDir) {
    $iconPath = Join-Path $dir "appicon.ico"
    $icon = if (Test-Path $iconPath) { "$iconPath,0" } else { "$exe,0" }
    $name = "立收富收银"
    $targets = @()
    if ($testDir -ne "") {
        $targets += $testDir
    } else {
        $desk = [Environment]::GetFolderPath("Desktop")
        $menu = Join-Path ([Environment]::GetFolderPath("Programs")) $name
        if ($desk) { $targets += $desk }
        if ($menu) {
            if (-not (Test-Path $menu)) { New-Item -ItemType Directory -Path $menu -Force | Out-Null }
            $targets += $menu
        }
    }
    $shell = New-Object -ComObject WScript.Shell
    $made = @()
    foreach ($t in $targets) {
        if (-not (Test-Path $t)) { continue }
        $lnkPath = Join-Path $t ($name + ".lnk")
        $lnk = $shell.CreateShortcut($lnkPath)
        $lnk.TargetPath = $exe
        $lnk.WorkingDirectory = $dir
        $lnk.IconLocation = $icon
        $lnk.Description = "立收富收银系统"
        $lnk.Save()
        $made += $lnkPath
    }
    return $made
}

function Fail($msg) {
    Say ""
    Say "  [失败] $msg" "Red"
    Say ""
    Write-UpgradeStatus "failed" $msg
    Restart-OldApp
    if (-not $Silent) { Read-Host "  按回车键退出" }
    exit 1
}

function Test-DirectoryWritable($dir) {
    $probe = Join-Path $dir (".cr-upgrade-write-" + [Guid]::NewGuid().ToString("N") + ".tmp")
    try {
        $stream = [IO.File]::Open($probe, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
        $stream.WriteByte(0)
        $stream.Dispose()
        Remove-Item $probe -Force -ErrorAction SilentlyContinue
        return $true
    } catch {
        Remove-Item $probe -Force -ErrorAction SilentlyContinue
        return $false
    }
}

function Read-Utf8Text($path) {
    return [IO.File]::ReadAllText($path, [Text.Encoding]::UTF8)
}

function Get-JsonStringValue($json, $name) {
    $m = [regex]::Match([string]$json, '"' + [regex]::Escape($name) + '"\s*:\s*"([^"]*)"')
    if ($m.Success) { return $m.Groups[1].Value }
    return ""
}

trap {
    $errorText = $_.Exception.Message
    Say ""
    Say "  [异常] $errorText" "Red"
    Say ("  日志：" + $LogPath) "DarkGray"
    Write-UpgradeStatus "failed" $errorText
    Restart-OldApp
    exit 1
}

Write-UpgradeStatus "checking" "开始升级"
Say ("  日志    ：" + $LogPath) "DarkGray"
Say ("  PowerShell：{0}" -f $PSVersionTable.PSVersion) "DarkGray"

Say ""
Say "  =========================================="
Say "        立收富收银系统 - 本地升级"
Say "  =========================================="
Say ""

# ---------- 1. 定位安装目录 ----------
if ([string]::IsNullOrWhiteSpace($InstallDir)) {
    $InstallDir = Split-Path -Parent $MyInvocation.MyCommand.Path
}
$InstallDir = (Resolve-Path $InstallDir).Path
$exePath = Join-Path $InstallDir "CashRegister.exe"
if (-not (Test-Path $exePath)) {
    Fail "这个目录里没有 CashRegister.exe，请把升级工具放到收银软件的安装目录里再运行。`n         当前目录：$InstallDir"
}
Say "  安装目录：$InstallDir" "DarkGray"

# -ShortcutOnly：只补图标，不动程序（给「桌面没有图标」的机器用）
if ($ShortcutOnly) {
    $made = EnsureShortcuts $InstallDir $exePath $TestDir
    if ($made.Count -eq 0) { Fail "创建快捷方式失败：没有找到桌面/开始菜单目录。" }
    foreach ($m in $made) { Say "  已创建：$m" "Green" }
    Say ""
    if (-not $Silent) { Read-Host "  按回车键关闭本窗口" }
    exit 0
}

# ---------- 2. 定位升级包 ----------
if ([string]::IsNullOrWhiteSpace($ZipPath)) {
    $cands = @(Get-ChildItem -Path $InstallDir -Filter "CashRegister-*.zip" -ErrorAction SilentlyContinue |
               Where-Object { -not $_.PSIsContainer } |
               Sort-Object LastWriteTime -Descending)
    if ($cands.Count -eq 0) {
        Fail "没有找到升级包。请把 CashRegister-win10.zip 或 CashRegister-win7.zip 放到安装目录里，`n         或者直接把 zip 文件拖到「一键升级.bat」上。"
    }
    $ZipPath = $cands[0].FullName
}
if (-not (Test-Path $ZipPath)) { Fail "升级包不存在：$ZipPath" }
Say "  升级包  ：$ZipPath" "DarkGray"
Say ("  包大小  ：{0:N1} MB" -f ((Get-Item $ZipPath).Length / 1MB)) "DarkGray"

# ---------- 2.5 安装目录权限不足时自动提升 ----------
if (-not $Elevated -and -not (Test-DirectoryWritable $InstallDir)) {
    Say "  安装目录没有写权限，正在请求管理员权限..." "Yellow"
    $scriptPath = $MyInvocation.MyCommand.Path
    $elevatedArgs = '-NoProfile -ExecutionPolicy Bypass -File "' + $scriptPath + '"' +
        ' -ZipPath "' + $ZipPath + '"' +
        ' -InstallDir "' + $InstallDir + '"' +
        ' -LogPath "' + $LogPath + '"' +
        ' -OriginalPid ' + $OriginalPid +
        ' -Elevated -Silent'
    if ($Force) { $elevatedArgs += ' -Force' }
    if ($NoLaunch) { $elevatedArgs += ' -NoLaunch' }
    if ($TestDir -ne '') { $elevatedArgs += ' -TestDir "' + $TestDir + '"' }
    try {
        $p = Start-Process -FilePath "powershell.exe" -Verb RunAs -ArgumentList $elevatedArgs -Wait -PassThru
        exit $p.ExitCode
    } catch {
        Fail ("无法获取安装目录写权限，升级未执行。`n         请右键以管理员身份运行收银程序后重试。`n         原因：" + $_.Exception.Message)
    }
}

# ---------- 3. 停掉正在运行的程序 ----------
$procs = @(Get-Process -Name "CashRegister" -ErrorAction SilentlyContinue)
if ($procs.Count -gt 0) {
    Say ""
    Say "  检测到收银软件正在运行，需要先关闭。" "Yellow"
    if (-not $Force) {
        $ans = Read-Host "  现在关闭吗？未结账的订单不会丢（数据都在服务器），输入 Y 继续"
        if ($ans -notmatch '^[Yy]') { Fail "已取消升级，未做任何改动。" }
    }
    foreach ($p in $procs) {
        try { $p.CloseMainWindow() | Out-Null } catch {}
    }
    Start-Sleep -Seconds 2
    $left = @(Get-Process -Name "CashRegister" -ErrorAction SilentlyContinue)
    foreach ($p in $left) {
        try { Stop-Process -Id $p.Id -Force } catch {}
    }
    Start-Sleep -Seconds 1
    Say "  已关闭。" "Green"
}

# ---------- 4. 备份 server.json（后端地址配置，绝不能丢） ----------
$srv = Join-Path $InstallDir "server.json"
$bakDir = Join-Path $InstallDir "backups"
if (-not (Test-Path $bakDir)) { New-Item -ItemType Directory -Path $bakDir | Out-Null }
$ts = Get-Date -Format "yyyyMMdd-HHmmss"
if (Test-Path $srv) {
    Copy-Item $srv (Join-Path $bakDir "server.json.$ts") -Force
    $srvText = (Read-Utf8Text $srv).Trim()
    Say "  后端地址：$srvText（已备份）" "DarkGray"
} else {
    $srvText = ""
    Say "  后端地址：目录里没有 server.json，升级后会使用默认地址。" "Yellow"
}

# ---------- 5. 解压到临时目录 ----------
$tmp = Join-Path $env:TEMP ("cr_upgrade_" + $ts)
if (Test-Path $tmp) { Remove-Item $tmp -Recurse -Force }

Say ""
Say "  正在解压升级包（大包需要 1-3 分钟，请稍等）..." "Gray"
$extracted = $false
try {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [System.IO.Compression.ZipFile]::ExtractToDirectory($ZipPath, $tmp)
    $extracted = $true
} catch {
    Say "  内置解压失败，改用系统方式重试..." "Yellow"
}
if (-not $extracted) {
    if (Test-Path $tmp) { Remove-Item $tmp -Recurse -Force -ErrorAction SilentlyContinue }
    New-Item -ItemType Directory -Path $tmp | Out-Null
    $tar = Join-Path $env:SystemRoot "System32\tar.exe"
    if (Test-Path $tar) {
        & $tar -xf $ZipPath -C $tmp
        if ($LASTEXITCODE -eq 0) { $extracted = $true }
    }
}
if (-not $extracted) {
    Say "  正在使用 Windows 兼容解压方式重试..." "Yellow"
    try {
        $shell = New-Object -ComObject Shell.Application
        $zipFolder = $shell.NameSpace($ZipPath)
        $targetFolder = $shell.NameSpace($tmp)
        if ($zipFolder -and $targetFolder) {
            foreach ($item in $zipFolder.Items()) {
                $targetFolder.CopyHere($item, 16)
            }
            Start-Sleep -Seconds 2
            $extracted = (Test-Path (Join-Path $tmp "patch.json")) -or (Test-Path (Join-Path $tmp "CashRegister.exe"))
        }
    } catch {
        Say ("  兼容解压失败：" + $_.Exception.Message) "Yellow"
    }
}
if (-not $extracted) {
    Remove-Item $tmp -Recurse -Force -ErrorAction SilentlyContinue
    Fail "解压失败。请手动把 zip 解压到安装目录覆盖（务必保留 server.json）。"
}

# 包内顶层可能是 publish-win10 / win7-publish 目录，剥掉这一层。
# 同时识别两种包：完整包（含 CashRegister.exe）/ 增量补丁包（含 patch.json）。
$src = $tmp
$hasExe = Test-Path (Join-Path $src "CashRegister.exe")
$hasPatch = Test-Path (Join-Path $src "patch.json")
if (-not $hasExe -and -not $hasPatch) {
    foreach ($d in @(Get-ChildItem $tmp | Where-Object { $_.PSIsContainer })) {
        if ((Test-Path (Join-Path $d.FullName "CashRegister.exe")) -or (Test-Path (Join-Path $d.FullName "patch.json"))) {
            $src = $d.FullName
            $hasExe = Test-Path (Join-Path $src "CashRegister.exe")
            $hasPatch = Test-Path (Join-Path $src "patch.json")
            break
        }
    }
}
$isPatch = $hasPatch
if (-not $hasExe -and -not $hasPatch) {
    Remove-Item $tmp -Recurse -Force -ErrorAction SilentlyContinue
    Fail "升级包里没有找到 CashRegister.exe 或 patch.json，包可能不完整，已中止（未改动任何文件）。"
}

# ---- 补丁包：校验基线版本，防止跨版本乱套 ----
$patchVersion = ""
if ($isPatch) {
    $metaJson = Read-Utf8Text (Join-Path $src "patch.json")
    $base = Get-JsonStringValue $metaJson "base"
    $patchVersion = Get-JsonStringValue $metaJson "version"
    $patchName = Get-JsonStringValue $metaJson "name"
    $cur = ""
    $verFile = Join-Path $InstallDir "version.txt"
    if (Test-Path $verFile) { $cur = (Read-Utf8Text $verFile).Trim() }
    Say ("  补丁    ：{0}（{1} 个文件）" -f $patchName, (([regex]::Match($metaJson, '"fileCount"\s*:\s*(\d+)')).Groups[1].Value)) "DarkGray"
    if ($cur -eq "") {
        Say "  这台机器没有版本记录（首次用补丁），跳过基线校验。" "Yellow"
    } elseif ($base -ne "" -and $cur -ne $base) {
        if (-not $Force) {
            Remove-Item $tmp -Recurse -Force -ErrorAction SilentlyContinue
            Fail ("这个补丁是给版本 $base 的，本机是 $cur。`n         请改用完整安装包升级；确认无误要强制覆盖，请在命令行加 -Force。")
        }
        Say "  版本不匹配（补丁基线 $base / 本机 $cur），已强制继续。" "Yellow"
    }
}

# 包内版本号：补丁取自 patch.json，完整包取自包根 version.txt。
# 必须在清理临时目录之前读，否则文件已经没了。
$pkgVersion = $patchVersion
if ($pkgVersion -eq "") {
    $vf = Join-Path $src "version.txt"
    if (Test-Path $vf) { $pkgVersion = (Read-Utf8Text $vf).Trim() }
}
Write-UpgradeStatus "installing" "升级包校验通过，正在覆盖文件" $pkgVersion

# ---------- 6. 覆盖文件 ----------
Say "  正在覆盖程序文件..." "Gray"
# 用 robocopy 合并覆盖：Win7 起自带，能把新文件叠进已有目录而不产生嵌套，
# 并明确排除 server.json（后端地址必须沿用门店自己的配置）。
$rcLog = & robocopy "$src" "$InstallDir" /E /IS /IT /XF server.json /R:2 /W:1 /NFL /NDL /NJH /NJS /NP
$rc = $LASTEXITCODE
if ($rc -ge 8) {
    Remove-Item $tmp -Recurse -Force -ErrorAction SilentlyContinue
    Fail ("覆盖文件失败（robocopy 返回 $rc）。`n         常见原因：程序没完全退出，或没有管理员权限。")
}

# ---------- 6.5 补丁包：处理删除清单 ----------
if ($isPatch) {
    $delFile = Join-Path $src "delete.txt"
    if (Test-Path $delFile) {
        $delCount = 0
        foreach ($line in (Get-Content $delFile)) {
            $rel = $line.Trim()
            if ($rel -eq "" -or $rel -match "\.\.") { continue }   # 防目录穿越
            $p = Join-Path $InstallDir ($rel -replace "/", "\")
            if (Test-Path $p -PathType Leaf) {
                Remove-Item $p -Force -ErrorAction SilentlyContinue
                $delCount++
            }
        }
        if ($delCount -gt 0) { Say "  已删除 $delCount 个旧文件" "DarkGray" }
    }
}

# ---------- 7. 还原 server.json ----------
if ($srvText -ne "") {
    Set-Content -Path $srv -Value $srvText -Encoding UTF8 -NoNewline
    Say "  已还原后端地址：$srvText" "Green"
}

Remove-Item $tmp -Recurse -Force -ErrorAction SilentlyContinue

# ---------- 8. 校验 + 启动 ----------
$exe = Join-Path $InstallDir "CashRegister.exe"
if (-not (Test-Path $exe)) { Fail "升级后找不到 CashRegister.exe，请用旧包回滚。" }
$ver = $pkgVersion
if ($ver -eq "") { $ver = (Get-Item $exe).VersionInfo.ProductVersion }
# 版本戳落盘：下次发补丁时用来校验基线（程序自身版本号是 1.0.0，区分不出版次）
Set-Content -Path (Join-Path $InstallDir "version.txt") -Value $ver -Encoding UTF8 -NoNewline
Say ""
Say "  升级完成，当前版本：$ver" "Green"
Say "  备份在：$bakDir" "DarkGray"

# 备份只留最近一份（上一版），更早的删掉，避免目录越堆越多。
# 只认脚本自己生成的 server.json.yyyyMMdd-HHmmss，别的文件一律不碰。
$oldBaks = @(Get-ChildItem -Path $bakDir -Filter "server.json.*" -ErrorAction SilentlyContinue |
             Where-Object { (-not $_.PSIsContainer) -and $_.Name -match '^server\.json\.\d{8}-\d{6}$' } |
             Sort-Object LastWriteTime -Descending)
$trimmed = 0
if ($oldBaks.Count -gt 1) {
    foreach ($ob in $oldBaks[1..($oldBaks.Count - 1)]) {
        try { Remove-Item $ob.FullName -Force -ErrorAction Stop; $trimmed++ } catch {}
    }
}
if ($trimmed -gt 0) { Say "  已清理 $trimmed 份更早的备份（只保留最近一份）" "DarkGray" }

# 快捷方式：没有就建，已有就按当前安装路径修（换过目录也不会失效）
$made = EnsureShortcuts $InstallDir $exe $TestDir
foreach ($m in $made) { Say "  快捷方式：$m" "DarkGray" }

if (-not $NoLaunch) {
    Start-Process -FilePath $exe -WorkingDirectory $InstallDir
    Say "  已启动收银软件。" "Green"
}
Write-UpgradeStatus "success" "升级完成" $ver
Say ""
if (-not $Silent) { Read-Host "  按回车键关闭本窗口" }
# 显式返回成功：robocopy 的成功码是 1-7，不清零会让外层误判成失败
exit 0
