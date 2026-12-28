<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conta_pagar_pagamentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conta_pagar_id')->constrained('contas_pagar')->cascadeOnDelete();
            $table->decimal('valor', 12, 2);
            $table->date('data')->nullable();
            $table->string('descricao_pagamento')->nullable();
            $table->string('quem_pagou')->nullable();
            $table->timestamps();
        });

        // Backfill: contas que já tinham valor pago ganham um lançamento de
        // histórico com o saldo pago até aqui (datas/descrição anteriores).
        DB::table('contas_pagar')
            ->where('valor_pago', '>', 0)
            ->orderBy('id')
            ->each(function ($conta) {
                DB::table('conta_pagar_pagamentos')->insert([
                    'conta_pagar_id' => $conta->id,
                    'valor' => $conta->valor_pago,
                    'data' => substr($conta->updated_at ?? $conta->created_at ?? now(), 0, 10),
                    'descricao_pagamento' => $conta->descricao_pagamento ?: 'Saldo anterior (antes do histórico)',
                    'quem_pagou' => $conta->quem_pagou,
                    'created_at' => $conta->updated_at ?? now(),
                    'updated_at' => $conta->updated_at ?? now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('conta_pagar_pagamentos');
    }
};
