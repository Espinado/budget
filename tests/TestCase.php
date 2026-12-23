<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Symfony's test client sends Accept-Language: en-us. The suite asserts
        // the Russian UI unless a test asks for another browser language.
        $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9');
    }
}
