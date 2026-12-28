<?php

namespace Database\Seeders;

use App\Models\Lancamento;
use Illuminate\Database\Seeder;

/**
 * A despesa fixa "Plano" (não é o "Plano de Viagem" do cartão) vale
 * R$ 1.080,00 de janeiro/2027 em diante. Idempotente: só atualiza linhas
 * que ainda estão com outro valor. Rodar manualmente:
 * php artisan db:seed --class=AjustePlanoDespesaSeeder --force
 */
class AjustePlanoDespesaSeeder extends Seeder
{
    public function run(): void
    {
        $atualizados = 0;

        Lancamento::where('descricao', 'Plano')
            ->where('tipo', 'despesa')
            ->where('recorrente', true)
            ->whereNull('assinatura_id')
            ->where('data', '>=', '2027-01-01')
            ->where('valor', '!=', 1080)
            ->get()
            ->each(function (Lancamento $lancamento) use (&$atualizados) {
                $lancamento->update(['valor' => 1080]);
                $atualizados++;
            });

        if ($this->command) {
            $this->command->info("Plano (despesa fixa): {$atualizados} linha(s) atualizada(s) para R$ 1.080,00 desde jan/2027.");
        }
    }
}
