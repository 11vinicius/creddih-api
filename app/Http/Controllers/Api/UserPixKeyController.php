<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserPixKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserPixKeyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $pixKeys = UserPixKey::query()
            ->where('user_id', $userId)
            ->with('user:id,name,email,cpf')
            ->when($request->filled('search'), function ($query) use ($request) {
                $term = (string) $request->string('search');
                $query->where('chave_pix', 'ilike', "%{$term}%");
            })
            ->latest()
            ->paginate(15);

        return response()->json($pixKeys);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'chave_pix' => ['required', 'string', 'max:255'],
        ]);

        $pixKey = UserPixKey::create([
            'user_id' => $user->id,
            'chave_pix' => $validated['chave_pix'],
        ]);

        $pixKey->load('user:id,name,email');

        return response()->json([
            'message' => 'Chave Pix registada com sucesso.',
            'data' => $pixKey,
        ], 201);
    }

    public function show(Request $request, UserPixKey $pixKey): JsonResponse
    {
        $this->ensureOwner($request, $pixKey);
        $pixKey->load('user:id,name,email,cpf');

        return response()->json(['data' => $pixKey]);
    }

    public function update(Request $request, UserPixKey $pixKey): JsonResponse
    {
        $this->ensureOwner($request, $pixKey);

        $validated = $request->validate([
            'chave_pix' => ['required', 'string', 'max:255'],
        ]);

        $pixKey->update([
            'chave_pix' => $validated['chave_pix'],
        ]);

        $pixKey->load('user:id,name,email');

        return response()->json([
            'message' => 'Chave Pix atualizada com sucesso.',
            'data' => $pixKey,
        ]);
    }

    public function destroy(Request $request, UserPixKey $pixKey): JsonResponse
    {
        $this->ensureOwner($request, $pixKey);
        $pixKey->delete();

        return response()->json([
            'message' => 'Chave Pix removida com sucesso.',
        ]);
    }

    private function ensureOwner(Request $request, UserPixKey $pixKey): void
    {
        abort_unless($pixKey->user_id === $request->user()->id, 404);
    }
}