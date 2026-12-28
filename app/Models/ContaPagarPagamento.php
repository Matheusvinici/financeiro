<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContaPagarPagamento extends Model
{
    protected $table = 'conta_pagar_pagamentos';

    protected $fillable = [
        'conta_pagar_id', 'valor', 'data', 'descricao_pagamento', 'quem_pagou',
    ];

    protected $casts = [
        'valor' => 'decimal:2',
        'data' => 'date',
    ];

    public function conta(): BelongsTo
    {
        return $this->belongsTo(ContaPagar::class, 'conta_pagar_id');
    }
}
