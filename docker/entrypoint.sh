#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

mkdir -p storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache
chmod 0750 storage/logs
find storage/logs -type f -name '*.log' -exec chmod 0640 {} +
touch /var/log/nginx/public.log
chown www-data:www-data /var/log/nginx/public.log
chmod 0640 /var/log/nginx/public.log

if [[ "${DB_CONNECTION:-}" == "mysql" ]]; then
  until mysqladmin ping -h"${DB_HOST:-mysql}" -P"${DB_PORT:-3306}" -u"${DB_USERNAME:-salonos}" -p"${DB_PASSWORD:-}" --silent; do
    echo "Waiting for MySQL..."
    sleep 2
  done
fi

php artisan storage:link --force || true
php artisan optimize --except=routes
php artisan route:cache
php artisan route:list --path=sitemap --json | php -r '
$routes = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$sitemap = array_values(array_filter($routes, static fn (array $route): bool => ($route["uri"] ?? null) === "sitemap.xml"));
if (count($sitemap) !== 1 || ! str_ends_with((string) ($sitemap[0]["action"] ?? ""), "SitemapController@index")) {
    fwrite(STDERR, "Refusing to start: sitemap route is not SitemapController@index.\n");
    exit(1);
}
'
echo "Verified sitemap route cache targets SitemapController@index."

exec "$@"
