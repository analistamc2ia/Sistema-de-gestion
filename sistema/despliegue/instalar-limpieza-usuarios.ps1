$ErrorActionPreference='Stop'
$cleanupAppRoot=Split-Path -Parent $PSScriptRoot
$cleanupPrivateRoot=Join-Path (Split-Path -Parent (Split-Path -Parent $cleanupAppRoot)) 'sistema-private'
$cleanupConfig=Get-Content -LiteralPath (Join-Path $cleanupPrivateRoot 'config.json') -Raw | ConvertFrom-Json
$cleanupPython=Join-Path (Split-Path -Parent $cleanupConfig.python) 'pythonw.exe'
if(-not(Test-Path -LiteralPath $cleanupPython)){throw 'No se encontró pythonw.exe.'}
$cleanupAccount=[Security.Principal.WindowsIdentity]::GetCurrent().Name
$cleanupPrincipal=New-ScheduledTaskPrincipal -UserId $cleanupAccount -LogonType Interactive -RunLevel Limited
$cleanupSettings=New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 3)
$cleanupAction=New-ScheduledTaskAction -Execute $cleanupPython -Argument ('"'+(Join-Path $cleanupAppRoot 'tools\cleanup_users.py')+'"') -WorkingDirectory (Join-Path $cleanupAppRoot 'tools')
$cleanupTrigger=New-ScheduledTaskTrigger -Once -At ((Get-Date).AddMinutes(1)) -RepetitionInterval (New-TimeSpan -Hours 1)
Register-ScheduledTask -TaskName 'SistemaGestion-LimpiarUsuarios' -Action $cleanupAction -Trigger $cleanupTrigger -Principal $cleanupPrincipal -Settings $cleanupSettings -Description 'Cada hora elimina las cuentas y su historial privado al cumplir 30 días en papelera. Conserva documentos compartidos y auditoría.' -Force | Select-Object TaskName,State
