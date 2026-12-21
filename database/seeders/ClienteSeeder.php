<?php

namespace Database\Seeders;

use App\Models\Cliente;
use App\Models\User;
use Illuminate\Database\Seeder;

class ClienteSeeder extends Seeder
{
    public function run(): void
    {
        $userIds = User::pluck('id')->all();

        for ($i = 1; $i <= 10; $i++) {
            $cpf = sprintf('%03d.%03d.%03d-%02d', 100 + $i, 200 + $i, 300 + $i, 10 + $i);

            Cliente::firstOrCreate(
                ['cpf' => $cpf],
                [
                    'user_id' => $userIds[($i - 1) % count($userIds)] ?? null,
                    'nome_completo' => "Cliente Exemplo {$i}",
                    'email' => "cliente{$i}@exemplo.com.br",
                    'rg' => (string) (1000000 + $i),
                    'data_emissao_rg' => '2018-05-10',
                    'orgao_expedidor' => 'SSP-MT',
                    'sexo' => $i % 2 === 0 ? 'F' : 'M',
                    'estado_civil' => $i % 2 === 0 ? 'casado(a)' : 'solteiro(a)',
                    'data_nascimento' => now()->subYears(25 + $i)->format('Y-m-d'),
                    'telefone_1' => sprintf('(65) 99900-%04d', 1000 + $i),
                    'cep' => '78115-000',
                    'endereco' => "Rua das Flores, {$i}00",
                    'cidade' => 'Várzea Grande',
                    'estado' => 'MT',
                    'status' => 'ativo',
                    'profissao' => 'Autônomo',
                    'renda_mensal' => 2800 + ($i * 250),
                    'tipo_fonte_pagadora' => 'CLT',
                    'nome_empregador' => 'Empresa Local Ltda',
                    'cidade_empregador' => 'Cuiabá',
                    'estado_empregador' => 'MT',
                ]
            );
        }
    }
}