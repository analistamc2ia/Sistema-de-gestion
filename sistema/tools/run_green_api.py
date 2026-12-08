"""Launch the PHP receiver without a console window; never log credentials."""
from pathlib import Path
import argparse
import json
import os
import subprocess
import sys

APP = Path(__file__).resolve().parents[1]
PRIVATE = Path(os.environ.get('SISTEMA_PRIVATE_DIR', str(APP.parents[1] / 'sistema-private')))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--private-dir', default=str(PRIVATE))
    args = parser.parse_args()
    private = Path(args.private_dir)
    config = json.loads((private / 'config.json').read_text(encoding='utf-8'))
    php = os.environ.get('SISTEMA_PHP') or config.get('php') or str(APP.parents[1] / 'php/php.exe')
    env = os.environ.copy()
    env['SISTEMA_PRIVATE_DIR'] = str(private)
    result = subprocess.run([php, str(APP / 'tools/green_api_worker.php')], cwd=APP, env=env,
                            stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                            creationflags=subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0)
    return result.returncode


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Exception:
        sys.exit(1)
