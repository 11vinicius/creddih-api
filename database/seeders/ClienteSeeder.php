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
        $userCount = count($userIds);

        for ($i = 1; $i <= 200; $i++) {
            $cpf = $this->gerarCpfValido($i);

            Cliente::firstOrCreate(
                ['cpf' => $cpf],
                [
                    'user_id' => $userCount > 0 ? $userIds[($i - 1) % $userCount] : null,
                    'nome_completo' => "Cliente Exemplo {$i}",
                    'email' => "cliente{$i}@exemplo.com.br",
                    'rg' => (string) (1000000 + $i),
                    'data_emissao_rg' => '2018-05-10',
                    'orgao_expedidor' => 'SSP-MT',
                    'sexo' => $i % 2 === 0 ? 'F' : 'M',
                    'estado_civil' => $i % 2 === 0 ? 'casado(a)' : 'solteiro(a)',
                    'data_nascimento' => now()->subYears(20 + ($i % 45))->format('Y-m-d'),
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

    private function gerarCpfValido(int $seed): string
    {
        $base = sprintf('%09d', 100000000 + $seed);
        $digits = array_map('intval', str_split($base));

        // Evita sequências repetidas inválidas
        if (count(array_unique($digits)) === 1) {
            $digits[8] = ($digits[8] + 1) % 10;
        }

        // 1º dígito verificador
        $soma = 0;
        for ($i = 0, $peso = 10; $i < 9; $i++, $peso--) {
            $soma += $digits[$i] * $peso;
        }
        $resto = $soma % 11;
        $digits[] = $resto < 2 ? 0 : 11 - $resto;

        // 2º dígito verificador
        $soma = 0;
        for ($i = 0, $peso = 11; $i < 10; $i++, $peso--) {
            $soma += $digits[$i] * $peso;
        }
        $resto = $soma % 11;
        $digits[] = $resto < 2 ? 0 : 11 - $resto;

        $cpf = implode('', $digits);

        return sprintf(
            '%s.%s.%s-%s',
            substr($cpf, 0, 3),
            substr($cpf, 3, 3),
            substr($cpf, 6, 3),
            substr($cpf, 9, 2)
        );
    }
}