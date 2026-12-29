<?php

namespace Database\Seeders;

use App\Models\Cliente;
use App\Models\User;
use Faker\Factory as Faker;
use Illuminate\Database\Seeder;

class ClienteSeeder extends Seeder
{
    public function run(): void
    {
        $userIds = User::pluck('id')->all();

        if (empty($userIds)) {
            return;
        }

        $faker = Faker::create('pt_BR');
        $faker->seed(20260320);

        $userCount = count($userIds);
        $cidades = ['Várzea Grande', 'Cuiabá', 'Rondonópolis', 'Sinop', 'Sorriso'];
        $convenios = ['INSS', 'Prefeitura', 'Estado MT', 'Privado', null];

        for ($i = 1; $i <= 320; $i++) {
            $cpf = $this->gerarCpfValido($i);
            $userId = $userIds[($i - 1) % $userCount];
            $cidade = $faker->randomElement($cidades);
            $temEmpresa = $i % 3 === 0;

            $tel1 = sprintf('(65) 9%04d-%04d', $faker->numberBetween(8100, 9999), $faker->numberBetween(1000, 9999));
            $tel2 = sprintf('(65) 9%04d-%04d', $faker->numberBetween(8100, 9999), $faker->numberBetween(1000, 9999));
            $tel3 = sprintf('(65) 9%04d-%04d', $faker->numberBetween(8100, 9999), $faker->numberBetween(1000, 9999));

            $lat1 = number_format($faker->latitude(-15.70, -15.55), 6, '.', '');
            $lng1 = number_format($faker->longitude(-56.20, -55.95), 6, '.', '');
            $lat2 = number_format($faker->latitude(-15.70, -15.55), 6, '.', '');
            $lng2 = number_format($faker->longitude(-56.20, -55.95), 6, '.', '');
            $lat3 = number_format($faker->latitude(-15.70, -15.55), 6, '.', '');
            $lng3 = number_format($faker->longitude(-56.20, -55.95), 6, '.', '');

            Cliente::firstOrCreate(
                [
                    'user_id' => $userId,
                    'cpf' => $cpf,
                ],
                [
                    'status' => $faker->randomElement(['ativo', 'ativo', 'ativo', 'inativo']),
                    'nome_completo' => $faker->name(),
                    'tipo_documento' => 'CPF',
                    'empresa_razao_social' => $temEmpresa ? $faker->company() : null,
                    'cnpj_empresa' => $temEmpresa ? $faker->numerify('##############') : null,
                    'inscricao_estadual' => $temEmpresa ? $faker->numerify('#########') : null,
                    'cep_empresa' => $temEmpresa ? $faker->numerify('78######') : null,
                    'telefone_empresa' => $temEmpresa ? sprintf('(65) 3%03d-%04d', $faker->numberBetween(100, 999), $faker->numberBetween(1000, 9999)) : null,
                    'email_empresa' => $temEmpresa ? $faker->companyEmail() : null,
                    'endereco_empresa' => $temEmpresa ? $faker->streetAddress() : null,
                    'convenio' => $faker->randomElement($convenios),
                    'telefone_1_ddi' => '+55',
                    'telefone_1' => $tel1,
                    'telefone_1_quem' => 'Titular',
                    'telefone_2_ddi' => '+55',
                    'telefone_2' => $tel2,
                    'telefone_2_quem' => 'Referência',
                    'telefone_3_ddi' => '+55',
                    'telefone_3' => $tel3,
                    'telefone_3_quem' => 'Contato',
                    'telefone_4_ddi' => '+55',
                    'telefone_4' => null,
                    'telefone_4_quem' => null,
                    'telefone_5_ddi' => '+55',
                    'telefone_5' => null,
                    'telefone_5_quem' => null,
                    'cep' => $faker->numerify('78######'),
                    'estado' => 'MT',
                    'cidade' => $cidade,
                    'endereco' => $faker->streetAddress(),
                    'localizacoes' => [
                        ['nome' => 'Residência', 'link_maps' => "https://maps.google.com/?q={$lat1},{$lng1}"],
                        ['nome' => 'Trabalho', 'link_maps' => "https://maps.google.com/?q={$lat2},{$lng2}"],
                        ['nome' => 'Referência', 'link_maps' => "https://maps.google.com/?q={$lat3},{$lng3}"],
                    ],
                    'comprovante_residencia_path' => null,
                    'selfie_path' => null,
                    'rg_frente_path' => null,
                    'rg_verso_path' => null,
                ]
            );
        }
    }

    private function gerarCpfValido(int $seed): string
    {
        $base = sprintf('%09d', 100000000 + $seed);
        $digits = array_map('intval', str_split($base));

        if (count(array_unique($digits)) === 1) {
            $digits[8] = ($digits[8] + 1) % 10;
        }

        $soma = 0;
        for ($i = 0, $peso = 10; $i < 9; $i++, $peso--) {
            $soma += $digits[$i] * $peso;
        }
        $resto = $soma % 11;
        $digits[] = $resto < 2 ? 0 : 11 - $resto;

        $soma = 0;
        for ($i = 0, $peso = 11; $i < 10; $i++, $peso--) {
            $soma += $digits[$i] * $peso;
        }
        $resto = $soma % 11;
        $digits[] = $resto < 2 ? 0 : 11 - $resto;

        return implode('', $digits);
    }
}