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
SCIENCE_IMAGE = IMAGE + '/science-sandbox'
DOCKER = ['/usr/bin/docker', '--config', str(AUTH)]
COMPOSE = DOCKER + [
    'compose', '--project-directory', str(ROOT), '--env-file', str(ROOT / '.env'),
    '-f', str(ROOT / 'compose.yml'), '-p', 'polylife',
]
WORKERS = ['queue', 'ai-worker', 'ai-worker-heavy']
RELEASE_SERVICES = [*WORKERS, 'scheduler']
DIGEST = r'sha256:[0-9a-f]{64}'


def run(arguments, *, timeout=900, **kwargs):
    subprocess.run(arguments, check=True, timeout=timeout, **kwargs)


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
    services = subprocess.check_output(COMPOSE + ['config', '--services'], text=True, timeout=20)
    if not {'billing-webhook', *RELEASE_SERVICES}.issubset(services.splitlines()):
        raise ValueError('Install the Compose configuration with the separate billing service first')


def write_state(filename, content):
    temporary = ROOT / ('.' + filename + '.pending')
    temporary.write_text(content, encoding='utf-8')
    os.replace(temporary, ROOT / filename)


def pinned_services_image():
    path = ROOT / 'services.env'
    trusted(path)
    pin = re.fullmatch(r'POLYLIFE_SERVICES_IMAGE=(' + re.escape(IMAGE) + '@' + DIGEST + r')\n?',
                       path.read_text(encoding='utf-8'))
    if pin is None:
        raise ValueError('Invalid billing and worker image pin')
    return pin[1]


def prepare_infrastructure():
    run(COMPOSE + ['up', '-d', '--wait', '--wait-timeout', '210', 'db', 'redis', 'redis-cache'])
    gateway = subprocess.check_output(
        DOCKER + ['network', 'inspect', 'polylife_polylife', '--format',
                  '{{(index .IPAM.Config 0).Gateway}}'], text=True, timeout=20,
    ).strip()
    ipaddress.ip_address(gateway)
    config = (ROOT / '.env').read_text(encoding='utf-8')
    config = re.sub(r'(?m)^TRUSTED_PROXIES=.*\n?', '', config)
    write_state('.env', config.rstrip() + '\nTRUSTED_PROXIES=' + gateway + '\n')


def start_billing():
    run(COMPOSE + ['up', '-d', '--no-deps', '--wait', '--wait-timeout', '180', 'billing-webhook'])
    # The endpoint is POST-only. Probe route registration without processing a payment.
    response = subprocess.check_output(
        COMPOSE + ['exec', '-T', 'billing-webhook', 'curl', '--silent', '--max-time', '8',
                   '--output', '/dev/null', '--write-out', '%{http_code}',
                   'http://127.0.0.1/api/webhooks/midtrans'],
        text=True, timeout=20,
    ).strip()
    if response != '405':
        raise ValueError('The billing image does not expose the expected Midtrans POST route')


def pinned_science_image():
    path = ROOT / 'science.env'
    if not path.exists():
        return None
    trusted(path)
    pin = re.fullmatch(r'POLYLIFE_SCIENCE_IMAGE=(' + re.escape(SCIENCE_IMAGE) + '@' + DIGEST + r')\n?',
                       path.read_text(encoding='utf-8'))
    if pin is None:
        raise ValueError('Invalid science sandbox image pin')
    return pin[1]


def start_science(science_image):
    if science_image is None:
        return
    run(COMPOSE + ['up', '-d', '--no-deps', '--wait', '--wait-timeout', '180', 'science-sandbox'])


def start_workers():
    run(COMPOSE + ['up', '-d', '--no-deps', '--wait', '--wait-timeout', '90', *RELEASE_SERVICES])


def release(command, digest, science_digest=None):
    web_image = IMAGE + '@' + digest
    rollback = command == 'rollback'
    services_image = pinned_services_image() if rollback else web_image
    if science_digest is not None:
        science_image = SCIENCE_IMAGE + '@' + science_digest
    elif rollback:
        science_image = pinned_science_image()
    else:
        science_image = pinned_science_image()
    env_updates = dict(POLYLIFE_IMAGE=web_image, POLYLIFE_SERVICES_IMAGE=services_image)
    if science_image is not None:
        env_updates['POLYLIFE_SCIENCE_IMAGE'] = science_image
    os.environ.update(env_updates)
    configured()
    run(DOCKER + ['pull', web_image])
    if science_digest is not None and not rollback:
        run(DOCKER + ['pull', science_image])

    if not rollback:
        prepare_infrastructure()
        # Stop producers first, then let the old workers finish their in-flight jobs.
        # Older web requests may queue jobs until the new workers are ready.
        run(COMPOSE + ['stop', 'scheduler'])
        run(COMPOSE + ['stop', *WORKERS], timeout=1080)
        run(COMPOSE + ['run', '--rm', '--no-deps', 'app', 'php', 'artisan',
                       'migrate', '--force', '--no-interaction'])

    if science_digest is not None and not rollback:
        start_science(science_image)
        write_state('science.env', 'POLYLIFE_SCIENCE_IMAGE=' + science_image + '\n')

    start_billing()
    if not rollback:
        # Once this image can acknowledge payments, keep it available for recovery.
        write_state('services.env', 'POLYLIFE_SERVICES_IMAGE=' + services_image + '\n')
    start_workers()
    run(COMPOSE + ['up', '-d', '--no-deps', '--wait', '--wait-timeout', '180', 'app'])
    run(COMPOSE + ['exec', '-T', 'app', 'php', 'artisan', 'storage:link', '--force'])
    run(COMPOSE + ['exec', '-T', 'app', 'php', 'artisan', 'optimize'])
    write_state('image.env', 'POLYLIFE_IMAGE=' + web_image + '\n')
    print(f'PolyLife {command} completed: {digest}; billing and workers: {services_image}; science: {science_image}')


def main():
    os.umask(0o077)
    if os.geteuid() != 0:
        raise ValueError('Use sudo to invoke the installed deployment entry point')
    args = sys.argv[1:]
    if args not in (['login'], ['check'], ['status']) and not (
        len(args) in {2, 3} and args[0] in {'deploy', 'deploy-safe', 'rollback'}
        and re.fullmatch(DIGEST, args[1])
        and (len(args) == 2 or re.fullmatch(DIGEST, args[2]))
    ):
        raise ValueError('Usage: polylife-deploy {login|check|status|deploy-safe sha256:DIGEST [sha256:SCIENCE_DIGEST]|rollback sha256:DIGEST}')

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

        if args == ['check']:
            configured()
            print('PolyLife configuration and ownership checks passed')
            return

        release(*args)


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        print(f'Deployment failed: {error}', file=sys.stderr)
        sys.exit(1)
