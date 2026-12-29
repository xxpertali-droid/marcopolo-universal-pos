<?php

namespace Tests;

use App\Models\Setting;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The Setting model memoizes the whole settings table (static array +
        // cache entry) for the request. RefreshDatabase rolls the DB back
        // between tests but not that memo/cache, so a setting written by one
        // test (e.g. tax_rate=0) would otherwise leak into the next test in the
        // same PHP process. Reset it so every test starts from a clean slate.
        Setting::flushMemo();
        Cache::flush();
    }
}
