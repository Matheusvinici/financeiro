<?php

namespace App\Http\Controllers;

use App\Models\Lancamento;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class LancamentoController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        \App\Services\FixasRecorrentes::sincronizarUsuario($user);
        $query = $user->lancamentos()->with(['categoria', 'subcategoria', 'cartao', 'origem']);

        $mes = max(1, min(12, (int) $request->input('mes', now()->month)));
        $ano = (int) $request->input('ano', now()->year);

        // Filtro por dia (clique no número do dia na agenda): vale para o dia
        // todo, independente de mes/ano dos selects.
        $dia = null;
        if ($request->filled('dia')) {
            try {
                $diaCandidata = Carbon::createFromFormat('Y-m-d', $request->dia);
                if ($diaCandidata && $diaCandidata->format('Y-m-d') === $request->dia) {
                    $dia = $diaCandidata;
                }
            } catch (\Exception $e) {
                $dia = null;
            }
        }

        if ($dia) {
            $mes = $dia->month;
            $ano = $dia->year;
            $query->whereDate('data', $dia->toDateString());
        } else {
            $query->noMes($ano, $mes);
        }

        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }
        if ($request->filled('categoria_id')) {
            $query->where('categoria_id', $request->categoria_id);
        }
        if ($request->filled('cartao_id')) {
            $query->where('cartao_id', $request->cartao_id);
        }
        // Ajustes de fatura ficam só na área de Cartões — aqui é a agenda do mês.
        $query->where(fn ($q) => $q->where('ajuste', false)->orWhereNull('ajuste'));

        // Dívida de cartão de crédito é da área de Cartões: não lista aqui
        // (abas, agenda, busca e contadores). Débito no cartão continua —
        // é saída imediata, como Pix/boleto.
        $query->where(fn ($q) => $q
            ->where('tipo', '!=', 'despesa')
            ->orWhere('forma_pagamento', '!=', 'cartao')
            ->orWhere('cartao_debito', true)
            ->orWhereNull('cartao_id'));

        // Despesa que não abate o saldo não mistura nas abas de dinheiro
        // (Todas/Fixas/Variáveis/Parceladas): tem a aba própria "Não abate",
        // paginada como as demais.
        $excluirNaoAbate = fn ($q) => $q->where(fn ($w) => $w
            ->where('tipo', '!=', 'despesa')
            ->orWhere('abate_saldo', true));
        $soNaoAbate = fn ($q) => $q->where('tipo', 'despesa')
            ->where(fn ($w) => $w->where('abate_saldo', false)->orWhereNull('abate_saldo'));

        if ($request->filled('busca')) {
            $termo = '%' . $request->busca . '%';
            $query->where(fn ($q) => $q
                ->where('descricao', 'like', $termo)
                ->orWhere('observacao', 'like', $termo)
                ->orWhereHas('categoria', fn ($c) => $c->where('nome', 'like', $termo))
                ->orWhereHas('subcategoria', fn ($c) => $c->where('nome', 'like', $termo))
                ->orWhereHas('cartao', fn ($c) => $c->where('nome', 'like', $termo)));
        }

        // Abas por tipo de conta: os contadores respeitam mês/dia e os demais
        // filtros, mas não a própria aba — assim cada aba mostra quantos
        // lançamentos tem antes de clicar.
        $contagemTipos = [
            'todas' => $excluirNaoAbate(clone $query)->count(),
            'fixa' => $excluirNaoAbate(clone $query)->where('recorrente', true)->count(),
            'variavel' => $excluirNaoAbate(clone $query)->where('recorrente', false)->where('qtd_parcelas', 1)->whereNull('assinatura_id')->count(),
            'periodo' => $excluirNaoAbate(clone $query)->where('qtd_parcelas', '>', 1)->count(),
            'naoabate' => $soNaoAbate(clone $query)->count(),
        ];

        if ($request->input('conta') === 'naoabate') {
            $soNaoAbate($query);
        } else {
            $excluirNaoAbate($query);

            if ($request->filled('conta')) {
                match ($request->conta) {
                    'fixa' => $query->where('recorrente', true),
                    'periodo' => $query->where('qtd_parcelas', '>', 1),
                    'variavel' => $query->where('recorrente', false)->where('qtd_parcelas', 1)->whereNull('assinatura_id'),
                    default => null,
                };
            }
        }

        $visao = $request->input('visao', 'lista') === 'agenda' ? 'agenda' : 'lista';

        if ($visao === 'agenda') {
            $todos = (clone $query)->orderBy('data')->orderBy('id')->limit(1000)->get();
            $assinaturaIds = $todos->whereNotNull('assinatura_id')->pluck('assinatura_id')->unique();
            $assinaturas = $user->assinaturas()->with(['categoria', 'cartao'])
                ->whereIn('id', $assinaturaIds)->get()->keyBy('id');

            $porDia = $todos->groupBy(fn ($l) => $l->data->format('Y-m-d'));
            $totalReceitas = (float) $todos->where('tipo', 'receita')->sum('valor');
            $totalDespesas = (float) $todos->where('tipo', 'despesa')->sum('valor');

            $categorias = $user->categorias()->orderBy('tipo')->orderBy('nome')->get();
            $cartoes = $user->cartoes()->orderBy('nome')->get();
            $lancamentos = collect();

            return view('lancamentos.index', compact(
                'lancamentos', 'categorias', 'cartoes', 'assinaturas',
                'visao', 'porDia', 'totalReceitas', 'totalDespesas', 'mes', 'ano', 'dia', 'contagemTipos'
            ));
        }

        $porPagina = (int) $request->input('por_pagina', 30);
        $porPagina = in_array($porPagina, [15, 30, 50, 100], true) ? $porPagina : 30;

        $lancamentos = $query->orderByDesc('data')->orderByDesc('id')->paginate($porPagina)->withQueryString();

        $colecao = $lancamentos->getCollection();
        $assinaturaIds = $colecao->whereNotNull('assinatura_id')->pluck('assinatura_id')->unique();
        $assinaturas = $user->assinaturas()->with(['categoria', 'cartao'])
            ->whereIn('id', $assinaturaIds)->get()->keyBy('id');

        if ($assinaturaIds->isNotEmpty()) {
            $agrupados = $colecao->whereNotNull('assinatura_id')
                ->groupBy('assinatura_id')
                ->map(fn ($g) => $g->sortByDesc('data')->first());
            $colecao = $colecao->whereNull('assinatura_id')
                ->concat($agrupados)
                ->sortByDesc('data')->sortByDesc('id')
                ->values();
            $lancamentos->setCollection($colecao);
        }

        $categorias = $user->categorias()->orderBy('tipo')->orderBy('nome')->get();
        $cartoes = $user->cartoes()->orderBy('nome')->get();

        return view('lancamentos.index', compact('lancamentos', 'categorias', 'cartoes', 'assinaturas', 'visao', 'mes', 'ano', 'dia', 'porPagina', 'contagemTipos'));
    }

    public function create()
    {
        $user = auth()->user();

        return view('lancamentos.form', [
            'lancamento' => new Lancamento(['data' => now(), 'tipo' => 'despesa', 'qtd_parcelas' => 1]),
            'categorias' => $user->categorias()->with('subcategorias')->orderBy('tipo')->orderBy('nome')->get(),
            'cartoes' => $user->cartoes()->where('ativo', true)->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validar($request);
        $user = auth()->user();

        $qtdParcelas = (int) ($data['qtd_parcelas'] ?? 1);
        $qtdParcelas = max(1, min(120, $qtdParcelas));

        if ($qtdParcelas === 1) {
            $criado = $user->lancamentos()->create($this->campos($data, 1, 1, null));

            return $this->destinoAposSalvar($criado)->with('success', 'Lançamento registrado.');
        }

        $primeiro = $user->lancamentos()->create($this->campos($data, $qtdParcelas, 1, null));

        for ($i = 2; $i <= $qtdParcelas; $i++) {
            $user->lancamentos()->create($this->campos($data, $qtdParcelas, $i, $primeiro->id));
        }

        return $this->destinoAposSalvar($primeiro)->with('success', "Lançamento criado em {$qtdParcelas} parcelas.");
    }

    public function edit(Lancamento $lancamento)
    {
        abort_unless($lancamento->user_id === auth()->id(), 403);
        $user = auth()->user();

        return view('lancamentos.form', [
            'lancamento' => $lancamento,
            'categorias' => $user->categorias()->with('subcategorias')->orderBy('tipo')->orderBy('nome')->get(),
            'cartoes' => $user->cartoes()->where('ativo', true)->get(),
        ]);
    }

    public function update(Request $request, Lancamento $lancamento)
    {
        abort_unless($lancamento->user_id === auth()->id(), 403);

        $data = $this->validar($request);
        $propagar = ($data['propagar'] ?? 'todos') === 'todos';

        foreach ($lancamento->serieRelacionada() as $item) {
            if ($item->id !== $lancamento->id) {
                if (!$propagar) {
                    continue;
                }
                // Propagar para todos inclui o valor; só a data é por mês.
                unset($data['data']);
            }

            $campos = $this->campos($data, $item->qtd_parcelas, $item->parcela_atual, $item->origem_id);
            $item->update($campos);
        }

        $total = $lancamento->serieRelacionada()->count();
        $lancamento->refresh();

        return $this->destinoAposSalvar($lancamento)
            ->with('success', $total > 1 && $propagar
                ? 'Lançamento atualizado em todos os ' . $total . ' meses da conta.'
                : 'Lançamento atualizado.');
    }

    public function destroy(Lancamento $lancamento)
    {
        abort_unless($lancamento->user_id === auth()->id(), 403);

        $serie = $lancamento->isParcela()
            ? $this->lancamentosSerie($lancamento)
            : collect([$lancamento]);

        foreach ($serie as $item) {
            $item->delete();
        }

        return back()->with('success', 'Lançamento(s) removido(s).');
    }

    public function alterarValor(Request $request, Lancamento $lancamento)
    {
        abort_unless($lancamento->user_id === auth()->id(), 403);
        abort_if($lancamento->assinatura_id, 403, 'Use a edição da assinatura.');

        $data = $this->validate($request, [
            'novo_valor' => ['required', 'numeric', 'min:0.01'],
            'aplicacao' => ['required', 'in:todos,mes,apartir'],
            'mes_inicio' => ['nullable', 'required_if:aplicacao,apartir', 'date_format:Y-m'],
        ]);

        $aplicacao = $data['aplicacao'];
        $inicio = isset($data['mes_inicio']) ? Carbon::createFromFormat('Y-m', $data['mes_inicio'])->startOfMonth() : null;
        $atualizados = 0;

        foreach ($lancamento->serieRelacionada() as $l) {
            if ($aplicacao === 'mes' && $l->id !== $lancamento->id) {
                continue;
            }
            if ($aplicacao === 'apartir' && !$l->data->gte($inicio)) {
                continue;
            }
            $l->update(['valor' => $data['novo_valor']]);
            $atualizados++;
        }

        $mensagem = match ($aplicacao) {
            'mes' => 'Valor atualizado somente neste mês.',
            'apartir' => "Valor atualizado em {$atualizados} lançamento(s) a partir de " . $inicio->translatedFormat('m/Y') . '.',
            default => "Valor atualizado em todos os {$atualizados} lançamentos da conta.",
        };

        return back()->with('success', $mensagem);
    }

    /**
     * Flag de tipo da conta (Variável/Fixa/Período), aplicada à série inteira.
     * Sem `tipo_conta` mantém o comportamento antigo de apenas alternar
     * fixa↔variável. Período monta a série de parcelas a partir da primeira
     * linha; variável/fixa normalizam as linhas sem apagar nenhuma.
     */
    public function alternarTipo(Request $request, Lancamento $lancamento)
    {
        abort_unless($lancamento->user_id === auth()->id(), 403);
        abort_if($lancamento->assinatura_id, 403, 'Assinatura não muda de aba por aqui — use ativar/desativar na área de Cartões.');

        $destino = $request->input('tipo_conta');
        $serie = $lancamento->serieRelacionada()->sortBy('data')->values();

        if (!in_array($destino, ['variavel', 'fixa', 'periodo'], true)) {
            $novoRecorrente = !$lancamento->recorrente;

            foreach ($serie as $item) {
                $item->update(['recorrente' => $novoRecorrente]);
            }

            return back()->with('success', $novoRecorrente
                ? 'Agora é despesa fixa: repete todo mês (a série dos próximos meses é criada ao abrir a lista).'
                : 'Agora é despesa variável: não repete mais todo mês. As linhas já lançadas foram mantidas.');
        }

        $atual = $lancamento->isParcela() ? 'periodo' : ($lancamento->recorrente ? 'fixa' : 'variavel');
        if ($destino === $atual) {
            return back()->with('success', 'Esta conta já está como ' . $atual . '.');
        }

        if ($destino === 'periodo') {
            $qtd = max(2, min(120, (int) $request->input('qtd_parcelas', 2) ?: 2));
            [$criadas, $removidas] = $this->converterParaPeriodo($serie, $qtd);

            return back()->with('success', "Agora é conta por período: {$qtd} parcelas mensais a partir de " . $serie->first()->data->format('d/m/Y')
                . ($criadas ? " ({$criadas} parcela(s) criada(s))" : '')
                . ($removidas ? " ({$removidas} linha(s) excedente(s) removida(s))" : '')
                . '.');
        }

        $recorrente = $destino === 'fixa';
        foreach ($serie as $item) {
            $item->update([
                'descricao' => preg_replace('/\s*\(\d+\/\d+\)\s*$/', '', $item->descricao),
                'recorrente' => $recorrente,
                'qtd_parcelas' => 1,
                'parcela_atual' => 1,
                'origem_id' => null,
            ]);
        }

        return back()->with('success', $recorrente
            ? 'Agora é despesa fixa: repete todo mês (a série dos próximos meses é criada ao abrir a lista).'
            : 'Agora é despesa variável: não repete mais todo mês. As linhas já lançadas foram mantidas.');
    }

    /**
     * Converte a série para parcelada: a 1ª linha vira a parcela 1, as
     * seguintes reaproveitam linhas existentes da série (mesma ordem por
     * data) ou são criadas mês a mês; excedentes além do período são removidos.
     *
     * @return array{0:int,1:int} [parcelas criadas, linhas excedentes removidas]
     */
    private function converterParaPeriodo($serie, int $qtd): array
    {
        $base = $serie->first();
        $nomeBase = preg_replace('/\s*\(\d+\/\d+\)\s*$/', '', $base->descricao);

        $base->update([
            'descricao' => $nomeBase,
            'recorrente' => false,
            'qtd_parcelas' => $qtd,
            'parcela_atual' => 1,
            'origem_id' => null,
        ]);

        $extras = $serie->slice(1)->values();
        $criadas = 0;

        for ($i = 2; $i <= $qtd; $i++) {
            $dataParcela = $base->data->copy()->addMonthsNoOverflow($i - 1);
            $extra = $extras->get($i - 2);

            if ($extra) {
                $extra->update([
                    'descricao' => $nomeBase . " ({$i}/{$qtd})",
                    'data' => $dataParcela->format('Y-m-d'),
                    'recorrente' => false,
                    'qtd_parcelas' => $qtd,
                    'parcela_atual' => $i,
                    'origem_id' => $base->id,
                ]);
            } else {
                $base->user->lancamentos()->create([
                    'data' => $dataParcela->format('Y-m-d'),
                    'descricao' => $nomeBase . " ({$i}/{$qtd})",
                    'valor' => $base->valor,
                    'tipo' => $base->tipo,
                    'categoria_id' => $base->categoria_id,
                    'subcategoria_id' => $base->subcategoria_id,
                    'forma_pagamento' => $base->forma_pagamento,
                    'cartao_id' => $base->cartao_id,
                    'recorrente' => false,
                    'qtd_parcelas' => $qtd,
                    'parcela_atual' => $i,
                    'origem_id' => $base->id,
                    'observacao' => $base->observacao,
                    'pago' => $dataParcela->startOfDay()->lte(now()->startOfDay()) ? (bool) $base->pago : false,
                    'abate_saldo' => (bool) $base->abate_saldo,
                    'cartao_debito' => (bool) $base->cartao_debito,
                ]);
                $criadas++;
            }
        }

        $removidas = 0;
        foreach ($extras->slice($qtd - 1) as $excedente) {
            $excedente->delete();
            $removidas++;
        }

        return [$criadas, $removidas];
    }

    public function pausar(Lancamento $lancamento)
    {
        abort_unless($lancamento->user_id === auth()->id(), 403);
        abort_if($lancamento->assinatura_id, 403, 'Use a opção da assinatura.');

        $eraFixa = (bool) $lancamento->recorrente;

        $removidos = $lancamento->serieRelacionada()
            ->filter(fn ($l) => $l->data->gt(now()->endOfMonth()))
            ->each->delete()
            ->count();

        if ($eraFixa) {
            // Desativa a renovação automática: sem isso a fixa se recriaria sozinha.
            $lancamento->serieRelacionada()->each->update(['recorrente' => false]);
        }

        return back()->with('success', "Pausado: {$removidos} lançamento(s) futuro(s) removido(s). O histórico foi preservado.");
    }

    /**
     * Após salvar: crédito volta para a fatura em Cartões (mês da fatura);
     * o resto volta para a lista no mês do lançamento, com destaque.
     */
    private function destinoAposSalvar(Lancamento $lancamento)
    {
        if ($lancamento->isCreditoCartao()) {
            [$anoFatura, $mesFatura] = array_map('intval', explode('-', $lancamento->faturaChave()));

            return redirect()->route('cartoes.index', ['mes' => $mesFatura, 'ano' => $anoFatura]);
        }

        return redirect()->route('lancamentos.index', [
            'mes' => $lancamento->data->month, 'ano' => $lancamento->data->year, 'destaque' => $lancamento->id,
        ]);
    }

    private function lancamentosSerie(Lancamento $lancamento)
    {
        if ($lancamento->origem_id) {
            $origem = Lancamento::find($lancamento->origem_id);
        } else {
            $origem = $lancamento;
        }

        return Lancamento::where('user_id', $lancamento->user_id)
            ->where(function ($q) use ($origem) {
                $q->where('id', $origem->id)->orWhere('origem_id', $origem->id);
            })
            ->orderBy('parcela_atual')
            ->get();
    }

    private function validar(Request $request): array
    {
        return $this->validate($request, [
            'data' => ['required', 'date'],
            'descricao' => ['required', 'string', 'max:150'],
            'valor' => ['required', 'numeric', 'min:0.01'],
            'tipo' => ['required', 'in:receita,despesa'],
            'categoria_id' => ['nullable', 'exists:categorias,id'],
            'subcategoria_id' => ['nullable', 'exists:subcategorias,id'],
            'forma_pagamento' => ['nullable', 'in:cartao,pix,dinheiro,boleto,outros'],
            'cartao_id' => ['nullable', 'exists:cartoes,id'],
            'recorrente' => ['nullable', 'boolean'],
            'qtd_parcelas' => ['nullable', 'integer', 'min:1', 'max:120'],
            'observacao' => ['nullable', 'string', 'max:500'],
            'abate_saldo' => ['nullable', 'boolean'],
            'propagar' => ['nullable', 'in:todos,mes'],
        ]);
    }

    private function campos(array $data, int $qtdParcelas, int $parcelaAtual, ?int $origemId): array
    {
        $data = collect($data);

        $base = Carbon::parse($data['data']);
        // Parcelas seguintes caem nos meses seguintes (antes todas caíam no mesmo mês).
        $dataParcela = $parcelaAtual > 1 ? $base->copy()->addMonths($parcelaAtual - 1) : $base;

        return [
            'data' => $dataParcela->format('Y-m-d'),
            'descricao' => $parcelaAtual > 1 ? $data['descricao'] . " ({$parcelaAtual}/{$qtdParcelas})" : $data['descricao'],
            'valor' => $data['valor'],
            'tipo' => $data['tipo'],
            'categoria_id' => $data['categoria_id'] ?? null,
            'subcategoria_id' => $data['subcategoria_id'] ?? null,
            'forma_pagamento' => $data['forma_pagamento'] ?? null,
            'cartao_id' => $data['cartao_id'] ?? null,
            'recorrente' => $data['recorrente'] ?? false,
            'qtd_parcelas' => $qtdParcelas,
            'parcela_atual' => $parcelaAtual,
            'origem_id' => $origemId,
            'observacao' => $data['observacao'] ?? null,
            'abate_saldo' => (bool) ($data['abate_saldo'] ?? false),
        ];
    }

    public function subcategorias(Request $request)
    {
        $items = \App\Models\Subcategoria::where('categoria_id', $request->categoria_id)
            ->where('user_id', auth()->id())
            ->orderBy('nome')->get(['id', 'nome']);

        return response()->json($items);
    }
}
