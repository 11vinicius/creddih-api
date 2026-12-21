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
     * Dar baixa (total, parcial ou com excedente aplicado nas próximas parcelas).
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

        $dataPagamento = $dados['data_pagamento'] ?? now()->format('Y-m-d');

        $resultado = DB::transaction(function () use ($parcela, $dados, $dataPagamento) {
            $parcelaAtual = EmprestimoParcela::query()
                ->whereKey($parcela->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($parcelaAtual->status === 'pago') {
                return ['erro' => 'ja_pago'];
            }

            $saldoRestanteAtual = round((float) $parcelaAtual->valor - (float) $parcelaAtual->valor_pago, 2);

            // Se não informar valor_pago, quita o saldo restante automaticamente
            $valorRecebido = isset($dados['valor_pago'])
                ? round((float) $dados['valor_pago'], 2)
                : $saldoRestanteAtual;

            $valorAplicadoNaAtual = min($valorRecebido, $saldoRestanteAtual);
            $excedente = round(max(0, $valorRecebido - $saldoRestanteAtual), 2);

            $novoValorPagoAtual = round((float) $parcelaAtual->valor_pago + $valorAplicadoNaAtual, 2);
            $parcelaQuitada = $novoValorPagoAtual >= (float) $parcelaAtual->valor - 0.0001;

            $parcelaAtual->update([
                'valor_pago' => $parcelaQuitada ? (float) $parcelaAtual->valor : $novoValorPagoAtual,
                'data_pagamento' => $dataPagamento,
                'status' => $parcelaQuitada ? 'pago' : 'pendente',
            ]);

            $parcelasAtualizadas = [$parcelaAtual->fresh()->append('saldo_restante')];

            // Aplica o excedente nas próximas parcelas pendentes do empréstimo
            if ($excedente > 0.0001) {
                $proximasParcelas = EmprestimoParcela::query()
                    ->where('emprestimo_id', $parcelaAtual->emprestimo_id)
                    ->where('id', '!=', $parcelaAtual->id)
                    ->where('status', '!=', 'pago')
                    ->orderBy('vencimento')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($proximasParcelas as $proxima) {
                    if ($excedente <= 0.0001) {
                        break;
                    }

                    $saldoProxima = round((float) $proxima->valor - (float) $proxima->valor_pago, 2);
                    if ($saldoProxima <= 0.0001) {
                        continue;
                    }

                    $aplicado = min($excedente, $saldoProxima);
                    $novoPagoProxima = round((float) $proxima->valor_pago + $aplicado, 2);
                    $proximaQuitada = $novoPagoProxima >= (float) $proxima->valor - 0.0001;

                    $proxima->update([
                        'valor_pago' => $proximaQuitada ? (float) $proxima->valor : $novoPagoProxima,
                        'data_pagamento' => $dataPagamento,
                        'status' => $proximaQuitada ? 'pago' : 'pendente',
                    ]);

                    $excedente = round($excedente - $aplicado, 2);
                    $parcelasAtualizadas[] = $proxima->fresh()->append('saldo_restante');
                }
            }

            $possuiParcelasPendentes = EmprestimoParcela::query()
                ->where('emprestimo_id', $parcelaAtual->emprestimo_id)
                ->where('status', '!=', 'pago')
                ->lockForUpdate()
                ->exists();

            $emprestimoQuitado = false;
            $parcelaFinal = $parcelaAtual->fresh()->append('saldo_restante');

            if (! $possuiParcelasPendentes) {
                $parcelaAtual->emprestimo()->update(['status' => 'quitado']);
                $emprestimoQuitado = true;
            } elseif ($parcelaFinal->status === 'pago') {
                $parcelaAtual->emprestimo()->update(['status' => 'ativo']);
            } else {
                $parcelaAtual->emprestimo()
                    ->where('status', '!=', 'quitado')
                    ->update(['status' => 'pendente']);
            }

            return [
                'erro' => null,
                'parcela' => $parcelaFinal,
                'parcelas_atualizadas' => $parcelasAtualizadas,
                'excedente_nao_aplicado' => $excedente,
                'emprestimo_quitado' => $emprestimoQuitado,
                'pagamento_parcial' => $parcelaFinal->status !== 'pago',
            ];
        });

        if ($resultado['erro'] === 'ja_pago') {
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
                    ? 'Parcela baixada (quitada); empréstimo ativo.'
                    : 'Pagamento parcial registrado; parcela e empréstimo permanecem pendentes.'),
            'emprestimo_quitado' => $resultado['emprestimo_quitado'],
            'pagamento_parcial' => $resultado['pagamento_parcial'],
            'excedente_nao_aplicado' => $resultado['excedente_nao_aplicado'],
            'data' => $parcelaAtualizada,
            'parcelas_atualizadas' => $resultado['parcelas_atualizadas'],
        ]);
    }
}