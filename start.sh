#!/bin/bash
node /bgutil/server/build/main.js --port 4416 &
sleep 5
cd /app
php -S 0.0.0.0:${PORT:-10000} index.php
