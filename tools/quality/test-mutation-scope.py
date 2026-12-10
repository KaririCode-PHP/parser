import importlib.util
from pathlib import Path
import subprocess
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('scope', Path(__file__).with_name('mutation-scope.py'))
scope = importlib.util.module_from_spec(spec)
spec.loader.exec_module(scope)


class ScopeTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.root = Path(self.dir.name)
        self.run_git('init', '-q', '-b', 'main')
        self.run_git('config', 'user.email', 'ci@example.invalid')
        self.run_git('config', 'user.name', 'CI')
        self.write('src/A.php', '<?php\n')
        self.write('README.md', 'x\n')
        self.base = self.commit('base')
        self.git = scope.make_git(self.root)

    def tearDown(self):
        self.dir.cleanup()

    def run_git(self, *args):
        return subprocess.run(['git', *args], cwd=self.root, check=True, capture_output=True, text=True).stdout.strip()

    def write(self, path, text):
        target = self.root / path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(text)

    def commit(self, message):
        self.run_git('add', '-A')
        self.run_git('commit', '-q', '-m', message)
        return self.run_git('rev-parse', 'HEAD')

    def resolve(self, event='push', ref='refs/heads/main', **kwargs):
        return scope.resolve(self.git, event, ref, **kwargs)

    def test_a_push_mutates_the_changed_lines_of_its_sources(self):
        self.write('src/A.php', '<?php\nfunction f() {}\n')
        self.write('src/B.php', '<?php\n')
        self.write('docs/x.md', 'y\n')
        self.commit('change')
        got = self.resolve(base=self.base)
        self.assertEqual(('changed', self.base, ['src/A.php', 'src/B.php']), (got['mode'], got['base'], got['files']))

    def test_a_change_without_sources_runs_nothing(self):
        self.write('README.md', 'changed\n')
        self.write('tests/ATest.php', '<?php\n')
        self.commit('docs and tests')
        self.assertEqual('none', self.resolve(base=self.base)['mode'])

    def test_deleted_sources_leave_nothing_to_mutate(self):
        self.run_git('rm', '-q', 'src/A.php')
        self.commit('delete')
        self.assertEqual('none', self.resolve(base=self.base)['mode'])

    def test_the_mutation_machinery_gets_the_full_gate(self):
        for path in ('infection.json5', 'phpunit.xml.dist', 'devkit.php', 'devkit.lock',
                     '.github/workflows/mutation-orchestration.yml',
                     'tools/quality/mutation-opcache.sh', 'tools/quality/php/mutation-opcache.ini'):
            with self.subTest(path=path):
                self.write(path, path)
                self.write('src/A.php', '<?php // ' + path + '\n')
                self.commit(path)
                got = self.resolve(base=self.run_git('rev-parse', 'HEAD~1'))
                self.assertEqual('full', got['mode'])
                self.assertIn(path, got['reason'])

    def test_the_selective_lane_itself_is_no_machinery(self):
        for path in ('.github/workflows/ci.yml', '.github/workflows/mutation-selective.yml',
                     'tools/quality/mutation-scope.py', 'tools/quality/mutation-selective-guard.py'):
            self.write(path, path)
        self.commit('lane')
        self.assertEqual('none', self.resolve(base=self.base)['mode'])

    def test_many_sources_get_the_full_gate(self):
        limit = scope.MAX_FILES
        try:
            scope.MAX_FILES = 2
            for i in range(3):
                self.write(f'src/N{i}.php', '<?php\n')
            self.commit('many')
            self.assertEqual('full', self.resolve(base=self.base)['mode'])
            self.assertEqual('changed', self.resolve(base=self.base, scope='changed')['mode'], 'an explicit scope is kept')
        finally:
            scope.MAX_FILES = limit

    def test_a_pull_request_diffs_against_the_branch_it_merges_into(self):
        self.run_git('checkout', '-q', '-b', 'topic')
        self.write('src/T.php', '<?php\n')
        self.commit('topic')
        self.run_git('checkout', '-q', 'main')
        self.write('src/M.php', '<?php\n')
        main_tip = self.commit('main moved')
        self.run_git('merge', '-q', '--no-ff', '-m', 'test merge', 'topic')
        got = self.resolve(event='pull_request', ref='refs/pull/1/merge', base=self.base)
        self.assertEqual(('changed', main_tip, ['src/T.php']), (got['mode'], got['base'], got['files']))

    def test_tags_schedules_and_manual_runs_get_the_full_gate(self):
        for event, ref in (('push', 'refs/tags/v4.13.0'), ('schedule', 'refs/heads/main'), ('workflow_dispatch', 'refs/heads/main')):
            with self.subTest(event=event):
                self.assertEqual('full', self.resolve(event=event, ref=ref)['mode'])
        self.assertEqual('full', self.resolve(scope='full', base=self.base)['mode'])

    def test_a_push_without_a_known_base_gets_the_full_gate(self):
        self.write('src/A.php', '<?php\n// x\n')
        self.commit('change')
        for base in ('0' * 40, 'f' * 40):
            with self.subTest(base=base):
                self.assertEqual('full', self.resolve(base=base)['mode'])
        with self.assertRaises(ValueError):
            self.resolve(event='workflow_dispatch', scope='changed', base='f' * 40)

    def test_an_explicit_scope_wins_over_the_machinery_rule(self):
        self.write('infection.json5', '{}')
        self.write('src/A.php', '<?php\n// y\n')
        self.commit('both')
        got = self.resolve(event='workflow_dispatch', scope='changed-files', base=self.base)
        self.assertEqual(('changed-files', ['src/A.php']), (got['mode'], got['files']))

    def test_listed_paths_must_be_tracked_php_sources(self):
        self.write('src/B.php', '<?php\n')
        self.commit('b')
        got = self.resolve(event='workflow_dispatch', scope='paths', paths='src/B.php, src/A.php src/B.php')
        self.assertEqual(('paths', ['src/A.php', 'src/B.php']), (got['mode'], got['files']))
        for paths in ('', 'README.md', 'src/Missing.php', 'tests/ATest.php', '../src/A.php'):
            with self.subTest(paths=paths), self.assertRaises(ValueError):
                self.resolve(event='workflow_dispatch', scope='paths', paths=paths)

    def test_ci_wiring(self):
        root = Path(__file__).resolve().parents[2]
        ci = (root / '.github/workflows/ci.yml').read_text()
        self.assertIn('python3 tools/quality/test-mutation-scope.py', ci)
        self.assertIn('python3 tools/quality/mutation-scope.py', ci)
        fast = ci.split('  mutation-fast:\n', 1)[1].split('\n  mutation-', 1)[0]
        self.assertIn("needs.mutation-scope.outputs.mode == 'full'", fast)
        selective = ci.split('  mutation-selective:\n', 1)[1].split('\n  mutation-', 1)[0]
        self.assertIn('uses: ./.github/workflows/mutation-selective.yml', selective)
        workflow = (root / '.github/workflows/mutation-selective.yml').read_text()
        self.assertIn('python3 tools/quality/mutation-selective-guard.py', workflow)
        self.assertIn('--ignore-msi-with-no-mutations', workflow)
        self.assertIn('--git-diff-filter=AMR', workflow)
        # The selective lane runs with the full gate's compiled-code cache (ADR-023).
        self.assertLess(workflow.index('python3 tools/quality/test-mutation-opcache.py'),
                        workflow.index('eval "$(tools/quality/mutation-opcache.sh --export)"'))
        self.assertLess(workflow.index('eval "$(tools/quality/mutation-opcache.sh --export)"'),
                        workflow.index('kcode --no-docker run infection'))
        self.assertEqual([], sorted(p for p in scope.MACHINERY if not (root / p).is_file()), 'every machinery path exists')


if __name__ == '__main__':
    unittest.main()
