"""Install the exported package into an independent, production-only consumer."""
import json
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile


def main():
    composer = shutil.which('composer')
    if not composer:
        raise RuntimeError('Composer is required')
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        archive = root / 'package.tar'
        dist = root / 'dist'
        consumer = root / 'consumer'
        dist.mkdir()
        consumer.mkdir()
        subprocess.run(['git', 'archive', '--format=tar', '-o', str(archive), 'HEAD'], check=True)
        with tarfile.open(archive) as bundle:
            bundle.extractall(dist, filter='data')
        for forbidden in ('tests', 'tools', '.github', 'docs', 'composer.lock'):
            if (dist / forbidden).exists():
                raise RuntimeError(f'development file exported: {forbidden}')
        if not (dist / 'src').is_dir():
            raise RuntimeError('source missing from package')
        manifest = {'name': 'kariricode/readiness-consumer', 'require': {'kariricode/parser': 'dev-main'},
                    'repositories': [{'type': 'path', 'url': dist.as_posix(),
                                      'options': {'symlink': False, 'versions': {'kariricode/parser': 'dev-main'}}}]}
        (consumer / 'composer.json').write_text(json.dumps(manifest))
        subprocess.run([composer, 'install', '--no-dev', '--no-interaction', '--no-progress',
                        '--prefer-dist', '--no-plugins', '--no-scripts'], cwd=consumer, check=True)
        quality = Path(__file__).resolve().parent
        shutil.copyfile(quality / 'release-consumer-smoke.php', consumer / 'smoke.php')
        shutil.copyfile(quality / 'fixtures/controller.php.txt', consumer / 'controller.php.txt')
        subprocess.run(['php', 'smoke.php'], cwd=consumer, check=True)


if __name__ == '__main__':
    main()
