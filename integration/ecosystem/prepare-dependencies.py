#!/usr/bin/env python3
"""Prepare pinned checkouts next to queue-app; never replace existing work."""

import argparse
import json
import pathlib
import re
import subprocess


root = pathlib.Path(__file__).resolve().parent
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--releases', action='store_true', help='Use released dependencies and the current Queue App checkout.')
if parser.parse_args().releases:
    manifest = json.loads((root / 'composer.json').read_text(encoding='utf-8'))
    package = 'componenta/queue-app'
    checkout = next(repository for repository in manifest['repositories'] if repository['only'] == [package])
    checkout['options']['versions'][package] = '1.0.0'
    manifest['repositories'] = [checkout]
    manifest['require'] = {
        name: constraint.removesuffix('@dev') for name, constraint in manifest['require'].items()
    }
    (root / 'composer.release.json').write_text(json.dumps(manifest, indent=4) + '\n', encoding='utf-8')
    raise SystemExit(0)

workspace = root.parents[2]
dependencies = json.loads((root / 'dependencies.json').read_text())

for dependency in dependencies:
    repository = dependency['repository']
    commit = dependency['commit']
    if not re.fullmatch(r'componenta/[a-z0-9-]+', repository):
        raise SystemExit('Unexpected dependency repository.')
    if not re.fullmatch(r'[0-9a-f]{40}', commit):
        raise SystemExit('Every dependency must identify a reviewed commit.')
    checkout = (workspace / dependency['path']).resolve()
    if not checkout.is_relative_to(workspace):
        raise SystemExit('Dependency checkout must remain within the workspace.')
    if not checkout.exists():
        checkout.parent.mkdir(parents=True, exist_ok=True)
        subprocess.run(['git', 'clone', '--quiet', '--no-checkout', 'https://github.com/' + repository + '.git', str(checkout)], check=True)
        subprocess.run(['git', '-C', str(checkout), 'checkout', '--quiet', '--detach', commit], check=True)
    head = subprocess.check_output(['git', '-C', str(checkout), 'rev-parse', 'HEAD'], text=True).strip()
    changes = subprocess.check_output(['git', '-C', str(checkout), 'status', '--porcelain'], text=True).strip()
    if head != commit or changes:
        raise SystemExit(repository + ': existing checkout differs from the pinned clean dependency; use a separate workspace.')
    print(repository + ' ' + commit[:12])
