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
            'whatsapp' => isset($data['whatsapp']) && $data['whatsapp'] !== null
                ? preg_replace('/\D/', '', $data['whatsapp'])
                : null,
            'password' => $data['password'],
        ]);

        $user->assignRole('user');

        $token = JWTAuth::fromUser($user);

        return $this->tokenPayload($token, $user);
    }

    public function updateProfile(User $user, array $data): array
    {
        $payload = [];

        if (array_key_exists('name', $data)) {
            $payload['name'] = $data['name'];
        }

        if (array_key_exists('email', $data)) {
            $payload['email'] = $data['email'];
        }

        if (array_key_exists('cpf', $data)) {
            $payload['cpf'] = $data['cpf'] ? preg_replace('/\D/', '', $data['cpf']) : null;
        }

        if (array_key_exists('whatsapp', $data)) {
            $payload['whatsapp'] = $data['whatsapp'] ? preg_replace('/\D/', '', $data['whatsapp']) : null;
        }

        if (array_key_exists('chave_pix', $data)) {
            $payload['chave_pix'] = $data['chave_pix'];
        }

        if (! empty($data['password'])) {
            $payload['password'] = $data['password']; // Model User já tem cast 'hashed'
        }

        if ($payload !== []) {
            $user->update($payload);
        }

        // Se for gerente e tiver perfil_gerente, sincroniza documento/telefone/chave_pix caso existam lá
        if ($user->perfilGerente) {
            $perfilPayload = [];
            if (array_key_exists('cpf', $data)) {
                $perfilPayload['documento'] = $payload['cpf'];
            }
            if (array_key_exists('whatsapp', $data)) {
                $perfilPayload['telefone'] = $payload['whatsapp'];
            }
            if (array_key_exists('chave_pix', $data)) {
                $perfilPayload['chave_pix'] = $payload['chave_pix'];
            }
            if ($perfilPayload !== []) {
                $user->perfilGerente->update($perfilPayload);
            }
        }

        return $this->meCompleto();
    }

    public function meCompleto(): array
    {
        /** @var User $user */
        $user = auth('api')->user();

        $user->refresh();
        $user->load([
            'perfilGerente',
            'owner:id,name,email',
            'gerentes' => function ($query) {
                $query->with('perfilGerente')->latest();
            },
            'clientes',
        ]);

        $roles = $user->getRoleNames()->values()->all();
        $permissions = $user->getAllPermissions()->pluck('name')->values()->all();
        $isAdmin = in_array('admin', $roles, true);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'cpf' => $user->cpf,
            'whatsapp' => $user->whatsapp,
            'chave_pix' => $user->chave_pix,
            'owner_id' => $user->owner_id,
            'ativo' => (bool) $user->ativo,
            'email_verified_at' => $user->email_verified_at,
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
            'roles' => $roles,
            'permissions' => $permissions,
            'is_admin' => $isAdmin,
            'perfil_gerente' => $user->perfilGerente,
            'owner' => $user->owner,
            'gerentes' => ($isAdmin && $user->owner_id === null) ? $user->gerentes : [],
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
            'whatsapp' => $user->whatsapp,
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
                'whatsapp' => $user->whatsapp,
                'roles' => $user->getRoleNames()->values()->all(),
            ],
        ];
    }
}