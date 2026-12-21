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

        $periodicidades = ['mensal', 'quinzenal', 'semanal', 'diaria'];
        $tiposCalculo = ['price', 'simples'];
        $statuses = ['ativo', 'ativo', 'ativo', 'quitado', 'inadimplente'];

        for ($i = 1; $i <= 10; $i++) {
            $cliente = $clientes[($i - 1) % $clientes->count()];
            $quantidadeParcelas = 10 + ($i % 5); // 10, 11, 12, 13, 14
            $valorPrincipal = 2000 + ($i * 500);
            $taxaJurosMensal = 2.5 + ($i * 0.25);
            $taxaAbertura = 50.00;
            $periodicidade = $periodicidades[$i % count($periodicidades)];
            $tipoCalculo = $tiposCalculo[$i % count($tiposCalculo)];
            $status = $statuses[$i % count($statuses)];

            $dataContratacao = Carbon::now()->subMonths(4)->addDays($i * 2);
            $primeiroVencimento = (clone $dataContratacao)->addMonth();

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
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }
    }
}