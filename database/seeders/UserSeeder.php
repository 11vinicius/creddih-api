<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $usuarios = [
            ['name' => 'Administrador', 'email' => 'admin@sistema.com.br'],
            ['name' => 'Operador 01', 'email' => 'operador1@sistema.com.br'],
            ['name' => 'Operador 02', 'email' => 'operador2@sistema.com.br'],
        ];

        foreach ($usuarios as $usuario) {
            User::firstOrCreate(
                ['email' => $usuario['email']],
                [
                    'name' => $usuario['name'],
                    'email_verified_at' => now(),
                    'password' => Hash::make('senha123'),
                ]
            );
        }
    }
}