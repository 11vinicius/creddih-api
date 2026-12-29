<?php

namespace Database\Seeders;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EmprestimoParcelaSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $batch = [];
        $batchSize = 500;
        $baixadoPorId = User::orderBy('id')->value('id');

        DB::table('emprestimos')
            ->orderBy('id')
            ->chunkById(50, function ($emprestimos) use (&$batch, $batchSize, $now, $baixadoPorId) {
                foreach ($emprestimos as $emprestimo) {
                    $totalParcelas = min(20, max(10, (int) $emprestimo->quantidade_parcelas));
                    $baseVencimento = Carbon::parse($emprestimo->primeiro_vencimento);
                    $valor = (float) $emprestimo->valor_parcela;

                    for ($numero = 1; $numero <= $totalParcelas; $numero++) {
                        $vencimento = match ($emprestimo->periodicidade) {
                            'diario' => (clone $baseVencimento)->addDays($numero - 1),
                            'semanal' => (clone $baseVencimento)->addWeeks($numero - 1),
                            'quinzenal' => (clone $baseVencimento)->addDays(($numero - 1) * 15),
                            default => (clone $baseVencimento)->addMonths($numero - 1),
                        };

                        $status = 'pendente';
                        $valorPago = 0.00;
                        $desconto = 0.00;
                        $dataPagamento = null;
                        $baixadoPor = null;

                        if ($emprestimo->status === 'quitado' || $numero <= 3) {
                            $status = 'pago';
                            $valorPago = $valor;
                            $dataPagamento = (clone $vencimento)->subDays(1)->toDateString();
                            $baixadoPor = $baixadoPorId;
                        } elseif ($vencimento->isPast() && $emprestimo->status === 'inadimplente') {
                            $status = 'atrasado';
                        }

                        $batch[] = [
                            'emprestimo_id' => $emprestimo->id,
                            'numero' => $numero,
                            'vencimento' => $vencimento->toDateString(),
                            'valor' => $valor,
                            'valor_pago' => $valorPago,
                            'desconto' => $desconto,
                            'data_pagamento' => $dataPagamento,
                            'status' => $status,
                            'baixado_por' => $baixadoPor,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];

                        if (count($batch) >= $batchSize) {
                            DB::table('emprestimo_parcelas')->upsert(
                                $batch,
                                ['emprestimo_id', 'numero'],
                                ['vencimento', 'valor', 'valor_pago', 'desconto', 'data_pagamento', 'status', 'baixado_por', 'updated_at']
                            );
                            $batch = [];
                        }
                    }
                }
            });

        if (!empty($batch)) {
            DB::table('emprestimo_parcelas')->upsert(
                $batch,
                ['emprestimo_id', 'numero'],
                ['vencimento', 'valor', 'valor_pago', 'desconto', 'data_pagamento', 'status', 'baixado_por', 'updated_at']
            );
        }
    }
}