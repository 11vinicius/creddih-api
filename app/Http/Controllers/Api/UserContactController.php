<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserContact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserContactController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $contacts = UserContact::query()
            ->where('user_id', $userId)
            ->with('user:id,name,email,cpf')
            ->when($request->filled('search'), function ($query) use ($request) {
                $term = $request->string('search');
                $query->where(function ($q) use ($term) {
                    $q->where('chave_pix', 'like', "%{$term}%")
                        ->orWhere('whatsapp', 'like', "%{$term}%");
                });
            })
            ->latest()
            ->paginate(15);

        return response()->json($contacts);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'chave_pix' => ['nullable', 'string', 'max:255'],
            'whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]+$/'],
        ]);

        if (UserContact::where('user_id', $user->id)->exists()) {
            return response()->json([
                'message' => 'Este número já está cadastrados.',
            ], 409);
        }

        $contact = UserContact::create([
            ...$validated,
            'user_id' => $user->id,
        ]);

        $contact->load('user:id,name,email');

        return response()->json([
            'message' => 'Contato e chave Pix cadastrados com sucesso.',
            'data' => $contact,
        ], 201);
    }

    public function show(Request $request, UserContact $contact): JsonResponse
    {
        $this->ensureOwner($request, $contact);
        $contact->load('user:id,name,email,cpf');

        return response()->json(['data' => $contact]);
    }

    public function update(Request $request, UserContact $contact): JsonResponse
    {
        $this->ensureOwner($request, $contact);

        $validated = $request->validate([
            'chave_pix' => ['nullable', 'string', 'max:255'],
            'whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]+$/'],
        ]);

        $contact->update($validated);
        $contact->load('user:id,name,email');

        return response()->json([
            'message' => 'Contato e chave Pix atualizados com sucesso.',
            'data' => $contact,
        ]);
    }

    public function destroy(Request $request, UserContact $contact): JsonResponse
    {
        $this->ensureOwner($request, $contact);
        $contact->delete();

        return response()->json([
            'message' => 'Contato removido com sucesso.',
        ]);
    }

    private function ensureOwner(Request $request, UserContact $contact): void
    {
        abort_unless($contact->user_id === $request->user()->id, 404);
    }
}