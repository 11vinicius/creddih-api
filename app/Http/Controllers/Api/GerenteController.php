<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GerentePerfil;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class GerenteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $owner = $request->user();

        if ($owner->owner_id !== null) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        $gerentes = User::query()
            ->where('owner_id', $owner->id)
            ->role('manager', 'api')
            ->with('perfilGerente')
            ->latest()
            ->get();

        return response()->json(['data' => $gerentes]);
    }

    public function store(Request $request): JsonResponse
    {
        $owner = $request->user();

        if ($owner->owner_id !== null) {
            return response()->json(['message' => 'Apenas o proprietário pode cadastrar gerentes.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)],
            'comissao_percentual' => ['required', 'numeric', 'min:0', 'max:100'],
            'telefone' => ['nullable', 'string', 'max:30'],
            'documento' => ['nullable', 'string', 'max:30'],
            'observacoes' => ['nullable', 'string'],
        ]);

        $gerente = DB::transaction(function () use ($owner, $validated) {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'owner_id' => $owner->id,
                'ativo' => true,
            ]);

            $user->assignRole('manager');

            GerentePerfil::create([
                'user_id' => $user->id,
                'owner_id' => $owner->id,
                'comissao_percentual' => $validated['comissao_percentual'],
                'telefone' => $validated['telefone'] ?? null,
                'documento' => $validated['documento'] ?? null,
                'observacoes' => $validated['observacoes'] ?? null,
            ]);

            return $user->load('perfilGerente');
        });

        return response()->json([
            'message' => 'Gerente cadastrado com sucesso.',
            'data' => $gerente,
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $gerente = $this->buscarGerenteDoOwner($request, $id);

        return response()->json(['data' => $gerente]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $gerente = $this->buscarGerenteDoOwner($request, $id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($gerente->id)],
            'password' => ['nullable', 'string', Password::min(8)],
            'ativo' => ['sometimes', 'boolean'],
            'comissao_percentual' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'telefone' => ['nullable', 'string', 'max:30'],
            'documento' => ['nullable', 'string', 'max:30'],
            'observacoes' => ['nullable', 'string'],
        ]);

        DB::transaction(function () use ($gerente, $validated) {
            $userPayload = [];
            if (array_key_exists('name', $validated)) {
                $userPayload['name'] = $validated['name'];
            }
            if (array_key_exists('email', $validated)) {
                $userPayload['email'] = $validated['email'];
            }
            if (! empty($validated['password'])) {
                $userPayload['password'] = Hash::make($validated['password']);
            }
            if (array_key_exists('ativo', $validated)) {
                $userPayload['ativo'] = $validated['ativo'];
            }

            if ($userPayload !== []) {
                $gerente->update($userPayload);
            }

            $perfilPayload = array_intersect_key($validated, array_flip([
                'comissao_percentual',
                'telefone',
                'documento',
                'observacoes',
            ]));

            if ($perfilPayload !== []) {
                $gerente->perfilGerente()->updateOrCreate(
                    ['user_id' => $gerente->id],
                    ['owner_id' => $gerente->owner_id, ...$perfilPayload]
                );
            }
        });

        return response()->json([
            'message' => 'Gerente atualizado com sucesso.',
            'data' => $gerente->fresh('perfilGerente'),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $gerente = $this->buscarGerenteDoOwner($request, $id);
        $gerente->update(['ativo' => false]);

        return response()->json(['message' => 'Gerente desativado com sucesso.']);
    }

    private function buscarGerenteDoOwner(Request $request, int $id): User
    {
        $owner = $request->user();

        if ($owner->owner_id !== null) {
            abort(403, 'Acesso negado.');
        }

        return User::query()
            ->where('owner_id', $owner->id)
            ->role('manager', 'api')
            ->with('perfilGerente')
            ->findOrFail($id);
    }
}