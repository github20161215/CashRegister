; Lishoufu offline business-test setup
; Build input: offline/staging/server, offline/staging/cashier, offline/staging/web
#define AppName "Lishoufu Offline"
#define AppVersion "2026.11.21.1"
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
OutputDir=..\..\work\offline-release-2026.11.21.1\installer-output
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
Name: "C:\ProgramData\Lishoufu\data\logs"; Permissions: admins-full system-full users-readexec
Name: "C:\ProgramData\Lishoufu\license"; Permissions: admins-full system-full
Name: "C:\ProgramData\Lishoufu\backups"; Permissions: admins-full system-full
Name: "C:\ProgramData\Lishoufu\diagnostics"; Permissions: admins-full system-full

[Files]
Source: "..\staging\server\*"; DestDir: "{app}\server"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\staging\cashier\win10\*"; DestDir: "{app}\cashier\win10"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\staging\cashier\webview2\*"; DestDir: "{app}\cashier\webview2"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\staging\web\*"; DestDir: "{app}\web"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "..\services\config-service.php"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\services\*.xml"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\services\install-services.ps1"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\services\uninstall-services.ps1"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\cache\WinSW.NET461.exe"; DestDir: "{app}\server\services"; Flags: ignoreversion
Source: "..\cache\VC_redist.x64.exe"; DestDir: "{app}\prereq"; Flags: ignoreversion
Source: "..\scripts\initialize-instance.php"; DestDir: "{app}\server\scripts"; Flags: ignoreversion
Source: "..\migrations-manifest.json"; DestDir: "{app}\server\migrations"; DestName: "migrations.json"; Flags: ignoreversion
Source: "..\install-resources\db\schema.sql"; DestDir: "{app}\server\migrations"; Flags: ignoreversion
; 与 migrations-manifest.json 保持一致；通配避免新增迁移漏打包。
Source: "..\install-resources\db\migrations\*.sql"; DestDir: "{app}\server\migrations"; Flags: ignoreversion
; Vendor license public keys are supplied by the authorized packaging step.
; Building without offline/license/public-keys.json must fail.
Source: "..\license\public-keys.json"; DestDir: "{app}\server\license"; Flags: ignoreversion
Source: "..\..\docs\离线版安装使用说明-2026.11.21.1.txt"; DestDir: "{app}"; Flags: ignoreversion
Source: "..\..\docs\离线版安装说明-2026.11.21.1-简版.txt"; DestDir: "{app}"; Flags: ignoreversion

[Code]
var
  AdminPhonePage: TInputQueryWizardPage;
  AdminPhone: String;
  InstallSucceeded: Boolean;

function InitializeSetup(): Boolean;
begin
  InstallSucceeded := False;
  Result := True;
end;

procedure InitializeWizard;
begin
  AdminPhonePage := CreateInputQueryPage(
    wpSelectDir,
    '管理员手机号',
    '设置老板端登录手机号',
    '老板端只能使用 11 位手机号 + 密码登录。请输入这台收银机管理员本人的手机号。');
  AdminPhonePage.Add('管理员手机号（11 位）:', False);
end;

function IsMobileNumber(const Value: String): Boolean;
var
  I: Integer;
  C: Char;
begin
  Result := False;
  if Length(Value) <> 11 then Exit;
  if (Value[1] <> '1') or (Value[2] < '3') or (Value[2] > '9') then Exit;
  for I := 1 to Length(Value) do
  begin
    C := Value[I];
    if (C < '0') or (C > '9') then Exit;
  end;
  Result := True;
end;

function NextButtonClick(CurPageID: Integer): Boolean;
begin
  Result := True;
  if CurPageID = AdminPhonePage.ID then
  begin
    AdminPhone := Trim(AdminPhonePage.Values[0]);
    if not IsMobileNumber(AdminPhone) then
    begin
      MsgBox('请输入正确的 11 位管理员手机号。', mbError, MB_OK);
      Result := False;
    end;
  end;
end;

procedure RunChecked(const FileName, Params, Step: String);
var
  ResultCode: Integer;
begin
  if not Exec(FileName, Params, '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    RaiseException(Format('%s 无法启动（%s）', [Step, FileName]));
  if ResultCode <> 0 then
    RaiseException(Format('%s 失败，退出码 %d。请查看 C:\ProgramData\Lishoufu\diagnostics 与服务日志。', [Step, ResultCode]));
end;

procedure RunAllowReboot(const FileName, Params, Step: String);
var
  ResultCode: Integer;
begin
  if not Exec(FileName, Params, '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    RaiseException(Format('%s 无法启动（%s）', [Step, FileName]));
  if (ResultCode <> 0) and (ResultCode <> 3010) then
    RaiseException(Format('%s 失败，退出码 %d。', [Step, ResultCode]));
end;

function IsVCRuntimeInstalled: Boolean;
begin
  Result :=
    FileExists(ExpandConstant('{sys}\VCRUNTIME140.dll')) and
    FileExists(ExpandConstant('{sys}\VCRUNTIME140_1.dll')) and
    FileExists(ExpandConstant('{sys}\MSVCP140.dll'));
end;

procedure EnsureVCRuntime(const FileName: String);
var
  ResultCode: Integer;
begin
  if IsVCRuntimeInstalled then Exit;
  if not Exec(FileName, '/install /quiet /norestart', '', SW_HIDE,
              ewWaitUntilTerminated, ResultCode) then
    RaiseException(Format('Microsoft Visual C++ 运行库无法启动（%s）', [FileName]));
  if not IsVCRuntimeInstalled then
    RaiseException(Format('Microsoft Visual C++ 运行库安装失败，退出码 %d。', [ResultCode]));
end;

function IsWebView2RuntimeInstalled: Boolean;
var
  Version: String;
begin
  Result := False;
  if RegQueryStringValue(
       HKLM32,
       'SOFTWARE\Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}',
       'pv',
       Version) then
    Result := (Version <> '') and (Version <> '0.0.0.0');
  if Result then Exit;
  if RegQueryStringValue(
       HKCU,
       'Software\Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}',
       'pv',
       Version) then
    Result := (Version <> '') and (Version <> '0.0.0.0');
end;

procedure EnsureWebView2Runtime(const FileName: String);
begin
  if IsWebView2RuntimeInstalled then Exit;
  RunAllowReboot(FileName, '/silent /install', '安装 WebView2 运行时');
  if not IsWebView2RuntimeInstalled then
    RaiseException('WebView2 运行时安装后仍未检测到，请手工安装随包运行时后重试。');
end;

function ReadFailureMessage(const ReportPath: String): String;
var
  S: AnsiString;
  P, I, Len: Integer;
  Ch: Char;
  Escaped: Boolean;
begin
  Result := '';
  if not FileExists(ReportPath) then Exit;
  if not LoadStringFromFile(ReportPath, S) then Exit;
  P := Pos('"error": "', S);
  if P = 0 then Exit;
  P := P + Length('"error": "');
  Len := Length(S);
  I := P;
  Escaped := False;
  while I <= Len do
  begin
    Ch := S[I];
    if Escaped then
    begin
      if (Ch = 'n') or (Ch = 'r') or (Ch = 't') then
        Result := Result + ' '
      else
        Result := Result + Ch;
      Escaped := False;
    end
    else if Ch = '\' then
      Escaped := True
    else if Ch = '"' then
      Break
    else
      Result := Result + Ch;
    Inc(I);
  end;
  if Length(Result) > 700 then
    Result := Copy(Result, 1, 700) + '...';
end;

procedure ShowInitializeFailure(const Message, StdOutLog, StdErrLog, ReportPath: String);
begin
  MsgBox('初始化实例失败，安装已终止。' + #13#10#13#10 + Message + #13#10#13#10 +
         '诊断文件：' + #13#10 + ReportPath + #13#10 + StdOutLog + #13#10 + StdErrLog,
         mbError, MB_OK);
end;

function RunInitializer(const AppDir, PhpExe, InitScript: String): Boolean;
var
  ResultCode: Integer;
  Params, CmdLine, StdOutLog, StdErrLog, FailureReport, Detail: String;
begin
  Result := False;
  ForceDirectories(ExpandConstant('{commonappdata}\Lishoufu\diagnostics'));
  StdOutLog := ExpandConstant('{commonappdata}\Lishoufu\diagnostics\initialize-instance.stdout.log');
  StdErrLog := ExpandConstant('{commonappdata}\Lishoufu\diagnostics\initialize-instance.stderr.log');
  FailureReport := ExpandConstant('{commonappdata}\Lishoufu\diagnostics\initialize-failure.json');
  DeleteFile(StdOutLog);
  DeleteFile(StdErrLog);
  Params := '-c "' + AppDir + '\server\php\php.ini" "' + InitScript + '" ' +
            '--install-root="' + AppDir + '" --data-root="C:\ProgramData\Lishoufu" ' +
            '--source-root="' + AppDir + '" --mysql-port=3306 ' +
            '--admin-phone="' + AdminPhone + '"';
  CmdLine := '/C ""' + PhpExe + '" ' + Params +
             ' > "' + StdOutLog + '" 2> "' + StdErrLog + '""';
  if not Exec(ExpandConstant('{cmd}'), CmdLine, '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
  begin
    ShowInitializeFailure('无法启动 PHP 初始化进程：' + PhpExe, StdOutLog, StdErrLog, FailureReport);
    Exit;
  end;
  if ResultCode = 0 then
  begin
    Result := True;
    Exit;
  end;
  Detail := ReadFailureMessage(FailureReport);
  if Detail = '' then
    Detail := 'PHP 初始化进程退出码 ' + IntToStr(ResultCode) + '。';
  ShowInitializeFailure(Detail, StdOutLog, StdErrLog, FailureReport);
end;

function ShouldSkipPage(PageID: Integer): Boolean;
begin
  Result := (PageID = wpFinished) and (not InstallSucceeded);
end;

function GetCustomSetupExitCode: Integer;
begin
  if InstallSucceeded then
    Result := 0
  else
    Result := 1;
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
  if (Pos('"aes256gcmBackend": "sodium"', S) = 0) and
     (Pos('"aes256gcmBackend": "openssl"', S) = 0) then
    RaiseException('初始化报告缺少有效的 AES-256-GCM 后端记录：' + P);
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
  AppDir, PhpExe, InitScript, ServicesScript, VCRedistExe, WebView2Exe,
  Params: String;
begin
  if CurStep <> ssPostInstall then Exit;
  AppDir := ExpandConstant('{app}');
  PhpExe := AppDir + '\server\php\php.exe';
  InitScript := AppDir + '\server\scripts\initialize-instance.php';
  ServicesScript := AppDir + '\server\services\install-services.ps1';
  VCRedistExe := AppDir + '\prereq\VC_redist.x64.exe';
  WebView2Exe := AppDir + '\cashier\webview2\MicrosoftEdgeWebView2RuntimeInstallerX64.exe';

  EnsureVCRuntime(VCRedistExe);
  EnsureWebView2Runtime(WebView2Exe);

  // A failed initializer must stop Setup here: no service registration and no
  // Finished page. RunInitializer captures PHP stdout/stderr and surfaces the
  // machine-readable failure report when PHP wrote one.
  if not RunInitializer(AppDir, PhpExe, InitScript) then
  begin
    InstallSucceeded := False;
    Abort;
  end;
  VerifyInstallReport;

  Params := '-NoProfile -ExecutionPolicy Bypass -File "' + ServicesScript + '" ' +
            '-InstallRoot "' + AppDir + '" -OfflineRoot "' + AppDir + '"';
  RunChecked(ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'), Params, '注册并启动服务');

  ShowInitialPasswordOnce;
  InstallSucceeded := True;
end;

[UninstallRun]
Filename: "powershell.exe"; Parameters: "-NoProfile -ExecutionPolicy Bypass -File ""{app}\server\services\uninstall-services.ps1"" -InstallRoot ""{app}"""; Flags: runhidden waituntilterminated

[UninstallDelete]
Type: filesandordirs; Name: "{app}\server"
Type: filesandordirs; Name: "{app}\cashier"
Type: filesandordirs; Name: "{app}\web"
; Never delete C:\ProgramData\Lishoufu automatically (data/license/backups).
