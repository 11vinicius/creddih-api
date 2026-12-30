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
                $term = (string) $request->string('search');
                $query->where(function ($q) use ($term) {
                    $q->where('whatsapp', 'ilike', "%{$term}%")
                        ->orWhere('whatsapp_instance', 'ilike', "%{$term}%");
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
            'whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]+$/'],
            'whatsapp_instance' => ['nullable', 'string', 'max:100'],
        ]);

        $contact = UserContact::create([
            'user_id' => $user->id,
            'whatsapp' => $validated['whatsapp'] ?? null,
            'whatsapp_instance' => $validated['whatsapp_instance'] ?? null,
        ]);

        $contact->load('user:id,name,email');

        return response()->json([
            'message' => 'Contacto e instância WhatsApp registados com sucesso.',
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
            'whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]+$/'],
            'whatsapp_instance' => ['nullable', 'string', 'max:100'],
        ]);

        $contact->update([
            'whatsapp' => array_key_exists('whatsapp', $validated) ? $validated['whatsapp'] : $contact->whatsapp,
            'whatsapp_instance' => array_key_exists('whatsapp_instance', $validated)
                ? $validated['whatsapp_instance']
                : $contact->whatsapp_instance,
        ]);

        $contact->load('user:id,name,email');

        return response()->json([
            'message' => 'Contacto atualizado com sucesso.',
            'data' => $contact,
        ]);
    }

    public function destroy(Request $request, UserContact $contact): JsonResponse
    {
        $this->ensureOwner($request, $contact);
        $contact->delete();

        return response()->json([
            'message' => 'Contacto removido com sucesso.',
        ]);
    }

    private function ensureOwner(Request $request, UserContact $contact): void
    {
        abort_unless($contact->user_id === $request->user()->id, 404);
    }
}