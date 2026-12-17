<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
header('Location: ' . (current_user() ? 'app.php' : 'login.php'));
