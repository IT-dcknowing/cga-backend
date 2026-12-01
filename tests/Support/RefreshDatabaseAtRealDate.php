<?php

namespace Tests\Support;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;

/**
 * LazilyRefreshDatabase, mais la base de test se crée toujours à la date réelle. Un test qui se place
 * à une autre date avant son premier accès à la base (travelTo dans un beforeEach) déclencherait sinon
 * les migrations à cette date : les partitions mensuelles des journaux (05-BACKEND-SCHEMA §16)
 * seraient celles du faux mois, et les tests suivants du même processus ne trouveraient pas celles du
 * mois réel. La date du test est rétablie aussitôt après.
 */
trait RefreshDatabaseAtRealDate
{
    use LazilyRefreshDatabase;

    private ?CarbonInterface $testNowBeforeRefresh = null;

    protected function beforeRefreshingDatabase(): void
    {
        $this->testNowBeforeRefresh = Carbon::getTestNow();
        Carbon::setTestNow();
    }

    protected function afterRefreshingDatabase(): void
    {
        Carbon::setTestNow($this->testNowBeforeRefresh);
        $this->testNowBeforeRefresh = null;
    }
}
