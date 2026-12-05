"""Checks required at push (ADR-021): the instruction gate, and CI's checks of documentation alone.

Git runs this as the pre-push hook (.githooks/pre-push, enabled once per
clone with `git config core.hooksPath .githooks`) and passes on stdin one
line per ref: <local ref> <local sha> <remote ref> <remote sha>. A push
whose commits change a file MEASURED matches waits while
performance-gate.py measures the pushed tree on the frozen corpora and is
refused when the gate fails. A push whose commits change DOCUMENTATION
alone runs no workflow (ci.yml and performance.yml ignore those paths), so
the checks CI runs on documentation, the conformance suite's documentation
tests and the secret scan, run here and refuse it when they fail. Any
other push costs a git diff.

The pushed tree is the working tree when it is clean and checked out at
the pushed commit, a temporary worktree otherwise. The gate needs Valgrind
and the PHP minor of the baseline (`php8.4`, or PERF_PHP), the
documentation checks kcode; without them the push is refused, not waved
through. nikic/php-parser's counts are cached in build/perf, so a second
push measures this parser alone.

    pre-push.py [REMOTE [URL]] < refs     (the hook)
    pre-push.py --range BASE TIP          (the same decision and checks for a range)
"""
import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
# The package's src at the revision ADR-020 measured; .github/workflows/performance.yml names the same commit.
FROZEN_SRC = 'e66b3530b8e0c7cf0875a20e13c310af93b0a6c9'
# The paths whose change can move the measured speed.
MEASURED = re.compile(r'^(src/|composer\.lock$|tools/quality/(bootstrap\.php|parser-benchmark\.php|parser-instructions\.php'
                      r'|parser-competition\.py|performance-gate\.py|performance-baseline\.json|performance-corpus\.json'
                      r'|conformance-packages\.py|pre-push\.py)$|\.githooks/pre-push$)')
# The paths whose change alone runs no workflow: the paths-ignore of ci.yml and performance.yml, in their glob syntax.
DOCUMENTATION = ('docs/**', 'CHANGELOG.md', 'CONTRIBUTING.md', 'README.md', 'SECURITY.md', 'UPGRADING.md')
# What CI checks in them: the documentation tests of the conformance suite (a filter that
# matches no test fails instead of passing), and the secret scan.
DOCUMENTATION_CHECKS = (
    ('kcode', '--no-docker', 'test', '--testsuite=conformance', '--filter=ArfaConformanceTest::documentation',
     '--fail-on-empty-test-suite'),
    ('kcode', '--no-docker', 'secret:scan'),
)
WORK = ROOT / 'build/perf'


class PushError(Exception):
    pass


def git(*args, cwd=ROOT):
    done = subprocess.run(['git', *args], capture_output=True, text=True, cwd=cwd)
    if done.returncode != 0:
        raise PushError(f'git {" ".join(args)}: {done.stderr.strip()}')
    return done.stdout


def is_zero(sha):
    return set(sha) == {'0'}


def refs(text):
    """The (local sha, remote sha) pairs of a push, without deletions."""
    pairs = []
    for line in text.splitlines():
        fields = line.split()
        if len(fields) == 4 and not is_zero(fields[1]):
            pairs.append((fields[1], fields[3]))
    return pairs


def base(local, remote, run=git):
    """Where the pushed range starts: the remote's old tip, or for a new ref its fork point from main."""
    if not is_zero(remote):
        return remote
    for main in ('refs/remotes/origin/main', 'refs/heads/main'):
        try:
            return run('merge-base', local, main).strip()
        except PushError:
            continue
    return None


def measured(files):
    """The changed files that can move the speed."""
    return [name for name in files if MEASURED.match(name)]


def is_documentation(name):
    """Whether a path matches DOCUMENTATION: a `dir/**` pattern covers the directory, any other names one root file."""
    return any(name.startswith(pattern[:-2]) if pattern.endswith('/**') else name == pattern for pattern in DOCUMENTATION)


def documentation_only(files):
    """Whether a push changes documentation alone, which runs no workflow."""
    return bool(files) and all(is_documentation(name) for name in files)


def changes(local, remote, run=git):
    """The files the push changes; every tracked file when no base is known."""
    start = base(local, remote, run)
    names = run('diff', '--name-only', start, local) if start else run('ls-tree', '-r', '--name-only', local)
    return [name for name in names.splitlines() if name]


def php_binary(baseline):
    """PERF_PHP, else php<minor of the baseline>, else php, if its minor is the baseline's."""
    minor = '.'.join(baseline['php'].split('.')[:2])
    candidates = [os.environ['PERF_PHP']] if os.environ.get('PERF_PHP') else [f'php{minor}', 'php']
    for php in candidates:
        if shutil.which(php):
            version = subprocess.run([php, '-r', 'echo PHP_VERSION;'], capture_output=True, text=True).stdout
            if version.startswith(minor + '.'):
                return php
    raise PushError(f'the baseline was measured with PHP {minor}: install php{minor} or name it in PERF_PHP')


def corpora(tree):
    """The three frozen corpora, fetched once into build/perf."""
    own = WORK / 'own'
    if not (own / 'src').is_dir():
        try:
            git('cat-file', '-e', FROZEN_SRC + '^{commit}')
        except PushError:
            git('fetch', '--no-tags', '--depth=1', 'origin', FROZEN_SRC)
        own.mkdir(parents=True, exist_ok=True)
        archive = subprocess.run(['git', 'archive', FROZEN_SRC, 'src'], capture_output=True, cwd=ROOT, check=True).stdout
        subprocess.run(['tar', '-x', '-C', str(own)], input=archive, check=True)
    symfony = WORK / 'symfony'
    fetch = [sys.executable, str(tree / 'tools/quality/conformance-packages.py'), 'fetch',
             '--manifest', str(tree / 'tools/quality/performance-corpus.json'), '--dest', str(symfony)]
    if subprocess.run(fetch, cwd=tree).returncode != 0:
        raise PushError('could not fetch the Symfony corpus')
    return [f'nikic={tree / "vendor/nikic/php-parser/lib"}', f'symfony={symfony}', f'own={own / "src"}']


def checkout(sha):
    """The tree to check and whether it is temporary."""
    clean = git('status', '--porcelain', '--untracked-files=no').strip() == ''
    if clean and git('rev-parse', 'HEAD').strip() == sha:
        return ROOT, False
    tree = WORK / f'push-{sha[:12]}'
    if tree.exists():
        release(tree, True)
    git('worktree', 'add', '--detach', '--force', str(tree), sha)
    # Hard links: the copy's autoloader must map the copy's src, which a symlinked vendor would not.
    subprocess.run(['cp', '-al', str(ROOT / 'vendor'), str(tree / 'vendor')], check=True)
    return tree, True


def release(tree, temporary):
    """Remove a temporary tree; its link to the clone's toolchain goes first, so nothing deletes through it."""
    if not temporary:
        return
    link = tree / '.kcode'
    if link.is_symlink():
        link.unlink()
    git('worktree', 'remove', '--force', str(tree))


def gate(sha):
    """Measure the pushed tree and check it against its own baseline; True when the gate passes."""
    if shutil.which('valgrind') is None:
        raise PushError('the instruction gate needs Valgrind')
    tree, temporary = checkout(sha)
    try:
        baseline_file = tree / 'tools/quality/performance-baseline.json'
        php = php_binary(json.loads(baseline_file.read_text()))
        out = WORK / f'push-{sha[:12]}.json'
        command = [sys.executable, str(tree / 'tools/quality/performance-gate.py'), 'measure', '--php', php,
                   '--jobs', str(max(1, min(4, os.cpu_count() or 1))), '--nikic-cache', str(WORK / 'nikic-instructions.json'),
                   '--out', str(out), *corpora(tree)]
        if subprocess.run(command, cwd=tree).returncode != 0:
            raise PushError('the measurement failed')
        verdict = subprocess.run([sys.executable, str(tree / 'tools/quality/performance-gate.py'), 'check', str(out),
                                  '--baseline', str(baseline_file)], cwd=tree)
        return verdict.returncode == 0
    finally:
        release(tree, temporary)


def documented(sha):
    """Run CI's documentation checks on the pushed tree; True when they pass."""
    if shutil.which('kcode') is None:
        raise PushError('the documentation checks need kcode (CONTRIBUTING.md)')
    tree, temporary = checkout(sha)
    try:
        env = None
        if temporary:
            # The clone's toolchain, linked, and never provisioned from the pushed tree's manifests.
            (tree / '.kcode').symlink_to(ROOT / '.kcode', target_is_directory=True)
            env = {**os.environ, 'KCODE_NO_PROVISION': '1'}
        return all(subprocess.run(list(command), cwd=tree, env=env).returncode == 0 for command in DOCUMENTATION_CHECKS)
    finally:
        release(tree, temporary)


def refusal(local, remote):
    """Run the checks one pushed ref requires; None when they pass or none applies, else why the push is refused."""
    files = changes(local, remote)
    if documentation_only(files):
        print(f'documentation checks: {local[:12]} changes documentation alone, which runs no workflow; checking it here')
        return None if documented(local) else 'documentation checks: push refused; see the failures above (ADR-021)'
    touched = measured(files)
    if not touched:
        return None
    print(f'performance gate: {local[:12]} changes {len(touched)} measured file(s), e.g. {touched[0]}; measuring')
    return None if gate(local) else 'performance gate: push refused; see the verdict above (ADR-021)'


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('remote', nargs='*')
    parser.add_argument('--range', nargs=2, metavar=('BASE', 'TIP'))
    args = parser.parse_args(argv)
    try:
        pushes = [(git('rev-parse', args.range[1]).strip(), git('rev-parse', args.range[0]).strip())] if args.range \
            else refs(sys.stdin.read())
        for local, remote in dict.fromkeys(pushes):
            message = refusal(local, remote)
            if message:
                print(message, file=sys.stderr)
                return 1
        return 0
    except (PushError, subprocess.CalledProcessError) as error:
        print(f'pre-push: push refused: {error}', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
