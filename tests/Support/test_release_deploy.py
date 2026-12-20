import importlib.util
import os
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import Mock, call, patch


SCRIPT = Path(__file__).resolve().parents[2] / 'docker/production/polylife-deploy.py'
SPEC = importlib.util.spec_from_file_location('polylife_deploy', SCRIPT)
DEPLOY = importlib.util.module_from_spec(SPEC)
if os.name == 'nt':
    # These tests exercise release ordering only. The VPS entry point locks on Linux.
    with patch.dict(sys.modules, fcntl=Mock()):
        SPEC.loader.exec_module(DEPLOY)
else:
    SPEC.loader.exec_module(DEPLOY)

DIGEST = 'sha256:' + 'a' * 64
SCIENCE_DIGEST = 'sha256:' + 'c' * 64
WEB_IMAGE = DEPLOY.IMAGE + '@' + DIGEST
SERVICES_IMAGE = DEPLOY.IMAGE + '@sha256:' + 'b' * 64
SCIENCE_IMAGE = DEPLOY.SCIENCE_IMAGE + '@' + SCIENCE_DIGEST


class ReleaseDeployTest(unittest.TestCase):
    def setUp(self):
        self.actions = Mock()
        self.actions.route_status.return_value = '405'
        self.addCleanup(patch.stopall)
        patch.dict(os.environ).start()
        patch.multiple(
            DEPLOY, configured=self.actions.configured, run=self.actions.run,
            prepare_infrastructure=self.actions.infrastructure,
            write_state=self.actions.write_state,
            pinned_services_image=Mock(return_value=SERVICES_IMAGE),
            pinned_science_image=Mock(return_value=SCIENCE_IMAGE),
        ).start()
        patch.object(DEPLOY.subprocess, 'check_output', self.actions.route_status).start()
        self.migrate = DEPLOY.COMPOSE + [
            'run', '--rm', '--no-deps', 'app', 'php', 'artisan', 'migrate', '--force', '--no-interaction',
        ]
        self.science_up = DEPLOY.COMPOSE + [
            'up', '-d', '--no-deps', '--wait', '--wait-timeout', '180', 'science-sandbox',
        ]
        self.workers_up = DEPLOY.COMPOSE + [
            'up', '-d', '--no-deps', '--wait', '--wait-timeout', '90', *DEPLOY.RELEASE_SERVICES,
        ]
        self.web_up = DEPLOY.COMPOSE + ['up', '-d', '--no-deps', '--wait', '--wait-timeout', '180', 'app']

    def test_deploy_drains_previous_workers_before_migrating_and_waits_for_new_workers(self):
        DEPLOY.release('deploy-safe', DIGEST)

        actions = self.actions.mock_calls
        self.assertEqual(os.environ['POLYLIFE_SERVICES_IMAGE'], WEB_IMAGE)
        scheduler_stop = actions.index(call.run(DEPLOY.COMPOSE + ['stop', 'scheduler']))
        drain = actions.index(call.run(DEPLOY.COMPOSE + ['stop', *DEPLOY.WORKERS], timeout=1080))
        migrate = actions.index(call.run(self.migrate))
        billing_pin = actions.index(call.write_state('services.env', f'POLYLIFE_SERVICES_IMAGE={WEB_IMAGE}\n'))
        workers = actions.index(call.run(self.workers_up))
        web = actions.index(call.run(self.web_up))
        self.assertEqual([scheduler_stop, drain, migrate, billing_pin, workers, web],
                         sorted([scheduler_stop, drain, migrate, billing_pin, workers, web]))

    def test_unavailable_worker_prevents_web_switch(self):
        def fail_workers(command, **kwargs):
            if command == self.workers_up:
                raise TimeoutError('workers did not become healthy')

        self.actions.run.side_effect = fail_workers
        with self.assertRaises(TimeoutError):
            DEPLOY.release('deploy-safe', DIGEST)

        self.assertNotIn(call.run(self.web_up), self.actions.mock_calls)

    def test_absent_webhook_prevents_replacing_the_recovery_pin(self):
        self.actions.route_status.return_value = '404'
        with self.assertRaisesRegex(ValueError, 'does not expose'):
            DEPLOY.release('deploy-safe', DIGEST)

        self.actions.write_state.assert_not_called()
        self.assertNotIn(call.run(self.web_up), self.actions.mock_calls)

    def test_rollback_replaces_web_only_and_keeps_the_billing_image(self):
        DEPLOY.release('rollback', DIGEST)

        self.assertEqual(os.environ['POLYLIFE_IMAGE'], WEB_IMAGE)
        self.assertEqual(os.environ['POLYLIFE_SERVICES_IMAGE'], SERVICES_IMAGE)
        self.actions.infrastructure.assert_not_called()
        self.assertNotIn(call.run(self.migrate), self.actions.mock_calls)
        self.assertFalse(any(args and 'stop' in args[0] for args, _ in self.actions.run.call_args_list))
        self.actions.write_state.assert_called_once_with('image.env', f'POLYLIFE_IMAGE={WEB_IMAGE}\n')
        self.assertEqual(os.environ['POLYLIFE_SCIENCE_IMAGE'], SCIENCE_IMAGE)

    def test_deploy_with_science_digest_pulls_starts_and_pins_science_sandbox(self):
        DEPLOY.release('deploy-safe', DIGEST, SCIENCE_DIGEST)

        actions = self.actions.mock_calls
        self.assertEqual(os.environ['POLYLIFE_SCIENCE_IMAGE'], SCIENCE_IMAGE)
        pull_science = actions.index(call.run(DEPLOY.DOCKER + ['pull', SCIENCE_IMAGE]))
        migrate = actions.index(call.run(self.migrate))
        science_up = actions.index(call.run(self.science_up))
        science_pin = actions.index(call.write_state('science.env', f'POLYLIFE_SCIENCE_IMAGE={SCIENCE_IMAGE}\n'))
        web_up = actions.index(call.run(self.web_up))
        self.assertEqual([pull_science, migrate, science_up, science_pin, web_up],
                         sorted([pull_science, migrate, science_up, science_pin, web_up]))


class ServicePinTest(unittest.TestCase):
    def test_recovery_pin_only_accepts_digests_from_the_configured_registry_image(self):
        with tempfile.TemporaryDirectory() as directory:
            with patch.object(DEPLOY, 'ROOT', Path(directory)), patch.object(DEPLOY, 'trusted'):
                DEPLOY.write_state('services.env', f'POLYLIFE_SERVICES_IMAGE={SERVICES_IMAGE}\n')
                self.assertEqual(DEPLOY.pinned_services_image(), SERVICES_IMAGE)
                DEPLOY.write_state('services.env', 'POLYLIFE_SERVICES_IMAGE=example.invalid/other:latest\n')
                with self.assertRaisesRegex(ValueError, 'Invalid billing and worker image pin'):
                    DEPLOY.pinned_services_image()

    def test_science_pin_only_accepts_digests_from_configured_science_image(self):
        with tempfile.TemporaryDirectory() as directory:
            with patch.object(DEPLOY, 'ROOT', Path(directory)), patch.object(DEPLOY, 'trusted'):
                self.assertIsNone(DEPLOY.pinned_science_image())
                DEPLOY.write_state('science.env', f'POLYLIFE_SCIENCE_IMAGE={SCIENCE_IMAGE}\n')
                self.assertEqual(DEPLOY.pinned_science_image(), SCIENCE_IMAGE)
                DEPLOY.write_state('science.env', 'POLYLIFE_SCIENCE_IMAGE=example.invalid/other:latest\n')
                with self.assertRaisesRegex(ValueError, 'Invalid science sandbox image pin'):
                    DEPLOY.pinned_science_image()

    def test_prepare_infrastructure_starts_db_redis_and_redis_cache(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / '.env').write_text('APP_ENV=production\n', encoding='utf-8')
            run_mock = Mock()
            with patch.object(DEPLOY, 'ROOT', root), \
                patch.object(DEPLOY, 'run', run_mock), \
                patch.object(DEPLOY.subprocess, 'check_output', return_value='172.18.0.1\n'):
                DEPLOY.prepare_infrastructure()

            run_mock.assert_called_once_with(
                DEPLOY.COMPOSE + ['up', '-d', '--wait', '--wait-timeout', '210', 'db', 'redis', 'redis-cache']
            )
            self.assertIn('TRUSTED_PROXIES=172.18.0.1', (root / '.env').read_text(encoding='utf-8'))
