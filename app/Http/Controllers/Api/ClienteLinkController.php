<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ClienteLinkController extends Controller
{
    private const CAMPOS_DOCUMENTOS = [
        'selfie_cliente',
        'documento_frente',
        'documento_verso',
        'comprovante_endereco',
        'documento_adicional',
    ];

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
            config('app.frontend_url')
                ?: env('FRONTEND_URL')
                ?: ($origin ?: $refererHost)
                ?: 'http://187.127.59.110',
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

        $userId = (int) $data['uid'];

        if ($request->exists('cpf')) {
            $request->merge(['cpf' => $this->normalizarCpf($request->input('cpf'))]);
        }

        $request->validate([
            'nome_completo' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'cpf' => [
                'nullable',
                'string',
                'size:11',
                Rule::unique('clientes', 'cpf')
                    ->where(fn ($query) => $query->where('user_id', $userId)),
            ],
            'selfie_cliente' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_frente' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_verso' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'comprovante_endereco' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_adicional' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ], [
            'cpf.size' => 'O CPF deve conter exatamente 11 dígitos.',
            'cpf.unique' => 'Este CPF já está cadastrado para este usuário.',
        ]);

        $payload = $request->except(self::CAMPOS_DOCUMENTOS);
        $payload['user_id'] = $userId;
        $payload['status'] = $payload['status'] ?? 'ativo';

        foreach (self::CAMPOS_DOCUMENTOS as $campo) {
            if ($request->hasFile($campo)) {
                $payload[$campo] = $request->file($campo)->store("clientes/{$userId}", 'public');
            }
        }

        try {
            $cliente = DB::transaction(function () use ($payload) {
                return Cliente::create($payload);
            });
        } catch (QueryException $e) {
            $this->removerDocumentosEnviados($request, $payload);

            if ($this->isCpfDuplicado($e)) {
                $mensagem = 'Este CPF já está cadastrado para este usuário.';

                return response()->json([
                    'message' => $mensagem,
                    'errors' => [
                        'cpf' => [$mensagem],
                    ],
                ], 422);
            }

            throw $e;
        }

        return response()->json([
            'message' => 'Cadastro enviado com sucesso!',
            'id' => $cliente->id,
        ], 201);
    }

    private function normalizarCpf(mixed $cpf): ?string
    {
        if ($cpf === null) {
            return null;
        }

        $digitos = preg_replace('/\D+/', '', (string) $cpf);

        return $digitos === '' ? null : $digitos;
    }

    private function isCpfDuplicado(QueryException $e): bool
    {
        $code = $e->errorInfo[1] ?? null;
        $sqlState = $e->errorInfo[0] ?? null;

        return in_array($code, [1062], true)
            || in_array($sqlState, ['23000', '23505'], true);
    }

    private function removerDocumentosEnviados(Request $request, array $payload): void
    {
        foreach (self::CAMPOS_DOCUMENTOS as $campo) {
            if ($request->hasFile($campo) && !empty($payload[$campo])) {
                Storage::disk('public')->delete($payload[$campo]);
            }
        }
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