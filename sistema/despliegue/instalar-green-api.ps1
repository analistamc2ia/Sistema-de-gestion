param([switch]$AlArrancar)
$ErrorActionPreference='Stop'
$taskAppRoot=Split-Path -Parent $PSScriptRoot
$taskPrivateRoot=$env:SISTEMA_PRIVATE_DIR
if(-not $taskPrivateRoot){$taskPrivateRoot=Join-Path (Split-Path -Parent (Split-Path -Parent $taskAppRoot)) 'sistema-private'}
$taskConfig=Get-Content -LiteralPath (Join-Path $taskPrivateRoot 'config.json') -Raw | ConvertFrom-Json
$taskPython=Join-Path (Split-Path -Parent $taskConfig.python) 'pythonw.exe'
if(-not(Test-Path -LiteralPath $taskPython)){throw 'No se encontró pythonw.exe. Revisa python en config.json.'}
$taskAccount=[Security.Principal.WindowsIdentity]::GetCurrent().Name
if($AlArrancar){
    $taskIdentity=[Security.Principal.WindowsIdentity]::GetCurrent()
    $taskAdmin=[Security.Principal.WindowsPrincipal]::new($taskIdentity)
    if(-not $taskAdmin.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'Para instalar al arrancar Windows, abre PowerShell como administrador.'}
    $taskPrincipal=New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    $taskTrigger=New-ScheduledTaskTrigger -AtStartup
}else{
    $taskPrincipal=New-ScheduledTaskPrincipal -UserId $taskAccount -LogonType Interactive -RunLevel Limited
    $taskTrigger=New-ScheduledTaskTrigger -AtLogOn -User $taskAccount
}
$taskTrigger.Delay='PT30S'
$taskSettings=New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) -Hidden
$taskAction=New-ScheduledTaskAction -Execute $taskPython -Argument ('"'+(Join-Path $taskAppRoot 'tools\run_green_api.py')+'" --private-dir "'+$taskPrivateRoot+'"') -WorkingDirectory $taskAppRoot
Register-ScheduledTask -TaskName 'SistemaGestion-GreenAPI' -Action $taskAction -Trigger $taskTrigger -Principal $taskPrincipal -Settings $taskSettings -Description 'Receptor directo de Green API: cotizaciones y consultas del Bot de compras. Una sola instancia por equipo.' -Force | Select-Object TaskName,State
Start-ScheduledTask -TaskName 'SistemaGestion-GreenAPI'
