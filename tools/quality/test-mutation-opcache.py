"""The OPcache file cache of mutation runs never serves the code under test (ADR-023).

A mutant process includes the original path of the mutated file, and
Infection's include interceptor, a stream wrapper for file://, answers with
the mutant's code. These tests run PHP under the environment that
tools/quality/mutation-opcache.sh prints, in a scratch tree laid out like the
repository, with an interceptor of the same kind: each process must execute
the code its interceptor serves, even when processes run within the same
second, and nothing under src/ or build/ may reach the cache. Test and tool
code, which no mutant changes, must reach it.
"""
from concurrent.futures import ThreadPoolExecutor
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import time
import unittest

SCRIPT = Path(__file__).with_name('mutation-opcache.sh')
OLD = time.time() - 3600

# The mechanism of infection/include-interceptor: replace the file:// wrapper,
# and open the mutant's file when PHP opens the original.
INTERCEPTOR = r'''<?php
final class Interceptor
{
    public static string $original = '';
    public static string $mutant = '';
    /** @var resource|null */
    public $context;
    /** @var resource|null */
    private $handle;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        stream_wrapper_restore('file');
        try {
            $this->handle = fopen($path === self::$original ? self::$mutant : $path, $mode);
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
        return $this->handle !== false;
    }

    public function stream_read(int $count): string|false { return fread($this->handle, $count); }
    public function stream_eof(): bool { return feof($this->handle); }
    public function stream_close(): void { fclose($this->handle); }
    public function stream_stat(): array|false { return fstat($this->handle); }
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool { return false; }

    public function url_stat(string $path, int $flags): array|false
    {
        stream_wrapper_restore('file');
        try {
            $target = $path === self::$original ? self::$mutant : $path;
            return ($flags & STREAM_URL_STAT_QUIET) !== 0 ? @stat($target) : stat($target);
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }
}
Interceptor::$original = $argv[1];
Interceptor::$mutant = $argv[2];
stream_wrapper_unregister('file');
stream_wrapper_register('file', Interceptor::class);
'''


class MutationOpcacheTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        base = Path(self.dir.name)
        self.root = base / 'repo'
        self.temp = base / 'runner-temp'
        self.temp.mkdir()
        self.write('src/Subject.php', '<?php return "original";\n')
        self.write('tests/Helper.php', '<?php return "helper";\n')
        self.write('build/interceptor.php', INTERCEPTOR)
        self.env = self.environment()

    def tearDown(self):
        self.dir.cleanup()

    def write(self, path, text):
        target = self.root / path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(text)
        # An hour old: OPcache does not cache a file younger than
        # opcache.file_update_protection (2 seconds), so a fresh file would
        # stay out of the cache whatever the blacklist says.
        os.utime(target, (OLD, OLD))
        return target

    def environment(self, root=None):
        env = dict(os.environ, MUTATION_OPCACHE_ROOT=str(root or self.root), RUNNER_TEMP=str(self.temp))
        env.pop('PHP_INI_SCAN_DIR', None)
        out = subprocess.run(['sh', str(SCRIPT)], env=env, check=True, capture_output=True, text=True).stdout
        for line in out.splitlines():
            key, _, value = line.partition('=')
            env[key] = value
        return env

    def php(self, code, *args):
        result = subprocess.run(['php', '-r', code, '--', *args], cwd=self.root, env=self.env,
                                capture_output=True, text=True)
        self.assertEqual(0, result.returncode, result.stderr)
        return result.stdout

    def cached(self):
        cache = Path(self.env['MUTATION_OPCACHE_DIR'])
        return sorted(str(p.relative_to(cache)) for p in cache.rglob('*.bin'))

    def test_the_environment_enables_the_file_cache_with_the_blacklist(self):
        self.assertTrue(self.env['PHP_INI_SCAN_DIR'].startswith(':'), 'the default scan directory stays first')
        self.assertTrue(self.env['PHP_INI_SCAN_DIR'].endswith('/tools/quality/php'))
        self.assertEqual(
            [str(self.root.resolve()) + '/src/*', str(self.root.resolve()) + '/build/*'],
            Path(self.env['MUTATION_OPCACHE_BLACKLIST']).read_text().splitlines(),
        )
        settings = self.php('echo ini_get("opcache.enable_cli"), "|", ini_get("opcache.file_cache_only"), "|",'
                            ' ini_get("opcache.file_cache"), "|", ini_get("opcache.optimization_level");')
        self.assertEqual('1|1|' + self.env['MUTATION_OPCACHE_DIR'] + '|0', settings)
        exported = subprocess.run(['sh', str(SCRIPT), '--export'], env=dict(self.env, PHP_INI_SCAN_DIR=''),
                                  check=True, capture_output=True, text=True).stdout
        self.assertEqual(3, exported.count("export "), exported)

    def test_concurrent_campaigns_have_private_caches_and_blacklists(self):
        other = self.root.parent / 'other-checkout'
        other.mkdir()
        roots = [self.root, other, self.root, other]
        with ThreadPoolExecutor(max_workers=4) as pool:
            environments = list(pool.map(self.environment, roots))
        all_envs = [self.env, *environments]
        self.assertEqual(len(all_envs), len({e['MUTATION_OPCACHE_DIR'] for e in all_envs}))
        self.assertEqual(len(all_envs), len({e['MUTATION_OPCACHE_BLACKLIST'] for e in all_envs}))
        for root, env in zip([self.root, *roots], all_envs):
            with self.subTest(root=root, cache=env['MUTATION_OPCACHE_DIR']):
                self.assertEqual(
                    [str(root.resolve()) + '/src/*', str(root.resolve()) + '/build/*'],
                    Path(env['MUTATION_OPCACHE_BLACKLIST']).read_text().splitlines(),
                )
                self.assertEqual(0o700, Path(env['MUTATION_OPCACHE_DIR']).parent.stat().st_mode & 0o777)
        # A second checkout cannot silently enable caching of this one's src.
        self.assertEqual('helper|original', self.php(
            'echo require $argv[1], "|", require $argv[2];', 'tests/Helper.php', 'src/Subject.php'))
        self.assertTrue(any(p.endswith('/tests/Helper.php.bin') for p in self.cached()), self.cached())
        self.assertEqual([], [p for p in self.cached() if '/src/' in p or '/build/' in p])

    def test_test_code_is_cached_and_the_code_under_test_never(self):
        include = 'echo require $argv[1], "|", require $argv[2];'
        for _ in range(2):
            self.assertEqual('helper|original', self.php(include, 'tests/Helper.php', 'src/Subject.php'))
        cached = self.cached()
        self.assertTrue(any(p.endswith('/tests/Helper.php.bin') for p in cached), cached)
        self.assertEqual([], [p for p in cached if '/src/' in p or '/build/' in p])

    def test_each_mutant_process_runs_the_code_its_interceptor_serves(self):
        subject = str((self.root / 'src/Subject.php').resolve())
        run = ('require $argv[1]; Interceptor::$original = $argv[2]; Interceptor::$mutant = $argv[3];'
               ' echo require $argv[2];')
        # Every variant has the original's age: a cache keyed by path and
        # timestamp would serve the first variant to the others.
        for n in range(1, 4):
            self.write(f'build/mutant.{n}.php', f'<?php return "mutant {n}";\n')
        for n in (1, 2, 3, 2, 1):
            self.assertEqual(f'mutant {n}', self.php(run, 'build/interceptor.php', subject, f'build/mutant.{n}.php'))
        self.assertEqual('original', self.php('echo require $argv[1];', subject))
        self.assertEqual([], [p for p in self.cached() if '/src/' in p or '/build/' in p])


if __name__ == '__main__':
    if shutil.which('php') is None:
        raise SystemExit('php is required')
    unittest.main()
