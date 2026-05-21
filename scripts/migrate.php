<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/migrations.php';

run_migrations(db(), __DIR__ . '/../migrations');

echo "Migrations applied.\n";
