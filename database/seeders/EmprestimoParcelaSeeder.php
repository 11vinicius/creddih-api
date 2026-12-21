<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EmprestimoParcelaSeeder extends Seeder
{
    public function run(): void
    {
        $emprestimos = DB::table('emprestimos')->orderBy('id')->get();

        foreach ($emprestimos as $emprestimo) {
            $totalParcelas = max(10, (int) $emprestimo->quantidade_parcelas);
            $baseVencimento = Carbon::parse($emprestimo->primeiro_vencimento);

            for ($numero = 1; $numero <= $totalParcelas; $numero++) {
                $vencimento = match ($emprestimo->periodicidade) {
                    'diaria' => (clone $baseVencimento)->addDays($numero - 1),
                    'semanal' => (clone $baseVencimento)->addWeeks($numero - 1),
                    'quinzenal' => (clone $baseVencimento)->addDays(($numero - 1) * 15),
                    default => (clone $baseVencimento)->addMonths($numero - 1),
                };

                $valor = (float) $emprestimo->valor_parcela;
                $status = 'pendente';
                $valorPago = 0.00;
                $dataPagamento = null;

                if ($emprestimo->status === 'quitado' || $numero <= 3) {
                    $status = 'pago';
                    $valorPago = $valor;
                    $dataPagamento = (clone $vencimento)->subDays(1)->toDateString();
                } elseif ($vencimento->isPast() && $emprestimo->status === 'inadimplente') {
                    $status = 'atrasado';
                }

                DB::table('emprestimo_parcelas')->updateOrInsert(
                    [
                        'emprestimo_id' => $emprestimo->id,
                        'numero' => $numero,
                    ],
                    [
                        'vencimento' => $vencimento->toDateString(),
                        'valor' => $valor,
                        'valor_pago' => $valorPago,
                        'data_pagamento' => $dataPagamento,
                        'status' => $status,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }
        }
    }
}