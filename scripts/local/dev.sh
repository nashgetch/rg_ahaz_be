#!/usr/bin/env bash
# Start everything the backend needs for local testing, in one terminal:
#   API            http://localhost:8000
#   Realtime       ws://localhost:8080   (Laravel Reverb)
#   Scheduler      turn timeouts, room cleanup, subscription expiry
#
# First time on a machine:
#   cp .env.example .env   (or use the .env already prepared for this machine)
#   composer install
#   scripts/local/dev.sh --fresh      # rebuilds the local database with test data
#
# Afterwards just:  scripts/local/dev.sh
# Stop everything with Ctrl+C.
set -euo pipefail

cd "$(dirname "$0")/../.."

# Quiet PHP's deprecation notices for every PHP process started from here.
export PHP_INI_SCAN_DIR=":$(pwd)/scripts/local/php"

if [ ! -f .env ]; then
  echo "No .env file. Copy .env.example to .env and fill in the database settings first." >&2
  exit 1
fi

if grep -Eq '^APP_ENV=production' .env; then
  echo "Refusing to run: .env says APP_ENV=production. This script is for local testing only." >&2
  exit 1
fi

if [ "${1:-}" = "--fresh" ]; then
  echo "Rebuilding the local database with test data..."
  php artisan migrate:fresh --force --seed --seeder=LocalTestSeeder
else
  php artisan migrate --force
fi

php artisan config:clear >/dev/null

pids=()
cleanup() {
  echo
  echo "Stopping..."
  for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null || true; done
  wait 2>/dev/null || true
}
trap cleanup EXIT INT TERM

php artisan serve --host=127.0.0.1 --port=8000 & pids+=($!)
php artisan reverb:start & pids+=($!)
php artisan schedule:work & pids+=($!)

echo
echo "API       http://localhost:8000/api"
echo "Realtime  ws://localhost:8080"
echo "Players   0911000001 .. 0911000004, code = last six digits (e.g. 000001)"
echo

wait
