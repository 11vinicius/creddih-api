<?php

namespace App\Services;

use App\Models\WhatsappLine;
use Illuminate\Support\Facades\Http;

class WhatsAppGatewayService
{
    private function baseUrl(): string
    {
        return rtrim((string) config('services.wa.url', 'http://127.0.0.1:3001'), '/');
    }

    private function client()
    {
        $req = Http::timeout(20);
        $token = config('services.wa.token');
        if ($token) {
            $req = $req->withHeaders(['x-wa-token' => $token]);
        }
        return $req;
    }

    public function syncStatus(WhatsappLine $line): WhatsappLine
    {
        try {
            $res = $this->client()->get("{$this->baseUrl()}/sessions/{$line->session_key}/status");
            $payload = $res->json() ?? [];
        } catch (\Throwable $e) {
            $line->forceFill([
                'status' => 'disconnected',
                'last_error' => 'Serviço WhatsApp indisponível.',
            ])->save();

            return $line;
        }

        $status = $payload['status'] ?? $line->status ?? 'disconnected';
        $qrDataUrl = $payload['qr_data_url'] ?? $payload['qr'] ?? null;
        $error = $payload['error'] ?? null;

        $line->forceFill([
            'status' => $status,
            'qr_data_url' => $status === 'connected' ? null : ($qrDataUrl ?: $line->qr_data_url),
            'last_error' => $status === 'connected' ? null : $error,
            'qr_updated_at' => $qrDataUrl ? now() : $line->qr_updated_at,
            'connected_at' => $status === 'connected' ? ($line->connected_at ?? now()) : $line->connected_at,
        ])->save();

        return $line;
    }

    /**
     * @return array{ok:bool, code:string, message_id:?string, chat_id:?string, error:?string}
     */
    public function sendMessage(string $sessionKey, string $phone, string $message): array
    {
        try {
            $res = $this->client()->post("{$this->baseUrl()}/sessions/{$sessionKey}/send", [
                'phone' => $phone,
                'message' => $message,
            ]);
            $payload = $res->json() ?? [];

            if ($res->successful() && !empty($payload['ok'])) {
                return [
                    'ok' => true,
                    'code' => 'SENT',
                    'message_id' => $payload['message_id'] ?? null,
                    'chat_id' => $payload['chat_id'] ?? null,
                    'error' => null,
                ];
            }

            $code = (string) ($payload['error'] ?? "HTTP_{$res->status()}");
            return [
                'ok' => false,
                'code' => $code,
                'message_id' => null,
                'chat_id' => null,
                'error' => $payload['detail'] ?? $code,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'code' => 'SERVICE_UNAVAILABLE',
                'message_id' => null,
                'chat_id' => null,
                'error' => $e->getMessage(),
            ];
        }
    }
}