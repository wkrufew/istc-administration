<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Ninguna prueba envía notificaciones de verdad a los celulares (Firebase)
        $this->app->instance(\App\Services\Push\EmisorPush::class, new \App\Services\Push\EmisorSimulado());
    }
}
