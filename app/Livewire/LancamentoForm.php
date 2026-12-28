<?php

namespace App\Livewire;

use App\Models\Cartao;
use App\Models\Lancamento;
use App\Models\Subcategoria;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class LancamentoForm extends Component
{
    public ?int $lancamentoId = null;

    public string $tipo = '';

    public string $descricao = '';

    public string $valor = '';

    public string $data = '';

    public ?int $categoria_id = null;

    public ?int $subcategoria_id = null;

    public ?string $forma_pagamento = null;

    public ?int $cartao_id = null;

    public string $repeticao = 'unica';

    public ?string $data_fim = null;

    public string $observacao = '';

    public bool $pago = true;

    public bool $abate_saldo = true;

    public bool $cartao_debito = false;

    public string $propagar = 'todos';

    public function mount(?Lancamento $lancamento = null): void
    {
        $this->lancamentoId = $lancamento?->id;
        $this->data = $lancamento?->data?->format('Y-m-d') ?? now()->format('Y-m-d');

        if (!$lancamento) {
            // "+ Novo neste dia" da agenda: ?data=YYYY-MM-DD pré-preenche a data.
            $dataQuery = request()->query('data');
            if (is_string($dataQuery) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataQuery)) {
                try {
                    $dataCandidata = Carbon::createFromFormat('Y-m-d', $dataQuery);
                    if ($dataCandidata && $dataCandidata->format('Y-m-d') === $dataQuery) {
                        $this->data = $dataQuery;
                    }
                } catch (\Exception $e) {
                    // Data inválida na URL: mantém hoje.
                }
            }

            if (request()->query('forma') === 'cartao') {
                $this->tipo = 'despesa';
                $this->forma_pagamento = 'cartao';

                $cartaoId = (int) request()->query('cartao', 0);
                if ($cartaoId && auth()->user()->cartoes()->where('id', $cartaoId)->exists()) {
                    $this->cartao_id = $cartaoId;
                }
            }

            return;
        }

        $this->tipo = $lancamento->tipo;
        $this->descricao = $lancamento->descricao;
        $this->valor = number_format((float) $lancamento->valor, 2, ',', '.');
        $this->categoria_id = $lancamento->categoria_id;
        $this->subcategoria_id = $lancamento->subcategoria_id;
        $this->forma_pagamento = $lancamento->forma_pagamento;
        $this->cartao_id = $lancamento->cartao_id;
        $this->cartao_debito = (bool) $lancamento->cartao_debito;
        $this->observacao = $lancamento->observacao ?? '';
        $this->pago = (bool) $lancamento->pago;
        $this->abate_saldo = (bool) $lancamento->abate_saldo;

        if ($lancamento->recorrente) {
            $this->repeticao = 'todo_mes';
        } elseif ($lancamento->isParcela()) {
            $this->repeticao = 'periodo';
            $this->data_fim = $lancamento->data?->copy()->addMonths($lancamento->qtd_parcelas - 1)->format('Y-m-d');
        }
    }

    public function title(): string
    {
        return $this->lancamentoId ? 'Editar lançamento' : 'Novo lançamento';
    }

    /**
     * Volta para a lista já no mês do lançamento salvo, com a linha
     * destacada — sem isso, inserir/alterar um item de outro mês caía no
     * mês atual e era preciso refiltrar para achá-lo de novo.
     */
    private function voltarParaLista(int $lancamentoId)
    {
        $data = Carbon::parse($this->data);

        // Crédito não lista em Lançamentos: volta para a fatura em Cartões.
        if ($this->tipo === 'despesa' && $this->forma_pagamento === 'cartao' && !$this->cartao_debito && $this->cartao_id) {
            $cartao = Cartao::find($this->cartao_id);
            if ($cartao) {
                [$anoFatura, $mesFatura] = array_map('intval', explode('-', $cartao->faturaChave($data)));

                return redirect()->route('cartoes.index', [
                    'mes' => $mesFatura,
                    'ano' => $anoFatura,
                ]);
            }
        }

        return redirect()->route('lancamentos.index', [
            'mes' => $data->month,
            'ano' => $data->year,
            'destaque' => $lancamentoId,
        ]);
    }

    #[Computed]
    public function lancamento()
    {
        return $this->lancamentoId ? Lancamento::find($this->lancamentoId) : null;
    }

    #[Computed]
    public function categorias()
    {
        return auth()->user()->categorias()->orderBy('tipo')->orderBy('nome')->get();
    }

    #[Computed]
    public function cartoes()
    {
        return auth()->user()->cartoes()->where('ativo', true)->orderBy('nome')->get();
    }

    #[Computed]
    public function itens()
    {
        if (!$this->categoria_id) {
            return collect();
        }

        return Subcategoria::where('categoria_id', $this->categoria_id)
            ->where('user_id', auth()->id())
            ->orderBy('nome')->get();
    }

    public function updatedTipo(): void
    {
        $this->categoria_id = null;
        $this->subcategoria_id = null;
        $this->forma_pagamento = null;
        $this->cartao_id = null;
    }

    public function updatedCategoriaId(): void
    {
        $this->subcategoria_id = null;
    }

    public function updatedRepeticao(): void
    {
        if ($this->tipo === 'despesa'
            && in_array($this->repeticao, ['todo_mes', 'periodo'], true)
            && $this->forma_pagamento !== 'cartao') {
            $this->pago = false;
        }
    }

    public function updatedFormaPagamento(): void
    {
        if ($this->forma_pagamento === 'cartao') {
            $this->categoria_id = null;
            $this->subcategoria_id = null;
            $this->pago = true;
            $this->cartao_debito = false;
        }
    }

    public function updatedCartaoDebito(): void
    {
        if ($this->forma_pagamento !== 'cartao') {
            return;
        }

        if ($this->cartao_debito) {
            $this->pago = true;
        } else {
            $this->categoria_id = null;
            $this->subcategoria_id = null;
            $this->pago = true;
        }
    }

    private function converterValor($valor): ?float
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $s = (string) $valor;
        $s = preg_replace('/[^\d.,\-]/', '', $s);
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

    public function save()
    {
        $this->validate([
            'descricao' => ['required', 'string', 'max:150'],
            'data' => ['required', 'date'],
            'tipo' => ['required', 'in:receita,despesa'],
            'categoria_id' => ['nullable', 'exists:categorias,id'],
            'subcategoria_id' => ['nullable', 'exists:subcategorias,id'],
            'forma_pagamento' => ['nullable', 'in:cartao,pix,dinheiro,boleto,outros'],
            'cartao_id' => ['nullable', 'exists:cartoes,id'],
            'repeticao' => ['required', 'in:unica,todo_mes,periodo'],
            'data_fim' => ['nullable', 'required_if:repeticao,periodo', 'date', 'after_or_equal:data'],
            'observacao' => ['nullable', 'string', 'max:500'],
        ]);

        $valor = $this->converterValor($this->valor);

        if ($valor === null || $valor < 0.01) {
            $this->addError('valor', 'Informe um valor válido (mínimo R$ 0,01).');
            return;
        }

        $this->valor = number_format($valor, 2, ',', '.');

        $user = auth()->user();
        $subcategoriaId = $this->subcategoria_id;

        $recorrente = $this->repeticao === 'todo_mes';

        if ($this->repeticao === 'periodo' && $this->data_fim) {
            $qtd = max(1, Carbon::parse($this->data)->startOfMonth()
                ->diffInMonths(Carbon::parse($this->data_fim)->startOfMonth()) + 1);
        } elseif ($this->repeticao === 'todo_mes') {
            // Conta fixa: gera série mensal para frente (36 meses) para que
            // apareça nos filtros de anos seguintes, pendências, dashboard e
            // relatório mensal — mesmo padrão das linhas importadas da planilha.
            $qtd = 36;
        } else {
            $qtd = 1;
        }

        if ($this->lancamentoId) {
            $lancamento = Lancamento::findOrFail($this->lancamentoId);
            abort_unless($lancamento->user_id === $user->id, 403);

            $serie = $lancamento->serieRelacionada();
            $total = $this->propagar === 'todos' ? $serie->count() : 1;

            $comuns = [
                'descricao' => $this->descricao,
                'tipo' => $this->tipo,
                'categoria_id' => $this->categoria_id ?: null,
                'subcategoria_id' => $subcategoriaId ?: null,
                'forma_pagamento' => $this->forma_pagamento ?: null,
                'cartao_id' => $this->forma_pagamento === 'cartao' ? $this->cartao_id : null,
                'recorrente' => $recorrente,
                'observacao' => $this->observacao ?: null,
                'abate_saldo' => $this->abate_saldo,
                'cartao_debito' => $this->cartao_debito,
            ];

            $lancamento->update(array_merge($comuns, [
                'data' => $this->data,
                'valor' => $valor,
                'pago' => $this->pago,
            ]));

            if ($this->propagar === 'todos') {
                foreach ($serie as $item) {
                    if ($item->id === $lancamento->id) {
                        continue;
                    }

                    // "Todos os meses" inclui o valor (a data continua por mês).
                    $item->update(array_merge($comuns, [
                        'valor' => $valor,
                        'descricao' => $item->parcela_atual > 1
                            ? $this->descricao . " ({$item->parcela_atual}/{$item->qtd_parcelas})"
                            : $this->descricao,
                    ]));
                }
            }

            session()->flash('success', $total > 1
                ? "Lançamento atualizado em todos os {$total} meses da conta."
                : 'Lançamento atualizado.');

            return $this->voltarParaLista($lancamento->id);
        }

        if ($this->repeticao === 'todo_mes' && !$this->lancamentoId) {
            $hoje = Carbon::now()->startOfDay();
            $primeiroId = null;
            for ($i = 0; $i < $qtd; $i++) {
                $dataParcela = Carbon::parse($this->data)->addMonths($i);
                $criadoFixo = $user->lancamentos()->create([
                    'data' => $dataParcela->format('Y-m-d'),
                    'descricao' => $this->descricao,
                    'valor' => $valor,
                    'tipo' => $this->tipo,
                    'categoria_id' => $this->categoria_id ?: null,
                    'subcategoria_id' => $subcategoriaId ?: null,
                    'forma_pagamento' => $this->forma_pagamento ?: null,
                    'cartao_id' => $this->forma_pagamento === 'cartao' ? $this->cartao_id : null,
                    'recorrente' => true,
                    'qtd_parcelas' => 1,
                    'parcela_atual' => 1,
                    'origem_id' => null,
                    'observacao' => $this->observacao ?: null,
                    'pago' => $dataParcela->startOfDay()->lte($hoje) ? $this->pago : false,
                    'abate_saldo' => $this->abate_saldo,
                    'cartao_debito' => $this->cartao_debito,
                ]);
                $primeiroId ??= $criadoFixo->id;
            }

            session()->flash('success', "Conta fixa criada para {$qtd} meses.");

            return $this->voltarParaLista($primeiroId);
        }

        if ($qtd === 1) {
            $primeiro = $user->lancamentos()->create([
                'data' => $this->data,
                'descricao' => $this->descricao,
                'valor' => $valor,
                'tipo' => $this->tipo,
                'categoria_id' => $this->categoria_id ?: null,
                'subcategoria_id' => $subcategoriaId ?: null,
                'forma_pagamento' => $this->forma_pagamento ?: null,
                'cartao_id' => $this->forma_pagamento === 'cartao' ? $this->cartao_id : null,
                'recorrente' => $recorrente,
                'qtd_parcelas' => 1,
                'parcela_atual' => 1,
                'origem_id' => null,
                'observacao' => $this->observacao ?: null,
                'pago' => $this->pago,
                'abate_saldo' => $this->abate_saldo,
                'cartao_debito' => $this->cartao_debito,
            ]);
        } else {
            $primeiro = $user->lancamentos()->create([
                'data' => $this->data,
                'descricao' => $this->descricao,
                'valor' => $valor,
                'tipo' => $this->tipo,
                'categoria_id' => $this->categoria_id ?: null,
                'subcategoria_id' => $subcategoriaId ?: null,
                'forma_pagamento' => $this->forma_pagamento ?: null,
                'cartao_id' => $this->forma_pagamento === 'cartao' ? $this->cartao_id : null,
                'recorrente' => $recorrente,
                'qtd_parcelas' => $qtd,
                'parcela_atual' => 1,
                'origem_id' => null,
                'observacao' => $this->observacao ?: null,
                'pago' => $this->pago,
                'abate_saldo' => $this->abate_saldo,
                'cartao_debito' => $this->cartao_debito,
            ]);

            for ($i = 2; $i <= $qtd; $i++) {
                $user->lancamentos()->create([
                    'data' => Carbon::parse($this->data)->addMonths($i - 1)->format('Y-m-d'),
                    'descricao' => $this->descricao . " ({$i}/{$qtd})",
                    'valor' => $valor,
                    'tipo' => $this->tipo,
                    'categoria_id' => $this->categoria_id ?: null,
                    'subcategoria_id' => $subcategoriaId ?: null,
                    'forma_pagamento' => $this->forma_pagamento ?: null,
                    'cartao_id' => $this->forma_pagamento === 'cartao' ? $this->cartao_id : null,
                    'recorrente' => $recorrente,
                    'qtd_parcelas' => $qtd,
                    'parcela_atual' => $i,
                    'origem_id' => $primeiro->id,
                    'observacao' => $this->observacao ?: null,
                'pago' => $this->pago,
                'abate_saldo' => $this->abate_saldo,
                'cartao_debito' => $this->cartao_debito,
                ]);
            }
        }

        session()->flash('success', $qtd > 1 ? "Lançamento criado para {$qtd} meses." : 'Lançamento registrado.');

        return $this->voltarParaLista($primeiro->id);
    }

    public function render()
    {
        return view('livewire.lancamento-form');
    }
}
