<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /**
     * Traits que apagam ou recriam tabelas ao preparar um teste.
     */
    private const DESTRUCTIVE_TRAITS = [
        RefreshDatabase::class,
        DatabaseMigrations::class,
        DatabaseTruncation::class,
    ];

    /**
     * Recusa preparar o banco quando ele não é claramente descartável.
     *
     * A verificação fica aqui, e não em beforeRefreshingDatabase(), porque o
     * trait RefreshDatabase declara esse gancho vazio e, por ser método de
     * trait, ele sobrescreveria uma versão herdada desta classe. setUpTraits()
     * roda antes de qualquer migrate:fresh ou truncate.
     */
    protected function setUpTraits()
    {
        $this->refuseNonDisposableDatabase();

        return parent::setUpTraits();
    }

    private function refuseNonDisposableDatabase(): void
    {
        $uses = $this->traitsUsedByTest ?? class_uses_recursive(static::class);

        if (array_intersect(self::DESTRUCTIVE_TRAITS, array_keys($uses)) === []) {
            return;
        }

        $database = (string) DB::connection()->getDatabaseName();

        if ($database === ':memory:' || str_ends_with($database, '_test')) {
            return;
        }

        $this->fail(
            "Banco '{$database}' recusado: este teste apagaria suas tabelas. "
            .'Use SQLite em memória ou um banco cujo nome termine em _test.'
        );
    }
}
