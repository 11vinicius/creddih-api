<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmprestimoParcela;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmprestimoParcelaController extends Controller
{
    // ... outros métodos (index, store, show, update, destroy) ...

    /**
     * Dar baixa (total ou parcial) em uma parcela.
     */
    public function baixar(Request $request, EmprestimoParcela $parcela): JsonResponse
    {
        if ($parcela->status === 'pago') {
            return response()->json([
                'message' => 'Esta parcela já está totalmente paga.',
            ], 422);
        }

        $dados = $request->validate([
            'valor_pago' => ['nullable', 'numeric', 'min:0.01'],
            'data_pagamento' => ['nullable', 'date_format:Y-m-d'],
        ]);

        // Se não informar valor_pago, quita o saldo restante automaticamente
        $valorRecebido = isset($dados['valor_pago'])
            ? (float) $dados['valor_pago']
            : $parcela->saldo_restante;

        if ($valorRecebido > $parcela->saldo_restante) {
            return response()->json([
                'message' => 'O valor informado é maior que o saldo restante da parcela.',
                'saldo_restante' => $parcela->saldo_restante,
            ], 422);
        }

        $novoValorPago = (float) $parcela->valor_pago + $valorRecebido;
        $novoStatus = $novoValorPago >= (float) $parcela->valor ? 'pago' : 'parcial';

        $parcela->update([
            'valor_pago' => $novoValorPago,
            'data_pagamento' => $dados['data_pagamento'] ?? now()->format('Y-m-d'),
            'status' => $novoStatus,
        ]);

        return response()->json([
            'message' => $novoStatus === 'pago'
                ? 'Parcela baixada (quitada) com sucesso.'
                : 'Pagamento parcial registrado com sucesso.',
            'data' => $parcela->fresh()->append('saldo_restante'),
        ]);
    }
}