"""Exporta toda la instalación a sistema/_migracion sin mover sus datos vivos."""
from __future__ import annotations
import argparse
import datetime as dt
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zipfile

import backup_system as backup

APP = Path(__file__).resolve().parents[1]
OUTPUT = APP / '_migracion'
PACKAGE = OUTPUT / 'sistema-completo.zip'
OPS = backup.PRIVATE / 'ops'
LOCK = OPS / 'migration.lock'
STATUS = OPS / 'migration-status.json'
BASE_URL = 'http://localhost/sistema/'


def publish_status(state, stage, **extra):
    backup.write_json(STATUS, {'state': state, 'stage': stage, 'updated': backup.now(), **extra})


def is_link(path):
    return path.is_symlink() or getattr(path, 'is_junction', lambda: False)()


def safe_output():
    if OUTPUT.resolve() != APP.resolve() / '_migracion' or is_link(OUTPUT):
        raise RuntimeError('La carpeta de exportación no es un directorio propio del proyecto.')
    OUTPUT.mkdir(exist_ok=True)
    guard = OUTPUT / '.htaccess'
    root_guard = APP / '.htaccess'
    if not root_guard.is_file() or '_migracion' not in root_guard.read_text():
        raise RuntimeError('Falta la protección de migración en la raíz de la página.')
    # The export directory is intentionally absent from application backups.
    # Recreate its deny rule on a restored installation before adding any data.
    if not guard.exists():
        guard.write_text('Options -Indexes\nRequire all denied\n', encoding='utf-8')
    if not guard.is_file() or is_link(guard) or not re.search(r'^\s*Require\s+all\s+denied\s*$', guard.read_text(), re.M | re.I):
        raise RuntimeError('Falta la protección web de la carpeta de migración.')
    if os.name == 'nt':
        sid = backup.run(['powershell.exe', '-NoProfile', '-Command', '[Security.Principal.WindowsIdentity]::GetCurrent().User.Value']).decode().strip()
        if not re.fullmatch(r'S-1-[0-9-]+', sid):
            raise RuntimeError('No se confirmó la identidad local para proteger el paquete.')
        backup.run(['icacls.exe', str(OUTPUT), '/inheritance:r', '/grant:r',
                    '*' + sid + ':(OI)(CI)(F)', '*S-1-5-18:(OI)(CI)(F)', '*S-1-5-32-544:(OI)(CI)(F)'])
    else:
        OUTPUT.chmod(0o700)


def http_code(relative):
    url = urllib.parse.urljoin(BASE_URL, relative)
    request = urllib.request.Request(url, headers={'Cache-Control': 'no-cache'}, method='GET')
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            return response.status
    except urllib.error.HTTPError as error:
        return error.code


def protect_and_check():
    safe_output()
    # This marker contains no private information. Refuse to export secrets
    # until Apache demonstrates that the directory and its files are denied.
    (OUTPUT / 'comprobar-acceso.txt').write_text('Prueba de bloqueo. Este directorio no se publica.\n', encoding='utf-8')
    if http_code('index.php') != 200:
        raise RuntimeError('La dirección de la página no está disponible para comprobar su protección.')
    denied = ('_migracion/', '_migracion/comprobar-acceso.txt',
              '_MIGRACION/comprobar-acceso.txt', '_migracion/.htaccess',
              '_migracion/sistema-completo.zip')
    codes = {name: http_code(name) for name in denied}
    if set(codes.values()) != {403}:
        raise RuntimeError('La carpeta de migración no quedó bloqueada por HTTP. No se exportaron datos privados.')
    return {'ok': True, 'blocked_requests': len(codes)}


def acquire_lock():
    OPS.mkdir(exist_ok=True)
    try:
        handle = os.open(LOCK, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    except FileExistsError:
        try:
            pid = int(LOCK.read_text().strip())
        except (OSError, ValueError):
            pid = 0
        if time.time() - LOCK.stat().st_mtime < 7200 and pid and backup.process_alive(pid):
            raise RuntimeError('Ya se está preparando otro paquete de migración.')
        os.replace(LOCK, OPS / 'migration-last-aborted.lock')
        handle = os.open(LOCK, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    with os.fdopen(handle, 'w') as stream:
        stream.write(str(os.getpid()))


def fresh_backup():
    previous = {file.name for file in backup.ROOT.glob('respaldo-*.zip')}
    if backup.backup() != 0:
        raise RuntimeError('No se completó el respaldo de origen. El paquete anterior se conserva.')
    state = json.loads(backup.STATUS.read_text(encoding='utf-8'))
    info = state.get('last_success', {})
    name = info.get('file', '')
    if (state.get('state') != 'success' or not re.fullmatch(r'respaldo-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\.zip', name)
            or name in previous or not info.get('verified')):
        raise RuntimeError('Hay otro respaldo en curso o no se confirmó una copia nueva. Vuelve a intentarlo al terminar.')
    archive = backup.ROOT / name
    if not archive.is_file() or backup.sha(archive) != info['sha256']:
        raise RuntimeError('La copia nueva no pasó la verificación.')
    if not info.get('mysql_restore') or not info.get('postgres_restore') or info.get('sqlite_count', 0) < 4:
        raise RuntimeError('La copia nueva no confirmó todas sus bases de datos.')
    return archive, info


def model_files():
    models = Path(os.environ.get('OLLAMA_MODELS', str(Path.home() / '.ollama/models')))
    manifest = models / 'manifests/registry.ollama.ai/library/nomic-embed-text/latest'
    if is_link(manifest) or not manifest.is_file():
        raise RuntimeError('No se encontró el manifiesto de nomic-embed-text.')
    data = json.loads(manifest.read_text(encoding='utf-8'))
    files = {'ollama/models/' + manifest.relative_to(models).as_posix(): manifest}
    descriptors = [data['config'], *data['layers']]
    for descriptor in descriptors:
        digest = descriptor['digest']
        if not re.fullmatch(r'sha256:[a-f0-9]{64}', digest):
            raise RuntimeError('El modelo contiene una referencia de archivo no válida.')
        path = models / 'blobs' / digest.replace(':', '-')
        if is_link(path) or not path.is_file() or path.stat().st_size != descriptor['size'] or backup.sha(path) != digest[7:]:
            raise RuntimeError('Un archivo del modelo local no pasó su verificación.')
        files['ollama/models/' + path.relative_to(models).as_posix()] = path
    return files


def origin_routes():
    # Paths only. Never add passwords, tokens, phone numbers, or whole configs.
    config = backup.CONFIG
    return {'application': str(APP), 'private': str(backup.PRIVATE),
            'documents': config['documents_root'], 'n8n': 'C:/n8n-data',
            'whatsapp': 'C:/xampp/whatsapp-agente-data', 'reports': 'C:/xampp/reportes-data',
            'public_web_cache': 'C:/xampp/chat-analitico-data', 'mysql_database': config['mysql_database'],
            'groq_config': 'C:/xampp/groq-chat-config.php', 'reports_config': 'C:/xampp/reportes-config.php',
            'ollama_model': 'nomic-embed-text:latest'}


def verifier():
    source = APP / 'despliegue/verificar-paquete.py'
    spec = importlib.util.spec_from_file_location('sg_verify_migration', source)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module.verify


def build_archive(stage, archive, info, protections):
    image_name = info['image_bundle']
    if not re.fullmatch(r'imagenes-[a-f0-9]{16}\.tar', image_name):
        raise RuntimeError('Nombre de paquete Docker no válido.')
    image = backup.ROOT / image_name
    metadata_path = image.with_suffix('.json')
    metadata = json.loads(metadata_path.read_text(encoding='utf-8'))
    if backup.sha(image) != metadata['sha256']:
        raise RuntimeError('El paquete Docker no pasó la verificación.')
    routes = stage / 'origen-rutas.json'
    backup.write_json(routes, origin_routes())
    inputs = {'respaldo.zip': archive, 'comprobantes/respaldo.json': archive.with_suffix('.json'),
              'docker/' + image.name: image, 'docker/' + metadata_path.name: metadata_path,
              'LEEME.txt': APP / 'despliegue/MIGRACION.txt', 'origen-rutas.json': routes,
              'verificar-paquete.py': APP / 'despliegue/verificar-paquete.py', **model_files()}
    files = {name: {'bytes': path.stat().st_size, 'sha256': backup.sha(path)} for name, path in inputs.items()}
    manifest = {'format': 'sistema-gestion-migracion-1', 'created': backup.now(),
                'backup_created': info['created'], 'files': files, 'web_protection': protections,
                'backup_checks': {key: info[key] for key in ('mysql_restore', 'postgres_restore', 'sqlite_count')},
                'live_data_moved': False, 'requires_server_configuration': True}
    target = stage / 'sistema-completo.zip'
    # Backups are already compressed; store the large binaries without another
    # compression layer so validation and refreshing remain predictable.
    with zipfile.ZipFile(target, 'w', zipfile.ZIP_STORED, allowZip64=True) as package:
        for name, path in inputs.items():
            package.write(path, name)
        package.writestr('manifest.json', json.dumps(manifest, ensure_ascii=False, indent=2))
    result = verifier()(target)
    return target, manifest, result


def cleanup_stage(stage):
    resolved = stage.resolve()
    if (resolved.parent != backup.ROOT.resolve() or not re.fullmatch(r'_migracion-preparando-[a-f0-9]{32}', resolved.name)
            or is_link(stage)):
        raise RuntimeError('La carpeta temporal no pertenece a esta exportación.')
    shutil.rmtree(resolved)


def export():
    acquired = False
    stage = None
    try:
        protections = protect_and_check()
        acquire_lock()
        acquired = True
        publish_status('running', 'Preparando una copia actualizada de todas las bases y archivos')
        archive, info = fresh_backup()
        stage = backup.ROOT / ('_migracion-preparando-' + uuid.uuid4().hex)
        stage.mkdir()
        publish_status('running', 'Empaquetando Docker y el modelo local de búsqueda')
        target, manifest, checks = build_archive(stage, archive, info, protections)
        receipt = {'ok': True, 'file': PACKAGE.name, 'created': manifest['created'],
                   'backup_created': info['created'], 'bytes': target.stat().st_size,
                   'sha256': backup.sha(target), 'checks': checks, 'web_protection': protections,
                   'live_data_moved': False}
        # Atomic replacement: a failed refresh never destroys the previous zip.
        os.replace(target, PACKAGE)
        backup.write_json(PACKAGE.with_suffix('.json'), receipt)
        shutil.copy2(APP / 'despliegue/MIGRACION.txt', OUTPUT / 'LEEME.txt')
        publish_status('success', 'Paquete completo verificado y protegido', package=receipt)
        print(json.dumps(receipt, ensure_ascii=False))
        return 0
    except Exception as error:
        message = str(error) if isinstance(error, RuntimeError) else 'No se completó el paquete. Revisa los servicios y vuelve a intentarlo.'
        if acquired:
            publish_status('error', 'No se publicó un paquete nuevo', error=message)
        print(json.dumps({'ok': False, 'error': message}, ensure_ascii=False))
        return 1
    finally:
        try:
            if stage is not None and stage.exists():
                cleanup_stage(stage)
        finally:
            if acquired:
                LOCK.unlink(missing_ok=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    actions = parser.add_mutually_exclusive_group(required=True)
    actions.add_argument('--run', action='store_true')
    actions.add_argument('--check', action='store_true')
    args = parser.parse_args()
    if args.check:
        try:
            print(json.dumps(protect_and_check(), ensure_ascii=False))
        except Exception:
            print(json.dumps({'ok': False, 'error': 'No se confirmó la protección HTTP del directorio.'}, ensure_ascii=False))
            sys.exit(1)
    else:
        sys.exit(export())
