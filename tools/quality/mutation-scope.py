#!/usr/bin/env python3
"""Choose the mutation scope of a CI run (ADR-017).

Routine runs (pull requests and branch pushes) mutate only the changed
lines of the changed source files. The ten-shard full gate runs on release
tags, on the weekly schedule, on manual request, and whenever a routine run
touches the mutation machinery or more than MAX_FILES source files. Manual
runs may also ask for whole changed files or for an explicit list of files.

Writes the scope as JSON and, under GitHub Actions, as step outputs:
mode (full, changed, changed-files, paths or none), base, files, reason.
"""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess
import sys

SCOPES = ('auto', 'full', 'changed', 'changed-files', 'paths')
SELECTIVE = ('changed', 'changed-files', 'paths')
# Files that decide which mutants exist, how they run, or how the full gate
# judges them: a routine run that changes one of them gets the full gate.
# The selective lane's own files are checked by their unit tests instead.
MACHINERY = frozenset({
    'infection.json5', 'phpunit.xml.dist', 'devkit.php', 'devkit.lock', 'composer.lock',
    '.github/workflows/mutation-orchestration.yml', 'tools/quality/mutation-runtime-guard.py',
    'tools/quality/mutation-opcache.sh', 'tools/quality/php/mutation-opcache.ini',
})
# Past this many changed source files, one selective runner would cost about
# as much as the full gate, so a routine run takes the full gate.
MAX_FILES = 40
DEFAULT_BASE = 'origin/main'


def require(condition, message):
    if not condition:
        raise ValueError(message)


def make_git(cwd=None):
    def git(*args, check=True):
        result = subprocess.run(['git', *args], cwd=cwd, capture_output=True, text=True)
        if check and result.returncode != 0:
            raise ValueError('git ' + ' '.join(args) + ' failed: ' + result.stderr.strip())
        return result.stdout.strip() if result.returncode == 0 else None
    return git


def commit(git, rev):
    """The full SHA of rev when it names a commit here, else None."""
    if not rev or re.fullmatch(r'0+', rev):
        return None
    return git('rev-parse', '--verify', '--quiet', rev + '^{commit}', check=False) or None


def diff_base(git, event, base):
    """The commit a selective run diffs against, or None when there is none.

    A pull request is checked out as a test merge: its first parent is the
    base branch the change lands on. A push diffs against the commit it
    replaced. Anything else diffs against the merge base with `base`.
    """
    if event == 'pull_request':
        parents = (git('rev-list', '--parents', '-n', '1', 'HEAD') or '').split()
        if len(parents) == 3:
            return parents[1]
    target = commit(git, base or DEFAULT_BASE)
    if target is None:
        return None
    return git('merge-base', target, 'HEAD', check=False) or None


def changed_paths(git, base):
    """Added, modified and renamed paths since base: what Infection mutates."""
    out = git('diff', '--name-only', '--diff-filter=AMR', base, 'HEAD')
    return sorted(p for p in out.splitlines() if p)


def listed_sources(git, paths):
    files = sorted({p for p in re.split(r'[\s,]+', paths or '') if p})
    require(files, 'no path given for the paths scope')
    for path in files:
        require(path.startswith('src/') and path.endswith('.php'), path + ': only PHP files under src/ are mutated')
        require(git('ls-files', '--error-unmatch', '--', path, check=False) is not None, path + ': not a tracked file')
    return files


def result(mode, reason, base=None, files=()):
    return {'mode': mode, 'reason': reason, 'base': base, 'files': list(files)}


def resolve(git, event, ref, scope='auto', base=None, paths=None):
    require(scope in SCOPES, 'unknown scope ' + str(scope))
    if scope == 'auto':
        if event == 'schedule':
            return result('full', 'weekly full run')
        if event == 'push' and ref.startswith('refs/tags/'):
            return result('full', 'release tag ' + ref[len('refs/tags/'):])
        if event not in ('pull_request', 'push'):
            return result('full', 'event ' + event)
    if scope == 'full':
        return result('full', 'requested')
    if scope == 'paths':
        files = listed_sources(git, paths)
        return result('paths', f'{len(files)} requested file(s)', files=files)

    target = diff_base(git, event, base)
    if target is None:
        require(scope == 'auto', 'no commit to diff against: ' + str(base))
        return result('full', 'no commit to diff against')
    changed = changed_paths(git, target)
    if scope == 'auto':
        machinery = sorted(MACHINERY.intersection(changed))
        if machinery:
            return result('full', 'mutation machinery changed: ' + ', '.join(machinery), base=target)
    sources = [p for p in changed if p.startswith('src/') and p.endswith('.php')]
    if not sources:
        return result('none', 'no PHP source changed', base=target)
    if scope == 'auto' and len(sources) > MAX_FILES:
        return result('full', f'{len(sources)} source files changed (more than {MAX_FILES})', base=target)
    mode = 'changed-files' if scope == 'changed-files' else 'changed'
    unit = 'whole file(s)' if mode == 'changed-files' else 'file(s), changed lines'
    return result(mode, f'{len(sources)} {unit}', base=target, files=sources)


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--event', required=True)
    cli.add_argument('--ref', default='')
    cli.add_argument('--scope', default='auto')
    cli.add_argument('--base', default='')
    cli.add_argument('--paths', default='')
    cli.add_argument('--output', type=Path, required=True)
    args = cli.parse_args()
    try:
        scope = resolve(make_git(), args.event, args.ref, args.scope or 'auto', args.base, args.paths)
    except ValueError as error:
        print('::error::' + str(error), file=sys.stderr)
        return 1
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(scope, indent=2) + '\n')
    if os.environ.get('GITHUB_OUTPUT'):
        with open(os.environ['GITHUB_OUTPUT'], 'a') as out:
            out.write(f"mode={scope['mode']}\nbase={scope['base'] or ''}\n")
            out.write(f"files={' '.join(scope['files'])}\nreason={scope['reason']}\n")
    print(json.dumps(scope, indent=2))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
