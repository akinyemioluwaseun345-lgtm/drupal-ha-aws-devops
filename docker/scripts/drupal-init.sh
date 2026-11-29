#!/bin/sh
# One-shot initialisation, run by the "drupal-init" compose service BEFORE the two web
# containers start. It installs Drupal once (the database and files are shared), enables the
# Redis module, and then exits. Safe to run again: it never touches an existing site.
set -eu

export HOME=/tmp
DRUSH="/var/www/drupal/vendor/bin/drush --root=/var/www/drupal/web"

: "${DRUPAL_ADMIN_USER:?DRUPAL_ADMIN_USER is not set}"
: "${DRUPAL_ADMIN_PASSWORD:?DRUPAL_ADMIN_PASSWORD is not set}"
: "${DRUPAL_ADMIN_EMAIL:?DRUPAL_ADMIN_EMAIL is not set}"
DRUPAL_SITE_NAME="${DRUPAL_SITE_NAME:-Drupal HA Local}"

mkdir -p /var/www/private/files /var/www/private/config/sync

echo "[init] Waiting for the database..."
tries=0
while true; do
  rc=0
  php /usr/local/bin/db-has-drupal.php || rc=$?
  [ "$rc" -ne 2 ] && break
  tries=$((tries + 1))
  if [ "$tries" -ge 30 ]; then
    echo "[init] ERROR: database still unreachable after 60 seconds." >&2
    exit 1
  fi
  sleep 2
done

if [ "$rc" -eq 0 ]; then
  echo "[init] Drupal is already installed in this database; skipping installation."
else
  echo "[init] Empty database: installing Drupal (this takes a minute or two)..."
  $DRUSH site:install standard --yes --locale=en \
    --site-name="$DRUPAL_SITE_NAME" \
    --account-name="$DRUPAL_ADMIN_USER" \
    --account-pass="$DRUPAL_ADMIN_PASSWORD" \
    --account-mail="$DRUPAL_ADMIN_EMAIL"
fi

if [ "$($DRUSH php:eval "echo \Drupal::moduleHandler()->moduleExists('redis') ? 'yes' : 'no';")" = "yes" ]; then
  echo "[init] Redis module already enabled."
else
  echo "[init] Enabling the Redis module..."
  $DRUSH pm:install redis --yes
  $DRUSH cache:rebuild
fi

echo "[init] Done."
