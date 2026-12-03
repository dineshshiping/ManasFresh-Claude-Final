#!/usr/bin/env bash
# Static scan for committed secrets, default credentials, production dummy OTP and hard-coded root paths.
# Exits non-zero on any finding. Run from the repository root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
fail=0
EXCLUDE=(--exclude-dir=vendor --exclude-dir=.git --exclude-dir=build --exclude-dir=.dart_tool --exclude-dir=.artifacts
         --exclude-dir=node_modules --exclude-dir=.phpunit.cache --exclude-dir=Pods --exclude=*.lock --exclude=*.png --exclude=*.jar
         --exclude=*.min.js --exclude=*.min.css --exclude=*.woff* --exclude=security-scan.sh)
report() { echo "FAIL: $1"; echo "$2" | head -20; fail=1; }

# 1. Private keys / cloud keys / tokens
out=$(grep -rInE "BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY|AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z_-]{35}|ghp_[0-9A-Za-z]{36}|xox[baprs]-[0-9A-Za-z-]{10,}|sk_live_[0-9A-Za-z]{20,}" "${EXCLUDE[@]}" --exclude-dir=tests . || true)
[ -n "$out" ] && report "private keys or API tokens committed" "$out"

# 2. Keystores / signing files / real env files
out=$(find . \( -path ./vendor -o -path ./.git -o -path ./app/build -o -path ./app/.dart_tool -o -path ./tests/.artifacts \) -prune -o -type f \( -name '*.jks' -o -name '*.keystore' -o -name 'key.properties' -o -name '.env' -o -name 'google-services.json' -o -name 'GoogleService-Info.plist' -o -name 'config.php' -path '*private*' \) -print)
[ -n "$out" ] && report "signing keystores, real env files or Firebase config committed" "$out"

# 3. Default admin credentials in seed/schema
out=$(grep -nEi "insert into .?users" database/schema.sql database/seed.sql database/migrations/*.sql || true)
[ -n "$out" ] && report "seed/schema/migration creates a user" "$out"
out=$(grep -rnEi "(password|passwd)\s*[=:]\s*['\"](admin|password|123456|secret|changeme)['\"]" "${EXCLUDE[@]}" --include=*.php --include=*.dart --include=*.sql --include=*.js . | grep -v "^./tests/" || true)
[ -n "$out" ] && report "default credentials" "$out"

# 4. app_secret_key must be empty in seed; dummy OTP must be empty and mode not dummy
grep -qE "\('app_secret_key',\s*''," database/seed.sql || report "app_secret_key is not empty in seed.sql" ""
grep -qE "\('dummy_otp',\s*''," database/seed.sql || report "dummy_otp is not empty in seed.sql" ""
grep -qE "\('otp_mode',\s*'disabled'," database/seed.sql || report "otp_mode default must be disabled" ""
grep -qE "\('app_env',\s*'production'," database/seed.sql || report "app_env default must be production" ""

# 5. Production must refuse dummy OTP in code
grep -q "Dummy OTP mode is not allowed in production" includes/Services/OtpService.php || report "OtpService lost the production dummy-OTP guard" ""

# 6. Hard-coded absolute root paths / API paths in app code
out=$(grep -rnE "(['\"])/(api|admin|user|assets|uploads)/" "${EXCLUDE[@]}" --include=*.php --include=*.js admin api includes user assets/js *.php 2>/dev/null | grep -v "^assets/vendor" | grep -vE "MF_ROOT \. |this\.baseUrl \+|Config::(baseUrl|privateDir|logDir)" || true)
[ -n "$out" ] && report "hard-coded root-relative paths (use url()/Url::api())" "$out"
out=$(grep -rnE "/(home|var/www|projects|root)/[A-Za-z]" "${EXCLUDE[@]}" --include=*.php --include=*.js --include=*.dart admin api includes user assets/js app/lib *.php || true)
[ -n "$out" ] && report "hard-coded filesystem paths" "$out"

# 7. Flutter: no http:// API URL or token logging in lib/
out=$(grep -rnE "print\(.*[Tt]oken|debugPrint\(.*[Tt]oken|https?://[a-z0-9.-]+\.(com|in|net|org)" app/lib | grep -vE "^[^:]+:[0-9]+:\s*///?|example\.(com|test)" || true)
[ -n "$out" ] && report "Flutter code logs tokens or hard-codes a server URL" "$out"

[ "$fail" = 0 ] && echo "Security scan passed."
exit "$fail"
