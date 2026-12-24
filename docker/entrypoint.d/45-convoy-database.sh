#!/bin/sh
# Refuses to start with an APP_KEY that isn't the one this database was
# encrypted with, as after a restore or a move without the old .env. The panel
# would come up looking fine, with every node's credentials unreadable. Before
# the migrations, so nothing has changed when it stops.

script_name="convoy-database"

# 4 is the command's own code for another key. Anything else, such as a
# database that isn't up yet, is for the scripts after this one.
status=0
message="$(php "${APP_BASE_DIR:-/var/www/html}/artisan" maintenance:check-database --key-only 2>/dev/null)" || status=$?
if [ "$status" -eq 4 ]; then
    echo "🛑 ERROR ($script_name): $(echo "$message" | tail -n 1)" >&2
    exit 1
fi
exit 0
