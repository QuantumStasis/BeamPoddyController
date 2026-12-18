#!/bin/sh
set -eu
cd "$(dirname "$0")/.."

for path in public/*.php; do
  case "$path" in
    public/remote.php|public/setup.php) ;;
    *) echo "Unexpected public PHP entry point: $path" >&2; exit 1 ;;
  esac
done

php -l src/DeviceController.php >/dev/null
php -l public/remote.php >/dev/null
php -l public/setup.php >/dev/null
echo 'PASS: public endpoints and PHP syntax'
