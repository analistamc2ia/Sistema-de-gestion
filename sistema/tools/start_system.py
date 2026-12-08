"""Start the local stack at Windows sign-in without displaying terminal windows."""
import datetime
import json
import os
from pathlib import Path
import socket
import shutil
import subprocess
import time

APP=Path(__file__).resolve().parents[1]
PRIVATE=Path(os.environ.get('SISTEMA_PRIVATE_DIR',str(APP.parents[1]/'sistema-private')))
FLAGS=subprocess.CREATE_NO_WINDOW if os.name=='nt' else 0
DOCKER=shutil.which('docker') or str(Path(os.environ['LOCALAPPDATA'])/'Programs/DockerDesktop/resources/bin/docker.exe')

def listen(port):
    try:
        with socket.create_connection(('127.0.0.1',port),timeout=1):return True
    except OSError:return False

def launch(args,cwd=None):
    info=None
    if os.name=='nt':
        info=subprocess.STARTUPINFO();info.dwFlags|=subprocess.STARTF_USESHOWWINDOW;info.wShowWindow=0
    return subprocess.Popen(args,cwd=cwd,stdin=subprocess.DEVNULL,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,creationflags=FLAGS,startupinfo=info)

def run(args):
    if args[0]=='docker':args=[DOCKER,*args[1:]]
    return subprocess.run(args,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,creationflags=FLAGS,timeout=40).returncode==0

results={}
for name,port,args,cwd in [
    ('mysql',3306,['C:/xampp/mysql/bin/mysqld.exe','--defaults-file=C:/xampp/mysql/bin/my.ini','--standalone'],'C:/xampp/mysql/bin'),
    ('apache',80,['C:/xampp/apache/bin/httpd.exe','-f','C:/xampp/apache/conf/httpd.conf'],'C:/xampp/apache/bin'),
    ('ollama',11434,[str(Path(os.environ['LOCALAPPDATA'])/'Programs/Ollama/ollama.exe'),'serve'],None)]:
    try:
        if not listen(port):launch(args,cwd)
        for _ in range(15):
            if listen(port):break
            time.sleep(1)
        results[name]=listen(port)
    except Exception:results[name]=False
try:
    if not run(['docker','info']):
        executable=Path(os.environ['LOCALAPPDATA'])/'Programs/DockerDesktop/Docker Desktop.exe'
        if not executable.is_file():executable=Path('C:/Program Files/Docker/Docker/Docker Desktop.exe')
        launch([str(executable)])
        for _ in range(90):
            time.sleep(2)
            if run(['docker','info']):break
    results['docker']=run(['docker','compose','-f',str(APP/'despliegue/compose.local.json'),'up','-d','--wait'])
except Exception:results['docker']=False
try:
    if results.get('mysql'):
        config=json.loads((PRIVATE/'config.json').read_text(encoding='utf-8'))
        pythonw=Path(config['python']).with_name('pythonw.exe')
        launch([str(pythonw),str(APP/'tools/cleanup_users.py')],str(APP/'tools'))
except Exception:pass
folder=PRIVATE/'ops';folder.mkdir(exist_ok=True)
(folder/'startup-status.json').write_text(json.dumps({'updated':datetime.datetime.now(datetime.timezone.utc).isoformat(),'services':results}),encoding='utf-8')
