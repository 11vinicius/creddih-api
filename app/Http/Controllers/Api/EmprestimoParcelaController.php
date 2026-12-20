<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmprestimoParcela;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmprestimoParcelaController extends Controller
{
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
            : (float) $parcela->saldo_restante;

        if ($valorRecebido > (float) $parcela->saldo_restante) {
            return response()->json([
                'message' => 'O valor informado é maior que o saldo restante da parcela.',
                'saldo_restante' => $parcela->saldo_restante,
            ], 422);
        }

        $resultado = DB::transaction(function () use ($parcela, $dados, $valorRecebido) {
            $parcelaAtual = EmprestimoParcela::query()
                ->whereKey($parcela->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($parcelaAtual->status === 'pago') {
                return ['ja_pago' => true];
            }

            $novoValorPago = round((float) $parcelaAtual->valor_pago + $valorRecebido, 2);
            $parcelaQuitada = $novoValorPago >= (float) $parcelaAtual->valor;
            $novoStatus = $parcelaQuitada ? 'pago' : 'parcial';

            $parcelaAtual->update([
                'valor_pago' => $novoValorPago,
                'data_pagamento' => $dados['data_pagamento'] ?? now()->format('Y-m-d'),
                'status' => $novoStatus,
            ]);

            $emprestimoQuitado = false;

            if ($parcelaQuitada) {
                $possuiParcelasPendentes = EmprestimoParcela::query()
                    ->where('emprestimo_id', $parcelaAtual->emprestimo_id)
                    ->where('status', '!=', 'pago')
                    ->lockForUpdate()
                    ->exists();

                if (! $possuiParcelasPendentes) {
                    $parcelaAtual->emprestimo()->update([
                        'status' => 'quitado',
                    ]);

                    $emprestimoQuitado = true;
                }
            }

            return [
                'ja_pago' => false,
                'parcela' => $parcelaAtual->fresh()->append('saldo_restante'),
                'emprestimo_quitado' => $emprestimoQuitado,
            ];
        });

        if ($resultado['ja_pago']) {
            return response()->json([
                'message' => 'Esta parcela já está totalmente paga.',
            ], 422);
        }

        /** @var EmprestimoParcela $parcelaAtualizada */
        $parcelaAtualizada = $resultado['parcela'];

        return response()->json([
            'message' => $resultado['emprestimo_quitado']
                ? 'Parcela baixada e empréstimo quitado com sucesso.'
                : ($parcelaAtualizada->status === 'pago'
                    ? 'Parcela baixada (quitada) com sucesso.'
                    : 'Pagamento parcial registrado com sucesso.'),
            'emprestimo_quitado' => $resultado['emprestimo_quitado'],
            'data' => $parcelaAtualizada,
        ]);
    }
}