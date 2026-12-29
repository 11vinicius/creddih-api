<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Emprestimo;
use App\Models\EmprestimoParcela;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmprestimoController extends Controller
{
    private const CLIENTE_RELACOES_TELEFONE = [
        'telefones',
        'contatos',
        'numeros',
    ];

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $query = Emprestimo::query()
            ->whereHas('cliente', fn ($q) => $q->where('user_id', $userId))
            ->with($this->relacoesClienteCompleto())
            ->withCount([
                'parcelas',
                'parcelas as parcelas_pagas_count' => fn ($q) => $q->where('status', 'pago'),
            ])
            ->latest();

        if ($request->filled('cliente_id')) {
            $query->where('cliente_id', $request->integer('cliente_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return response()->json($query->paginate(15));
    }

    public function store(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $validated = $request->validate([
            'cliente_id' => [
                'required',
                'integer',
                Rule::exists('clientes', 'id')
                    ->where('user_id', $userId)
                    ->whereNull('deleted_at'),
            ],
            'valor_principal' => ['required', 'numeric', 'min:0.01'],
            'taxa_juros_mensal' => ['nullable', 'numeric', 'min:0'],
            'multa_percentual' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'mora_diaria_percentual' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'mora_minima' => ['nullable', 'numeric', 'min:0'],
            'carencia_dias' => ['nullable', 'integer', 'min:0', 'max:365'],
            'teto_divida' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'quantidade_parcelas' => ['required', 'integer', 'min:1', 'max:120'],
            'periodicidade' => ['required', Rule::in(['semanal', 'quinzenal', 'mensal', 'diario'])],
            'tipo_cobranca_diaria' => [
                'nullable',
                'required_if:periodicidade,diario',
                Rule::in(['seg_sex', 'seg_sab', 'todos_os_dias', 'personalizado']),
            ],
            'dias_cobranca' => [
                'nullable',
                'required_if:tipo_cobranca_diaria,personalizado',
                'array',
                'min:1',
            ],
            'dias_cobranca.*' => ['integer', 'between:1,7'],
            'tipo_calculo' => ['required', Rule::in(['price', 'simples'])],
            'data_contratacao' => ['required', 'date'],
            'primeiro_vencimento' => ['required', 'date'],
            'taxa_abertura' => ['nullable', 'numeric', 'min:0'],
            'valor_parcela' => ['required', 'numeric', 'min:0.01'],
            'valor_total' => ['required', 'numeric', 'min:0.01'],
            'status' => ['required', Rule::in(['ativo', 'pendente', 'quitado', 'inadimplente'])],
            'observacoes' => ['nullable', 'string'],

            'parcelas' => ['required', 'array', 'min:1'],
            'parcelas.*.numero' => ['required', 'integer', 'min:1'],
            'parcelas.*.vencimento' => ['required', 'date'],
            'parcelas.*.valor' => ['required', 'numeric', 'min:0.01'],
        ]);

        [$tipoCobrancaDiaria, $diasCobranca] = $this->resolverConfiguracaoDiaria(
            $validated['periodicidade'],
            $validated['tipo_cobranca_diaria'] ?? null,
            $validated['dias_cobranca'] ?? null
        );

        $emprestimo = DB::transaction(function () use ($validated, $tipoCobrancaDiaria, $diasCobranca) {
            $emprestimo = Emprestimo::create([
                'cliente_id' => $validated['cliente_id'],
                'valor_principal' => $validated['valor_principal'],
                'taxa_juros_mensal' => $validated['taxa_juros_mensal'] ?? 0,
                'multa_percentual' => $validated['multa_percentual'] ?? 0,
                'mora_diaria_percentual' => $validated['mora_diaria_percentual'] ?? 0,
                'mora_minima' => $validated['mora_minima'] ?? 0,
                'carencia_dias' => $validated['carencia_dias'] ?? 0,
                'teto_divida' => $validated['teto_divida'] ?? 0,
                'quantidade_parcelas' => $validated['quantidade_parcelas'],
                'periodicidade' => $validated['periodicidade'],
                'tipo_cobranca_diaria' => $tipoCobrancaDiaria,
                'dias_cobranca' => $diasCobranca,
                'tipo_calculo' => $validated['tipo_calculo'],
                'data_contratacao' => $validated['data_contratacao'],
                'primeiro_vencimento' => $validated['primeiro_vencimento'],
                'taxa_abertura' => $validated['taxa_abertura'] ?? 0,
                'valor_parcela' => $validated['valor_parcela'],
                'valor_total' => $validated['valor_total'],
                'status' => $validated['status'],
                'observacoes' => $validated['observacoes'] ?? null,
            ]);

            $agora = now();
            $linhasParcelas = array_map(fn (array $parcela) => [
                'emprestimo_id' => $emprestimo->id,
                'numero' => $parcela['numero'],
                'vencimento' => $parcela['vencimento'],
                'valor' => $parcela['valor'],
                'valor_pago' => 0,
                'desconto' => 0,
                'data_pagamento' => null,
                'status' => 'pendente',
                'baixado_por' => null,
                'created_at' => $agora,
                'updated_at' => $agora,
            ], $validated['parcelas']);

            $emprestimo->parcelas()->insert($linhasParcelas);

            return $emprestimo->load([
                ...$this->relacoesClienteCompleto(),
                'parcelas' => fn ($q) => $q->with('baixadoPor:id,name')->orderBy('numero'),
            ]);
        });

        $this->prepararEmprestimoParaResposta($emprestimo);

        return response()->json([
            'message' => 'Empréstimo e parcelas cadastrados com sucesso!',
            'data' => $emprestimo,
        ], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $userId = $request->user()->id;

        $emprestimo = Emprestimo::whereHas('cliente', fn ($q) => $q->where('user_id', $userId))
            ->with([
                ...$this->relacoesClienteCompleto(),
                'parcelas' => fn ($q) => $q->with('baixadoPor:id,name')->orderBy('numero'),
            ])
            ->findOrFail($id);

        $this->prepararEmprestimoParaResposta($emprestimo);

        return response()->json(['data' => $emprestimo]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $userId = $request->user()->id;

        $emprestimo = Emprestimo::whereHas('cliente', fn ($q) => $q->where('user_id', $userId))
            ->findOrFail($id);

        $validated = $request->validate([
            'multa_percentual' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'mora_diaria_percentual' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'mora_minima' => ['sometimes', 'numeric', 'min:0'],
            'carencia_dias' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'teto_divida' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'status' => ['sometimes', Rule::in(['ativo', 'pendente', 'quitado', 'inadimplente'])],
            'observacoes' => ['nullable', 'string'],
        ]);

        $emprestimo->update($validated);

        $emprestimoAtualizado = $emprestimo->fresh([
            ...$this->relacoesClienteCompleto(),
            'parcelas' => fn ($q) => $q->with('baixadoPor:id,name')->orderBy('numero'),
        ]);

        if ($emprestimoAtualizado) {
            $this->prepararEmprestimoParaResposta($emprestimoAtualizado);
        }

        return response()->json([
            'message' => 'Empréstimo atualizado com sucesso!',
            'data' => $emprestimoAtualizado,
        ]);
    }

    /**
     * Reparcelar / Renegociar o saldo em aberto de um empréstimo.
     */
    public function reparcelar(Request $request, string $id): JsonResponse
    {
        $userId = $request->user()->id;

        $validated = $request->validate([
            'quantidade_parcelas' => ['required', 'integer', 'min:1', 'max:120'],
            'primeiro_vencimento' => ['required', 'date'],
            'periodicidade' => ['sometimes', Rule::in(['semanal', 'quinzenal', 'mensal', 'diario'])],
            'tipo_cobranca_diaria' => [
                'nullable',
                Rule::in(['seg_sex', 'seg_sab', 'todos_os_dias', 'personalizado']),
            ],
            'dias_cobranca' => ['nullable', 'array', 'min:1'],
            'dias_cobranca.*' => ['integer', 'between:1,7'],
            'tipo_calculo' => ['sometimes', Rule::in(['price', 'simples'])],
            'taxa_juros_mensal' => ['sometimes', 'numeric', 'min:0'],

            // Ajustes financeiros da renegociação
            'valor_acrescimo' => ['nullable', 'numeric', 'min:0'], // multas/juros atraso consolidados
            'valor_desconto' => ['nullable', 'numeric', 'min:0'],  // desconto concedido no acordo
            'valor_entrada' => ['nullable', 'numeric', 'min:0'],   // entrada paga no ato do acordo
            'data_entrada' => ['nullable', 'date'],
            'observacoes' => ['nullable', 'string'],

            // Opcional: caso o frontend já envie a grade de parcelas calculada
            'parcelas' => ['nullable', 'array', 'min:1'],
            'parcelas.*.numero' => ['required_with:parcelas', 'integer', 'min:1'],
            'parcelas.*.vencimento' => ['required_with:parcelas', 'date'],
            'parcelas.*.valor' => ['required_with:parcelas', 'numeric', 'min:0.01'],
        ]);

        $resultado = DB::transaction(function () use ($userId, $id, $validated) {
            $emprestimo = Emprestimo::query()
                ->whereHas('cliente', fn ($q) => $q->where('user_id', $userId))
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($emprestimo->status === 'quitado') {
                throw ValidationException::withMessages([
                    'emprestimo' => ['Não é possível reparcelar um empréstimo já quitado.'],
                ]);
            }

            $parcelas = EmprestimoParcela::query()
                ->where('emprestimo_id', $emprestimo->id)
                ->orderBy('numero')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $parcelasPagas = $parcelas->where('status', 'pago');
            $parcelasEmAberto = $parcelas->where('status', '!=', 'pago');

            if ($parcelasEmAberto->isEmpty()) {
                throw ValidationException::withMessages([
                    'parcelas' => ['Este empréstimo não possui parcelas pendentes para reparcelar.'],
                ]);
            }

            // 1. Calcula o saldo devedor atual considerando pagamentos parciais e descontos
            $saldoEmAberto = round((float) $parcelasEmAberto->sum(
                fn (EmprestimoParcela $p) => max(
                    0,
                    (float) $p->valor - (float) $p->valor_pago - (float) ($p->desconto ?? 0)
                )
            ), 2);

            $acrescimo = round((float) ($validated['valor_acrescimo'] ?? 0), 2);
            $desconto = round((float) ($validated['valor_desconto'] ?? 0), 2);
            $entrada = round((float) ($validated['valor_entrada'] ?? 0), 2);

            if ($desconto > ($saldoEmAberto + $acrescimo)) {
                throw ValidationException::withMessages([
                    'valor_desconto' => ['O desconto não pode ser maior que o saldo devedor acrescido.'],
                ]);
            }

            $saldoNegociado = round($saldoEmAberto + $acrescimo - $desconto - $entrada, 2);

            if ($saldoNegociado <= 0) {
                throw ValidationException::withMessages([
                    'valor_entrada' => ['O saldo restante após desconto e entrada deve ser maior que zero. Utilize a baixa de parcela para quitar.'],
                ]);
            }

            // 2. Define parâmetros financeiros do reparcelamento
            $periodicidade = $validated['periodicidade'] ?? $emprestimo->periodicidade;
            $tipoCobrancaReq = $validated['tipo_cobranca_diaria'] ?? $emprestimo->tipo_cobranca_diaria;
            $diasCobrancaReq = $validated['dias_cobranca'] ?? $emprestimo->dias_cobranca;

            if ($periodicidade === 'diario' && empty($tipoCobrancaReq)) {
                throw ValidationException::withMessages([
                    'tipo_cobranca_diaria' => ['Informe o tipo de cobrança diária para periodicidade diária.'],
                ]);
            }

            if ($periodicidade === 'diario' && $tipoCobrancaReq === 'personalizado' && empty($diasCobrancaReq)) {
                throw ValidationException::withMessages([
                    'dias_cobranca' => ['Informe os dias da semana para cobrança diária personalizada.'],
                ]);
            }

            [$tipoCobrancaDiaria, $diasCobranca] = $this->resolverConfiguracaoDiaria(
                $periodicidade,
                $tipoCobrancaReq,
                $diasCobrancaReq
            );

            $tipoCalculo = $validated['tipo_calculo'] ?? $emprestimo->tipo_calculo;
            $taxaJurosMensal = array_key_exists('taxa_juros_mensal', $validated)
                ? (float) $validated['taxa_juros_mensal']
                : (float) $emprestimo->taxa_juros_mensal;

            $qtdNovasParcelas = (int) $validated['quantidade_parcelas'];
            $primeiroVencimento = Carbon::parse($validated['primeiro_vencimento']);
            $numeroInicial = ((int) $parcelasPagas->max('numero')) + 1;

            // 3. Remove somente as parcelas que não foram pagas
            EmprestimoParcela::query()
                ->whereIn('id', $parcelasEmAberto->pluck('id'))
                ->delete();

            $agora = now();
            $linhasInserir = [];

            // Se houve entrada paga no ato, registra uma parcela já quitada para manter o caixa íntegro
            if ($entrada > 0) {
                $dataEntrada = isset($validated['data_entrada'])
                    ? Carbon::parse($validated['data_entrada'])->format('Y-m-d')
                    : $agora->format('Y-m-d');

                $linhasInserir[] = [
                    'emprestimo_id' => $emprestimo->id,
                    'numero' => $numeroInicial++,
                    'vencimento' => $dataEntrada,
                    'valor' => $entrada,
                    'valor_pago' => $entrada,
                    'desconto' => 0,
                    'data_pagamento' => $dataEntrada,
                    'status' => 'pago',
                    'baixado_por' => $userId,
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ];
            }

            // 4. Monta as novas parcelas (enviadas pelo front ou geradas automaticamente)
            if (! empty($validated['parcelas'])) {
                foreach ($validated['parcelas'] as $index => $item) {
                    $linhasInserir[] = [
                        'emprestimo_id' => $emprestimo->id,
                        'numero' => $numeroInicial + $index,
                        'vencimento' => Carbon::parse($item['vencimento'])->format('Y-m-d'),
                        'valor' => round((float) $item['valor'], 2),
                        'valor_pago' => 0,
                        'desconto' => 0,
                        'data_pagamento' => null,
                        'status' => 'pendente',
                        'baixado_por' => null,
                        'created_at' => $agora,
                        'updated_at' => $agora,
                    ];
                }
            } else {
                $parcelasGeradas = $this->gerarGradeParcelas(
                    saldoBase: $saldoNegociado,
                    quantidade: $qtdNovasParcelas,
                    primeiroVencimento: $primeiroVencimento,
                    periodicidade: $periodicidade,
                    diasCobranca: $diasCobranca,
                    tipoCalculo: $tipoCalculo,
                    taxaJurosMensal: $taxaJurosMensal,
                    numeroInicial: $numeroInicial
                );

                foreach ($parcelasGeradas as $item) {
                    $linhasInserir[] = [
                        'emprestimo_id' => $emprestimo->id,
                        'numero' => $item['numero'],
                        'vencimento' => $item['vencimento'],
                        'valor' => $item['valor'],
                        'valor_pago' => 0,
                        'desconto' => 0,
                        'data_pagamento' => null,
                        'status' => 'pendente',
                        'baixado_por' => null,
                        'created_at' => $agora,
                        'updated_at' => $agora,
                    ];
                }
            }

            $emprestimo->parcelas()->insert($linhasInserir);

            // 5. Atualiza os totais e metadados do empréstimo
            $todasParcelas = EmprestimoParcela::query()
                ->where('emprestimo_id', $emprestimo->id)
                ->orderBy('numero')
                ->get();

            $parcelasPendentesFinais = $todasParcelas->where('status', '!=', 'pago');
            $valorParcelaReferencia = round((float) ($parcelasPendentesFinais->first()?->valor ?? 0), 2);
            $valorTotalAtualizado = round((float) $todasParcelas->sum('valor'), 2);

            $notaHistorico = sprintf(
                '[%s] Reparcelado: saldo anterior R$ %s | acréscimo R$ %s | desconto R$ %s | entrada R$ %s | %dx de R$ %s.%s',
                $agora->format('d/m/Y H:i'),
                number_format($saldoEmAberto, 2, ',', '.'),
                number_format($acrescimo, 2, ',', '.'),
                number_format($desconto, 2, ',', '.'),
                number_format($entrada, 2, ',', '.'),
                $parcelasPendentesFinais->count(),
                number_format($valorParcelaReferencia, 2, ',', '.'),
                ! empty($validated['observacoes']) ? ' Obs: ' . trim($validated['observacoes']) : ''
            );

            $observacoesAtualizadas = trim(
                ($emprestimo->observacoes ? $emprestimo->observacoes . "\n" : '') . $notaHistorico
            );

            $dadosUpdate = [
                'taxa_juros_mensal' => $taxaJurosMensal,
                'quantidade_parcelas' => $todasParcelas->count(),
                'periodicidade' => $periodicidade,
                'tipo_cobranca_diaria' => $tipoCobrancaDiaria,
                'dias_cobranca' => $diasCobranca,
                'tipo_calculo' => $tipoCalculo,
                'primeiro_vencimento' => $primeiroVencimento->format('Y-m-d'),
                'valor_parcela' => $valorParcelaReferencia,
                'valor_total' => $valorTotalAtualizado,
                'status' => 'ativo',
                'observacoes' => $observacoesAtualizadas,
            ];

            if (Schema::hasColumn('emprestimos', 'reparcelamentos_count')) {
                $dadosUpdate['reparcelamentos_count'] = ((int) ($emprestimo->reparcelamentos_count ?? 0)) + 1;
            }

            if (Schema::hasColumn('emprestimos', 'ultimo_reparcelamento_em')) {
                $dadosUpdate['ultimo_reparcelamento_em'] = $agora->format('Y-m-d');
            }

            $emprestimo->update($dadosUpdate);

            $emprestimoFinal = $emprestimo->fresh([
                ...$this->relacoesClienteCompleto(),
                'parcelas' => fn ($q) => $q->with('baixadoPor:id,name')->orderBy('numero'),
            ]);

            if ($emprestimoFinal) {
                $this->prepararEmprestimoParaResposta($emprestimoFinal);
            }

            return [
                'emprestimo' => $emprestimoFinal,
                'resumo' => [
                    'parcelas_pagas_mantidas' => $parcelasPagas->count(),
                    'saldo_anterior_aberto' => $saldoEmAberto,
                    'valor_acrescimo' => $acrescimo,
                    'valor_desconto' => $desconto,
                    'valor_entrada' => $entrada,
                    'saldo_reparcelado' => $saldoNegociado,
                    'novas_parcelas_geradas' => $parcelasPendentesFinais->count(),
                    'valor_nova_parcela' => $valorParcelaReferencia,
                    'novo_valor_total_contrato' => $valorTotalAtualizado,
                ],
            ];
        });

        return response()->json([
            'message' => 'Empréstimo reparcelado com sucesso!',
            'resumo_reparcelamento' => $resultado['resumo'],
            'data' => $resultado['emprestimo'],
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $userId = $request->user()->id;

        $emprestimo = Emprestimo::whereHas('cliente', fn ($q) => $q->where('user_id', $userId))
            ->findOrFail($id);

        $emprestimo->delete();

        return response()->json(['message' => 'Empréstimo excluído com sucesso!']);
    }

    private function prepararEmprestimoParaResposta(Emprestimo $emprestimo): Emprestimo
    {
        if ($emprestimo->relationLoaded('parcelas')) {
            $emprestimo->parcelas->each(function (EmprestimoParcela $parcela) {
                $parcela->setAttribute('desconto', round((float) ($parcela->desconto ?? 0), 2));
                $parcela->append('saldo_restante');
            });
        }

        return $emprestimo;
    }

    private function resolverConfiguracaoDiaria(
        string $periodicidade,
        ?string $tipoCobrancaDiaria,
        ?array $diasCobranca
    ): array {
        $isDiario = $periodicidade === 'diario';
        $tipo = $isDiario ? $tipoCobrancaDiaria : null;

        $dias = match (true) {
            ! $isDiario => null,
            $tipo === 'seg_sex' => [1, 2, 3, 4, 5],
            $tipo === 'seg_sab' => [1, 2, 3, 4, 5, 6],
            $tipo === 'todos_os_dias' => [1, 2, 3, 4, 5, 6, 7],
            $tipo === 'personalizado' => array_values(array_unique(array_map('intval', $diasCobranca ?? []))),
            default => null,
        };

        return [$tipo, $dias];
    }

    private function gerarGradeParcelas(
        float $saldoBase,
        int $quantidade,
        Carbon $primeiroVencimento,
        string $periodicidade,
        ?array $diasCobranca,
        string $tipoCalculo,
        float $taxaJurosMensal,
        int $numeroInicial
    ): array {
        // Converte taxa mensal para taxa equivalente ao período
        $fatorPeriodoMes = match ($periodicidade) {
            'diario' => 1 / 30,
            'semanal' => 7 / 30,
            'quinzenal' => 15 / 30,
            default => 1.0, // mensal
        };

        $taxaPeriodo = ($taxaJurosMensal / 100) * $fatorPeriodoMes;

        if ($taxaPeriodo <= 0) {
            $valorTotal = $saldoBase;
        } elseif ($tipoCalculo === 'price') {
            $fator = pow(1 + $taxaPeriodo, $quantidade);
            $parcelaPrice = $saldoBase * (($taxaPeriodo * $fator) / ($fator - 1));
            $valorTotal = round($parcelaPrice * $quantidade, 2);
        } else {
            // Juros simples
            $valorTotal = round($saldoBase * (1 + ($taxaPeriodo * $quantidade)), 2);
        }

        $valorParcelaBase = floor(($valorTotal / $quantidade) * 100) / 100;
        $diferencaCentavos = round($valorTotal - ($valorParcelaBase * $quantidade), 2);

        $datas = $this->gerarDatasVencimento($primeiroVencimento, $quantidade, $periodicidade, $diasCobranca);
        $parcelas = [];

        for ($i = 0; $i < $quantidade; $i++) {
            // Ajusta eventual diferença de arredondamento na última parcela
            $valor = ($i === $quantidade - 1)
                ? round($valorParcelaBase + $diferencaCentavos, 2)
                : $valorParcelaBase;

            $parcelas[] = [
                'numero' => $numeroInicial + $i,
                'vencimento' => $datas[$i]->format('Y-m-d'),
                'valor' => $valor,
            ];
        }

        return $parcelas;
    }

    private function gerarDatasVencimento(
        Carbon $primeiroVencimento,
        int $quantidade,
        string $periodicidade,
        ?array $diasCobranca
    ): array {
        $datas = [];
        $atual = $primeiroVencimento->copy();

        if ($periodicidade === 'diario') {
            $diasPermitidos = ! empty($diasCobranca) ? $diasCobranca : [1, 2, 3, 4, 5, 6, 7];

            while (count($datas) < $quantidade) {
                // Carbon::dayOfWeekIso -> 1 (Seg) a 7 (Dom)
                if (in_array($atual->dayOfWeekIso, $diasPermitidos, true)) {
                    $datas[] = $atual->copy();
                }
                $atual->addDay();
            }

            return $datas;
        }

        for ($i = 0; $i < $quantidade; $i++) {
            if ($i === 0) {
                $datas[] = $atual->copy();
                continue;
            }

            match ($periodicidade) {
                'semanal' => $atual->addWeek(),
                'quinzenal' => $atual->addDays(15),
                default => $atual->addMonthNoOverflow(),
            };

            $datas[] = $atual->copy();
        }

        return $datas;
    }

    private function relacoesClienteCompleto(): array
    {
        $clienteModel = new Cliente();
        $relacoes = ['cliente'];

        foreach (self::CLIENTE_RELACOES_TELEFONE as $relacao) {
            if (method_exists($clienteModel, $relacao)) {
                $relacoes[] = "cliente.{$relacao}";
            }
        }

        return $relacoes;
    }
}