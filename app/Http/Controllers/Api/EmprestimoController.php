<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Emprestimo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmprestimoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Emprestimo::query()
            ->with(['cliente:id,nome_completo,cpf,telefone_1'])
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
        $validated = $request->validate([
            'cliente_id' => ['required', 'integer', 'exists:clientes,id'],
            'valor_principal' => ['required', 'numeric', 'min:0.01'],
            'taxa_juros_mensal' => ['nullable', 'numeric', 'min:0'],
            'quantidade_parcelas' => ['required', 'integer', 'min:1', 'max:120'],
            'periodicidade' => ['required', 'in:semanal,quinzenal,mensal,diaria'],
            'tipo_calculo' => ['required', 'in:price,simples'],
            'data_contratacao' => ['required', 'date'],
            'primeiro_vencimento' => ['required', 'date'],
            'taxa_abertura' => ['nullable', 'numeric', 'min:0'],
            'valor_parcela' => ['required', 'numeric', 'min:0.01'],
            'valor_total' => ['required', 'numeric', 'min:0.01'],
            'status' => ['required', 'in:ativo,pendente,quitado,inadimplente'],
            'observacoes' => ['nullable', 'string'],

            'parcelas' => ['required', 'array', 'min:1'],
            'parcelas.*.numero' => ['required', 'integer', 'min:1'],
            'parcelas.*.vencimento' => ['required', 'date'],
            'parcelas.*.valor' => ['required', 'numeric', 'min:0.01'],
        ]);

        $emprestimo = DB::transaction(function () use ($validated) {
            $emprestimo = Emprestimo::create([
                'cliente_id' => $validated['cliente_id'],
                'valor_principal' => $validated['valor_principal'],
                'taxa_juros_mensal' => $validated['taxa_juros_mensal'] ?? 0,
                'quantidade_parcelas' => $validated['quantidade_parcelas'],
                'periodicidade' => $validated['periodicidade'],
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

            return $emprestimo->load(['cliente:id,nome_completo,cpf,telefone_1', 'parcelas']);
        });

        return response()->json([
            'message' => 'Empréstimo e parcelas cadastrados com sucesso!',
            'data' => $emprestimo,
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $emprestimo = Emprestimo::with([
            'cliente:id,nome_completo,cpf,telefone_1',
            'parcelas',
        ])->findOrFail($id);

        return response()->json(['data' => $emprestimo]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $emprestimo = Emprestimo::findOrFail($id);

        $validated = $request->validate([
            'status' => ['sometimes', 'in:ativo,pendente,quitado,inadimplente'],
            'observacoes' => ['nullable', 'string'],
        ]);

        $emprestimo->update($validated);

        return response()->json([
            'message' => 'Empréstimo atualizado com sucesso!',
            'data' => $emprestimo->fresh(['cliente:id,nome_completo,cpf,telefone_1', 'parcelas']),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $emprestimo = Emprestimo::findOrFail($id);
        $emprestimo->delete();

        return response()->json(['message' => 'Empréstimo excluído com sucesso!']);
    }
}