"""Private local backup with isolated MySQL/PostgreSQL restore verification.

Run from the scheduled task. Secrets are read only from the private configuration;
status.json deliberately contains no credentials or document contents.
"""
from __future__ import annotations
import argparse
from contextlib import closing
import datetime as dt
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import subprocess
import sys
import time
import traceback
import uuid
import zipfile

APP = Path(__file__).resolve().parents[1]
PRIVATE = Path(os.environ.get('SISTEMA_PRIVATE_DIR', str(APP.parents[1] / 'sistema-private')))
CONFIG = json.loads(Path(os.environ.get('SISTEMA_BACKUP_CONFIG', str(PRIVATE / 'config.json'))).read_text(encoding='utf-8'))
ROOT = Path(CONFIG['backup_root']).resolve()
OPS = PRIVATE / 'ops'
STATUS = OPS / 'backup-status.json'
LOCK = OPS / 'backup.lock'
ENV = os.environ.copy()
ENV['PYTHONUTF8'] = '1'
FLAGS = subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0
DOCKER = shutil.which('docker') or str(Path(os.environ['LOCALAPPDATA']) / 'Programs/DockerDesktop/resources/bin/docker.exe')


def now():
    return dt.datetime.now(dt.timezone.utc).isoformat(timespec='seconds')


def write_json(path, data):
    tmp = path.with_suffix(path.suffix + '.tmp')
    tmp.write_text(json.dumps(data, ensure_ascii=False, indent=2), encoding='utf-8')
    if os.name != 'nt' and CONFIG.get('web_group_id') is not None:
        os.chown(tmp, -1, int(CONFIG['web_group_id']))
        tmp.chmod(0o640)
    os.replace(tmp, path)


def status(state, stage, **extra):
    old = json.loads(STATUS.read_text(encoding='utf-8')) if STATUS.exists() else {}
    data = {**old, 'state': state, 'stage': stage, 'updated': now(), **extra}
    write_json(STATUS, data)


def run(args, *, stdin=None, stdout=None, timeout=300):
    if args[0] == 'docker':
        aliases = CONFIG.get('containers', {})
        args = [DOCKER, *(aliases.get(arg, arg) for arg in args[1:])]
    result = subprocess.run(args, stdin=stdin, stdout=stdout or subprocess.PIPE,
                            stderr=subprocess.PIPE, env=ENV, timeout=timeout,
                            creationflags=FLAGS)
    if result.returncode:
        # Do not put stderr in web status: it can contain confidential SQL data.
        raise RuntimeError('Falló una herramienta del respaldo: ' + Path(args[0]).name)
    return result.stdout or b''


def sha(path):
    digest = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b''):
            digest.update(block)
    return digest.hexdigest()


def owned_remove(path):
    resolved = path.resolve()
    if resolved == ROOT or ROOT not in resolved.parents:
        raise RuntimeError('La limpieza quedó fuera de la carpeta de respaldos.')
    if resolved.is_dir():
        shutil.rmtree(resolved)
    elif resolved.exists():
        resolved.unlink()


def sqlite_copy(source, target):
    target.parent.mkdir(parents=True, exist_ok=True)
    with closing(sqlite3.connect(source.resolve().as_uri() + '?mode=ro', uri=True, timeout=30)) as src:
        with closing(sqlite3.connect(target)) as dst:
            src.backup(dst, pages=1000, sleep=.05)
            if dst.execute('PRAGMA integrity_check').fetchone()[0] != 'ok':
                raise RuntimeError('Una base SQLite no pasó su verificación.')


def copy_tree(source, target, exclude=()):
    source = Path(source)
    if not source.is_dir():
        return
    target.mkdir(parents=True, exist_ok=True)
    for entry in source.iterdir():
        if entry.name in exclude or entry.name == '__pycache__' or entry.name.endswith(('-wal', '-shm', '.lock')):
            continue
        destination = target / entry.name
        if entry.is_symlink():
            raise RuntimeError('Se encontró un enlace que necesita revisión antes del respaldo.')
        if entry.is_dir():
            copy_tree(entry, destination)
        elif entry.suffix.lower() in ('.sqlite', '.sqlite3', '.db'):
            sqlite_copy(entry, destination)
        else:
            # auth.php and all secrets are copied opaquely, never displayed or parsed.
            shutil.copy2(entry, destination)


def running(container):
    return run(['docker', 'inspect', '--format', '{{.State.Running}}', container]).strip() == b'true'


def wait_jobs():
    deadline = time.monotonic() + 900
    while True:
        # The application selects the active catalog after taking its storage gate.
        # Never inspect the archived SQLite catalog after the MySQL cutover.
        count = int(run([CONFIG.get('php', 'php'), str(APP / 'tools/catalog_status.php')], timeout=30).strip())
        if count == 0:
            return
        if time.monotonic() > deadline:
            raise RuntimeError('Hay documentos en procesamiento. El respaldo se intentará en la siguiente ejecución.')
        status('running', 'Esperando a que terminen los documentos activos')
        time.sleep(5)


def mysql_tools(stage):
    defaults = stage / 'mysql-client.cnf'
    def quote(value):
        return '"' + str(value).replace('\\', '\\\\').replace('"', '\\"').replace('\n', '\\n').replace('\r', '\\r') + '"'
    if CONFIG.get('backup_mysql_defaults'):
        shutil.copyfile(CONFIG['backup_mysql_defaults'], defaults)
    else:
        defaults.write_text('[client]\nhost=' + quote(CONFIG['mysql_host']) + '\nuser=' + quote(CONFIG['mysql_user']) +
                            '\npassword=' + quote(CONFIG['mysql_password']) + '\nport=' + str(int(CONFIG.get('mysql_port', 3306))) +
                            '\ndefault-character-set=utf8mb4\n', encoding='utf-8')
    if os.name != 'nt': defaults.chmod(0o600)
    mysql = [str(Path(CONFIG['mysql_bin']) / ('mysql.exe' if os.name == 'nt' else 'mariadb')), '--defaults-extra-file=' + str(defaults), '--batch', '--skip-column-names']
    dump = [str(Path(CONFIG['mysql_bin']) / ('mysqldump.exe' if os.name == 'nt' else 'mariadb-dump')), '--defaults-extra-file=' + str(defaults)]
    return mysql, dump, defaults


def mysql_counts(client, database):
    tables = run(client + [database, '--execute', 'SHOW TABLES']).decode('utf-8').splitlines()
    result = {}
    for table in tables:
        safe = '`' + table.replace('`', '``') + '`'
        result[table] = int(run(client + [database, '--execute', 'SELECT COUNT(*) FROM ' + safe]).strip())
    return result


def backup_mysql(stage, data):
    client, dump, defaults = mysql_tools(stage)
    database = CONFIG['mysql_database']
    test = 'sg_restore_' + uuid.uuid4().hex[:12]
    try:
        # No --databases: the dump must not contain USE or CREATE DATABASE for production.
        before = mysql_counts(client, database)
        with (data / 'mysql.sql').open('wb') as stream:
            run(dump + ['--single-transaction', '--quick', '--routines', '--triggers', '--events', '--hex-blob', database], stdout=stream)
        run(client + ['--execute', 'CREATE DATABASE `' + test + '` CHARACTER SET utf8mb4'])
        try:
            with (data / 'mysql.sql').open('rb') as stream:
                run(client + [test], stdin=stream)
            restored = mysql_counts(client, test)
            # Live chat messages may arrive during the dump, so exact counts are required
            # for static tables and at least a complete schema for active history tables.
            if set(restored) != set(before):
                raise RuntimeError('La restauración de MySQL no conservó todas las tablas.')
            after = mysql_counts(client, database)
            for table, count in before.items():
                if after.get(table) == count and restored[table] != count:
                    raise RuntimeError('La restauración de MySQL no conservó todos los registros.')
            return {'ok': True, 'tables': len(restored), 'rows': restored}
        finally:
            if not re.fullmatch(r'sg_restore_[a-f0-9]{12}', test):
                raise RuntimeError('Nombre de restauración no válido.')
            run(client + ['--execute', 'DROP DATABASE IF EXISTS `' + test + '`'])
    finally:
        defaults.unlink(missing_ok=True)


def pg(script, *, stdin=None, stdout=None, timeout=300):
    return run(['docker', 'exec', '-i', 'evolution-postgres', 'sh', '-c', script], stdin=stdin, stdout=stdout, timeout=timeout)


def pg_counts(database):
    db = '"$POSTGRES_DB"' if database is None else database
    query = "SELECT quote_ident(tablename) FROM pg_tables WHERE schemaname='public' ORDER BY tablename"
    tables = pg('PGPASSWORD="$POSTGRES_PASSWORD" psql -U "$POSTGRES_USER" -d ' + db + ' -At -c "' + query + '"').decode().splitlines()
    counts = {}
    for table in tables:
        if not re.fullmatch(r'"?[A-Za-z0-9_]+"?', table):
            raise RuntimeError('Una tabla de PostgreSQL necesita revisión.')
        command = 'PGPASSWORD="$POSTGRES_PASSWORD" psql -U "$POSTGRES_USER" -d ' + db + " -At -c 'SELECT COUNT(*) FROM public." + table + "'"
        counts[table] = int(pg(command).strip())
    return counts


def backup_pg(data):
    before = pg_counts(None)
    test = 'sg_restore_' + uuid.uuid4().hex[:12]
    with (data / 'evolution-postgres.dump').open('wb') as stream:
        pg('PGPASSWORD="$POSTGRES_PASSWORD" pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc', stdout=stream)
    pg('PGPASSWORD="$POSTGRES_PASSWORD" createdb -U "$POSTGRES_USER" ' + test)
    try:
        with (data / 'evolution-postgres.dump').open('rb') as stream:
            pg('PGPASSWORD="$POSTGRES_PASSWORD" pg_restore -U "$POSTGRES_USER" -d ' + test + ' --no-owner --no-privileges --exit-on-error', stdin=stream)
        restored = pg_counts(test)
        if restored != before:
            raise RuntimeError('La restauración de PostgreSQL no conservó sus registros.')
        return {'ok': True, 'tables': len(restored)}
    finally:
        if not re.fullmatch(r'sg_restore_[a-f0-9]{12}', test):
            raise RuntimeError('Nombre de restauración no válido.')
        pg('PGPASSWORD="$POSTGRES_PASSWORD" dropdb -U "$POSTGRES_USER" --if-exists ' + test)


def image_bundle():
    compose = json.loads(Path(CONFIG.get('compose_file', str(APP / 'despliegue/compose.local.json'))).read_text(encoding='utf-8'))
    tags = sorted(service['image'] for service in compose['services'].values())
    ids = [run(['docker', 'image', 'inspect', '--format', '{{.Id}}', tag]).decode().strip() for tag in tags]
    key = hashlib.sha256('|'.join(ids).encode()).hexdigest()[:16]
    bundle = ROOT / ('imagenes-' + key + '.tar')
    metadata = bundle.with_suffix('.json')
    if not bundle.exists() or not metadata.exists():
        status('running', 'Conservando las imágenes de Docker para poder reconstruir los servicios')
        temp = bundle.with_suffix('.tmp')
        run(['docker', 'image', 'save', '--output', str(temp), *tags], timeout=1800)
        os.replace(temp, bundle)
        write_json(metadata, {'file': bundle.name, 'sha256': sha(bundle), 'images': dict(zip(tags, ids))})
    info = json.loads(metadata.read_text(encoding='utf-8'))
    if sha(bundle) != info['sha256']:
        raise RuntimeError('La copia de imágenes Docker no pasó su verificación.')
    return info


def process_alive(pid):
    if os.name != 'nt':
        try:
            os.kill(pid, 0)
            return True
        except ProcessLookupError:
            return False
        except PermissionError:
            return True
    import ctypes
    kernel = ctypes.WinDLL('kernel32', use_last_error=True)
    kernel.OpenProcess.restype = ctypes.c_void_p
    kernel.GetExitCodeProcess.argtypes = [ctypes.c_void_p, ctypes.POINTER(ctypes.c_ulong)]
    kernel.CloseHandle.argtypes = [ctypes.c_void_p]
    handle = kernel.OpenProcess(0x1000, False, pid)
    if not handle:
        return ctypes.get_last_error() == 5
    try:
        code = ctypes.c_ulong()
        return bool(kernel.GetExitCodeProcess(handle, ctypes.byref(code))) and code.value == 259
    finally:
        kernel.CloseHandle(handle)


def backup():
    ROOT.mkdir(parents=True, exist_ok=True)
    OPS.mkdir(parents=True, exist_ok=True)
    try:
        lock = os.open(LOCK, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    except FileExistsError:
        try:
            previous_pid = int(LOCK.read_text().strip())
        except (ValueError, OSError):
            previous_pid = 0
        if time.time() - LOCK.stat().st_mtime < 7200 and previous_pid and process_alive(previous_pid):
            return 0
        # Preserve an abandoned lock record, while allowing recovery after a crash.
        os.replace(LOCK, OPS / 'backup-last-aborted.lock')
        lock = os.open(LOCK, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    os.write(lock, str(os.getpid()).encode())
    os.close(lock)
    stamp = dt.datetime.now().strftime('%Y%m%d-%H%M%S') + '-' + uuid.uuid4().hex[:6]
    stage = ROOT / ('_preparando-' + stamp)
    final = ROOT / ('respaldo-' + stamp + '.zip')
    stage.mkdir(mode=0o700)
    data = stage / 'contenido'
    data.mkdir()
    stopped_chroma = False
    paused_evolution = False
    try:
        status('running', 'Preparando un respaldo completo', started=now(), error='')
        # Allow any upload that passed the guard immediately before the lock to register.
        time.sleep(2)
        wait_jobs()
        images = image_bundle()
        status('running', 'Copiando aplicación, originales, versiones y bases de datos')
        # An export contains a complete backup and Docker images. Never back it
        # up recursively, including while another export is being prepared.
        copy_tree(APP, data / 'aplicacion', exclude=('_migracion', '.git', '.claude', '__pycache__'))
        copy_tree(CONFIG['documents_root'], data / 'documentos')
        copy_tree(PRIVATE, data / 'privado', exclude=('ops', 'stack', 'docker-original.json', 'chroma-original.yaml'))
        copy_tree(Path(CONFIG.get('n8n_root','C:/n8n-data')), data / 'n8n')
        copy_tree(Path(CONFIG.get('whatsapp_root','C:/xampp/whatsapp-agente-data')), data / 'whatsapp')
        copy_tree(Path(CONFIG.get('reports_root','C:/xampp/reportes-data')), data / 'reportes')
        copy_tree(Path(CONFIG.get('web_cache_root','C:/xampp/chat-analitico-data')), data / 'chat-analitico')
        for file in ('groq-chat-config.php', 'reportes-config.php'):
            shutil.copy2(Path(CONFIG.get('installation_root','C:/xampp')) / file, data / file)
        if CONFIG.get('deployment_backup_root'):
            copy_tree(Path(CONFIG['deployment_backup_root']), data / 'despliegue-servidor')
        stack = data / 'privado/stack'
        stack.mkdir(parents=True, exist_ok=True)
        for file in (PRIVATE / 'stack').glob('*.env'):
            shutil.copy2(file, stack / file.name)
        mysql = backup_mysql(stage, data)
        status('running', 'Conservando el índice y comprobando WhatsApp')
        if running('chromadb'):
            run(['docker', 'stop', '--time', '30', 'chromadb'])
            stopped_chroma = True
        try:
            copy_tree(PRIVATE / 'stack/chroma-data', stack / 'chroma-data')
        finally:
            if stopped_chroma:
                run(['docker', 'start', 'chromadb'])
                stopped_chroma = False
        if running('evolution-api'):
            run(['docker', 'pause', 'evolution-api'])
            paused_evolution = True
        try:
            copy_tree(PRIVATE / 'stack/evolution-instances', stack / 'evolution-instances')
            postgres = backup_pg(data)
        finally:
            if paused_evolution:
                run(['docker', 'unpause', 'evolution-api'])
                paused_evolution = False
        checks = {'mysql_restore': mysql, 'postgres_restore': postgres, 'sqlite_integrity': []}
        for file in data.rglob('*'):
            if file.suffix.lower() in ('.sqlite', '.sqlite3', '.db'):
                with closing(sqlite3.connect(file)) as db:
                    if db.execute('PRAGMA integrity_check').fetchone()[0] != 'ok':
                        raise RuntimeError('Una base respaldada no pasó su verificación.')
                checks['sqlite_integrity'].append(file.relative_to(data).as_posix())
        status('running', 'Comprimiendo y verificando los archivos del respaldo')
        files = {file.relative_to(data).as_posix(): {'bytes': file.stat().st_size, 'sha256': sha(file)}
                 for file in data.rglob('*') if file.is_file()}
        manifest = {'format': 1, 'created': now(), 'images': images, 'checks': checks, 'files': files}
        write_json(data / 'manifest.json', manifest)
        archive = stage / 'respaldo.zip'
        with zipfile.ZipFile(archive, 'w', zipfile.ZIP_DEFLATED, compresslevel=5) as zip_file:
            for file in data.rglob('*'):
                if file.is_file():
                    zip_file.write(file, file.relative_to(data).as_posix())
        # Validate the actual archive, rather than just its source directory.
        with zipfile.ZipFile(archive) as zip_file:
            for name, info in files.items():
                digest = hashlib.sha256()
                with zip_file.open(name) as stream:
                    for block in iter(lambda: stream.read(1024 * 1024), b''):
                        digest.update(block)
                if digest.hexdigest() != info['sha256']:
                    raise RuntimeError('Un archivo comprimido no pasó la verificación.')
        os.replace(archive, final)
        info = {'file': final.name, 'created': manifest['created'], 'bytes': final.stat().st_size,
                'sha256': sha(final), 'verified': True, 'files': len(files),
                'mysql_restore': True, 'postgres_restore': True, 'sqlite_count': len(checks['sqlite_integrity']),
                'image_bundle': images['file']}
        write_json(final.with_suffix('.json'), info)
        # Only verified owned backups are eligible for retention cleanup.
        verified = []
        for file in ROOT.glob('respaldo-*.json'):
            item = json.loads(file.read_text(encoding='utf-8'))
            if item.get('verified') and (ROOT / item['file']).is_file():
                verified.append((file, item))
        verified.sort(key=lambda item: item[1]['created'], reverse=True)
        for file, item in verified[int(CONFIG.get('backup_retention', 7)):]:
            owned_remove(ROOT / item['file'])
            owned_remove(file)
        status('success', 'Respaldo completo y restauración de prueba verificada', completed=now(), last_success=info, error='')
        return 0
    except Exception as error:
        (OPS / 'backup-error.log').write_text(traceback.format_exc(), encoding='utf-8')
        message = str(error) if isinstance(error, RuntimeError) else 'El respaldo no pudo completarse. Revisa los servicios y vuelve a intentarlo.'
        status('error', 'No se completó el respaldo', error=message, completed=now())
        return 1
    finally:
        try:
            if stopped_chroma:
                run(['docker', 'start', 'chromadb'])
            if paused_evolution:
                run(['docker', 'unpause', 'evolution-api'])
        finally:
            try:
                owned_remove(stage)
            except OSError:
                (OPS / 'backup-cleanup.log').write_text(traceback.format_exc(), encoding='utf-8')
            finally:
                LOCK.unlink(missing_ok=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--run', action='store_true', required=True)
    parser.parse_args()
    sys.exit(backup())
