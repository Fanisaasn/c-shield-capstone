<?php

namespace Tests;

use App\Ai\Agents\VulnerabilitySummaryAgent;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // PB011: database lokal berisi data kerentanan hasil sync, jadi pertanyaan
        // kerentanan di test mana pun bisa sampai ke Gemini. Fake secara default;
        // test yang butuh perilaku khusus memanggil fake() lagi.
        VulnerabilitySummaryAgent::fake(fn () => 'Ringkasan kerentanan (fake).');
    }
}
