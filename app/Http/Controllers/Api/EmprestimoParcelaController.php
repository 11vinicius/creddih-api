<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmprestimoParcela;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmprestimoParcelaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $usuario = $request->user();

        $dados = $request->validate([
            'status' => ['nullable', 'in:pendente,pago,atrasado'],
            'emprestimo_id' => ['nullable', 'integer', 'exists:emprestimos,id'],
            'vencimento_inicio' => ['nullable', 'date_format:Y-m-d'],
            'vencimento_fim' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = EmprestimoParcela::query()
            ->with([
                'emprestimo:id,cliente_id,status,valor_total',
                'emprestimo.cliente',
            ])
            ->whereHas('emprestimo.cliente', function ($q) use ($usuario) {
                $q->where('user_id', $usuario->id);
            })
            ->when(! empty($dados['status']), fn ($q) => $q->where('status', $dados['status']))
            ->when(! empty($dados['emprestimo_id']), fn ($q) => $q->where('emprestimo_id', $dados['emprestimo_id']))
            ->when(! empty($dados['vencimento_inicio']), fn ($q) => $q->whereDate('vencimento', '>=', $dados['vencimento_inicio']))
            ->when(! empty($dados['vencimento_fim']), fn ($q) => $q->whereDate('vencimento', '<=', $dados['vencimento_fim']))
            ->orderBy('vencimento')
            ->orderBy('id');

        $perPage = $dados['per_page'] ?? 15;
        $parcelas = $query->paginate($perPage);

        $parcelas->getCollection()->transform(function (EmprestimoParcela $parcela) {
            return $parcela->append('saldo_restante');
        });

        return response()->json($parcelas);
    }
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
        $usuarioId = $request->user()?->id;

        $resultado = DB::transaction(function () use ($parcela, $dados, $dataPagamento, $usuarioId) {
            $parcelaAtual = EmprestimoParcela::query()
                ->whereKey($parcela->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($parcelaAtual->status === 'pago') {
                return ['erro' => 'ja_pago'];
            }

            $descontoAtual = (float) ($parcelaAtual->desconto ?? 0);
            $saldoRestanteAtual = round(max(0, (float) $parcelaAtual->valor - (float) $parcelaAtual->valor_pago - $descontoAtual), 2);

            // Se não informar valor_pago, quita o saldo restante automaticamente
            $valorRecebido = isset($dados['valor_pago'])
                ? round((float) $dados['valor_pago'], 2)
                : $saldoRestanteAtual;

            $valorAplicadoNaAtual = min($valorRecebido, $saldoRestanteAtual);
            $excedente = round(max(0, $valorRecebido - $saldoRestanteAtual), 2);

            $novoValorPagoAtual = round((float) $parcelaAtual->valor_pago + $valorAplicadoNaAtual, 2);
            $parcelaQuitada = ($novoValorPagoAtual + $descontoAtual) >= (float) $parcelaAtual->valor - 0.0001;

            $parcelaAtual->update([
                'valor_pago' => $parcelaQuitada
                    ? round(max(0, (float) $parcelaAtual->valor - $descontoAtual), 2)
                    : $novoValorPagoAtual,
                'data_pagamento' => $dataPagamento,
                'status' => $parcelaQuitada ? 'pago' : 'pendente',
                'baixado_por' => $usuarioId,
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

                    $descontoProxima = (float) ($proxima->desconto ?? 0);
                    $saldoProxima = round(max(0, (float) $proxima->valor - (float) $proxima->valor_pago - $descontoProxima), 2);
                    if ($saldoProxima <= 0.0001) {
                        continue;
                    }

                    $aplicado = min($excedente, $saldoProxima);
                    $novoPagoProxima = round((float) $proxima->valor_pago + $aplicado, 2);
                    $proximaQuitada = ($novoPagoProxima + $descontoProxima) >= (float) $proxima->valor - 0.0001;

                    $proxima->update([
                        'valor_pago' => $proximaQuitada
                            ? round(max(0, (float) $proxima->valor - $descontoProxima), 2)
                            : $novoPagoProxima,
                        'data_pagamento' => $dataPagamento,
                        'status' => $proximaQuitada ? 'pago' : 'pendente',
                        'baixado_por' => $usuarioId,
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

    public function pagamentosDoDia(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'data' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $data = $dados['data'] ?? now()->format('Y-m-d');

        $parcelasPagas = EmprestimoParcela::query()
            ->with([
                'emprestimo:id,cliente_id,status',
                'emprestimo.cliente',
                'baixadoPor:id,name',
            ])
            ->whereDate('data_pagamento', $data)
            ->where('valor_pago', '>', 0)
            ->orderByDesc('updated_at')
            ->orderBy('id')
            ->get();

        $pagamentos = $parcelasPagas->map(function (EmprestimoParcela $parcela) {
            $emprestimo = $parcela->emprestimo;
            $cliente = $emprestimo?->cliente;
            $usuarioBaixa = $parcela->baixadoPor;

            $nomeCliente = $cliente?->nome
                ?? $cliente?->nome_completo
                ?? $cliente?->razao_social
                ?? $cliente?->name;

            $documentoCliente = $cliente?->cpf_cnpj
                ?? $cliente?->cpf
                ?? $cliente?->cnpj
                ?? $cliente?->documento;

            $desconto = round((float) ($parcela->desconto ?? 0), 2);
            $saldoRestante = round(max(0, (float) $parcela->valor - (float) $parcela->valor_pago - $desconto), 2);

            return [
                'parcela_id' => $parcela->id,
                'emprestimo_id' => $parcela->emprestimo_id,
                'numero_parcela' => $parcela->numero ?? null,
                'vencimento' => $parcela->vencimento,
                'pagamento' => [
                    'data_pagamento' => $parcela->data_pagamento,
                    'valor_parcela' => (float) $parcela->valor,
                    'valor_pago' => (float) $parcela->valor_pago,
                    'desconto' => $desconto,
                    'saldo_restante' => $saldoRestante,
                    'status' => $parcela->status,
                    'baixado_por' => $usuarioBaixa ? [
                        'id' => $usuarioBaixa->id,
                        'nome' => $usuarioBaixa->name,
                    ] : null,
                ],
                'cliente' => $cliente ? [
                    'id' => $cliente->id,
                    'nome' => $nomeCliente,
                    'documento' => $documentoCliente,
                    'telefone' => $cliente->telefone ?? $cliente->celular ?? null,
                ] : null,
            ];
        });

        return response()->json([
            'data_referencia' => $data,
            'quantidade' => $pagamentos->count(),
            'total_recebido' => round((float) $parcelasPagas->sum('valor_pago'), 2),
            'total_descontos' => round((float) $parcelasPagas->sum(fn (EmprestimoParcela $p) => (float) ($p->desconto ?? 0)), 2),
            'pagamentos' => $pagamentos,
        ]);
    }

    public function baixarComDesconto(Request $request, EmprestimoParcela $parcela): JsonResponse
    {
        if ($parcela->status === 'pago') {
            return response()->json([
                'message' => 'Esta parcela já está totalmente paga.',
            ], 422);
        }

        $dados = $request->validate([
            'valor_pago' => ['required', 'numeric', 'min:0.01'],
            'data_pagamento' => ['nullable', 'date_format:Y-m-d'],
            'permitir_excedente' => ['nullable', 'boolean'],
        ]);

        $dataPagamento = $dados['data_pagamento'] ?? now()->format('Y-m-d');
        $permitirExcedente = (bool) ($dados['permitir_excedente'] ?? false);
        $usuarioId = $request->user()?->id;

        $resultado = DB::transaction(function () use ($parcela, $dados, $dataPagamento, $permitirExcedente, $usuarioId) {
            $parcelaAtual = EmprestimoParcela::query()
                ->whereKey($parcela->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($parcelaAtual->status === 'pago') {
                return ['erro' => 'ja_pago'];
            }

            $valorParcela = (float) $parcelaAtual->valor;
            $pagoAnterior = (float) $parcelaAtual->valor_pago;
            $descontoAnterior = (float) ($parcelaAtual->desconto ?? 0);

            $saldoRestante = round(max(0, $valorParcela - $pagoAnterior - $descontoAnterior), 2);
            $valorRecebido = round((float) $dados['valor_pago'], 2);

            if ($valorRecebido > $saldoRestante + 0.0001 && ! $permitirExcedente) {
                return [
                    'erro' => 'excedente',
                    'saldo_restante' => $saldoRestante,
                ];
            }

            $valorAplicado = min($valorRecebido, $saldoRestante);
            $descontoGerado = round(max(0, $saldoRestante - $valorAplicado), 2);
            $excedente = round(max(0, $valorRecebido - $saldoRestante), 2);

            $novoValorPago = round($pagoAnterior + $valorAplicado, 2);
            $novoDesconto = round($descontoAnterior + $descontoGerado, 2);

            $parcelaAtual->update([
                'valor_pago' => $novoValorPago,
                'desconto' => $novoDesconto,
                'data_pagamento' => $dataPagamento,
                'status' => 'pago',
                'baixado_por' => $usuarioId,
            ]);

            $possuiParcelasPendentes = EmprestimoParcela::query()
                ->where('emprestimo_id', $parcelaAtual->emprestimo_id)
                ->where('status', '!=', 'pago')
                ->lockForUpdate()
                ->exists();

            $emprestimoQuitado = false;
            if (! $possuiParcelasPendentes) {
                $parcelaAtual->emprestimo()->update(['status' => 'quitado']);
                $emprestimoQuitado = true;
            }

            $parcelaAtualizada = $parcelaAtual->fresh()->append('saldo_restante');

            return [
                'erro' => null,
                'parcela' => $parcelaAtualizada,
                'saldo_restante_anterior' => $saldoRestante,
                'saldo_restante_apos_baixa' => $parcelaAtualizada->saldo_restante,
                'desconto_aplicado' => $descontoGerado,
                'excedente_nao_aplicado' => $excedente,
                'emprestimo_quitado' => $emprestimoQuitado,
            ];
        });

        if ($resultado['erro'] === 'ja_pago') {
            return response()->json([
                'message' => 'Esta parcela já está totalmente paga.',
            ], 422);
        }

        if ($resultado['erro'] === 'excedente') {
            return response()->json([
                'message' => 'O valor informado é maior que o saldo restante da parcela.',
                'saldo_restante' => $resultado['saldo_restante'],
            ], 422);
        }

        return response()->json([
            'message' => $resultado['emprestimo_quitado']
                ? 'Parcela baixada com desconto e empréstimo quitado com sucesso.'
                : 'Parcela baixada com desconto aplicado ao saldo restante.',
            'saldo_restante_anterior' => $resultado['saldo_restante_anterior'],
            'saldo_restante_apos_baixa' => $resultado['saldo_restante_apos_baixa'],
            'desconto_aplicado' => $resultado['desconto_aplicado'],
            'excedente_nao_aplicado' => $resultado['excedente_nao_aplicado'],
            'emprestimo_quitado' => $resultado['emprestimo_quitado'],
            'data' => $resultado['parcela'],
        ]);
    }
}   