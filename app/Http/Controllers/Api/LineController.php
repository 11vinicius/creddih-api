<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserContact;
use App\Models\WhatsappLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class LineController extends Controller
{
    private function baseUrl(): string
    {
        return rtrim((string) config('services.wa.url', env('WA_SERVICE_URL', 'http://127.0.0.1:3001')), '/');
    }

    private function waClient(int $timeout = 20)
    {
        $req = Http::timeout($timeout);
        $token = config('services.wa.token', env('WA_SERVICE_TOKEN'));

        if ($token) {
            $req = $req->withHeaders(['x-wa-token' => $token]);
        }

        return $req;
    }

    public function index(): JsonResponse
    {
        $lines = WhatsappLine::query()->orderByDesc('id')->get();

        return response()->json([
            'lines' => $lines,
            'data' => $lines,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['nullable', 'integer', 'exists:user_contacts,id'],
            'label' => ['nullable', 'string', 'max:120'],
            'phone_e164' => ['nullable', 'string', 'max:20'],
            'session_key' => ['nullable', 'string', 'max:120'],
        ]);

        $contact = !empty($data['contact_id']) ? UserContact::find($data['contact_id']) : null;
        $sessionKey = $data['session_key']
            ?? ($contact?->whatsapp_instance)
            ?? ($contact ? "contact-{$contact->id}" : 'line-' . uniqid());

        $phone = preg_replace('/\D/', '', (string) ($data['phone_e164'] ?? $contact?->whatsapp ?? '')) ?: null;

        $line = WhatsappLine::firstOrCreate(
            ['session_key' => $sessionKey],
            [
                'user_contact_id' => $contact?->id,
                'label' => $data['label'] ?? ($contact ? "Contato #{$contact->id}" : $sessionKey),
                'phone_e164' => $phone,
                'status' => 'disconnected',
            ]
        );

        if ($contact && !$contact->whatsapp_instance) {
            $contact->forceFill(['whatsapp_instance' => $sessionKey])->save();
        }

        return response()->json([
            'line' => $line,
            'status' => $line->status,
            'qr_data_url' => $line->qr_data_url,
        ], 201);
    }

    public function show(WhatsappLine $line): JsonResponse
    {
        return response()->json(['line' => $line]);
    }

    public function connect(WhatsappLine $line): JsonResponse
    {
        try {
            $response = $this->waClient(20)->post(
                "{$this->baseUrl()}/sessions/{$line->session_key}/connect",
                ['phone' => $line->phone_e164]
            );
            $payload = $response->json() ?? [];
        } catch (\Throwable $e) {
            $line->forceFill([
                'status' => 'disconnected',
                'last_error' => 'Serviço WhatsApp indisponível em 127.0.0.1:3001.',
            ])->save();

            return response()->json([
                'line' => $line,
                'status' => 'disconnected',
                'error' => 'Serviço WhatsApp indisponível em 127.0.0.1:3001.',
            ], 502);
        }

        $status = $payload['status'] ?? 'starting';
        $qrDataUrl = $payload['qr_data_url'] ?? $payload['qr'] ?? null;
        $error = $payload['error'] ?? null;

        $line->forceFill([
            'status' => $status,
            'qr_data_url' => $status === 'connected' ? null : ($qrDataUrl ?: $line->qr_data_url),
            'last_error' => $status === 'connected' ? null : $error,
            'qr_updated_at' => $qrDataUrl ? now() : $line->qr_updated_at,
            'connected_at' => $status === 'connected' ? now() : $line->connected_at,
        ])->save();

        return response()->json([
            'line' => $line,
            'status' => $status,
            'qr_data_url' => $line->qr_data_url,
            'error' => $error,
        ]);
    }

    public function status(WhatsappLine $line): JsonResponse
    {
        try {
            $response = $this->waClient(15)->get(
                "{$this->baseUrl()}/sessions/{$line->session_key}/status"
            );
            $payload = $response->json() ?? [];
        } catch (\Throwable $e) {
            return response()->json([
                'line' => $line,
                'status' => $line->status ?: 'disconnected',
                'qr_data_url' => $line->qr_data_url,
                'error' => 'Serviço WhatsApp indisponível em 127.0.0.1:3001.',
            ], 502);
        }

        $status = $payload['status'] ?? $line->status ?? 'starting';
        $qrDataUrl = $payload['qr_data_url'] ?? $payload['qr'] ?? null;
        $error = $payload['error'] ?? null;

        $line->forceFill([
            'status' => $status,
            'qr_data_url' => $status === 'connected' ? null : ($qrDataUrl ?: $line->qr_data_url),
            'last_error' => $status === 'connected' ? null : $error,
            'qr_updated_at' => $qrDataUrl ? now() : $line->qr_updated_at,
            'connected_at' => $status === 'connected' ? now() : $line->connected_at,
        ])->save();

        return response()->json([
            'line' => $line,
            'status' => $status,
            'qr_data_url' => $line->qr_data_url,
            'error' => $error,
        ]);
    }

    public function logout(WhatsappLine $line): JsonResponse
    {
        try {
            $response = $this->waClient(20)->post(
                "{$this->baseUrl()}/sessions/{$line->session_key}/logout"
            );
            $payload = $response->json() ?? [];
        } catch (\Throwable $e) {
            return response()->json([
                'error' => 'WA_SERVICE_UNAVAILABLE',
                'message' => 'Não foi possível comunicar com o serviço de WhatsApp.',
            ], 502);
        }

        $line->forceFill([
            'status' => 'disconnected',
            'qr_data_url' => null,
            'qr_updated_at' => null,
            'connected_at' => null,
            'last_error' => null,
        ])->save();

        return response()->json([
            'status' => 'disconnected',
            'line' => $line->fresh(),
            'wa' => $payload,
        ]);
    }

    public function destroy(WhatsappLine $line): JsonResponse
    {
        try {
            $this->waClient(10)->post("{$this->baseUrl()}/sessions/{$line->session_key}/logout");
        } catch (\Throwable $e) {
            // ignora falha ao derrubar sessão no Node
        }

        $line->delete();

        return response()->json(['deleted' => true]);
    }

    public function listData(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:40'],
            'contact_id' => ['nullable', 'integer', 'exists:user_contacts,id'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort_by' => ['nullable', 'in:id,label,phone_e164,status,connected_at,created_at'],
            'sort_dir' => ['nullable', 'in:asc,desc'],
        ]);

        $user = $request->user();

        $query = WhatsappLine::query()
            ->with('contact')
            ->where('user_id', $user->id);

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (!empty($validated['contact_id'])) {
            $query->where('user_contact_id', $validated['contact_id']);
        }

        if (!empty($validated['search'])) {
            $search = trim($validated['search']);
            $digits = preg_replace('/\D/', '', $search);

            $query->where(function ($q) use ($search, $digits) {
                $q->where('label', 'like', "%{$search}%")
                    ->orWhere('session_key', 'like', "%{$search}%")
                    ->orWhere('phone_e164', 'like', "%{$search}%");

                if ($digits !== '') {
                    $q->orWhere('phone_e164', 'like', "%{$digits}%");
                }
            });
        }

        $sortBy = $validated['sort_by'] ?? 'id';
        $sortDir = $validated['sort_dir'] ?? 'desc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = $validated['per_page'] ?? 15;
        $paginator = $query->paginate($perPage);

        return response()->json([
            'lines' => $paginator->items(),
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}