"""Comprueba el paquete de traslado sin importar bases ni iniciar servicios."""
from __future__ import annotations
import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import stat
import sys
import zipfile


def safe_member(name):
    path = PurePosixPath(name)
    return (isinstance(name, str) and bool(name) and not path.is_absolute()
            and not any(part in ('', '.', '..') for part in name.split('/'))
            and '\\' not in name and ':' not in name and '\x00' not in name)


def verify(path):
    with zipfile.ZipFile(path) as archive:
        names = archive.namelist()
        if len(names) != len(set(names)) or not all(safe_member(n) for n in names):
            raise ValueError('El paquete contiene rutas no válidas o duplicadas.')
        if 'manifest.json' not in names:
            raise ValueError('Falta el comprobante del paquete.')
        if archive.getinfo('manifest.json').file_size > 2_000_000:
            raise ValueError('El comprobante excede el tamaño permitido.')
        manifest = json.loads(archive.read('manifest.json'))
        if manifest.get('format') != 'sistema-gestion-migracion-1':
            raise ValueError('Formato de paquete no reconocido.')
        files = manifest.get('files')
        if not isinstance(files, dict) or set(names) != set(files) | {'manifest.json'}:
            raise ValueError('El contenido no coincide con el comprobante.')
        if not {'respaldo.zip', 'LEEME.txt', 'origen-rutas.json'} <= set(files):
            raise ValueError('El paquete está incompleto.')
        if not any(n.startswith('docker/') and n.endswith('.tar') for n in files):
            raise ValueError('Faltan las imágenes de Docker.')
        if not any('/nomic-embed-text/' in n for n in files):
            raise ValueError('Falta el modelo local de búsqueda.')
        for name, expected in files.items():
            info = archive.getinfo(name)
            if stat.S_ISLNK(info.external_attr >> 16):
                raise ValueError('No se permiten enlaces en el paquete.')
            if info.file_size != expected['bytes']:
                raise ValueError('El tamaño de un archivo no coincide.')
            digest = hashlib.sha256()
            with archive.open(name) as stream:
                for block in iter(lambda: stream.read(1024 * 1024), b''):
                    digest.update(block)
            if digest.hexdigest() != expected['sha256']:
                raise ValueError('Un archivo no pasó su verificación SHA-256.')
        checks = manifest.get('backup_checks', {})
        if not checks.get('mysql_restore') or not checks.get('postgres_restore') or checks.get('sqlite_count', 0) < 4:
            raise ValueError('Faltan las pruebas de restauración del respaldo.')
        return {'ok': True, 'files': len(files), 'created': manifest['created'],
                'backup_created': manifest['backup_created'], 'mysql_restore': True,
                'postgres_restore': True, 'sqlite_count': checks['sqlite_count']}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('paquete', type=Path)
    args = parser.parse_args()
    try:
        print(json.dumps(verify(args.paquete), ensure_ascii=False))
    except Exception:
        print(json.dumps({'ok': False, 'error': 'El paquete no pasó su verificación. Conserva el original y vuelve a generarlo.'}, ensure_ascii=False))
        sys.exit(1)
