#!/usr/bin/env python3
"""Refuses a commit that adds a report link, signed URL or access token. Run by .githooks/pre-commit.

The repository is public. Values are never printed, only the file and line.
"""
import re, subprocess, sys

PATTERNS = {
    'prospect report link': r'prospect/report/[A-Za-z0-9]{40,}',
    'review access link': r'review-access/[a-z0-9-]+/\d{9,}/[a-f0-9]{32,}',
    'signed URL': r'[?&](amp;)?signature=[a-f0-9]{40,}',
    'bare access token': r'^\+[A-Za-z0-9]{64}\s*$',
}


def findings(diff):
    file, line = '', 0
    for text in diff.splitlines():
        if text.startswith('+++ '):
            file = text[6:]
        elif text.startswith('@@'):
            line = int(re.search(r'\+(\d+)', text).group(1)) - 1
        elif text.startswith('+'):
            line += 1
            for name, pattern in PATTERNS.items():
                if re.search(pattern, text if name == 'bare access token' else text[1:]):
                    yield f'{file}:{line}: {name}'


if __name__ == '__main__':
    diff = sys.stdin.read() if '--stdin' in sys.argv else subprocess.check_output(['git', 'diff', '--cached', '-U0', '--no-color'], text=True, errors='replace')
    found = list(findings(diff))
    if found:
        print('Commit refused, access links or tokens found:\n' + '\n'.join(found), file=sys.stderr)
        sys.exit(1)
