<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ZammadVkBot\App;
use ZammadVkBot\helpers\RequestParser;

$app = new App(RequestParser::fromGlobals());
$app->run();
