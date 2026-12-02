#!/usr/bin/env bash
# Local multisite test network for Label Vier Media Usage (subdirectory install on
# http://localhost:8099). Seeds media on the main site and a subsite, runs the index on
# every site and checks the results. Afterwards the Playwright tests in tests/e2e run
# against this network.
#
#   tests/multisite/setup.sh          start, install and seed (once), index and check
#   tests/multisite/setup.sh --reset  remove the network first
#
# Logins: admin / admin (super admin), siteadmin / siteadmin (administrator of /sub/).
set -euo pipefail
cd "$(dirname "$0")"

if [[ "${1:-}" == "--reset" ]]; then
	docker compose down -v
fi

docker compose up -d
wp() { docker compose exec -T cli wp "$@"; }

for _ in $(seq 1 30); do
	wp db check >/dev/null 2>&1 && break
	sleep 2
done

URL=localhost:8099
SUB=$URL/sub/

if ! wp core is-installed --network >/dev/null 2>&1; then
	wp core install --url="$URL" --title="LVMU network" --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email
	wp core multisite-convert --title="LVMU network"
	docker compose exec -T wordpress bash -c 'cat > /var/www/html/.htaccess <<"EOF"
RewriteEngine On
RewriteBase /
RewriteRule ^index\.php$ - [L]
RewriteRule ^wp-admin$ wp-admin/ [R=301,L]
RewriteCond %{REQUEST_FILENAME} -f [OR]
RewriteCond %{REQUEST_FILENAME} -d
RewriteRule ^ - [L]
RewriteRule ^([_0-9a-zA-Z-]+/)?(wp-(content|admin|includes).*) $2 [L]
RewriteRule ^([_0-9a-zA-Z-]+/)?(.*\.php)$ $2 [L]
RewriteRule . index.php [L]
EOF'
	wp site create --slug=sub --title="Subsite"
	wp site create --slug=empty --title="Empty"
	wp user create siteadmin siteadmin@example.test --role=administrator --user_pass=siteadmin --url="$SUB"
	wp plugin activate labelvier-media-usage --network
	# No update checks against GitHub in tests (the git repo also lacks the Parsedown copy of the release zip).
	docker compose exec -T wordpress bash -c "mkdir -p /var/www/html/wp-content/mu-plugins && echo \"<?php add_filter('lvmu_update_checker_enabled', '__return_false');\" > /var/www/html/wp-content/mu-plugins/lvmu-tests.php"

	docker compose exec -T cli php -r 'foreach (["main", "sub-used", "sub-unused"] as $n) { $i = imagecreatetruecolor(200, 200); imagepng($i, "/tmp/$n.png"); }'
	main=$(wp media import /tmp/main.png --porcelain)
	used=$(wp media import /tmp/sub-used.png --porcelain --url="$SUB")
	wp media import /tmp/sub-unused.png --porcelain --url="$SUB" >/dev/null
	wp post create --post_status=publish --post_title="Main uses" --post_content="<img src=\"$(wp post get "$main" --field=guid)\">" >/dev/null
	wp post create --post_status=publish --post_title="Sub uses" --post_content="<img src=\"$(wp post get "$used" --field=guid --url="$SUB")\">" --url="$SUB" >/dev/null

	# Folder of a site that no longer exists.
	docker compose exec -T wordpress bash -c 'mkdir -p /var/www/html/wp-content/uploads/sites/99/2024/01 && head -c 50000 /dev/urandom > /var/www/html/wp-content/uploads/sites/99/2024/01/old.jpg && chown -R www-data /var/www/html/wp-content/uploads'
fi

wp lvmu index --sync --network --force >/dev/null
wp lvmu size --network >/dev/null

fail=0
check() {
	if [[ "$2" == "$3" ]]; then echo "ok   $1"; else echo "FAIL $1: expected '$3', got '$2'"; fail=1; fi
}
status() { wp db query "SELECT usage_status FROM $1 WHERE path = '$2'" --skip-column-names; }

check "main site skips uploads/sites/" "$(wp db query "SELECT COUNT(*) FROM wp_lvmu_files WHERE path LIKE 'sites/%'" --skip-column-names)" "0"
check "main site file used" "$(status wp_lvmu_files "$(date +%Y/%m)/main.png")" "used"
check "subsite path is relative to its own uploads" "$(wp db query "SELECT COUNT(*) FROM wp_2_lvmu_files WHERE path LIKE 'sites/%'" --skip-column-names)" "0"
check "subsite used file" "$(status wp_2_lvmu_files "$(date +%Y/%m)/sub-used.png")" "used"
check "subsite unused file" "$(status wp_2_lvmu_files "$(date +%Y/%m)/sub-unused.png")" "unused"
check "subsite path ref" "$(wp db query "SELECT COUNT(*) FROM wp_2_lvmu_refs WHERE ref_type = 'path' AND ref_value = '$(date +%Y/%m)/sub-used.png'" --skip-column-names)" "1"
check "no network tables scanned on main site" "$(wp db query "SELECT COUNT(*) FROM wp_lvmu_refs WHERE source_table IN ('wp_blogs','wp_site','wp_sitemeta')" --skip-column-names)" "0"
check "subsite shares plugins" "$(wp eval 'echo (int) \LabelvierMediaUsage\SiteSize::stored()["plugins"];' --url="$SUB")" "0"
check "orphaned site folder found" "$(wp eval 'echo implode(",", array_column(\LabelvierMediaUsage\SiteSize::orphaned_sites(), "path"));')" "sites/99"
check "site admin cannot delete" "$(wp eval 'echo (int) \LabelvierMediaUsage\Network::can_delete(get_user_by("login", "siteadmin")->ID);' --url="$SUB")" "0"
check "super admin can delete" "$(wp eval 'echo (int) \LabelvierMediaUsage\Network::can_delete(1);' --url="$SUB")" "1"
check "site admin cannot schedule" "$(wp eval 'echo \LabelvierMediaUsage\DeleteQueue::schedule([1], false, get_user_by("login", "siteadmin")->ID);' --url="$SUB")" "0"

exit $fail
