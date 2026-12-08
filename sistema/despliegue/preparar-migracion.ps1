$ErrorActionPreference='Stop'
$migrationAppRoot=Split-Path -Parent $PSScriptRoot
$migrationPrivateRoot=if($env:SISTEMA_PRIVATE_DIR){$env:SISTEMA_PRIVATE_DIR}else{Join-Path (Split-Path -Parent (Split-Path -Parent $migrationAppRoot)) 'sistema-private'}
$migrationConfig=Get-Content -LiteralPath (Join-Path $migrationPrivateRoot 'config.json') -Raw | ConvertFrom-Json
if(-not(Test-Path -LiteralPath $migrationConfig.python)){throw 'No se encontro Python. Revisa la configuracion privada.'}
$env:PYTHONUTF8='1'
Write-Host 'Preparando un paquete completo y verificado. Puede tardar varios minutos.'
Write-Host 'El indice se detiene brevemente y WhatsApp se pausa durante su copia.'
& $migrationConfig.python (Join-Path $migrationAppRoot 'tools\preparar_migracion.py') --run
if($LASTEXITCODE -ne 0){throw 'No se publico un paquete nuevo. La instalacion y el paquete anterior se conservan.'}
Write-Host ('Paquete listo: '+(Join-Path $migrationAppRoot '_migracion\sistema-completo.zip'))
