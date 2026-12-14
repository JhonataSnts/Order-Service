<?php

namespace Tests\Unit;

use App\Support\Lab\LabQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LabQueueSpacingTest extends TestCase
{
    #[DataProvider('sequences')]
    public function test_it_classifies_the_queue_order(array $ids, string $expected): void
    {
        $this->assertSame($expected, LabQueue::spacingOf($ids));
    }

    public static function sequences(): array
    {
        return [
            'juntas' => [[1, 1, 1, 2, 2, 2, 3, 3, 3], LabQueue::ADJACENT],
            'espalhadas' => [[1, 2, 3, 1, 2, 3, 1, 2, 3], LabQueue::SPREAD],
            'uma cópia' => [[1, 2, 3], 'single'],
            'vazia' => [[], 'empty'],
            'quantidades diferentes' => [[1, 1, 1, 2, 2, 3, 3, 3], 'irregular'],
            'cópias fora de ordem' => [[1, 2, 3, 3, 2, 1], 'irregular'],
            'bloco interrompido' => [[1, 1, 2, 1, 2, 2], 'irregular'],
        ];
    }
}
