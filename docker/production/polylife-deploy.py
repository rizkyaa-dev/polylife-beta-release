"""Root-owned deployment entry point for this one Compose project."""

import fcntl
import ipaddress
import os
from pathlib import Path
import re
import stat
import subprocess
import sys


ROOT = Path('/opt/polylife')
AUTH = Path('/etc/polylife/docker')
IMAGE = 'ghcr.io/rizkyaa-dev/polylife-beta-release'
DOCKER = ['/usr/bin/docker', '--config', str(AUTH)]
COMPOSE = DOCKER + [
    'compose', '--project-directory', str(ROOT), '--env-file', str(ROOT / '.env'),
    '-f', str(ROOT / 'compose.yml'), '-p', 'polylife',
]


def run(arguments, **kwargs):
    subprocess.run(arguments, check=True, timeout=900, **kwargs)


def trusted(path):
    info = path.lstat()
    if stat.S_ISLNK(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
        raise ValueError(f'Expected a root-owned path without group/other write access: {path}')


def configured():
    for path in (ROOT.parent, ROOT, ROOT / 'compose.yml', ROOT / '.env'):
        trusted(path)
    if (ROOT / '.env').stat().st_mode & 0o077:
        raise ValueError('Production .env must be readable only by root')
    run(COMPOSE + ['config', '--quiet'])


def main():
    os.umask(0o077)
    if os.geteuid() != 0:
        raise ValueError('Use sudo to invoke the installed deployment entry point')
    args = sys.argv[1:]
    if args not in (['login'], ['check'], ['status']) and not (
        len(args) == 2 and args[0] == 'deploy'
        and re.fullmatch(r'sha256:[0-9a-f]{64}', args[1])
    ):
        raise ValueError('Usage: polylife-deploy {login|check|status|deploy sha256:DIGEST}')

    with open('/run/lock/polylife-deploy.lock', 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if args == ['login']:
            token = sys.stdin.buffer.read(8193).strip()
            if not token or len(token) > 8192 or b'\n' in token or b'\r' in token:
                raise ValueError('Expected one registry token on stdin')
            trusted(AUTH.parent)
            trusted(AUTH)
            run(DOCKER + ['login', 'ghcr.io', '-u', 'rizkyaa-dev', '--password-stdin'], input=token)
            return
        if args == ['status']:
            run(DOCKER + ['ps', '-a', '--filter', 'label=com.docker.compose.project=polylife',
                          '--format', 'table {{.Names}}\t{{.Status}}\t{{.Ports}}'])
            return

        configured()
        if args == ['check']:
            print('PolyLife configuration and ownership checks passed')
            return

        image = IMAGE + '@' + args[1]
        # The caller can select a digest only within this fixed image repository.
        os.environ['POLYLIFE_IMAGE'] = image
        run(DOCKER + ['pull', image])
        run(COMPOSE + ['up', '-d', '--wait', '--wait-timeout', '210', 'db', 'redis'])
        gateway = subprocess.check_output(
            DOCKER + ['network', 'inspect', 'polylife_polylife', '--format',
                      '{{(index .IPAM.Config 0).Gateway}}'], text=True, timeout=20,
        ).strip()
        ipaddress.ip_address(gateway)
        env_path = ROOT / '.env'
        config = env_path.read_text(encoding='utf-8')
        config = re.sub(r'(?m)^TRUSTED_PROXIES=.*\n?', '', config)
        pending_env = ROOT / '.env.pending'
        pending_env.write_text(config.rstrip() + '\nTRUSTED_PROXIES=' + gateway + '\n', encoding='utf-8')
        os.replace(pending_env, env_path)
        run(COMPOSE + ['run', '--rm', '--no-deps', 'app', 'php', 'artisan',
                       'migrate', '--force', '--no-interaction'])
        run(COMPOSE + ['up', '-d', '--wait', '--wait-timeout', '180', 'app'])
        run(COMPOSE + ['exec', '-T', 'app', 'php', 'artisan', 'storage:link', '--force'])
        run(COMPOSE + ['exec', '-T', 'app', 'php', 'artisan', 'optimize'])
        run(COMPOSE + ['up', '-d', '--wait', '--wait-timeout', '90', 'queue', 'ai-worker', 'ai-worker-heavy', 'scheduler'])
        # Remember the successful digest for admin operations and machine restarts.
        temporary = ROOT / '.image.env.pending'
        temporary.write_text('POLYLIFE_IMAGE=' + image + '\n', encoding='utf-8')
        os.replace(temporary, ROOT / 'image.env')
        print('PolyLife deployment completed: ' + args[1])


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        print(f'Deployment failed: {error}', file=sys.stderr)
        sys.exit(1)
