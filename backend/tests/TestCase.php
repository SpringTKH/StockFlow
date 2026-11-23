<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");
        $url = $app['config']->get("database.connections.{$connection}.url");

        if ($connection !== 'mysql'
            || $database !== 'stockflow_test'
            || ($url !== null && $url !== '')) {
            throw new RuntimeException('Tests must use the MySQL stockflow_test database.');
        }

        $actualDatabase = $app['db']
            ->connection($connection)
            ->selectOne('SELECT DATABASE() AS database_name')
            ->database_name;

        if ($actualDatabase !== 'stockflow_test') {
            throw new RuntimeException('Tests must use the MySQL stockflow_test database.');
        }

        return $app;
    }
}
