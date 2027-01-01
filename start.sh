#!/bin/bash
cd /bgutil/server && deno run -A src/main.ts --port 4416 &
sleep 5
cd /app
php -S 0.0.0.0:${PORT:-10000} index.php
