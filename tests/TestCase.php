<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    final protected function refreshApplication()
    {
        $refreshing = isset($this->app);
        parent::refreshApplication();
        DatabaseIsolation::install($this->app);

        // A mid-test application refresh must keep the transaction's in-memory PDO.
        if ($refreshing && isset($this->traitsUsedByTest[\Illuminate\Foundation\Testing\RefreshDatabase::class])
            && $this->usingInMemoryDatabase()) {
            $this->restoreInMemoryDatabase();
        }
    }

    protected function setUpTraits()
    {
        if (isset($this->traitsUsedByTest[\Illuminate\Foundation\Testing\RefreshDatabase::class])) {
            DatabaseIsolation::verify($this->app['db']->connection());
        }

        return parent::setUpTraits();
    }
}
