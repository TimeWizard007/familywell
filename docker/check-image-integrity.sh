#!/usr/bin/env bash
# Repeatable local image-integrity check for FamilyWell production images.
# Suitable for later S5 CI. Does not publish, prune, or contact production.
set -euo pipefail

IMAGE="${1:-}"
if [[ -z "$IMAGE" ]]; then
  echo "usage: $0 <image>" >&2
  exit 2
fi

fail=0
note() { printf '%s\n' "$*"; }
bad() { printf 'FAIL %s\n' "$*"; fail=1; }
ok() { printf 'OK   %s\n' "$*"; }

note "image=$IMAGE"
docker image inspect "$IMAGE" --format 'Id={{.Id}} Size={{.Size}} Created={{.Created}}' 

WORKDIR="$(mktemp -d)"
cleanup() { rm -rf "$WORKDIR"; }
trap cleanup EXIT

CID="$(docker create "$IMAGE")"
docker export "$CID" > "$WORKDIR/rootfs.tar"
docker rm "$CID" >/dev/null

python3 - "$WORKDIR/rootfs.tar" << 'PY'
import sys, tarfile
tar = tarfile.open(sys.argv[1])
names = tar.getnames()
forbidden_substrings = [
    'database.sqlite',
    'sec001-viewports.sqlite',
    'demo.json',
    '/.env',
    'oauth-private.key',
    'oauth-public.key',
    'storage/logs/laravel.log',
    'node_modules/',
    'tests/Viewports/.auth',
    'playwright-report',
    'test-results/',
]
# Compiled Pest views and test leftovers must not ship.
compiled_test_views = [n for n in names if '/storage/framework/views/test_' in n or n.endswith('/storage/framework/views/test_')]
hits = []
for n in names:
    low = n.lower()
    if n.endswith('.sqlite') or n.endswith('.sqlite-wal') or n.endswith('.sqlite-shm'):
        hits.append(n)
    for s in forbidden_substrings:
        if s in n or s in low:
            hits.append(n)
            break
print(f'rootfs_entries={len(names)}')
print(f'compiled_test_views={len(compiled_test_views)}')
if compiled_test_views:
    print('FORBIDDEN compiled test views:')
    for n in compiled_test_views[:20]:
        print(' ', n)
if hits:
    print('FORBIDDEN rootfs paths:')
    for n in sorted(set(hits))[:50]:
        print(' ', n)
    sys.exit(1)
print('rootfs_forbidden=0')
PY

# Inspect every saved layer, not only the merged filesystem. A later whiteout
# must not hide a secret that was committed in an earlier layer.
docker save "$IMAGE" -o "$WORKDIR/image.tar"
python3 - "$WORKDIR/image.tar" << 'PY'
import io, sys, tarfile
outer = tarfile.open(sys.argv[1])
layer_hits = []
layers = 0
for member in outer.getmembers():
    if not member.isfile():
        continue
    name = member.name
    if not (name.endswith('/layer.tar') or name.endswith('.tar') or name == 'layer.tar'):
        # docker save uses <id>/layer.tar; some builders use blobs.
        if '/layer.tar' not in name and not name.startswith('blobs/'):
            continue
    raw = outer.extractfile(member)
    if raw is None:
        continue
    data = raw.read()
    try:
        inner = tarfile.open(fileobj=io.BytesIO(data))
    except tarfile.ReadError:
        continue
    layers += 1
    for n in inner.getnames():
        low = n.lower()
        base = n.split('/')[-1]
        is_env = base == '.env' or base.startswith('.env.')
        if n.endswith('.sqlite') or is_env or n.endswith('demo.json') or 'oauth-private.key' in n or 'oauth-public.key' in n:
            layer_hits.append(f'{name}:{n}')
        if '/storage/framework/views/test_' in n:
            layer_hits.append(f'{name}:{n}')
print(f'layers_inspected={layers}')
if layer_hits:
    print('FORBIDDEN layer paths:')
    for n in layer_hits[:50]:
        print(' ', n)
    sys.exit(1)
print('layer_forbidden=0')
PY

if [[ "$fail" -ne 0 ]]; then
  exit 1
fi
ok "image integrity"
