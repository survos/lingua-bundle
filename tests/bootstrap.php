<?php

declare(strict_types=1);

$autoload = getenv('LINGUA_TEST_AUTOLOAD') ?: (is_file(dirname(__DIR__).'/vendor/autoload.php') ? dirname(__DIR__).'/vendor/autoload.php' : dirname(__DIR__, 3).'/vendor/autoload.php');
$loader = require $autoload;
$loader->addPsr4('Survos\\LinguaBundle\\', dirname(__DIR__).'/src', prepend: true);
$loader->addPsr4('Survos\\DuckDbBundle\\', dirname(__DIR__, 2).'/duckdb-bundle/src', prepend: true);
