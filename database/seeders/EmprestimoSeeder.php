<?php

namespace Database\Seeders;

use App\Models\Cliente;
use Carbon\Carbon;
use Faker\Factory as Faker;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EmprestimoSeeder extends Seeder
{
    public function run(): void
    {
        $clientes = Cliente::orderBy('id')->take(200)->get();

        if ($clientes->isEmpty()) {
            return;
        }

        $faker = Faker::create('pt_BR');
        $faker->seed(20260200);

        $periodicidades = ['mensal', 'quinzenal', 'semanal', 'diario'];
        $tiposCalculo = ['price', 'simples'];
        $tiposCobrancaDiaria = ['seg_sex', 'seg_sab', 'todos_os_dias'];
        $statuses = ['ativo', 'ativo', 'ativo', 'quitado', 'inadimplente'];
        $now = now();

        foreach ($clientes->values() as $index => $cliente) {
            $i = $index + 1;
            $quantidadeParcelas = $faker->numberBetween(10, 20);
            $valorPrincipal = $faker->randomFloat(2, 1500, 12000);
            $taxaJurosMensal = $faker->randomFloat(2, 1.8, 6.5);
            $taxaAbertura = 50.00;
            $periodicidade = $faker->randomElement($periodicidades);
            $tipoCalculo = $faker->randomElement($tiposCalculo);
            $status = $faker->randomElement($statuses);

            $dataContratacao = Carbon::instance(
                $faker->dateTimeBetween('-8 months', '-1 month')
            )->startOfDay();

            $primeiroVencimento = match ($periodicidade) {
                'diario' => (clone $dataContratacao)->addDay(),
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
                    'tipo_cobranca_diaria' => $periodicidade === 'diario'
                        ? $faker->randomElement($tiposCobrancaDiaria)
                        : null,
                    'dias_cobranca' => $periodicidade === 'semanal'
                        ? json_encode([1, 2, 3, 4, 5])
                        : null,
                    'data_contratacao' => $dataContratacao->toDateString(),
                    'primeiro_vencimento' => $primeiroVencimento->toDateString(),
                    'taxa_abertura' => $taxaAbertura,
                    'valor_parcela' => $valorParcela,
                    'valor_total' => $valorTotal,
                    'status' => $status,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }
}