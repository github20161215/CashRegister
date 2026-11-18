#define AppName "Lishoufu Old Uninstaller With Data Wipe"
#define AppVersion "2026.11.16.1"
#define AppPublisher "Lishoufu"

[Setup]
AppId={{5A4E9D55-4B72-43A5-8E1D-03D4B18BD3A1}
AppName={#AppName}
AppVersion={#AppVersion}
AppPublisher={#AppPublisher}
DefaultDirName={tmp}\Lishoufu-Old-Uninstaller-Wipe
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
OutputBaseFilename=Lishoufu-Uninstall-Old-Wipe-2026.11.16.1
Compression=lzma2
SolidCompression=yes
WizardStyle=modern

[Files]
Source: "Uninstall-LishoufuOldWipe.ps1"; DestDir: "{tmp}"; Flags: ignoreversion

[Code]
function InitializeSetup(): Boolean;
begin
  Result := False;
  if MsgBox(
    '危险操作：将永久删除旧版程序及其全部数据。' + #13#10#13#10 +
    '将要删除：' + #13#10 +
    'C:\Lishoufu' + #13#10 +
    'C:\ProgramData\Lishoufu' + #13#10#13#10 +
    '其中包括数据库、许可证、密钥、备份和上传文件。删除后无法恢复。' + #13#10#13#10 +
    '确认继续？',
    mbError, MB_YESNO or MB_DEFBUTTON2) <> IDYES then Exit;

  Result := MsgBox(
    '请再次确认：门店数据是否已经不再需要，并且没有其他要保留的数据？' + #13#10#13#10 +
    '选择“是”后立即执行彻底删除。',
    mbConfirmation, MB_YESNO or MB_DEFBUTTON2) = IDYES;
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  ResultCode: Integer;
  ScriptPath, Params: String;
begin
  if CurStep <> ssPostInstall then Exit;
  ScriptPath := ExpandConstant('{tmp}\Uninstall-LishoufuOldWipe.ps1');
  Params := '-NoProfile -ExecutionPolicy Bypass -File "' + ScriptPath +
            '" -InstallRoot "C:\Lishoufu" -DataRoot "C:\ProgramData\Lishoufu"';
  if not Exec(
    ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'),
    Params, '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
  begin
    MsgBox('彻底卸载程序无法启动。', mbError, MB_OK);
    Abort;
  end;
  if ResultCode <> 0 then
  begin
    MsgBox(
      '彻底卸载未完整完成，请查看日志：' + #13#10 +
      'C:\Windows\Temp\Lishoufu-uninstall-old-wipe.log',
      mbError, MB_OK);
    Abort;
  end;
  MsgBox(
    '旧版程序和数据已删除。' + #13#10#13#10 +
    '已删除：' + #13#10 +
    'C:\Lishoufu' + #13#10 +
    'C:\ProgramData\Lishoufu' + #13#10#13#10 +
    '现在可以安装新包。',
    mbInformation, MB_OK);
end;
