#!/bin/sh
set -eu
cd /var/www/html
if [ ! -f wp-includes/version.php ]; then
  cp -a /usr/src/wordpress/. .
fi
if [ ! -f wp-config.php ]; then
  wp config create --allow-root --skip-check --dbname=wordpress --dbuser=wordpress --dbpass=synthetic-db-password --dbhost=db
  wp config set --allow-root DISABLE_WP_CRON true --raw
  wp config set --allow-root WP_HTTP_BLOCK_EXTERNAL true --raw
  wp config set --allow-root WP_ACCESSIBLE_HOSTS api.stripe.com
fi
if ! wp core is-installed --allow-root; then
  wp core install --allow-root --url=http://wordpress --title=Synthetic --admin_user=audit --admin_password=synthetic-admin-password --admin_email=admin@synthetic.test --skip-email
fi
wp rewrite structure '/%postname%/' --hard --allow-root
wp plugin activate --allow-root woocommerce woocommerce-gateway-stripe
wp eval-file --allow-root /opt/audit-setup.php
chown -R www-data:www-data wp-content
exec apache2-foreground
