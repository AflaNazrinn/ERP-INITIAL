#!/usr/bin/env bash
# Builds the Hostinger upload on macOS or Linux: dist/hostinger/ and dist/growth-engine-hostinger.zip.
# The same package as build.ps1 (Windows).
#
#   bash deploy/hostinger/build.sh      (from the repository root)
#
# The zip unpacks into your domain folder (domains/<your-domain>/ in hPanel's File Manager):
#   public_html/        frontend files + backend/public/api, with .htaccess   (the only part on the web)
#   src/, config.php, db.php, migrations/, bin/, storage/, .env.example,
#   companyconfig.example.php                                                (outside the web root)
# backend/.env and backend/companyconfig.php (every company's database password) are never packed, so an
# update never overwrites the server's list of companies.

set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../.." && pwd)"
dist="$root/dist"
out="$dist/hostinger"
zip="$dist/growth-engine-hostinger.zip"

rm -rf "$out" "$zip"
mkdir -p "$out/public_html"

# Web root: the frontend (index.html is the local-dev redirect; .htaccess serves dashboard.html instead) and the API.
cp -R "$root/frontend/." "$out/public_html/"
rm -f "$out/public_html/index.html"
cp -R "$root/backend/public/." "$out/public_html/"
cp "$here/public_html.htaccess" "$out/public_html/.htaccess"

# Application code, outside the web root.
for item in src migrations bin config.php db.php .env.example companyconfig.example.php; do
    cp -R "$root/backend/$item" "$out/"
done
for dir in storage src migrations bin; do
    mkdir -p "$out/$dir"
    cp "$here/deny-all.htaccess" "$out/$dir/.htaccess"
done

# Production defaults in the example settings.
sed -i.bak \
    -e 's|^# Copy to backend/\.env.*$|# Copy to .env in this folder (next to config.php).|' \
    -e 's|APP_ENV=development|APP_ENV=production|' \
    -e 's|DB_HOST=127\.0\.0\.1|DB_HOST=localhost|' \
    -e 's|Defaults to backend/storage\.|Defaults to storage/ in this folder.|' \
    "$out/.env.example"
rm -f "$out/.env.example.bak"

# Not needed on the server: the local dev-router, and macOS Finder files.
rm -f "$out/bin/dev-router.php"
find "$out" -name '.DS_Store' -delete

for secret in .env companyconfig.php; do
    if [ -e "$out/$secret" ]; then
        echo "$secret ended up in the package; stop and check." >&2
        exit 1
    fi
done

(cd "$out" && zip -qr -X "$zip" .)
echo "Built $out"
echo "Zip   $zip"
echo "Migrations packed: $(ls "$out/migrations"/*.sql | wc -l | tr -d ' ') (newest: $(ls "$out/migrations"/*.sql | sort | tail -1 | xargs basename))"
