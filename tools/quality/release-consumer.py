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
        script = r"""<?php
require __DIR__ . '/vendor/autoload.php';
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Visitor\PrettyPrinter;
if (class_exists(PhpParser::class) === false || class_exists('PhpParser\\ParserFactory')) exit(1);
$parser = new PhpParser();
$config = new ParseConfig(targetVersion: PhpVersion::Php84, limits: new ResourceLimits(maxSourceBytes: 4096));
$result = $parser->parse('<?php function answer(): int { return 42; }', $config);
if ($result->hasErrors() || $result->ast === null) exit(2);
$printed = (new PrettyPrinter())->printFile($result->ast);
$again = $parser->parse($printed, $config);
if ($again->hasErrors() || $again->ast === null) exit(3);
$invalid = $parser->parse('<?php function (', $config);
if (!$invalid->hasErrors()) exit(4);
echo 'Consumer smoke passed on PHP ', PHP_VERSION, PHP_EOL;
"""
        (consumer / 'smoke.php').write_text(script)
        subprocess.run(['php', 'smoke.php'], cwd=consumer, check=True)


if __name__ == '__main__':
    main()
