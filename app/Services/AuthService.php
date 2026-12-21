<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class AuthService
{
    public function register(array $data): array
    {
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
        ]);

        $user->assignRole('user');

        $token = JWTAuth::fromUser($user);

        return $this->tokenPayload($token, $user);
    }

    public function meCompleto(): array
    {
        $user = auth('api')->user();

        $user->load([
            'perfilGerente',
            'owner:id,name,email',
            'gerentes' => function ($query) {
                $query->with('perfilGerente')->latest();
            },
            'clientes',
        ]);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'owner_id' => $user->owner_id,
            'ativo' => (bool) $user->ativo,
            'email_verified_at' => $user->email_verified_at,
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
            'roles' => $user->getRoleNames()->values()->all(),
            'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
            'perfil_gerente' => $user->perfilGerente,
            'owner' => $user->owner,
            'gerentes' => $user->owner_id === null ? $user->gerentes : [],
            'clientes' => $user->clientes,
        ];
    }

    public function login(string $email, string $password): array
    {
        $token = auth('api')->attempt([
            'email' => $email,
            'password' => $password,
        ]);

        if (! $token) {
            throw ValidationException::withMessages([
                'email' => ['Credenciais inválidas.'],
            ]);
        }

        /** @var User $user */
        $user = auth('api')->user();

        return $this->tokenPayload($token, $user);
    }

    public function refresh(): array
    {
        $token = auth('api')->refresh();

        /** @var User $user */
        $user = auth('api')->user();

        return $this->tokenPayload($token, $user);
    }

    public function logout(): void
    {
        auth('api')->logout();
    }

    public function me(): array
    {
        /** @var User $user */
        $user = auth('api')->user();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->getRoleNames()->values()->all(),
            'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
        ];
    }

    private function tokenPayload(string $token, User $user): array
    {
        return [
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => auth('api')->factory()->getTTL() * 60,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->getRoleNames()->values()->all(),
            ],
        ];
    }
}