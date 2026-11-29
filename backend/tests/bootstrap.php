<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

$envFile = dirname(__DIR__).'/.env';
if (method_exists(Dotenv::class, 'bootEnv')) {
    if (is_file($envFile) || is_file($envFile.'.dist')) {
        (new Dotenv())->bootEnv($envFile);
    } elseif (is_file($envFile.'.test')) {
        (new Dotenv())->load($envFile.'.test');
    }
}

if (!empty($_SERVER['APP_DEBUG'])) {
    umask(0000);
}
