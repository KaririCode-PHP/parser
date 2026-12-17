"""The pre-push hook's decisions: which refs, which range, which files, which checks, which PHP."""
import contextlib
import importlib.util
import io
import os
from pathlib import Path
import re
import subprocess
import tempfile
import unittest
from unittest import mock

spec = importlib.util.spec_from_file_location('prepush', Path(__file__).with_name('pre-push.py'))
prepush = importlib.util.module_from_spec(spec)
spec.loader.exec_module(prepush)

A, B, Z = 'a' * 40, 'b' * 40, '0' * 40


class PrePushTest(unittest.TestCase):
    def test_reads_the_pushed_refs_and_skips_deletions(self):
        text = f'refs/heads/x {A} refs/heads/x {B}\nrefs/heads/gone {Z} refs/heads/gone {B}\nrefs/heads/new {B} refs/heads/new {Z}\n'
        self.assertEqual([(A, B), (B, Z)], prepush.refs(text))
        self.assertEqual([], prepush.refs(f'refs/heads/y {"0" * 64} refs/heads/y {B}'))

    def test_a_known_remote_tip_starts_the_range(self):
        self.assertEqual(B, prepush.base(A, B, run=None))

    def test_a_new_ref_starts_where_it_left_main(self):
        calls = []

        def run(*args):
            calls.append(args)
            if args[2] == 'refs/remotes/origin/main':
                raise prepush.PushError('no remote main')
            return 'c' * 40 + '\n'
        self.assertEqual('c' * 40, prepush.base(A, Z, run))
        self.assertEqual([('merge-base', A, 'refs/remotes/origin/main'), ('merge-base', A, 'refs/heads/main')], calls)

    def test_without_a_fork_point_every_tracked_file_counts(self):
        def run(*args):
            if args[0] == 'merge-base':
                raise prepush.PushError('unrelated')
            self.assertEqual(('ls-tree', '-r', '--name-only', A), args)
            return 'README.md\nsrc/A.php\n'
        self.assertEqual(['README.md', 'src/A.php'], prepush.changes(A, Z, run))

    def test_only_what_can_move_the_speed_is_measured(self):
        files = ['src/Core/Parser/PhpParser.php', 'composer.lock', 'composer.json', 'README.md', 'docs/ADR/x.md',
                 'tests/Unit/SpanTest.php', 'tools/quality/performance-gate.py', 'tools/quality/pre-push.py',
                 'tools/quality/test-pre-push.py', 'tools/quality/other.py', '.githooks/pre-push', '.github/workflows/ci.yml']
        self.assertEqual(['src/Core/Parser/PhpParser.php', 'composer.lock', 'tools/quality/performance-gate.py',
                          'tools/quality/pre-push.py', '.githooks/pre-push'], prepush.measured(files))

    def test_documentation_alone_is_what_no_workflow_runs_for(self):
        self.assertTrue(prepush.documentation_only(['docs/ADR/ADR-021-performance-locks.md', 'README.md',
                                                    'docs/ebook/examples/bench.php', 'UPGRADING.md']))
        for files in ([], ['README.md', 'src/A.php'], ['tools/experiments/README.md'], ['docsx/a.md'], ['LICENSE'],
                      ['.github/workflows/ci.yml'], ['tests/Fixture/README.md']):
            with self.subTest(files=files):
                self.assertFalse(prepush.documentation_only(files))

    def test_the_workflows_ignore_exactly_that_documentation(self):
        workflows = Path(__file__).resolve().parents[2] / '.github/workflows'
        for name, events in (('ci.yml', 1), ('performance.yml', 1)):
            lists = re.findall(r'^ +paths-ignore: \[(.*)\]$', (workflows / name).read_text(), re.M)
            self.assertEqual(events, len(lists), name)
            for found in lists:
                self.assertEqual(list(prepush.DOCUMENTATION), [item.strip().strip("'") for item in found.split(',')], name)

    def test_the_documentation_filter_names_existing_tests(self):
        source = Path(__file__).resolve().parents[2] / 'tests/Conformance/ArfaConformanceTest.php'
        tests = re.findall(r'public function (documentation\w*)\(', source.read_text())
        self.assertGreaterEqual(len(tests), 2)
        self.assertIn('--filter=ArfaConformanceTest::documentation', prepush.DOCUMENTATION_CHECKS[0])
        self.assertIn('--fail-on-empty-test-suite', prepush.DOCUMENTATION_CHECKS[0])

    def test_each_push_runs_the_checks_its_files_require(self):
        calls = []

        def check(name):
            def run(sha):
                calls.append((name, sha))
                return sha != 'bad'
            return run
        cases = [(['docs/a.md', 'README.md'], [('documented', A)]), (['docs/a.md', 'src/A.php'], [('gate', A)]),
                 (['tests/ATest.php'], []), ([], [])]
        with mock.patch.object(prepush, 'documented', check('documented')), \
                mock.patch.object(prepush, 'gate', check('gate')), contextlib.redirect_stdout(io.StringIO()):
            for files, expected in cases:
                calls.clear()
                with mock.patch.object(prepush, 'changes', return_value=files):
                    self.assertIsNone(prepush.refusal(A, B))
                self.assertEqual(expected, calls, files)
            with mock.patch.object(prepush, 'changes', return_value=['CHANGELOG.md']):
                self.assertIn('push refused', prepush.refusal('bad', B))

    def test_documentation_checks_refuse_the_push_without_kcode(self):
        with mock.patch.object(prepush.shutil, 'which', return_value=None), self.assertRaisesRegex(prepush.PushError, 'kcode'):
            prepush.documented(A)

    def test_a_temporary_tree_unlinks_the_toolchain_before_it_goes(self):
        with tempfile.TemporaryDirectory() as scratch:
            toolchain, tree = Path(scratch, 'toolchain'), Path(scratch, 'tree')
            toolchain.mkdir()
            (toolchain / 'kept').write_text('x')
            tree.mkdir()
            (tree / '.kcode').symlink_to(toolchain, target_is_directory=True)
            removed = []

            def git(*args):
                self.assertFalse((tree / '.kcode').is_symlink(), 'the link goes before the tree')
                removed.append(args)
            with mock.patch.object(prepush, 'git', git):
                prepush.release(tree, True)
                prepush.release(tree, False)
            self.assertEqual([('worktree', 'remove', '--force', str(tree))], removed)
            self.assertTrue((toolchain / 'kept').is_file())

    def test_hook_isolates_git_environment_in_a_linked_worktree(self):
        hook = Path(__file__).resolve().parents[2] / '.githooks/pre-push'
        with tempfile.TemporaryDirectory() as scratch:
            root = Path(scratch)
            main, linked, remote = root / 'main', root / 'linked', root / 'remote'

            def run(*args, cwd=root):
                return subprocess.run(['git', *args], cwd=cwd, check=True, capture_output=True, text=True).stdout.strip()

            run('init', '-q', '--initial-branch=main', str(main))
            run('init', '-q', '--bare', str(remote))
            run('config', 'user.name', 'Hook Test', cwd=main)
            run('config', 'user.email', 'hook-test@example.invalid', cwd=main)
            run('commit', '--allow-empty', '-qm', 'initial', cwd=main)
            expected = run('rev-parse', 'HEAD', cwd=main)
            run('remote', 'add', 'origin', str(remote), cwd=main)
            run('worktree', 'add', '-qb', 'feature', str(linked), cwd=main)
            run('commit', '--allow-empty', '-qm', 'feature', cwd=linked)
            self.assertNotEqual(expected, run('rev-parse', 'HEAD', cwd=linked))

            installed = main / '.git/hooks/pre-push'
            installed.write_text(hook.read_text())
            installed.chmod(0o755)
            probe = linked / 'tools/quality/pre-push.py'
            probe.parent.mkdir(parents=True)
            probe.write_text(
                'import subprocess, sys\n'
                f'head = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd={str(main)!r}, text=True).strip()\n'
                f'sys.exit(head != {expected!r})\n'
            )
            run('push', 'origin', 'feature', cwd=linked)
            self.assertEqual(run('rev-parse', 'HEAD', cwd=linked),
                             run('--git-dir', str(remote), 'rev-parse', 'refs/heads/feature'))

    def test_the_workflow_names_the_same_frozen_corpus(self):
        workflow = Path(__file__).resolve().parents[2] / '.github/workflows/performance.yml'
        self.assertEqual([prepush.FROZEN_SRC], re.findall(r'FROZEN_SRC: ([0-9a-f]{40})', workflow.read_text()))

    def test_another_php_minor_refuses_the_push(self):
        saved = os.environ.get('PERF_PHP')
        os.environ['PERF_PHP'] = 'no-such-php-binary'
        try:
            with self.assertRaises(prepush.PushError):
                prepush.php_binary({'php': '8.4.28'})
        finally:
            if saved is None:
                del os.environ['PERF_PHP']
            else:
                os.environ['PERF_PHP'] = saved


if __name__ == '__main__':
    unittest.main()
