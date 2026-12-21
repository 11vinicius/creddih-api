<?php

namespace Database\Seeders;

use App\Models\Cliente;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EmprestimoSeeder extends Seeder
{
    public function run(): void
    {
        $clientes = Cliente::orderBy('id')->get();

        if ($clientes->isEmpty()) {
            return;
        }

        $periodicidades = ['mensal', 'quinzenal', 'semanal'];
        $tiposCalculo = ['price', 'simples'];
        $statuses = ['ativo', 'ativo', 'ativo', 'quitado', 'inadimplente'];

        $totalEmprestimos = 200;
        $now = now();

        for ($i = 1; $i <= $totalEmprestimos; $i++) {
            $cliente = $clientes[($i - 1) % $clientes->count()];
            $quantidadeParcelas = 10 + (($i - 1) % 11); // 10 a 20 parcelas
            $valorPrincipal = round(1500 + (($i % 25) * 350) + (($i % 7) * 120), 2);
            $taxaJurosMensal = round(1.8 + (($i % 12) * 0.35), 2);
            $taxaAbertura = 50.00;
            $periodicidade = $periodicidades[$i % count($periodicidades)];
            $tipoCalculo = $tiposCalculo[$i % count($tiposCalculo)];
            $status = $statuses[$i % count($statuses)];

            $dataContratacao = Carbon::now()->subMonths(6)->addDays($i);
            $primeiroVencimento = match ($periodicidade) {
                'semanal' => (clone $dataContratacao)->addWeek(),
                'quinzenal' => (clone $dataContratacao)->addDays(15),
                default => (clone $dataContratacao)->addMonth(),
            };

            $jurosTotais = round($valorPrincipal * ($taxaJurosMensal / 100) * ($quantidadeParcelas / 10), 2);
            $valorTotal = round($valorPrincipal + $jurosTotais + $taxaAbertura, 2);
            $valorParcela = round($valorTotal / $quantidadeParcelas, 2);

            DB::table('emprestimos')->updateOrInsert(
                [
                    'cliente_id' => $cliente->id,
                    'observacoes' => "Seed empréstimo #{$i}",
                ],
                [
                    'valor_principal' => $valorPrincipal,
                    'taxa_juros_mensal' => $taxaJurosMensal,
                    'quantidade_parcelas' => $quantidadeParcelas,
                    'periodicidade' => $periodicidade,
                    'tipo_calculo' => $tipoCalculo,
                    'data_contratacao' => $dataContratacao->toDateString(),
                    'primeiro_vencimento' => $primeiroVencimento->toDateString(),
                    'taxa_abertura' => $taxaAbertura,
                    'valor_parcela' => $valorParcela,
                    'valor_total' => $valorTotal,
                    'status' => $status,
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );
        }
    }
}