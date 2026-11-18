#define AppName "Lishoufu Old Uninstaller"
#define AppVersion "2026.11.16.1"
#define AppPublisher "Lishoufu"

[Setup]
AppId={{F26F07B2-5E09-4705-8D22-D5F486945F53}
AppName={#AppName}
AppVersion={#AppVersion}
AppPublisher={#AppPublisher}
DefaultDirName={tmp}\Lishoufu-Old-Uninstaller
DefaultGroupName=Lishoufu
DisableDirPage=yes
DisableProgramGroupPage=yes
DisableReadyPage=yes
DisableFinishedPage=yes
PrivilegesRequired=admin
ArchitecturesInstallIn64BitMode=x64compatible
Uninstallable=no
CreateAppDir=no
OutputDir=..\..\work\offline-release-2026.11.16.1\uninstaller-output
OutputBaseFilename=Lishoufu-Uninstall-Old-2026.11.16.1
Compression=lzma2
SolidCompression=yes
WizardStyle=modern

[Files]
Source: "Uninstall-LishoufuOld.ps1"; DestDir: "{tmp}"; Flags: ignoreversion

[Code]
function InitializeSetup(): Boolean;
begin
  Result := MsgBox(
    '将卸载旧的 Lishoufu 程序和服务。' + #13#10#13#10 +
    'C:\ProgramData\Lishoufu 中的数据库、许可证、备份和上传文件会保留，不会被删除。' + #13#10#13#10 +
    '是否继续？',
    mbConfirmation, MB_YESNO) = IDYES;
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  ResultCode: Integer;
  ScriptPath, Params: String;
begin
  if CurStep <> ssPostInstall then Exit;
  ScriptPath := ExpandConstant('{tmp}\Uninstall-LishoufuOld.ps1');
  Params := '-NoProfile -ExecutionPolicy Bypass -File "' + ScriptPath +
            '" -InstallRoot "C:\Lishoufu"';
  if not Exec(
    ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'),
    Params, '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
  begin
    MsgBox('旧版卸载程序无法启动。', mbError, MB_OK);
    Abort;
  end;
  if ResultCode <> 0 then
  begin
    MsgBox(
      '旧版卸载未完整完成，请查看：' + #13#10 +
      'C:\ProgramData\Lishoufu\diagnostics\uninstall-old.log',
      mbError, MB_OK);
    Abort;
  end;
  MsgBox(
    '旧版程序和服务已卸载。' + #13#10#13#10 +
    '门店数据目录已保留：' + #13#10 +
    'C:\ProgramData\Lishoufu' + #13#10#13#10 +
    '卸载日志：' + #13#10 +
    'C:\ProgramData\Lishoufu\diagnostics\uninstall-old.log',
    mbInformation, MB_OK);
end;
