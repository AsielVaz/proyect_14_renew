<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/cron.php';

send_security_headers();
handle_cron_endpoint('ingresar-depositos-stp');
