"""Run the 30-day trash policy locally; status contains counts, never user data."""
from __future__ import annotations
import argparse
import datetime as dt
import json
import os
from pathlib import Path
import subprocess
import sys
import uuid

APP=Path(__file__).resolve().parents[1]
PRIVATE=Path(os.environ.get('SISTEMA_PRIVATE_DIR',str(APP.parents[1]/'sistema-private')))
FLAGS=subprocess.CREATE_NO_WINDOW if os.name=='nt' else 0

def save_status(data):
    target=PRIVATE/'ops/users-trash-status.json'
    target.parent.mkdir(exist_ok=True)
    temp=target.with_name(target.name+'.'+uuid.uuid4().hex+'.tmp')
    temp.write_text(json.dumps(data,ensure_ascii=False),encoding='utf-8')
    os.replace(temp,target)

def main(preview=False):
    try:
        config=json.loads((PRIVATE/'config.json').read_text(encoding='utf-8'))
        result=subprocess.run([config['php'],str(APP/'tools/cleanup_users.php'),'--preview' if preview else '--run'],stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=120,creationflags=FLAGS)
        data=json.loads(result.stdout) if result.returncode==0 else {}
        if not data.get('ok'):raise RuntimeError('No se completó la limpieza de usuarios.')
        data.update(state='preview' if preview else 'deferred' if data['deferred'] else 'success',updated=dt.datetime.now(dt.timezone.utc).isoformat(timespec='seconds'))
        if not preview:save_status(data)
        return 0
    except Exception:
        if not preview:save_status({'state':'error','retention_days':30,'updated':dt.datetime.now(dt.timezone.utc).isoformat(timespec='seconds'),'error':'No se completó la limpieza. Comprueba MySQL y la configuración del sistema.'})
        return 1

if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('--preview',action='store_true')
    args=parser.parse_args()
    sys.exit(main(args.preview))
