; Lishoufu offline setup (template; do not compile until OFF-08 authorization)
; Build input: offline/staging/server, offline/staging/cashier, offline/staging/web
#define AppName "Lishoufu Offline"
#define AppVersion "2026.10.31.1"
#define AppPublisher "Lishoufu"

[Setup]
AppId={{8C1B4D6E-4E0A-4A74-9C1D-6C6A6A6E6F01}
AppName={#AppName}
AppVersion={#AppVersion}
AppPublisher={#AppPublisher}
DefaultDirName=C:\Lishoufu
DefaultGroupName=Lishoufu
DisableProgramGroupPage=yes
PrivilegesRequired=admin
ArchitecturesInstallIn64BitMode=x64
OutputDir=..\..\work\offline-off-03-2026-10-31\installer-output
OutputBaseFilename=Lishoufu-Offline-Setup-{#AppVersion}-win10-x64
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
UninstallDisplayName={#AppName}
; Runtime files are staged outside Git; builder must verify SHA256SUMS first.

[Dirs]
Name: "C:\ProgramData\Lishoufu"; Permissions: admins-full system-full
Name: "C:\ProgramData\Lishoufu\config"; Permissions: admins-full system-full
Name: "C:\ProgramData\Lishoufu\data\uploads"; Permissions: admins-full system-full
Name: "C:\ProgramData\Lishoufu\data\runtime"; Permissions: admins-full system-full
Name: "C:\ProgramData\Lishoufu\data\cache"; Permissions: admins-full system-full
Name: "C:\ProgramData\Lishoufu\data\logs"; Permissions: admins-full system-full users-read
Name: "C:\ProgramData\Lishoufu\license"; Permissions: admins-full system-full
Name: "C:\ProgramData\Lishoufu\backups"; Permissions: admins-full system-full
Name: "C:\ProgramData\Lishoufu\diagnostics"; Permissions: admins-full system-full

[Files]
Source: "..\staging\server\*"; DestDir: "{app}\server"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\staging\cashier\*"; DestDir: "{app}\cashier"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\staging\web\*"; DestDir: "{app}\web"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\services\config-service.php"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\services\*.xml"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\services\install-services.ps1"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\services\uninstall-services.ps1"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\cache\WinSW.NET461.exe"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\scripts\initialize-instance.php"; DestDir: "{app}\server\scripts"; Flags: ignoreversion
Source: "..\migrations-manifest.json"; DestDir: "{app}\server\migrations"; DestName: "migrations.json"; Flags: ignoreversion
Source: "..\install-resources\db\schema.sql"; DestDir: "{app}\server\migrations"; Flags: ignoreversion
Source: "..\install-resources\db\migrations\20261031_01_order_reversal.sql"; DestDir: "{app}\server\migrations"; Flags: ignoreversion
Source: "..\install-resources\db\migrations\20261031_02_front_printer_binding.sql"; DestDir: "{app}\server\migrations"; Flags: ignoreversion
Source: "..\install-resources\db\migrations\20261031_03_cashier_must_change_password.sql"; DestDir: "{app}\server\migrations"; Flags: ignoreversion
Source: "..\install-resources\db\migrations\20261031_04_license_clock_sync.sql"; DestDir: "{app}\server\migrations"; Flags: ignoreversion
; Vendor license public keys are supplied by the authorized packaging step.
; Building without offline/license/public-keys.json must fail.
Source: "..\license\public-keys.json"; DestDir: "{app}\server\license"; Flags: ignoreversion

[Code]
procedure RunChecked(const FileName, Params, Step: String);
var
  ResultCode: Integer;
begin
  if not Exec(FileName, Params, '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    RaiseException(Format('%s 无法启动（%s）', [Step, FileName]));
  if ResultCode <> 0 then
    RaiseException(Format('%s 失败，退出码 %d。请查看 C:\ProgramData\Lishoufu\diagnostics 与服务日志。', [Step, ResultCode]));
end;

procedure VerifyInstallReport;
var
  P: String;
  S: AnsiString;
begin
  P := ExpandConstant('{commonappdata}\Lishoufu\diagnostics\install-report.json');
  if not FileExists(P) then
    RaiseException('初始化报告不存在：' + P);
  if not LoadStringFromFile(P, S) then
    RaiseException('无法读取初始化报告：' + P);
  if Pos('"success": true', S) = 0 then
    RaiseException('初始化报告未标记成功：' + P);
  if Pos('"targetVerified": true', S) = 0 then
    RaiseException('上传目录 junction 未通过目标校验：' + P);
end;

procedure ShowInitialPasswordOnce;
var
  P: String;
  Password, S: AnsiString;
begin
  P := ExpandConstant('{commonappdata}\Lishoufu\config\admin-initial-password.txt');
  if not FileExists(P) then
    RaiseException('初始管理员密码文件不存在：' + P);
  if not LoadStringFromFile(P, S) then
    RaiseException('无法读取初始管理员密码文件：' + P);
  Password := Trim(S);
  if Password = '' then
    RaiseException('初始管理员密码文件为空：' + P);
  MsgBox('初始管理员密码（仅显示一次）：' + #13#10 + Password + #13#10#13#10 +
         '请立即记录。关闭本窗口后文件将被删除；首次登录必须修改密码。',
         mbInformation, MB_OK);
  if not DeleteFile(P) then
    RaiseException('初始密码文件删除失败：' + P);
  Password := '';
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  AppDir, PhpExe, InitScript, ServicesScript, Params: String;
begin
  if CurStep <> ssPostInstall then Exit;
  AppDir := ExpandConstant('{app}');
  PhpExe := AppDir + '\server\php\php.exe';
  InitScript := AppDir + '\server\scripts\initialize-instance.php';
  ServicesScript := AppDir + '\server\services\install-services.ps1';

  Params := '-c "' + AppDir + '\server\php\php.ini" "' + InitScript + '" ' +
            '--install-root="' + AppDir + '" --data-root="C:\ProgramData\Lishoufu" ' +
            '--source-root="' + AppDir + '" --mysql-port=3306';
  RunChecked(PhpExe, Params, '初始化实例');
  VerifyInstallReport;

  Params := '-NoProfile -ExecutionPolicy Bypass -File "' + ServicesScript + '" ' +
            '-InstallRoot "' + AppDir + '" -OfflineRoot "' + AppDir + '"';
  RunChecked(ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'), Params, '注册并启动服务');

  ShowInitialPasswordOnce;
end;

[UninstallRun]
Filename: "powershell.exe"; Parameters: "-NoProfile -ExecutionPolicy Bypass -File ""{app}\server\services\uninstall-services.ps1"" -InstallRoot ""{app}"""; Flags: runhidden waituntilterminated

[UninstallDelete]
Type: filesandordirs; Name: "{app}\server"
Type: filesandordirs; Name: "{app}\cashier"
Type: filesandordirs; Name: "{app}\web"
; Never delete C:\ProgramData\Lishoufu automatically (data/license/backups).
