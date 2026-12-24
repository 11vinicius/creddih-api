<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Emprestimo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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

        $isDiario = $validated['periodicidade'] === 'diario';
        $tipoCobrancaDiaria = $isDiario ? $validated['tipo_cobranca_diaria'] : null;
        $diasCobranca = match (true) {
            ! $isDiario => null,
            $tipoCobrancaDiaria === 'seg_sex' => [1, 2, 3, 4, 5],
            $tipoCobrancaDiaria === 'seg_sab' => [1, 2, 3, 4, 5, 6],
            $tipoCobrancaDiaria === 'todos_os_dias' => [1, 2, 3, 4, 5, 6, 7],
            $tipoCobrancaDiaria === 'personalizado' => array_values(array_unique($validated['dias_cobranca'] ?? [])),
            default => null,
        };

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
                'data_pagamento' => null,
                'status' => 'pendente',
                'created_at' => $agora,
                'updated_at' => $agora,
            ], $validated['parcelas']);

            $emprestimo->parcelas()->insert($linhasParcelas);

            return $emprestimo->load([
                ...$this->relacoesClienteCompleto(),
                'parcelas',
            ]);
        });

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
                'parcelas',
            ])
            ->findOrFail($id);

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

        return response()->json([
            'message' => 'Empréstimo atualizado com sucesso!',
            'data' => $emprestimo->fresh([
                ...$this->relacoesClienteCompleto(),
                'parcelas',
            ]),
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