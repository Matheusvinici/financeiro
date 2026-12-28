<?php

namespace App\Http\Controllers;

use App\Models\ContaPagar;
use Illuminate\Http\Request;

class ContaPagarController extends Controller
{
    public function index()
    {
        $statusOrdem = ['aberto' => 0, 'parcial' => 1, 'pago' => 2];

        $contas = auth()->user()->contasPagar()
            ->with(['categoria', 'pagamentos'])
            ->get()
            ->sortBy(fn (ContaPagar $c) => [$statusOrdem[$c->status] ?? 3, -$c->valor_restante]);

        $totalAberto = $contas->where('status', '!=', 'pago')->sum('valor_restante');

        return view('contas-pagar.index', compact('contas', 'totalAberto'));
    }

    public function store(Request $request)
    {
        $data = $this->validar($request);

        auth()->user()->contasPagar()->create([
            'descricao' => $data['descricao'],
            'valor_total' => round((float) $data['valor_total'], 2),
            'valor_pago' => 0,
            'status' => 'aberto',
            'data_vencimento' => $data['data_vencimento'] ?? null,
            'categoria_id' => $data['categoria_id'] ?? null,
            'observacao' => $data['observacao'] ?? null,
        ]);

        return back()->with('success', 'Conta a pagar registrada.');
    }

    public function update(Request $request, ContaPagar $conta)
    {
        abort_unless($conta->user_id === auth()->id(), 403);

        $data = $this->validar($request);
        $conta->update([
            'descricao' => $data['descricao'],
            'valor_total' => round((float) $data['valor_total'], 2),
            'data_vencimento' => $data['data_vencimento'] ?? null,
            'categoria_id' => $data['categoria_id'] ?? null,
            'observacao' => $data['observacao'] ?? null,
            'descricao_pagamento' => $data['descricao_pagamento'] ?? null,
            'quem_pagou' => $data['quem_pagou'] ?? null,
        ]);
        $conta->refreshStatus();

        return back()->with('success', 'Conta atualizada.');
    }

    public function pagar(Request $request, ContaPagar $conta)
    {
        abort_unless($conta->user_id === auth()->id(), 403);

        $valor = $request->filled('valor')
            ? $this->converterValor($request->input('valor'))
            : round((float) $conta->valor_restante, 2);

        if ($valor === null || $valor <= 0) {
            return back()->with('error', 'Informe um valor de pagamento válido.');
        }

        $dataPagamento = $request->input('data_pagamento') ?: now()->toDateString();
        if (!strtotime($dataPagamento)) {
            $dataPagamento = now()->toDateString();
        }

        $conta->valor_pago = round($conta->valor_pago + $valor, 2);
        $conta->descricao_pagamento = $request->input('descricao_pagamento') ?: null;
        $conta->quem_pagou = $request->input('quem_pagou') ?: null;
        $conta->refreshStatus();
        $conta->save();

        $conta->pagamentos()->create([
            'valor' => round($valor, 2),
            'data' => $dataPagamento,
            'descricao_pagamento' => $conta->descricao_pagamento,
            'quem_pagou' => $conta->quem_pagou,
        ]);

        return back()->with('success', 'Pagamento registrado na conta.');
    }

    public function destroy(ContaPagar $conta)
    {
        abort_unless($conta->user_id === auth()->id(), 403);
        $conta->delete();

        return back()->with('success', 'Conta removida.');
    }

    private function validar(Request $request): array
    {
        // Valores digitados em dinheiro pt-BR ("1.234,56" / "R$ 1.234,56")
        // viram número com ponto antes de validar.
        if ($request->filled('valor_total')) {
            $request->merge(['valor_total' => $this->converterValor($request->input('valor_total'))]);
        }

        return $this->validate($request, [
            'descricao' => ['required', 'string', 'max:150'],
            'valor_total' => ['required', 'numeric', 'min:0.01'],
            'data_vencimento' => ['nullable', 'date'],
            'categoria_id' => ['nullable', 'exists:categorias,id'],
            'observacao' => ['nullable', 'string', 'max:500'],
            'descricao_pagamento' => ['nullable', 'string', 'max:150'],
            'quem_pagou' => ['nullable', 'string', 'max:80'],
        ]);
    }

    private function converterValor($valor): ?float
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $s = preg_replace('/[^\d.,\-]/', '', (string) $valor);
        if ($s === '' || $s === '-') {
            return null;
        }

        $negativo = str_starts_with($s, '-');
        $s = ltrim($s, '-');
        if (str_contains($s, ',')) {
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        }

        return round((float) $s, 2) * ($negativo ? -1 : 1);
    }
}
