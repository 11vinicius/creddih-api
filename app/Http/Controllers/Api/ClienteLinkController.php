<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClienteLinkController extends Controller
{
    public function gerar(Request $request)
    {
        $hours = (int) $request->input('expires_in_hours', 72);
        $expiresAt = now()->addHours(max(1, min($hours, 720)))->timestamp;

        $payload = base64_encode(json_encode([
            'uid' => $request->user()->id,
            'exp' => $expiresAt,
        ]));
        $payload = rtrim(strtr($payload, '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payload, config('app.key'));
        $token = "{$payload}.{$sig}";

        $origin = $request->headers->get('Origin');
        $refererHost = null;
        $referer = $request->headers->get('Referer');
        if ($referer) {
            $parts = parse_url($referer);
            if (!empty($parts['scheme']) && !empty($parts['host'])) {
                $refererHost = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }

        $frontendUrl = rtrim(
            env('FRONTEND_URL')
                ?: config('app.frontend_url')
                ?: ($origin ?: $refererHost)
                ?: 'http://localhost:5173',
            '/'
        );

        return response()->json([
            'token' => $token,
            'expires_at' => date('c', $expiresAt),
            'url' => "{$frontendUrl}/cadastro/{$token}",
        ]);
    }               

    public function validar(string $token)
    {
        $data = $this->decodeToken($token);
        if (!$data) {
            return response()->json(['message' => 'Link inválido ou expirado.'], 404);
        }

        return response()->json([
            'valid' => true,
            'expires_at' => date('c', $data['exp']),
        ]);
    }

    public function cadastrarPublico(Request $request, string $token)
    {
        $data = $this->decodeToken($token);
        if (!$data) {
            return response()->json(['message' => 'Link inválido ou expirado.'], 422);
        }

        $request->validate([
            'nome_completo' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'cpf' => ['nullable', 'string', 'max:14'],
            'selfie_cliente' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_frente' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_verso' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'comprovante_endereco' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_adicional' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);

        return DB::transaction(function () use ($request, $data) {
            $payload = $request->except([
                'selfie_cliente',
                'documento_frente',
                'documento_verso',
                'comprovante_endereco',
                'documento_adicional',
            ]);

            $payload['user_id'] = $data['uid'];
            $payload['status'] = $payload['status'] ?? 'ativo';

            foreach (['selfie_cliente', 'documento_frente', 'documento_verso', 'comprovante_endereco', 'documento_adicional'] as $campo) {
                if ($request->hasFile($campo)) {
                    $payload[$campo] = $request->file($campo)->store("clientes/{$data['uid']}", 'public');
                }
            }

            $cliente = Cliente::create($payload);

            return response()->json([
                'message' => 'Cadastro enviado com sucesso!',
                'id' => $cliente->id,
            ], 201);
        });
    }

    private function decodeToken(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) return null;

        [$payload, $sig] = $parts;
        $expected = hash_hmac('sha256', $payload, config('app.key'));
        if (!hash_equals($expected, $sig)) return null;

        $json = base64_decode(strtr($payload, '-_', '+/'), true);
        if (!$json) return null;

        $data = json_decode($json, true);
        if (!is_array($data) || empty($data['uid']) || empty($data['exp'])) return null;
        if (time() > (int) $data['exp']) return null;

        return $data;
    }
}