<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** الاختبارات تحذف القاعدة وتبنيها من الصفر، فلا تعمل إلا على قاعدة الذاكرة. */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        $connection = config('database.default');
        if (config("database.connections.{$connection}.database") !== ':memory:') {
            throw new \RuntimeException('توقفت الاختبارات لأن الإعدادات تشير إلى قاعدة حقيقية. نفّذ php artisan config:clear ثم أعد تشغيلها.');
        }
    }
}
