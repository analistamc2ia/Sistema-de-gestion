$ErrorActionPreference='Stop'
$taskAppRoot=Split-Path -Parent $PSScriptRoot
$taskPrivateRoot=Join-Path (Split-Path -Parent (Split-Path -Parent $taskAppRoot)) 'sistema-private'
$taskConfig=Get-Content -LiteralPath (Join-Path $taskPrivateRoot 'config.json') -Raw | ConvertFrom-Json
$taskPython=Join-Path (Split-Path -Parent $taskConfig.python) 'pythonw.exe'
if(-not(Test-Path -LiteralPath $taskPython)){throw 'No se encontró pythonw.exe.'}
$taskAccount=[Security.Principal.WindowsIdentity]::GetCurrent().Name
$taskPrincipal=New-ScheduledTaskPrincipal -UserId $taskAccount -LogonType Interactive -RunLevel Limited
$taskSettings=New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 2)
$backupAction=New-ScheduledTaskAction -Execute $taskPython -Argument ('"'+(Join-Path $taskAppRoot 'tools\backup_system.py')+'" --run') -WorkingDirectory (Join-Path $taskAppRoot 'tools')
$backupTrigger=New-ScheduledTaskTrigger -Daily -At $taskConfig.backup_hour
Register-ScheduledTask -TaskName $taskConfig.backup_task -Action $backupAction -Trigger $backupTrigger -Principal $taskPrincipal -Settings $taskSettings -Description 'Respaldo privado del Sistema de Gestión con restauración temporal verificada. Conserva siete copias.' -Force | Select-Object TaskName,State
$startupAction=New-ScheduledTaskAction -Execute $taskPython -Argument ('"'+(Join-Path $taskAppRoot 'tools\start_system.py')+'"') -WorkingDirectory (Join-Path $taskAppRoot 'tools')
$startupTrigger=New-ScheduledTaskTrigger -AtLogOn -User $taskAccount
$startupTrigger.Delay='PT30S'
Register-ScheduledTask -TaskName 'SistemaGestion-IniciarServicios' -Action $startupAction -Trigger $startupTrigger -Principal $taskPrincipal -Settings $taskSettings -Description 'Prepara Apache, MySQL, Ollama y los contenedores de Docker al iniciar sesión en Windows.' -Force | Select-Object TaskName,State

& (Join-Path $PSScriptRoot 'instalar-limpieza-usuarios.ps1')

& (Join-Path $PSScriptRoot 'instalar-green-api.ps1')
