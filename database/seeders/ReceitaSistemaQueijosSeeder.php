<?php

namespace Database\Seeders;

use App\Models\Lancamento;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * Receita "Sistema de Queijos": R$ 200,00 no dia 17, de janeiro a junho/2027.
 * São 6 recebimentos mensais avulsos (não renova além de junho).
 * Idempotente: meses que já têm o lançamento são pulados.
 * Rodar manualmente:
 * php artisan db:seed --class=ReceitaSistemaQueijosSeeder --force
 */
class ReceitaSistemaQueijosSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::where('email', 'matheus2vandrade@gmail.com')->first();
        if (!$user) {
            return;
        }

        $categoriaReceita = $user->categorias()->where('nome', 'RECEITAS')->where('tipo', 'receita')->first();

        $criadas = 0;
        for ($mes = 1; $mes <= 6; $mes++) {
            $data = Carbon::create(2027, $mes, 17);

            $existe = Lancamento::where('user_id', $user->id)
                ->where('descricao', 'Sistema de Queijos')
                ->where('tipo', 'receita')
                ->whereDate('data', $data->toDateString())
                ->exists();

            if ($existe) {
                continue;
            }

            $user->lancamentos()->create([
                'data' => $data->format('Y-m-d'),
                'descricao' => 'Sistema de Queijos',
                'valor' => 200,
                'tipo' => 'receita',
                'categoria_id' => $categoriaReceita?->id,
                'forma_pagamento' => null,
                'recorrente' => false,
                'qtd_parcelas' => 1,
                'parcela_atual' => 1,
                'pago' => $data->startOfDay()->lte(now()->startOfDay()),
                'abate_saldo' => true,
            ]);
            $criadas++;
        }

        if ($this->command) {
            $this->command->info("Sistema de Queijos: {$criadas} recebimento(s) de R$ 200,00 criado(s) (17/01 a 17/06/2027).");
        }
    }
}
