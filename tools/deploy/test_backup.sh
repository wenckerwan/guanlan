#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/bin"
printf '#!/usr/bin/env bash\necho fixture-dump\n' > "$tmp/bin/docker"
chmod +x "$tmp/bin/docker"
export PATH="$tmp/bin:$PATH"
touch "$tmp/env"

archive="$(bash tools/deploy/backup.sh "$tmp/env" "$tmp/first")"
test -f "$archive"
sha256sum -c "$archive.sha256"

mkdir "$tmp/rotation"
for day in {1..7}; do
  old="$tmp/rotation/guanlan-2000010$day-000000.tar.gz"
  touch "$old" "$old.sha256"
done
archive="$(bash tools/deploy/backup.sh "$tmp/env" "$tmp/rotation")"
test -f "$archive"
test ! -e "$tmp/rotation/guanlan-20000101-000000.tar.gz"
test ! -e "$tmp/rotation/guanlan-20000101-000000.tar.gz.sha256"
archives=("$tmp"/rotation/*.tar.gz)
test "${#archives[@]}" -eq 7
