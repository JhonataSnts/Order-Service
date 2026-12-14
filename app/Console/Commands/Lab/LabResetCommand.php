<?php

namespace App\Console\Commands\Lab;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;

/**
 * Experimento #006: limpa o estado do Order Service entre rodadas.
 *
 * Apaga pedidos, itens, notificações, jobs e failed_jobs. Preserva
 * notification_deliveries, que é o histórico de todas as rodadas. Usa DELETE,
 * e não TRUNCATE, para o AUTO_INCREMENT continuar: assim um notification_id
 * nunca se repete entre rodadas.
 */
class LabResetCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'lab:reset {--force : Não pede confirmação em produção}';

    protected $description = 'Experimento #006: limpa pedidos, notificações e filas, preservando os envios registrados';

    private const TABLES = ['order_items', 'sent_notifications', 'orders', 'jobs', 'failed_jobs'];

    public function handle(): int
    {
        $database = DB::connection()->getDatabaseName();
        $this->components->info("Banco: {$database}");

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $reserved = DB::table('jobs')->whereNotNull('reserved_at')->count();

        if ($reserved > 0) {
            $this->components->error(
                "{$reserved} job(s) reservado(s): algum worker está rodando ou morreu no meio de um job. "
                .'Pare os workers (supervisorctl stop) e confira antes de limpar.'
            );

            return self::FAILURE;
        }

        $before = $this->counts();

        DB::transaction(function (): void {
            foreach (self::TABLES as $table) {
                DB::table($table)->delete();
            }
        });

        $after = $this->counts();

        $this->table(
            ['Tabela', 'Antes', 'Depois'],
            collect($before)->map(fn (int $count, string $table): array => [$table, $count, $after[$table]])->values()->all(),
        );

        if (array_sum(array_intersect_key($after, array_flip(self::TABLES))) !== 0) {
            $this->components->error('Alguma tabela não ficou vazia.');

            return self::FAILURE;
        }

        $this->components->info('Estado limpo. notification_deliveries preservada.');

        return self::SUCCESS;
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return collect([...self::TABLES, 'notification_deliveries'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])
            ->all();
    }
}
