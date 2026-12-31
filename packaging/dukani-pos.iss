; Dukani POS - Inno Setup 6 script
;
; Compile through packaging\build-installer.ps1, which passes the version, the
; staged portable folder and (optionally) the signing tool:
;
;   ISCC.exe /DAppVersion=1.4.1.1 /DSourceDir="...\dist\Dukani-POS" ^
;            /DOutputDir="...\dist" /DAppIcon="...\dukani-pos.ico" ^
;            /DSignToolName=dukanisign /Sdukanisign="...\sign-tool.cmd $f" ^
;            packaging\dukani-pos.iss
;
; The app installs per machine into Program Files. Its database, backups and
; uploads live in {app}\data, which gets a Modify ACL for standard users so the
; POS server (running as the cashier) can write to it.

#ifndef AppVersion
  #define AppVersion "0.0.0"
#endif
#ifndef SourceDir
  #define SourceDir "..\dist\Dukani-POS"
#endif
#ifndef OutputDir
  #define OutputDir "..\dist"
#endif
#ifndef AppIcon
  #define AppIcon "build\dukani-pos.ico"
#endif

[Setup]
AppId={{7C4E2A18-9B3D-4F6E-A1C5-2D8F0B6E4A93}
AppName=Dukani POS
AppVersion={#AppVersion}
AppVerName=Dukani POS {#AppVersion}
AppPublisher=Dukani POS
DefaultDirName={autopf}\Dukani-POS
DefaultGroupName=Dukani POS
DisableProgramGroupPage=yes
DisableWelcomePage=no
OutputDir={#OutputDir}
OutputBaseFilename=Dukani-POS-{#AppVersion}-setup
SetupIconFile={#AppIcon}
UninstallDisplayIcon={app}\dukani-pos.exe
UninstallDisplayName=Dukani POS {#AppVersion}
Compression=lzma2/max
SolidCompression=yes
WizardStyle=modern
PrivilegesRequired=admin
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
MinVersion=10.0
CloseApplications=yes
RestartApplications=no
AllowNoIcons=yes
VersionInfoVersion={#AppVersion}
VersionInfoCompany=Dukani POS
VersionInfoDescription=Dukani POS Installer
VersionInfoProductName=Dukani POS
VersionInfoProductVersion={#AppVersion}
VersionInfoCopyright=Copyright (C) Dukani POS
SetupLogging=yes

#ifdef SignToolName
SignTool={#SignToolName}
SignedUninstaller=yes
#endif

[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"

[Tasks]
Name: "desktopicon"; Description: "{cm:CreateDesktopIcon}"; GroupDescription: "{cm:AdditionalIcons}"; Flags: unchecked

[Files]
Source: "{#SourceDir}\*"; DestDir: "{app}"; Excludes: "\data\*"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "{#SourceDir}\data\.htaccess"; DestDir: "{app}\data"; Flags: ignoreversion skipifsourcedoesntexist

[Dirs]
Name: "{app}\data"; Permissions: users-modify
Name: "{app}\data\backups"; Permissions: users-modify
Name: "{app}\data\logs"; Permissions: users-modify
Name: "{app}\public\uploads"; Permissions: users-modify
Name: "{app}\php-conf.d"

[Icons]
Name: "{group}\Dukani POS"; Filename: "{app}\dukani-pos.exe"; WorkingDir: "{app}"; IconFilename: "{app}\dukani-pos.ico"; Comment: "Open the point of sale"
Name: "{group}\Stop Dukani POS Server"; Filename: "{app}\dukani-pos.exe"; Parameters: "--stop"; WorkingDir: "{app}"; IconFilename: "{app}\dukani-pos.ico"; Comment: "Stop the background POS server"
Name: "{group}\Dukani POS data folder"; Filename: "{app}\data"; Comment: "Open the folder holding the database, backups and uploads"
Name: "{group}\Uninstall Dukani POS"; Filename: "{uninstallexe}"
Name: "{autodesktop}\Dukani POS"; Filename: "{app}\dukani-pos.exe"; WorkingDir: "{app}"; IconFilename: "{app}\dukani-pos.ico"; Tasks: desktopicon

[Run]
Filename: "{app}\dukani-pos.exe"; Description: "Launch Dukani POS"; Flags: nowait postinstall skipifsilent runasoriginaluser

[UninstallRun]
Filename: "{app}\dukani-pos.exe"; Parameters: "--stop"; Flags: runhidden; RunOnceId: "StopDukaniPos"

[UninstallDelete]
Type: filesandordirs; Name: "{app}\php-conf.d"

[Code]
function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  ResultCode: Integer;
begin
  Result := '';
  // Stop a running server so its files can be replaced during an upgrade.
  if FileExists(ExpandConstant('{app}\dukani-pos.exe')) then
    Exec(ExpandConstant('{app}\dukani-pos.exe'), '--stop', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
end;

procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
var
  DataDir: String;
begin
  if CurUninstallStep = usPostUninstall then
  begin
    DataDir := ExpandConstant('{app}\data');
    if DirExists(DataDir) and not UninstallSilent then
    begin
      if MsgBox('Keep your POS data?' + #13#10#13#10 +
                'Yes - keep the database, backups and uploaded files in:' + #13#10 +
                DataDir + #13#10#13#10 +
                'No - delete them permanently.',
                mbConfirmation, MB_YESNO or MB_DEFBUTTON1) = IDNO then
        DelTree(DataDir, True, True, True);
    end;
  end;
end;
