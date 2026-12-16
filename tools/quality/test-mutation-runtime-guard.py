import copy
import importlib.util
import hashlib
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('guard', Path(__file__).with_name('mutation-runtime-guard.py'))
guard = importlib.util.module_from_spec(spec)
spec.loader.exec_module(guard)


class GuardTest(unittest.TestCase):
    def setUp(self):
        self.sources = [f'src/F{i}.php' for i in range(guard.SHARDS)]
        self.plan = {'schema': 1, 'weight_model': 'measured_process_runtime', 'sources': self.sources,
                     'identity': {'revision': 'sha', 'run': '1:1', 'infection': guard.INFECTION,
                                  'files': {'infection.json5': guard.CONFIG_SHA256}},
                     'groups': [{'index': i, 'paths': [p]} for i, p in enumerate(self.sources)]}
        counts = dict.fromkeys(guard.COUNTS, 0)
        counts.update(totalMutantsCount=100, killedCount=92, escapedCount=7, timeOutCount=1)
        self.report = {'counts': counts, 'all_exits_zero': True, 'global_thresholds_pass': True,
                       'shards': [{'index': i, 'exit_code': 0, 'seconds': 300} for i in range(guard.SHARDS)],
                       'seconds': 300, 'worker_seconds': 300 * guard.SHARDS, 'reference_status': 'not_compared',
                       'metrics': {'msi': 93.0, 'coveredCodeMsi': 93.0, 'mutationCodeCoverage': 100.0},
                       'strict_metrics': {'msi': 92.0, 'coveredCodeMsi': 92.0, 'mutationCodeCoverage': 100.0}}

    def check(self, plan=None, report=None, **kwargs):
        args = {'revision': 'sha', 'run': '1:1', 'sources': self.sources, 'config_sha': guard.CONFIG_SHA256}
        args.update(kwargs)
        return guard.validate(plan or self.plan, report or self.report, **args)

    def test_shard_cli_keeps_coverage_and_platform_checks(self):
        root = Path(__file__).resolve().parents[2]
        workflow = (root / '.github/workflows/mutation-orchestration.yml').read_text()
        shard = workflow.split('  shards:\n', 1)[1].split('    name: Consolidate', 1)[0]
        self.assertIn('coverage: pcov', shard)
        self.assertIn('echo "pcov.enabled=0"', shard)
        config = (root / 'infection.json5').read_bytes()
        option = b'    "initialTestsPhpOptions": "-d pcov.enabled=1",\n'
        self.assertEqual(1, config.count(option))
        # Removing the initial PHP option must restore the entire reviewed policy.
        self.assertEqual('7a9108fb5fc5e6ad59a0d29d7c2af6171b5537ff212b8feab08a64d704f2b236',
                         hashlib.sha256(config.replace(option, b'')).hexdigest())
        self.assertIn('composer install --optimize-autoloader', shard)
        self.assertIn('composer check-platform-reqs --no-plugins --no-scripts', shard)
        self.assertIn('composer check-platform-reqs --working-dir=.kcode', shard)
        self.assertIn('test-mutation-opcache.py', shard)
        self.assertIn('["pcov", "pcntl", "Zend OPcache"]', shard)

    def test_repository_policy_is_wired(self):
        root = Path(__file__).resolve().parents[2]
        self.assertEqual(guard.CONFIG_SHA256, hashlib.sha256((root / 'infection.json5').read_bytes()).hexdigest())
        self.assertEqual((10, 600, 3600, 90.0, 90.0),
                         (guard.SHARDS, guard.MAX_SECONDS, guard.MAX_WORKER_SECONDS,
                          guard.MIN_MSI, guard.MIN_TEST_KILL_RATE))
        ci = (root / '.github/workflows/ci.yml').read_text()
        scope = ci.split('  mutation-scope:\n', 1)[1].split('  mutation-fast:\n', 1)[0]
        self.assertIn('needs: classify', scope)
        self.assertIn("if: needs.classify.outputs.kind == 'full' && (github.event_name != 'workflow_dispatch' || inputs.mutation_pilot != true)", scope)
        fast = ci.split('  mutation-fast:\n', 1)[1].split('  mutation-selective:\n', 1)[0]
        self.assertIn('needs: [mutation-preflight, mutation-scope]', fast)
        self.assertIn("if: needs.mutation-scope.outputs.mode == 'full'", fast)
        for setting in ("shard_count: '10'", 'trace: false', 'require_measured_history: true',
                        'enforce_quality: true', 'benchmark_workers: false'):
            self.assertIn(setting, fast)
        self.assertNotIn('continue-on-error', fast)
        orchestration = (root / '.github/workflows/mutation-orchestration.yml').read_text()
        # The devkit consolidates shard trials of two Infection workers only.
        self.assertIn('--mode shard --threads 2 --index', orchestration)
        # Every shard checks, then uses, the compiled-code cache (ADR-023).
        shard = orchestration.split('      - name: Execute exactly one source partition\n', 1)[1].split('      - uses:', 1)[0]
        self.assertLess(shard.index('python3 tools/quality/test-mutation-opcache.py'),
                        shard.index('eval "$(tools/quality/mutation-opcache.sh --export)"'))
        self.assertLess(shard.index('eval "$(tools/quality/mutation-opcache.sh --export)"'),
                        shard.index('mutation-orchestrator run'))
        # Every shard of the gate runs at once, and the plan step accepts its count.
        self.assertIn('max-parallel: %d' % guard.SHARDS, orchestration)
        self.assertIn('case "$SHARD_COUNT" in 4|6|8|%d) ;;' % guard.SHARDS, orchestration)
        self.assertIn('python3 tools/quality/mutation-runtime-guard.py plan/plan.json results/comparison.json results/guard.json',
                      orchestration)
        reference = ci.split('      - name: Infection mutation testing (manual full reference audit only)\n', 1)[1].split('      - name: Record manual full reference', 1)[0]
        self.assertIn("if: ${{ success() && github.event_name == 'workflow_dispatch' && inputs.mutation_pilot == true }}", reference)
        self.assertEqual(1, ci.count('composer mutation '))
        self.assertIn('name: Integration quality verdict', ci)
        verdict = ci.split('  integration-verdict:\n', 1)[1]
        self.assertIn('needs: [classify, documentation, examples, gates, lowest, dependency-review, mutation-preflight, mutation-scope, mutation-fast, mutation-selective]', verdict)
        self.assertIn('test "$CLASSIFY" = success', verdict)
        self.assertIn('test "$EXAMPLES" = success', verdict)
        self.assertIn('test "$DOCS" = success', verdict)
        self.assertIn('test "$KIND" = full', verdict)
        self.assertIn('test "$DOCS" = skipped', verdict)
        self.assertIn('for status in "$GATES" "$LOWEST" "$PREFLIGHT" "$SCOPE" "$FAST" "$SELECTIVE"; do test "$status" = skipped; done', verdict)
        self.assertIn('test "$DEPENDENCY" = success', verdict)
        self.assertIn('full) test "$FAST" = success || exit 1; test "$SELECTIVE" = skipped || exit 1 ;;', verdict)
        self.assertNotIn('mutation-parity', verdict)
        self.assertNotIn('PARITY', verdict)
        parity = ci.split('  mutation-parity:\n', 1)[1].split('  integration-verdict:', 1)[0]
        self.assertIn('needs: [gates, mutation-pilot]', parity)
        self.assertIn("github.event_name == 'workflow_dispatch' && inputs.mutation_pilot == true", parity)
        self.assertIn('--reference reference', ci)
        self.assertIn('manual_reference_retained', parity)
        preflight = (root / '.github/workflows/preflight.yml').read_text()
        self.assertIn('php tools/quality/php86-signature-oracle.php', preflight)
        self.assertIn('php tools/quality/php86-pfa-version-oracle.php', preflight)

    def test_valid_guard(self):
        self.assertEqual('passed', self.check()['status'])

    def test_reject_stale_config_revision_and_run(self):
        for kwargs in ({'revision': 'old'}, {'run': '2:1'}, {'config_sha': 'changed'}):
            with self.subTest(kwargs=kwargs), self.assertRaises(ValueError):
                self.check(**kwargs)

    def test_reject_fallback_and_duplicate_source(self):
        for change in ('fallback', 'duplicate', 'missing', 'version'):
            plan = copy.deepcopy(self.plan)
            if change == 'fallback':
                plan['weight_model'] = 'file_bytes'
            elif change == 'duplicate':
                plan['groups'][0]['paths'].append(self.sources[1])
            elif change == 'missing':
                plan['groups'].pop()
            else:
                plan['identity']['infection'] = 'other'
            with self.subTest(change=change), self.assertRaises(ValueError):
                self.check(plan=plan)

    def test_accept_the_budgets_at_their_limits(self):
        report = copy.deepcopy(self.report)
        limits = (600, 450, 400, 400, 350, 350, 300, 300, 250, 200)
        self.assertEqual((guard.SHARDS, 3600), (len(limits), sum(limits)))
        for shard, seconds in zip(report['shards'], limits):
            shard['seconds'] = seconds
        report.update(seconds=600, worker_seconds=3600)
        result = self.check(report=report)
        self.assertEqual((600, 3600), (result['critical_seconds'], result['worker_seconds']))

    def test_reject_runtime_and_quality_regressions(self):
        for change in ('time', 'cost', 'exit', 'coverage', 'msi', 'fake_msi', 'kills', 'population', 'missing_report'):
            report = copy.deepcopy(self.report)
            if change == 'time':
                report['shards'][0]['seconds'] = 601
                report.update(seconds=601, worker_seconds=601 + 300 * (guard.SHARDS - 1))
            elif change == 'cost':
                # Every shard within its 600 seconds, the total just over 3,600.
                each = 3600 // guard.SHARDS + 1
                for shard in report['shards']:
                    shard['seconds'] = each
                report.update(seconds=each, worker_seconds=each * guard.SHARDS)
            elif change == 'exit':
                report['shards'][0]['exit_code'] = 1
            elif change == 'coverage':
                report['counts'].update(notCoveredCount=1, escapedCount=6)
            elif change == 'msi':
                report['global_thresholds_pass'] = False
            elif change == 'fake_msi':
                report['metrics']['msi'] = 99
            elif change == 'kills':
                report['counts'].update(killedCount=89, errorCount=3)
            elif change == 'population':
                report['counts']['totalMutantsCount'] = 99
            else:
                report['shards'].pop()
            with self.subTest(change=change), self.assertRaises(ValueError):
                self.check(report=report)


if __name__ == '__main__':
    unittest.main()
