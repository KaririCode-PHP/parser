"""Classify PR merge diffs without the Actions path-filter truncation limit."""
import importlib.util
import os
from pathlib import Path
import re
import subprocess

spec = importlib.util.spec_from_file_location('prepush', Path(__file__).with_name('pre-push.py'))
prepush = importlib.util.module_from_spec(spec)
spec.loader.exec_module(prepush)


def classify(event, files):
    return 'docs' if event == 'pull_request' and prepush.documentation_only(files) else 'full'


def main():
    event = os.environ['EVENT']
    files = []
    if event == 'pull_request':
        base = os.environ['BASE']
        if not re.fullmatch(r'[0-9a-f]{40}', base):
            raise ValueError('expected exact PR base commit')
        raw = subprocess.check_output(['git', 'diff', '--no-renames', '--name-only', '-z', base, 'HEAD'])
        files = [os.fsdecode(path) for path in raw.split(b'\0') if path]
    kind = classify(event, files)
    with open(os.environ['GITHUB_OUTPUT'], 'a', encoding='utf-8') as output:
        output.write(f'kind={kind}\n')
    print(f'Integration scope: {kind} ({len(files)} paths)')


if __name__ == '__main__':
    main()
