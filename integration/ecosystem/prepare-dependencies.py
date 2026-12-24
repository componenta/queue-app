#!/usr/bin/env python3
"""Prepare pinned checkouts next to queue-app; never replace existing work."""

import argparse
import json
import pathlib
import re
import subprocess


root = pathlib.Path(__file__).resolve().parent
parser = argparse.ArgumentParser(description=__doc__)
modes = parser.add_mutually_exclusive_group()
modes.add_argument('--releases', action='store_true', help='Resolve dependencies from releases.')
modes.add_argument('--local', action='store_true', help='Use sibling working copies without checking out or updating Git refs.')
args = parser.parse_args()
manifest = json.loads((root / 'composer.json').read_text(encoding='utf-8'))
package = 'componenta/queue-app'
checkout = next(repo for repo in manifest['repositories'] if repo['only'] == [package])
if args.releases:
    manifest['repositories'] = [checkout]
    (root / 'composer.release.json').write_text(json.dumps(manifest, indent=4) + '\n', encoding='utf-8')
    raise SystemExit(0)

project = root.parents[1]
workspace = project.parent
dependencies = json.loads((project / 'tests/dependency-refs.json').read_text(encoding='utf-8'))
extra = json.loads((root / 'dependencies.json').read_text(encoding='utf-8'))
if dependencies.keys() & extra.keys():
    raise SystemExit('Queue App and ecosystem-only dependencies must not overlap.')
dependencies.update(extra)
versions = {name: repo['options']['versions'][name] for repo in manifest['repositories'] for name in repo['only']}
if versions.keys() != dependencies.keys() | {package}:
    raise SystemExit('The Composer path repositories do not match the reviewed dependencies.')

local = [checkout]
required = set()
for repository, dependency in dependencies.items():
    commit = dependency['ref']
    if dependency['version'] != versions[repository]:
        raise SystemExit(repository + ': version differs from the Composer path repository.')
    if not re.fullmatch(r'componenta/[a-z0-9-]+', repository):
        raise SystemExit('Unexpected dependency repository.')
    if not re.fullmatch(r'[0-9a-f]{40}', commit):
        raise SystemExit('Every dependency must identify a reviewed commit.')
    if args.local:
        name = repository.split('/')[1]
        source = workspace / name / 'composer.json'
        sibling = json.loads(source.read_text(encoding='utf-8')) if source.is_file() else {}
        if sibling.get('name') != repository:
            raise SystemExit(repository + ': expected a sibling checkout at ' + str(source.parent))
        required.update(sibling.get('require', {}))
        local.append({
            'type': 'path', 'url': '../../../' + name, 'only': [repository],
            'options': {'symlink': True, 'versions': {repository: versions[repository]}, 'reference': 'config'},
        })
        continue

    checkout = (project / dependency['directory']).resolve()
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

if args.local:
    required.update(manifest['require'])
    required.update(manifest.get('require-dev', {}))
    required.update(json.loads((project / 'composer.json').read_text(encoding='utf-8'))['require'])
    missing = sorted(name for name in required if name.startswith('componenta/') and name not in versions)
    if missing:
        raise SystemExit('Missing sibling repositories: ' + ', '.join(missing))
    manifest['repositories'] = local
    manifest['scripts']['post-autoload-dump'] = '@php verify-local.php'
    manifest['scripts']['test'] = ['@php verify-local.php', manifest['scripts']['test']]
    (root / 'composer.local.json').write_text(json.dumps(manifest, indent=4) + '\n', encoding='utf-8')
